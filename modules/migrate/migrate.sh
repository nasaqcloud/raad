#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/migrate/migrate.sh — الانتقال إلى رعد من Engintron أو من Nginx الخاص بـ cPanel (ea-nginx)
#
#    migrate.sh detect                        ما المثبّت الآن؟ (KEY=VALUE، قراءة فقط)
#    migrate.sh plan [auto|engintron|ea-nginx]  الخطوات التي ستُنفَّذ (قراءة فقط)
#    migrate.sh run  [auto|engintron|ea-nginx] --yes
#    migrate.sh restore <مجلد النسخة>          إعادة ما كان قبل انتقال ناجح
#
#  Engintron (Apache على 8080/8443 أصلًا): **تسليم مباشر**. Apache لا يُلمس: نفصل
#  Engintron (الواجهة، الـ cron، ملفاته)، نكتب إعداد رعد ونختبره بـ nginx -t، ثم نعيد
#  تشغيل Nginx مرة واحدة (نحو ثانية). reload لا يكفي — جُرّب على سيرفر حقيقي: Engintron
#  يستمع بـ «listen [::]:80 ipv6only=off» ورعد بـ «listen 80» + «listen [::]:80»، فيفشل
#  bind عند reload ويبقى إعداد Engintron في الذاكرة و systemd يقول «Reloaded»؛ ومسار pid
#  المختلف نصًّا (/var/run ↔ /run) يجعل Nginx يحذف ملف pid نفسه. لذلك لا reload هنا إطلاقًا.
#  «engintron.sh remove» بالمقارنة يعيد Apache إلى 80 ويحذف Nginx ثم يعيد التثبيت = دقائق.
#
#  ea-nginx: حزمته تملك nginx نفسه وتتعارض مع حزمة nginx.org، فلا تسليم ساخن. نُنزّل
#  حزمة nginx مسبقًا، نزيل ea-nginx (تعيد cPanel Apache إلى 80/443 — المواقع تعمل)،
#  ثم نمط Nginx + Apache المعتاد في رعد. الانقطاع = إعادتا تشغيل Apache (ثوانٍ).
#
#  أي فشل بعد أول تغيير ⇒ تراجع تلقائي إلى ما كان بالضبط من النسخة الاحتياطية في
#  /opt/raad/backups/migrate-<وقت>-<مصدر>/ (تبقى بعد النجاح أيضًا: migrate.sh restore).
#
#  للاختبار: RAAD_SYS_ROOT جذر وهمي، والأوامر الخارجية قابلة للتجاوز (RAAD_SYSTEMCTL…).
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

R="${RAAD_SYS_ROOT:-}"
if [[ -z "$R" || "${RAAD_MIGRATE_TEST:-0}" != 1 ]]; then
    require_root
fi

MODULES="$(cd "$(dirname "$0")/.." && pwd)"
ENG_APP="$R/opt/engintron"
ENG_APPCONF="$R/var/cpanel/apps/engintron.conf"
ENG_CGI="$R/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php"
ENG_LINK="$R/usr/local/sbin/engintron"
ENG_SSL="$R/etc/ssl/engintron"
ENG_CRON_LINE='* * * * * root /etc/nginx/utilities/https_vhosts.sh > /dev/null 2>&1'
CRONTAB="$R/etc/crontab"
NGINX_DIR="$R/etc/nginx"
CACHE_ROOT="${RAAD_NGINX_CACHE_DIR:-$R/var/cache/nginx}"
CHK_DIR="$R/etc/chkserv.d"
CSF_PIGNORE="$R/etc/csf/csf.pignore"
REMOTEIP_CONF="${R}${RAAD_APACHE_REMOTEIP_CONF}"
CP_BIN="${RAAD_CPANEL_BIN:-$R/usr/local/cpanel/bin}"
CP_SCRIPTS="${RAAD_SCRIPTS_DIR:-$R/scripts}"
EA_NGINX_SCRIPT="$R/usr/local/cpanel/scripts/ea-nginx"
LSWS_CGI="$R/usr/local/cpanel/whostmgr/docroot/cgi/lsws"
LSWS_LICENSE="$R/usr/local/lsws/conf/license.key"
NGINX_REPO="$R/etc/yum.repos.d/nginx.repo"
BACKUP_ROOT="${RAAD_MIGRATE_BACKUP_DIR:-${RAAD_INSTALL_DIR}/backups}"
PATTERN_FILE="${RAAD_DATA_DIR}/current_pattern"
RECORD_FILE="${RAAD_DATA_DIR}/migration.json"
SYNC="${RAAD_MIGRATE_SYNC:-${MODULES}/webserver_composer/nginx_sync.sh}"
APPLY_NA="${RAAD_MIGRATE_APPLY:-${MODULES}/webserver_composer/apply_pattern_nginx_apache.sh}"
APPLY_AO="${RAAD_MIGRATE_APPLY_AO:-${MODULES}/webserver_composer/apply_pattern_apache_only.sh}"
SYSTEMCTL="${RAAD_SYSTEMCTL:-systemctl}"
DNF="${RAAD_DNF:-dnf}"
RPM="${RAAD_RPM:-rpm}"
NGINX_BIN="${RAAD_NGINX_BIN:-nginx}"
LOCK_FILE="${RAAD_MIGRATE_LOCK:-/run/raad-migrate.lock}"

