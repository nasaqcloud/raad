#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/nginx_sync.sh — مزامنة Nginx مع cPanel (نمط nginx_apache)
#
#  apply    توليد الإعداد من httpd.conf + إعدادات الواجهة ← nginx -t ← reload، وتراجع عند الفشل
#  cron     يُشغَّل كل دقيقة من /etc/cron.d: apply هادئ كل 15 ثانية (دومينات جديدة، تجديد AutoSSL)
#  purge    مسح كاش Nginx
#  status   طباعة ملف الحالة
#  enable   تجهيز Nginx للنمط (إبعاد conf.d الأخرى، cron، مراقبة chkservd، CSF) ثم apply
#  disable  عكس enable (يُستدعى عند الانتقال لنمط آخر)
#  hook     يستدعيه cpanel_hook.sh بعد حدث cPanel (حساب/دومين/شهادة جديدة): apply هادئ فوري
#  hooks_off إزالة Hooks cPanel فقط (يستدعيه uninstall.sh)
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

MODE="${1:-apply}"
START_ALLOWED=1
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
GENERATOR="${SCRIPT_DIR}/nginx_sync.php"
# فئات حماية البوتات تعيش في current_config داخل metrics.db — نمرّر مساره صراحةً
# كي لا يفترض المولّد أن مجلد البيانات هو دائماً <install>/data (RAAD_DATA_DIR قابل للتجاوز)
export RAAD_METRICS_DB="${RAAD_METRICS_DB:-${RAAD_DATA_DIR}/metrics.db}"
NGINX_DIR="${RAAD_NGINX_DIR:-/etc/nginx}"
RAAD_DIR="${NGINX_DIR}/raad"
DISABLED_DIR="${NGINX_DIR}/conf.d.raad-disabled"
CACHE_DIR="${RAAD_NGINX_CACHE_DIR:-/var/cache/nginx}"
LAST_GOOD="${RAAD_DATA_DIR}/nginx_last_good"
STATE_FILE="${RAAD_DATA_DIR}/webserver_state.json"
CRON_FILE="/etc/cron.d/raad-nginx"
LOCK_FILE="/run/raad-nginx.lock"
PATTERN_FILE="${RAAD_DATA_DIR}/current_pattern"
# بصمة مدخلات المولّد في آخر توليد ناجح (php nginx_sync.php inputs): الـ cron يتخطى
# التوليد الكامل حين لا يتغيّر شيء، مع توليد كامل إجباري كل FULL_SYNC_SECS مهما كان
INPUTS_FILE="${RAAD_DATA_DIR}/nginx_inputs"
FULL_SYNC_SECS="${RAAD_NGINX_FULL_SYNC_SECS:-300}"

# الملفات التي يملكها المولّد (نسبية لـ /etc/nginx) — لا نلمس غيرها أبدًا
MANAGED_FILES=(
    nginx.conf
    raad/http.conf raad/proxy_common.conf raad/proxy_dynamic.conf
    raad/proxy_static.conf raad/locations.conf raad/ssl_common.conf
    raad/wp_hardening.conf
    raad/backends.map raad/ssl_hosts.map raad/docroots.map raad/xmlrpc_absent.map
    # الكاش لكل دومين (config/cache_hosts.json) — يُكتب في كل دورة ولو فارغًا
    raad/host_cache.map
    conf.d/raad.conf
    # ── برق (Barq) ───────────────────────────────────────────────────────────
    # ⚠ درس v2.7.2: ملف مُضمَّن لا يولّده المولّد غير مرئي للمقارنة البايتية هنا،
    # فلا يحدث reload والتغيير لا يسري وهو يبدو ناجحًا. ولهذا المولّد يكتب هذه
    # الثلاثة في **كل** دورة — حتى وبرق مطفأ (بتعليق «معطَّل») — وكلها هنا.
    raad/proxy_barq.conf raad/locations_barq.conf
    conf.d/raad-barq.conf
)