# ملفات /etc/nginx التي تأتي مع حزمة nginx نفسها — تبقى. كل ما عداها من Engintron يُنقل للنسخة.
NGINX_STOCK=(nginx.conf mime.types fastcgi_params scgi_params uwsgi_params koi-utf koi-win win-utf modules conf.d raad main.d)
# ملفات conf.d من رعد نفسه (نفس KEEP_CONFS في nginx_sync.sh)
RAAD_CONFS=(raad.conf raad-barq.conf raad-brotli.conf raad-brotli-modules.conf raad-zones.conf raad-fastcgi-cache.conf raad-bot-maps.conf raad-custom-http.conf)

BK=""
ROLLBACK_FN=""

step() { echo; echo "══ $* ══"; log_info "$*" >/dev/null; }

in_list() {
    local x="$1"; shift
    local i
    for i in "$@"; do [[ "$i" == "$x" ]] && return 0; done
    return 1
}

svc_active() { "$SYSTEMCTL" is-active --quiet "$1" 2>/dev/null; }

nginx_ok() { "$NGINX_BIN" -t >/dev/null 2>&1; }

# ── الكشف (قراءة فقط) ────────────────────────────────────────────────────────

engintron_present() {
    [[ -e "$ENG_APPCONF" || -e "$ENG_CGI" || -f "$ENG_APP/engintron.sh" ]]
}

ea_nginx_present() {
    "$RPM" -q ea-nginx >/dev/null 2>&1 || [[ -d "$NGINX_DIR/ea-nginx" || -e "$NGINX_DIR/conf.d/ea-nginx.conf" ]]
}

ea_nginx_standalone() {
    "$RPM" -q ea-nginx-standalone >/dev/null 2>&1 || [[ -e "$NGINX_DIR/ea-nginx/enable.standalone" ]]
}

# إعادة تحميل Apache بلا قطع اتصالات (graceful) — في cPanel «--graceful» هو ما يعيد التحميل فعلًا
mig_apache_graceful() {
    if [[ -x "$CP_SCRIPTS/restartsrv_httpd" ]]; then
        "$CP_SCRIPTS/restartsrv_httpd" --graceful >/dev/null 2>&1
    else
        "$SYSTEMCTL" reload httpd
    fi
}

file_sig() { if [[ -f "$1" ]]; then md5sum < "$1"; else echo absent; fi; }

mig_apache_restart() {
    if [[ -x "$CP_SCRIPTS/restartsrv_httpd" ]]; then
        "$CP_SCRIPTS/restartsrv_httpd" >/dev/null 2>&1 && return 0
    fi
    "$SYSTEMCTL" restart httpd
}

apache_on_80() {
    local p
    p=$(cpanel_get_apache_ports)
    [[ "$p" == *":80 "* || "$p" == *":443" ]]
}

detect_source() {
    local e=0 n=0
    engintron_present && e=1
    ea_nginx_present && n=1
    if [[ $e -eq 1 && $n -eq 1 ]]; then echo both
    elif [[ $e -eq 1 ]]; then echo engintron
    elif [[ $n -eq 1 ]]; then echo ea-nginx
    else echo none; fi
}

# rpm -q يطبع «package ea-nginx is not installed» على stdout عند الغياب — لا نأخذ النص إلا عند النجاح
ea_nginx_version() {
    local v
    v=$("$RPM" -q --qf '%{VERSION}' ea-nginx 2>/dev/null) || v=""
    echo "$v"
}

engintron_version() {
    sed -n 's/^APP_VERSION="\([0-9.]*\)".*/\1/p' "$ENG_APP/engintron.sh" 2>/dev/null | head -1
}

do_detect() {
    local src blockers=()
    src=$(detect_source)
    echo "source=${src}"
    echo "engintron_version=$(engintron_version || true)"
    echo "ea_nginx_version=$(ea_nginx_version)"
    echo "apache_ports=$(cpanel_get_apache_ports)"
    echo "nginx_active=$(svc_active nginx && echo 1 || echo 0)"
    echo "pattern=$(cat "$PATTERN_FILE" 2>/dev/null || echo unknown)"
    local handover=0
    if [[ "$src" == engintron ]] && ! apache_on_80 && command -v "$NGINX_BIN" >/dev/null 2>&1; then
        handover=1
    fi
    echo "handover=${handover}"
    [[ "$src" == both ]] && blockers+=("Engintron و ea-nginx مثبّتان معًا — أزِل أحدهما يدويًا أولًا")
    [[ "$src" == ea-nginx ]] && ea_nginx_standalone && blockers+=("ea-nginx في وضع standalone (بلا Apache) — غير مدعوم")
    [[ -e "$LSWS_CGI" || -e "$LSWS_LICENSE" ]] && blockers+=("LiteSpeed Enterprise مثبّت — رعد لا يعمل أمامه")
    [[ "$(cat "$PATTERN_FILE" 2>/dev/null || true)" == nginx_apache ]] && blockers+=("نمط Nginx + Apache في رعد مفعّل أصلًا")
    local IFS=';'
    echo "blockers=${blockers[*]:-}"
}