# ملفات Apache الخاصة ببرق: مجلد userdata في cPanel، والمولّد هو من يُصدرها كذلك.
# المقارنة البايتية والتثبيت وإعادة التحميل والتراجع في modules/barq/barq_apache.sh،
# لأن مسارها خارج /etc/nginx فلا تصلح لحلقة MANAGED_FILES أعلاه.
BARQ_APACHE_SYNC="${RAAD_INSTALL_DIR}/modules/barq/barq_apache.sh"

# PHP الخاص بـ cPanel متوفر دائمًا ومستقل عن إصدارات PHP المواقع (كما يفعل Engintron)
php_bin() {
    local p
    for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
        [[ -n "$p" && -x "$p" ]] && { echo "$p"; return 0; }
    done
    log_error "لم يُعثر على PHP لتشغيل المولّد"
    return 1
}

nginx_version() {
    nginx -v 2>&1 | sed -n 's#.*nginx/\([0-9.]*\).*#\1#p'
}

# إدارة الخدمة دائمًا بلا واصف القفل (9): عملية nginx الدائمة لا يجوز أن ترث القفل فتحبس كل مزامنة لاحقة
svc() {
    systemctl "$@" 9>&-
}

pattern_active() {
    [[ "$(cat "$PATTERN_FILE" 2>/dev/null || true)" == "nginx_apache" ]]
}

# write_state <result> <error> [summary_file]
write_state() {
    local active=0
    pattern_active && active=1
    "$PHP" "$GENERATOR" state "${3:--}" "$1" "$2" "$(nginx_version)" "$active" || true
}

# ملفات ثابتة لا يعيد المولّد كتابتها: قواعد المستخدم تبقى، ونطاقات Cloudflare تُحدَّث مع الإصدار
ensure_static_files() {
    mkdir -p "$RAAD_DIR/main.d" "$NGINX_DIR/conf.d" "$CACHE_DIR"
    # جذر فارغ لكل دومين لا نعرف DocumentRoot له (إعداد «الملفات الثابتة» = serve/strict)
    mkdir -p "${RAAD_EMPTY_ROOT:-/var/lib/raad/empty}"
    if [[ ! -f "$RAAD_DIR/custom_rules.conf" ]]; then
        cp "${RAAD_INSTALL_DIR}/templates/nginx/custom_rules.conf" "$RAAD_DIR/custom_rules.conf"
    fi
    cp "${RAAD_INSTALL_DIR}/templates/nginx/cloudflare.conf" "$RAAD_DIR/cloudflare.conf"
    # $raad_ua في سياق http: ملف حظر البوتات (مستوى server) يفحصه بدل
    # $http_user_agent كي لا تُحجب /.well-known/ (AutoSSL). متغيّر غير معرَّف
    # يُسقط nginx تماماً، فنكتب التعريف في كل apply قبل أي include أو nginx -t.
    nginx_ensure_bot_maps
}

# ── apply ─────────────────────────────────────────────────────────────────
# quiet=1 (cron): لا نسخ snapshots لكل تغيير صغير؛ نسخة last_good الداخلية تكفي للتراجع
# inputs_unchanged — صفر إن كانت مدخلات المولّد كما في آخر توليد ناجح ولم يحن التوليد الإجباري
inputs_unchanged() {
    local cur saved age
    [[ -f "$INPUTS_FILE" ]] || return 1
    # ملف الحالة مفقود (حُذف أو فشلت كتابته): الواجهة بلا حالة حتى التوليد الإجباري — نولّد الآن
    [[ -f "$STATE_FILE" ]] || return 1
    age=$(( $(date +%s) - $(stat -c %Y "$INPUTS_FILE" 2>/dev/null || echo 0) ))
    (( age >= 0 && age < FULL_SYNC_SECS )) || return 1
    cur=$(RAAD_NGINX_VERSION="$(nginx_version)" "$PHP" "$GENERATOR" inputs 2>/dev/null) || return 1
    saved=$(cat "$INPUTS_FILE" 2>/dev/null || true)
    [[ -n "$cur" && "$cur" == "$saved" ]]
}