detect_val() { do_detect | sed -n "s/^$1=//p" | head -1; }

resolve_source() {
    local want="${1:-auto}" found
    found=$(detect_source)
    case "$want" in
        auto) ;;
        engintron|ea-nginx)
            if [[ "$found" != "$want" ]]; then
                log_error "طُلب الانتقال من ${want} لكن المكتشف: ${found}"
                return 1
            fi ;;
        *) log_error "مصدر غير معروف: ${want} (engintron | ea-nginx | auto)"; return 1 ;;
    esac
    case "$found" in
        engintron|ea-nginx) echo "$found" ;;
        none) log_error "لا Engintron ولا ea-nginx على هذا السيرفر — لا شيء للانتقال منه. فعّل نمط Nginx + Apache من رعد مباشرة."; return 1 ;;
        *) log_error "Engintron و ea-nginx مثبّتان معًا — أزِل أحدهما يدويًا أولًا"; return 1 ;;
    esac
}

preflight() {
    local src="$1" blockers
    blockers=$(detect_val blockers)
    if [[ -n "$blockers" ]]; then
        log_error "لا يمكن الانتقال: ${blockers//;/ · }"
        return 1
    fi
    command -v tar >/dev/null 2>&1 || { log_error "الأمر tar غير موجود"; return 1; }
    if [[ "$src" == ea-nginx ]]; then
        [[ -n "$(ea_packages)" ]] || { log_error "حزمة ea-nginx غير مثبّتة (rpm -q ea-nginx)"; return 1; }
    fi
    local free
    free=$(df -Pk "$(dirname "$BACKUP_ROOT")" 2>/dev/null | awk 'NR==2{print $4}')
    if [[ -n "$free" && "$free" -lt 102400 ]]; then
        log_error "المساحة الحرة أقل من 100MB في $(dirname "$BACKUP_ROOT") — لا مكان للنسخة الاحتياطية"
        return 1
    fi
}

do_plan() {
    local src
    src=$(resolve_source "${1:-auto}") || return 1
    echo "المصدر: ${src}"
    if [[ "$src" == engintron ]]; then
        echo "الإصدار: $(engintron_version || echo '?')"
        if [[ "$(detect_val handover)" == 1 ]]; then
            echo "الطريقة: تسليم مباشر — Apache يبقى على $(cpanel_get_apache_ports) ولا يُعاد تشغيله (graceful فقط إن تغيّر إعداد mod_remoteip)، وNginx يُعاد تشغيله مرة واحدة (انقطاع نحو ثانية)"
        else
            echo "الطريقة: Engintron معطَّل (Apache على 80) — فصله ثم تفعيل نمط Nginx + Apache (إعادة تشغيل Apache مرة)"
        fi
        echo "1) نسخة احتياطية: /etc/nginx كاملًا، /opt/engintron، إعداد chkservd وcsf.pignore و/etc/crontab"
        echo "2) فصل Engintron: إلغاء تسجيله من WHM، سطر الـ cron، الأمر engintron، ونقل ملفاته إلى النسخة"
        echo "3) إعداد رعد لـ Nginx: توليد، nginx -t، ثم إعادة تشغيل Nginx (التراجع تلقائي إن فشل)"
        echo "4) فحص كل الدومينات عبر Nginx"
        echo "5) تنظيف كاش Engintron القديم"
    else
        local eav; eav=$(ea_nginx_version)
        echo "الإصدار: ${eav:-?}"
        echo "الحزم التي ستُزال: $(ea_packages | tr '\n' ' ')"
        echo "1) نسخة احتياطية: /etc/nginx كاملًا (settings.json/cache.json) وقائمة الحزم ومنافذ Apache"
        echo "2) تنزيل حزمة nginx من nginx.org مسبقًا (كي لا يتوقف شيء على الشبكة لاحقًا)"
        echo "3) إزالة ea-nginx — cPanel يعيد Apache إلى 80/443 والمواقع تعمل مباشرة"
        echo "4) تثبيت nginx وتفعيل نمط Nginx + Apache في رعد (فحص كل دومين، تراجع تلقائي)"
        echo "الانقطاع المتوقع: ثوانٍ أثناء إعادتي تشغيل Apache"
    fi
    echo "عند أي فشل: يعود السيرفر كما كان تمامًا من النسخة الاحتياطية."
}

# ── النسخة الاحتياطية ────────────────────────────────────────────────────────

mf_set() { printf '%s=%s\n' "$1" "$2" >> "$BK/manifest.env"; }
mf_get() { sed -n "s/^$1=//p" "$BK/manifest.env" 2>/dev/null | tail -1; }

copy_if() { # copy_if <file> <name-in-backup>
    if [[ -e "$1" || -L "$1" ]]; then cp -a "$1" "$BK/files/$2"; mf_set "had_$2" 1; else mf_set "had_$2" 0; fi
}

backup_common() {
    local src="$1"
    BK="${BACKUP_ROOT}/migrate-$(date +%Y%m%d-%H%M%S)-${src}"
    mkdir -p "$BK/files"
    chmod 700 "$BACKUP_ROOT" "$BK" 2>/dev/null || true
    : > "$BK/manifest.env"
    mf_set source "$src"
    mf_set date "$(date -Is)"
    mf_set apache_ports "$(cpanel_get_apache_ports)"
    mf_set pattern "$(cat "$PATTERN_FILE" 2>/dev/null || echo unknown)"
    mf_set nginx_active "$(svc_active nginx && echo 1 || echo 0)"
    if [[ -d "$NGINX_DIR" ]]; then
        tar -C "$(dirname "$NGINX_DIR")" -czf "$BK/etc-nginx.tar.gz" "$(basename "$NGINX_DIR")"
        mf_set had_nginx_dir 1
    else
        mf_set had_nginx_dir 0
    fi
    copy_if "$CHK_DIR/httpd" chkserv-httpd
    copy_if "$CHK_DIR/nginx" chkserv-nginx
    copy_if "$CHK_DIR/chkservd.conf" chkservd.conf
    copy_if "$CSF_PIGNORE" csf.pignore
    copy_if "$PATTERN_FILE" current_pattern
    copy_if "$REMOTEIP_CONF" raad-remoteip.conf
    log_info "النسخة الاحتياطية: ${BK}"
}

restore_common_files() {
    local pair src dst
    for pair in "chkserv-httpd:$CHK_DIR/httpd" "chkserv-nginx:$CHK_DIR/nginx" \
                "chkservd.conf:$CHK_DIR/chkservd.conf" "csf.pignore:$CSF_PIGNORE" \
                "current_pattern:$PATTERN_FILE" "raad-remoteip.conf:$REMOTEIP_CONF"; do
        src="${pair%%:*}"; dst="${pair#*:}"
        if [[ "$(mf_get "had_${src}")" == 1 ]]; then
            cp -a "$BK/files/$src" "$dst"
        else
            rm -f "$dst"
        fi
    done
    [[ -x "$CP_SCRIPTS/restartsrv_chkservd" ]] && "$CP_SCRIPTS/restartsrv_chkservd" >/dev/null 2>&1 || true
}

# /etc/nginx كما كان حرفيًا (الملفات التي أضافها رعد تُحذف معه)
restore_nginx_dir() {
    [[ -n "$NGINX_DIR" && "$NGINX_DIR" != "/" ]] || return 1
    if [[ "$(mf_get had_nginx_dir)" == 1 ]]; then
        rm -rf "${NGINX_DIR:?}"
        tar -C "$(dirname "$NGINX_DIR")" -xzf "$BK/etc-nginx.tar.gz"
    fi
}

# إزالة ما يضيفه رعد حول Nginx (cron + Hooks cPanel) دون لمس Apache ولا chkservd
raad_sync_detach() {
    rm -f "$R/etc/cron.d/raad-nginx"
    if [[ -x "$SYNC" || -f "$SYNC" ]]; then
        bash "$SYNC" hooks_off >/dev/null 2>&1 || true
    fi
}

verify_sites() {
    if [[ -n "${RAAD_MIGRATE_VERIFY:-}" ]]; then
        "$RAAD_MIGRATE_VERIFY"
    else
        verify_all_domains
    fi
}

ensure_remoteip() {
    if [[ -n "${RAAD_MIGRATE_REMOTEIP:-}" ]]; then
        "$RAAD_MIGRATE_REMOTEIP"
    else
        apache_ensure_remoteip
    fi
}

write_record() {
    local result="$1" src="$2" method="$3"
    mkdir -p "$(dirname "$RECORD_FILE")"
    printf '{"result":"%s","source":"%s","method":"%s","backup":"%s","date":"%s"}\n' \
        "$result" "$src" "$method" "$BK" "$(date -Is)" > "$RECORD_FILE"
}

fail_and_rollback() {
    log_error "$*"
    if [[ -n "$ROLLBACK_FN" ]]; then
        step "تراجع تلقائي — إعادة كل شيء كما كان"
        local fn="$ROLLBACK_FN"
        ROLLBACK_FN=""
        if "$fn"; then
            log_info "✔ أُعيد السيرفر كما كان قبل الانتقال (النسخة: ${BK})"
        else
            log_error "التراجع لم يكتمل — راجع ${BK} و${RAAD_LOG}"
        fi
    fi
    write_record failed "$(mf_get source)" "${METHOD:-}"
    exit 1
}