# remember_inputs <fp> — بعد توليد ناجح فقط (فشل nginx -t يُعاد في الدورة التالية كما كان)
remember_inputs() {
    [[ -n "${1:-}" ]] || return 0
    printf '%s\n' "$1" > "${INPUTS_FILE}.tmp" && mv -f "${INPUTS_FILE}.tmp" "$INPUTS_FILE"
}

do_apply() {
    local quiet="${1:-0}" staging summary changed=0 rel prev_fp new_fp err inputs_fp
    staging=$(mktemp -d "${TMPDIR:-/tmp}/raad-nginx.XXXXXX")
    summary="${staging}.json"
    # trap RETURN عام في bash: يُزال فور تنفيذه كي لا يُطلق عند عودة دوال أخرى
    trap 'rm -rf "${staging:-}" "${summary:-}"; trap - RETURN' RETURN

    ensure_static_files
    local version
    version=$(nginx_version)
    if [[ -z "$version" ]]; then
        # بدون الإصدار يولّد المولّد صيغة HTTP/2 الافتراضية القديمة فيختلف الإعداد في كل دورة
        log_error "تعذّر تشغيل nginx -v (nginx غير مثبت أو خارج PATH)"
        write_state error "تعذّر تحديد إصدار Nginx (nginx -v)"
        return 1
    fi
    # البصمة **قبل** التوليد: تغيير يحدث أثناءه يظهر في الدورة التالية لا يضيع
    inputs_fp=$(RAAD_NGINX_VERSION="$version" "$PHP" "$GENERATOR" inputs 2>/dev/null || true)
    if ! err=$(RAAD_NGINX_VERSION="$version" "$PHP" "$GENERATOR" generate "$staging" 2>&1 >"$summary"); then
        log_error "فشل توليد إعداد Nginx: $err"
        write_state error "$err"
        return 1
    fi

    for rel in "${MANAGED_FILES[@]}"; do
        cmp -s "$staging/$rel" "$NGINX_DIR/$rel" || { changed=1; break; }
    done
    # ملفات Apache الخاصة ببرق تدخل كشف التغيير نفسه: تغيّرها وحده (سرّ جُدِّد،
    # دومين فُعِّل) يجب أن يُطلِق إعادة تحميل Apache ولو لم يتغيّر أي ملف Nginx.
    local barq_apache_changed=0
    if [[ -x "$BARQ_APACHE_SYNC" ]] && ! "$BARQ_APACHE_SYNC" check "$staging" >/dev/null 2>&1; then
        barq_apache_changed=1
        changed=1
    fi
    prev_fp=$("$PHP" "$GENERATOR" fingerprint)
    new_fp=$("$PHP" -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["cert_fingerprint"] ?? "";' "$summary")

    if [[ $changed -eq 0 && "$prev_fp" == "$new_fp" ]]; then
        [[ "$quiet" == 1 ]] || log_info "إعداد Nginx مطابق — لا تغيير"
        write_state ok "" "$summary"
        remember_inputs "$inputs_fp"
        return 0
    fi

    # نسخة آخر إعداد سليم قبل الاستبدال
    rm -rf "$LAST_GOOD"
    mkdir -p "$LAST_GOOD"
    for rel in "${MANAGED_FILES[@]}"; do
        if [[ -f "$NGINX_DIR/$rel" ]]; then
            mkdir -p "$LAST_GOOD/$(dirname "$rel")"
            cp -a "$NGINX_DIR/$rel" "$LAST_GOOD/$rel"
            # من الواجهة/CLI: snapshot قابل للتراجع من سجل التغييرات
            [[ "$quiet" == 1 ]] || backup_file "$NGINX_DIR/$rel" >/dev/null
        fi
    done

    for rel in "${MANAGED_FILES[@]}"; do
        mkdir -p "$NGINX_DIR/$(dirname "$rel")"
        install -m 0644 "$staging/$rel" "$NGINX_DIR/$rel"
    done

    if ! err=$(nginx -t 2>&1); then
        log_error "nginx -t فشل بعد التوليد — استعادة آخر إعداد سليم"
        restore_last_good
        write_state error "$(echo "$err" | grep -E 'emerg|error' | tail -3)" "$summary"
        return 1
    fi

    if [[ "${RAAD_SYNC_NO_RELOAD:-0}" == 1 ]]; then
        # المستدعي يعيد تشغيل Nginx بنفسه (raad migrate): reload فوق إعداد غير رعد لا ينقل
        # منافذ الاستماع (listen [::]:80 ipv6only=off عند Engintron) ويحذف ملف pid إن اختلف مساره
        :
    elif svc is-active --quiet nginx; then
        svc reload nginx
    elif pattern_active && [[ "$START_ALLOWED" == 1 ]]; then
        # Nginx متوقف والنمط مفعّل (توقف مفاجئ): نعيده. أثناء enable يكون Apache ما زال على 80
        svc start nginx
    fi
    # ملفات برق في Apache **بعد** نجاح Nginx: السكربت يأخذ نسخة، ويثبّت، ويختبر
    # بـ configtest، ويتراجع عند الفشل — ولا يُسقط apply لأن فشله لا يُسقط موقعًا
    # (الكشف يفشل مفتوحًا: كاش بالـ TTL وحده بلا إبطال بالوسوم).
    if [[ $barq_apache_changed -eq 1 && -x "$BARQ_APACHE_SYNC" ]]; then
        "$BARQ_APACHE_SYNC" apply "$staging" || log_error "برق: فشلت مزامنة ملفات Apache — الكاش يعمل بالـ TTL وحده"
    fi
    [[ "$quiet" == 1 ]] || log_info "✔ Nginx: $(grep -o '"http_hosts":[0-9]*' "$summary" | cut -d: -f2) دومين HTTP، $(grep -o '"https_vhosts":[0-9]*' "$summary" | cut -d: -f2) vhost HTTPS"
    write_state ok "" "$summary"
    remember_inputs "$inputs_fp"
}

restore_last_good() {
    local rel
    for rel in "${MANAGED_FILES[@]}"; do
        if [[ -f "$LAST_GOOD/$rel" ]]; then
            cp -a "$LAST_GOOD/$rel" "$NGINX_DIR/$rel"
        else
            rm -f "$NGINX_DIR/$rel" # لم يكن موجودًا قبل هذه المحاولة
        fi
    done
}

# ── enable / disable ──────────────────────────────────────────────────────

# ملفات conf.d على مستوى http من وحدات Raad نفسها — متوافقة، تبقى في مكانها
KEEP_CONFS=(raad.conf raad-barq.conf raad-brotli.conf raad-brotli-modules.conf raad-zones.conf raad-fastcgi-cache.conf raad-bot-maps.conf raad-custom-http.conf)

# إعدادات conf.d أخرى (default.conf من حزمة nginx، vhosts أنماط Raad الأخرى) تتعارض
# مع default_server الخاص بنا — تُنقل جانبًا لا تُحذف، وتعود عند disable
set_aside_other_confs() {
    local f keep
    mkdir -p "$DISABLED_DIR"
    for f in "$NGINX_DIR"/conf.d/*.conf; do
        [[ -e "$f" ]] || continue
        keep=0
        for k in "${KEEP_CONFS[@]}"; do [[ "$(basename "$f")" == "$k" ]] && keep=1; done
        [[ $keep -eq 1 ]] && continue
        mv -f "$f" "$DISABLED_DIR/"
        log_info "نُقل جانبًا: $f → $DISABLED_DIR/"
    done
}

restore_other_confs() {
    local f
    [[ -d "$DISABLED_DIR" ]] || return 0
    for f in "$DISABLED_DIR"/*.conf; do
        [[ -e "$f" ]] || continue
        mv -f "$f" "$NGINX_DIR/conf.d/"
    done
    rmdir "$DISABLED_DIR" 2>/dev/null || true
}

install_cron() {
    cat > "$CRON_FILE" <<CRON
# Raad — مزامنة Nginx مع cPanel (دومينات جديدة، تجديد شهادات AutoSSL)
* * * * * root ${SCRIPT_DIR}/nginx_sync.sh cron >/dev/null 2>&1
CRON
    chmod 0644 "$CRON_FILE"
}

# Hooks cPanel القياسية: الدومين الجديد يعمل خلف Nginx فوراً بدل انتظار دورة الـ cron
MANAGE_HOOKS="${RAAD_MANAGE_HOOKS_BIN:-/usr/local/cpanel/bin/manage_hooks}"
HOOK_SCRIPT="${SCRIPT_DIR}/cpanel_hook.sh"
HOOK_EVENTS=(
    Accounts::Create Accounts::Remove Accounts::Modify
    Accounts::suspendacct Accounts::unsuspendacct
    Domain::addsubdomain Domain::delsubdomain Domain::park
    ParkAdmin::park ParkAdmin::unpark
    SSL::installssl AutoSSL::installssl
)

# عدد Hooks رعد المسجّلة (manage_hooks بطيء نسبياً — نتجنب 24 استدعاءً بلا داعٍ)
hooks_count() {
    "$MANAGE_HOOKS" list 2>/dev/null 9>&- | grep -c -F "$HOOK_SCRIPT" || true
}

hooks_off() {
    [[ -x "$MANAGE_HOOKS" ]] || return 0
    [[ "$(hooks_count)" -gt 0 ]] || return 0
    local ev
    for ev in "${HOOK_EVENTS[@]}"; do
        "$MANAGE_HOOKS" delete script "$HOOK_SCRIPT" --manual --category Whostmgr \
            --event "$ev" --stage post >/dev/null 2>&1 9>&- || true
    done
}

hooks_on() {
    [[ -x "$MANAGE_HOOKS" && -x "$HOOK_SCRIPT" ]] || return 0
    [[ "$(hooks_count)" -ge ${#HOOK_EVENTS[@]} ]] && return 0
    hooks_off # بلا تكرار عند إعادة التفعيل أو التحديث
    local ev failed=0
    for ev in "${HOOK_EVENTS[@]}"; do
        "$MANAGE_HOOKS" add script "$HOOK_SCRIPT" --manual --category Whostmgr \
            --event "$ev" --stage post >/dev/null 2>&1 9>&- || failed=$((failed + 1))
    done
    if (( failed > 0 )); then
        log_warn "تعذّر تسجيل ${failed} من Hooks cPanel — الدومينات الجديدة ستُزامَن بالـ cron خلال 15 ثانية"
    fi
}

# مراقبة cPanel (chkservd): Apache يُفحص على منفذه الجديد، وNginx يُراقَب ويُعاد تشغيله إن توقف
chkservd_on() {
    [[ -f /etc/chkserv.d/httpd ]] || return 0
    sed -i 's/^service\[httpd\]=80,/service[httpd]=8080,/' /etc/chkserv.d/httpd
    echo 'service[nginx]=80,GET / HTTP/1.0,HTTP/1..,systemctl restart nginx' > /etc/chkserv.d/nginx
    grep -q '^nginx:1' /etc/chkserv.d/chkservd.conf 2>/dev/null || echo 'nginx:1' >> /etc/chkserv.d/chkservd.conf
    /scripts/restartsrv_chkservd >/dev/null 2>&1 9>&- || true
}

chkservd_off() {
    [[ -f /etc/chkserv.d/httpd ]] || return 0
    sed -i 's/^service\[httpd\]=8080,/service[httpd]=80,/' /etc/chkserv.d/httpd
    sed -i '/^nginx:1$/d' /etc/chkserv.d/chkservd.conf 2>/dev/null || true
    rm -f /etc/chkserv.d/nginx
    /scripts/restartsrv_chkservd >/dev/null 2>&1 9>&- || true
}

# LFD (CSF) ينبّه على عمليات nginx الطويلة كـ «مشبوهة» ما لم تُستثنَ
csf_on() {
    [[ -f /etc/csf/csf.pignore ]] || return 0
    grep -qx 'exe:/usr/sbin/nginx' /etc/csf/csf.pignore && return 0
    echo 'exe:/usr/sbin/nginx' >> /etc/csf/csf.pignore
    svc restart lfd >/dev/null 2>&1 || true
}

csf_off() {
    [[ -f /etc/csf/csf.pignore ]] || return 0
    grep -qx 'exe:/usr/sbin/nginx' /etc/csf/csf.pignore || return 0
    sed -i '\#^exe:/usr/sbin/nginx$#d' /etc/csf/csf.pignore
    svc restart lfd >/dev/null 2>&1 || true
}

do_enable() {
    START_ALLOWED=0 # من يفعّل النمط ينقل Apache ثم يشغّل Nginx بنفسه
    local was_on=0
    [[ -f "$CRON_FILE" ]] && was_on=1
    set_aside_other_confs
    # إعادة تفعيل نمط يعمل: ما نُقل جانبًا (default.conf…) يبقى جانبًا، فعودته تكرّر
    # default_server مع raad.conf القائم وتُسقط nginx -t
    do_apply 0 || { [[ $was_on -eq 1 ]] || restore_other_confs; return 1; }
    install_cron
    hooks_on
    chkservd_on
    csf_on
}

do_disable() {
    rm -f "$CRON_FILE" "$NGINX_DIR/conf.d/raad.conf" "$NGINX_DIR/conf.d/raad-barq.conf"
    hooks_off
    # الانتقال لنمط آخر: ملفات برق في Apache لا معنى لها بعده (ولا من يُعيد توليدها)
    if [[ -x "$BARQ_APACHE_SYNC" ]]; then
        "$BARQ_APACHE_SYNC" clean || log_warn "برق: تعذّر حذف ملفات Apache"
    fi
    restore_other_confs
    chkservd_off
    csf_off
    if [[ -f "$STATE_FILE" ]]; then
        write_state skipped "النمط غير مفعّل"
    fi
}

do_purge() {
    local d
    for d in raad_dynamic raad_static raad_temp; do
        [[ -d "$CACHE_DIR/$d" ]] && find "$CACHE_DIR/$d" -type f -delete
    done
    if svc is-active --quiet nginx; then svc reload nginx; fi
    log_info "✔ كاش Nginx مُسح"
    # صفحات الدومينات المفعَّلة لبرق في كاش المحرك لا في كاش Nginx
    if [[ -f "${RAAD_BARQ_YAML:-/etc/barq/barq.yaml}" ]]; then
        "${SCRIPT_DIR}/../cache_manager/cache_purge.sh" barq || return 1
    fi
}

# ── التنفيذ ───────────────────────────────────────────────────────────────
require_root
PHP=$(php_bin)

# قفل واحد: الواجهة والـ cron لا يكتبان الإعداد معًا
exec 9>"$LOCK_FILE"
case "$MODE" in
    cron)
        pattern_active || exit 0
        for _ in 1 2 3 4; do
            # الإزالة أو تغيير النمط أثناء الحلقة (حتى 45 ثانية): نتوقف بدل إعادة إنشاء ملفات حُذفت
            { pattern_active && [[ -f "$GENERATOR" ]]; } || exit 0
            # لا توليد كامل (تحليل httpd.conf وكل الشهادات) ما دامت المدخلات لم تتغيّر
            if flock -n 9; then
                inputs_unchanged || do_apply 1 || true
                flock -u 9
            fi
            sleep 15
        done
        ;;
    hook)
        pattern_active || exit 0
        flock -w 60 9 || exit 0
        do_apply 1 || true
        ;;
    hooks_off)
        hooks_off
        ;;
    apply)
        flock -w 60 9 || { log_error "مزامنة أخرى جارية"; exit 1; }
        do_apply 0
        ;;
    enable)
        flock -w 60 9 || { log_error "مزامنة أخرى جارية"; exit 1; }
        do_enable
        ;;
    disable)
        flock -w 60 9 || { log_error "مزامنة أخرى جارية"; exit 1; }
        do_disable
        ;;
    purge)
        do_purge
        ;;
    status)
        cat "$STATE_FILE" 2>/dev/null || echo '{}'
        ;;
    *)
        log_error "الاستخدام: $0 apply|cron|hook|purge|status|enable|disable|hooks_off"
        exit 1
        ;;
esac