# ══ Engintron ═══════════════════════════════════════════════════════════════

backup_engintron() {
    copy_if "$CRONTAB" crontab
    copy_if "$ENG_APPCONF" engintron.conf
    if [[ -L "$ENG_CGI" ]]; then mf_set eng_cgi_target "$(readlink "$ENG_CGI")"; fi
    copy_if "$ENG_CGI" engintron.php
    if [[ -L "$ENG_LINK" ]]; then mf_set eng_link_target "$(readlink "$ENG_LINK")"; fi
    mf_set had_eng_link "$([[ -e "$ENG_LINK" || -L "$ENG_LINK" ]] && echo 1 || echo 0)"
    mf_set had_eng_app "$([[ -d "$ENG_APP" ]] && echo 1 || echo 0)"
    mf_set had_eng_ssl "$([[ -d "$ENG_SSL" ]] && echo 1 || echo 0)"
    mf_set had_eng_cron "$(grep -qF '/etc/nginx/utilities/https_vhosts.sh' "$CRONTAB" 2>/dev/null && echo 1 || echo 0)"
}

detach_engintron() {
    # 1) الـ cron الذي يعيد كتابة vhosts HTTPS الخاصة بـ Engintron كل دقيقة
    if [[ -f "$CRONTAB" ]]; then
        sed -i '\#/etc/nginx/utilities/https_vhosts\.sh#d' "$CRONTAB"
        cp -a "$CRONTAB" "$BK/files/crontab.detached"
    fi
    # 2) واجهته في WHM والأمر المختصر
    if [[ -x "$CP_BIN/unregister_appconfig" ]]; then
        "$CP_BIN/unregister_appconfig" engintron >/dev/null 2>&1 || true
    fi
    rm -f "$ENG_APPCONF" "$ENG_CGI" "$ENG_LINK"
    # 3) ملفاته: /opt/engintron وكل ملف في /etc/nginx ليس من حزمة nginx ولا من رعد.
    #    Nginx الجاري لا يتأثر: إعداده في الذاكرة حتى reload.
    if [[ -d "$ENG_APP" ]]; then
        mv "$ENG_APP" "$BK/opt-engintron"
    fi
    mkdir -p "$BK/etc-nginx-engintron/conf.d"
    local f name
    for f in "$NGINX_DIR"/* "$NGINX_DIR"/.[!.]*; do
        [[ -e "$f" || -L "$f" ]] || continue
        name=$(basename "$f")
        in_list "$name" "${NGINX_STOCK[@]}" && continue
        mv "$f" "$BK/etc-nginx-engintron/"
    done
    for f in "$NGINX_DIR"/conf.d/*; do
        [[ -e "$f" || -L "$f" ]] || continue
        name=$(basename "$f")
        in_list "$name" "${RAAD_CONFS[@]}" && continue
        mv "$f" "$BK/etc-nginx-engintron/conf.d/"
    done
    log_info "Engintron مفصول (ملفاته في ${BK})"
}

reattach_engintron() {
    local ok=0
    raad_sync_detach
    restore_nginx_dir || ok=1
    restore_common_files
    if [[ "$(mf_get remoteip_changed)" == 1 ]]; then
        mig_apache_graceful || log_warn "تعذّرت إعادة تحميل Apache (graceful) بعد استعادة إعداد mod_remoteip"
    fi
    if [[ "$(mf_get had_eng_app)" == 1 && -d "$BK/opt-engintron" && ! -e "$ENG_APP" ]]; then
        mv "$BK/opt-engintron" "$ENG_APP"
    fi
    local t
    t=$(mf_get eng_cgi_target)
    if [[ -n "$t" ]]; then ln -sfn "$t" "$ENG_CGI"
    elif [[ "$(mf_get had_engintron.php)" == 1 ]]; then cp -a "$BK/files/engintron.php" "$ENG_CGI"; fi
    t=$(mf_get eng_link_target)
    [[ -n "$t" ]] && ln -sfn "$t" "$ENG_LINK"
    if [[ "$(mf_get had_engintron.conf)" == 1 ]]; then
        if [[ -x "$CP_BIN/register_appconfig" && -f "$ENG_APP/app/engintron.conf" ]]; then
            "$CP_BIN/register_appconfig" "$ENG_APP/app/engintron.conf" >/dev/null 2>&1 || ok=1
        fi
        [[ -e "$ENG_APPCONF" ]] || cp -a "$BK/files/engintron.conf" "$ENG_APPCONF"
    fi
    # /etc/crontab: إن لم يتغير منذ الفصل نعيده حرفيًا، وإلا نضيف سطر Engintron فقط
    if [[ "$(mf_get had_crontab)" == 1 && -f "$BK/files/crontab.detached" ]] && cmp -s "$CRONTAB" "$BK/files/crontab.detached"; then
        cp -a "$BK/files/crontab" "$CRONTAB"
    elif [[ "$(mf_get had_eng_cron)" == 1 ]] && ! grep -qF '/etc/nginx/utilities/https_vhosts.sh' "$CRONTAB" 2>/dev/null; then
        echo "$ENG_CRON_LINE" >> "$CRONTAB"
    fi
    if [[ "$(mf_get had_eng_ssl)" == 1 && -d "$BK/engintron-ssl" && ! -e "$ENG_SSL" ]]; then
        mv "$BK/engintron-ssl" "$ENG_SSL"
    fi
    # Nginx: إن لم نبدّل إعداده الجاري فالعملية ما زالت على إعداد Engintron في الذاكرة — لا نلمسها.
    # وإن بدّلناه فالعودة بإعادة تشغيل (لا reload: السبب نفسه في رأس الملف).
    if [[ "$(mf_get nginx_switched)" == 1 ]]; then
        if nginx_ok; then
            "$SYSTEMCTL" restart nginx || ok=1
        else
            log_error "nginx -t يفشل بعد استعادة إعداد Engintron — راجع ${NGINX_DIR}"
            ok=1
        fi
    elif ! svc_active nginx && [[ "$(mf_get nginx_active)" == 1 ]]; then
        if nginx_ok; then "$SYSTEMCTL" start nginx || ok=1; else ok=1; fi
    fi
    return $ok
}

run_engintron() {
    METHOD=apply
    [[ "$(detect_val handover)" == 1 ]] && METHOD=handover

    step "2) نسخة احتياطية"
    backup_common engintron
    backup_engintron
    mf_set method "$METHOD"
    ROLLBACK_FN=reattach_engintron

    step "3) فصل Engintron"
    detach_engintron || fail_and_rollback "تعذّر فصل Engintron"

    if [[ "$METHOD" == handover ]]; then
        step "4) تسليم Nginx لرعد — Apache يبقى على $(cpanel_get_apache_ports) بلا إعادة تشغيل"
        local rip_before
        rip_before=$(file_sig "$REMOTEIP_CONF")
        ensure_remoteip || fail_and_rollback "تعذّر ضبط mod_remoteip في Apache"
        if [[ "$(file_sig "$REMOTEIP_CONF")" != "$rip_before" ]]; then
            # عناوين الوكلاء الموثوقة تغيّرت: graceful يحمّلها دون قطع أي اتصال. فشله لا يوقف
            # الانتقال — إعداد mod_remoteip الذي حمّله Engintron ما زال يعمل حتى إعادة التحميل التالية.
            mf_set remoteip_changed 1
            mig_apache_graceful || log_warn "تعذّرت إعادة تحميل Apache (graceful) — إعداد mod_remoteip الجديد يسري عند إعادة التحميل التالية"
        fi
        echo nginx_apache > "$PATTERN_FILE"
        # التوليد و nginx -t فقط؛ التبديل بإعادة تشغيل منا (انظر رأس الملف: reload لا ينقل المنافذ)
        RAAD_SYNC_NO_RELOAD=1 bash "$SYNC" enable || fail_and_rollback "فشل توليد إعداد رعد لـ Nginx (nginx -t)"
        mf_set nginx_switched 1
        "$SYSTEMCTL" restart nginx || fail_and_rollback "تعذّرت إعادة تشغيل Nginx بإعداد رعد"
        svc_active nginx || fail_and_rollback "Nginx لا يعمل بعد إعادة التشغيل بإعداد رعد"
        step "5) فحص كل الدومينات عبر Nginx"
        verify_sites || fail_and_rollback "دومين أو أكثر لا يستجيب عبر إعداد رعد"
    else
        step "4) تفعيل نمط Nginx + Apache في رعد"
        bash "$APPLY_NA" || fail_and_rollback "فشل تفعيل نمط Nginx + Apache (رعد أعاد Apache إلى 80/443)"
    fi
    ROLLBACK_FN=""

    step "6) تنظيف"
    local d n=0
    for d in "$CACHE_ROOT"/engintron_*; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        rm -rf "${d:?}"; n=$((n + 1))
    done
    [[ $n -gt 0 ]] && log_info "حُذف كاش Engintron القديم (${n} مجلد)"
    if [[ -d "$ENG_SSL" ]]; then
        mv "$ENG_SSL" "$BK/engintron-ssl"
    fi
    write_record ok engintron "$METHOD"
    log_info "✔ اكتمل الانتقال من Engintron إلى رعد (${METHOD})"
    log_info "  قواعد Engintron الخاصة محفوظة في ${BK}/etc-nginx-engintron/ (custom_rules*) — انقل ما تحتاجه إلى"
    log_info "  WHM ← رعد ← الصيانة ← قواعد Nginx الخاصة. للعودة: raad migrate --restore ${BK}"
}

# ══ ea-nginx (cPanel) ═══════════════════════════════════════════════════════

ea_packages() {
    "$RPM" -qa --qf '%{NAME}\n' 2>/dev/null | grep -E '^(ea-nginx|ea-modsec[0-9]*-connector-nginx)' | sort -u || true
}

ensure_nginx_repo() {
    [[ -f "$NGINX_REPO" ]] && { mf_set created_nginx_repo 0; return 0; }
    mkdir -p "$(dirname "$NGINX_REPO")"
    cat > "$NGINX_REPO" <<'REPO'
[nginx-stable]
name=nginx stable repo
baseurl=https://nginx.org/packages/centos/$releasever/$basearch/
gpgcheck=1
enabled=1
gpgkey=https://nginx.org/keys/nginx_signing.key
module_hotfixes=true
priority=1
REPO
    mf_set created_nginx_repo 1
}

# الحزم التي سيزيلها dnf يجب أن تكون حزم ea-nginx وحدها — لا شيء يعتمد عليها يُزال معها
removal_is_safe() {
    local out names bad
    out=$("$DNF" remove --assumeno "$@" 2>&1 || true)
    names=$(awk '/^Removing/{f=1; next} /^(Transaction Summary|Transaction summary|Installing|Upgrading|Downgrading)/{f=0} f && NF>=4 && $1 !~ /:$/ {print $1}' <<< "$out")
    bad=$(grep -vE '^(ea-nginx|ea-modsec[0-9]*-connector-nginx)' <<< "$names" || true)
    if [[ -n "$bad" ]]; then
        log_error "إزالة ea-nginx ستزيل حزمًا أخرى أيضًا: $(tr '\n' ' ' <<< "$bad") — توقف ولم يتغير شيء"
        return 1
    fi
}

reattach_ea_nginx() {
    local ok=0 pkgs
    pkgs=$(mf_get ea_packages)
    # رعد أعاد Apache إلى 80/443 عند فشله (apply_pattern يتراجع بنفسه)؛ نزيل nginx.org ونعيد ea-nginx
    if "$RPM" -q nginx >/dev/null 2>&1; then
        "$SYSTEMCTL" stop nginx >/dev/null 2>&1 || true
        "$DNF" -y remove nginx >/dev/null 2>&1 || ok=1
    fi
    raad_sync_detach
    restore_nginx_dir || ok=1
    if [[ "$(mf_get created_nginx_repo)" == 1 ]]; then rm -f "$NGINX_REPO"; fi
    if [[ -n "$pkgs" ]]; then
        # shellcheck disable=SC2086 # قائمة حزم مفصولة بمسافات من البيان نفسه
        if ! "$DNF" -y install ${pkgs//,/ }; then
            log_error "تعذّرت إعادة تثبيت ea-nginx — المواقع تعمل على Apache مباشرة (80/443)."
            log_error "لإعادته يدويًا: WHM ← NGINX Manager ← Install"
            return 1
        fi
    fi
    # إعدادات ea-nginx (settings.json / cache.json) كما كانت، ثم إعادة توليد إعداده
    local f
    for f in settings.json cache.json; do
        [[ -f "$BK/files/ea-$f" ]] && cp -a "$BK/files/ea-$f" "$NGINX_DIR/ea-nginx/$f"
    done
    [[ -x "$EA_NGINX_SCRIPT" ]] && "$EA_NGINX_SCRIPT" config --all >/dev/null 2>&1 || true
    restore_common_files
    [[ -x "$CP_SCRIPTS/restartsrv_nginx" ]] && "$CP_SCRIPTS/restartsrv_nginx" >/dev/null 2>&1 || true
    return $ok
}

run_ea_nginx() {
    METHOD=replace
    local pkgs
    pkgs=$(ea_packages)
    # shellcheck disable=SC2086
    removal_is_safe $pkgs || exit 1

    step "2) نسخة احتياطية"
    backup_common ea-nginx
    mf_set method "$METHOD"
    mf_set ea_packages "$(tr '\n' ',' <<< "$pkgs" | sed 's/,$//')"
    local f
    for f in settings.json cache.json; do
        [[ -f "$NGINX_DIR/ea-nginx/$f" ]] && cp -a "$NGINX_DIR/ea-nginx/$f" "$BK/files/ea-$f"
    done

    step "3) تنزيل nginx من nginx.org مسبقًا"
    ensure_nginx_repo
    mkdir -p "$BK/rpms"
    if "$DNF" download --destdir "$BK/rpms" --disablerepo='*' --enablerepo=nginx-stable nginx >/dev/null 2>&1 \
        && compgen -G "$BK/rpms/nginx-*.rpm" >/dev/null; then
        log_info "حزمة nginx جاهزة محليًا: $(basename "$(compgen -G "$BK/rpms/nginx-*.rpm" | head -1)")"
    else
        log_warn "تعذّر التنزيل المسبق (dnf download) — ستُنزَّل بعد إزالة ea-nginx"
    fi
    ROLLBACK_FN=reattach_ea_nginx

    step "4) إزالة ea-nginx — cPanel يعيد Apache إلى 80/443"
    # shellcheck disable=SC2086
    "$DNF" -y remove $pkgs || fail_and_rollback "فشلت إزالة ea-nginx"
    if apache_on_80; then :; else
        log_warn "منافذ Apache بعد الإزالة: $(cpanel_get_apache_ports) — إعادتها إلى 80/443"
        cpanel_set_apache_ports "0.0.0.0:80" "0.0.0.0:443" || fail_and_rollback "تعذّر إعادة Apache إلى 80/443"
        mig_apache_restart || fail_and_rollback "تعذّر إعادة تشغيل Apache"
    fi
    svc_active httpd || mig_apache_restart || true
    # بقايا إعداد ea-nginx (ea-nginx/، conf.d/users …) لا تصلح لحزمة nginx.org: النسخة تحفظها
    if [[ -d "$NGINX_DIR" ]]; then
        mv "$NGINX_DIR" "$BK/etc-nginx-leftover"
    fi

    step "5) تثبيت nginx وتفعيل نمط Nginx + Apache في رعد"
    if compgen -G "$BK/rpms/nginx-*.rpm" >/dev/null; then
        # shellcheck disable=SC2046
        "$DNF" -y install $(compgen -G "$BK/rpms/nginx-*.rpm" | head -1) || fail_and_rollback "تعذّر تثبيت nginx"
    else
        "$DNF" -y install nginx || fail_and_rollback "تعذّر تثبيت nginx من nginx.org"
    fi
    bash "$APPLY_NA" || fail_and_rollback "فشل تفعيل نمط Nginx + Apache (رعد أعاد Apache إلى 80/443)"
    ROLLBACK_FN=""

    write_record ok ea-nginx "$METHOD"
    log_info "✔ اكتمل الانتقال من ea-nginx إلى رعد"
    log_info "  إعداد ea-nginx السابق محفوظ في ${BK}. للعودة: raad migrate --restore ${BK}"
}

# ══ العودة بعد انتقال ناجح ═══════════════════════════════════════════════════

do_restore() {
    BK="${1:-}"
    [[ -n "$BK" && -f "$BK/manifest.env" ]] || { log_error "نسخة غير صالحة: ${BK} (لا manifest.env)"; exit 1; }
    local real_bk real_root
    real_bk=$(realpath "$BK"); real_root=$(realpath "$BACKUP_ROOT" 2>/dev/null || echo "$BACKUP_ROOT")
    [[ "$real_bk" == "$real_root"/migrate-* ]] || { log_error "النسخة يجب أن تكون تحت ${BACKUP_ROOT}"; exit 1; }
    local src
    src=$(mf_get source)
    step "العودة إلى ${src} من ${BK}"
    case "$src" in
        engintron)
            if [[ "$(mf_get method)" == apply ]]; then
                bash "$APPLY_AO" || { log_error "تعذّرت إعادة Apache إلى 80/443"; exit 1; }
            fi
            reattach_engintron || { log_error "العودة لم تكتمل"; exit 1; }
            ;;
        ea-nginx)
            bash "$APPLY_AO" || { log_error "تعذّرت إعادة Apache إلى 80/443"; exit 1; }
            reattach_ea_nginx || exit 1
            ;;
        *) log_error "مصدر غير معروف في النسخة: ${src}"; exit 1 ;;
    esac
    write_record restored "$src" "$(mf_get method)"
    log_info "✔ أُعيد ${src} كما كان"
}

# ── التنفيذ ─────────────────────────────────────────────────────────────────

MODE="${1:-plan}"
shift || true
case "$MODE" in
    detect) do_detect ;;
    plan)   do_plan "${1:-auto}" ;;
    run)
        SRC_ARG=auto; YES=0
        for a in "$@"; do
            case "$a" in
                --yes|-y|yes) YES=1 ;;
                auto|engintron|ea-nginx) SRC_ARG="$a" ;;
                *) log_error "وسيط غير معروف: $a"; exit 2 ;;
            esac
        done
        exec 8>"$LOCK_FILE"
        flock -n 8 || { log_error "انتقال آخر جارٍ"; exit 1; }
        step "1) فحص ما قبل الانتقال"
        SRC=$(resolve_source "$SRC_ARG") || exit 1
        preflight "$SRC" || exit 1
        do_plan "$SRC"
        if [[ $YES -ne 1 ]]; then
            log_error "أعد التشغيل مع --yes للتنفيذ (هذه خطة فقط — لم يتغير شيء)"
            exit 2
        fi
        if [[ "$SRC" == engintron ]]; then run_engintron; else run_ea_nginx; fi
        ;;
    restore)
        exec 8>"$LOCK_FILE"
        flock -n 8 || { log_error "انتقال آخر جارٍ"; exit 1; }
        do_restore "${1:-}"
        ;;
    *)
        echo "الاستخدام: $0 detect | plan [auto|engintron|ea-nginx] | run [auto|engintron|ea-nginx] --yes | restore <backup>" >&2
        exit 2
        ;;
esac
