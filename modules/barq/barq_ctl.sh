#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/barq/barq_ctl.sh — واجهة موديول برق للوحة (CommandRunner)
#
#    status                      JSON: حالة المحرك والسرّ ووحدات Apache والدومينات
#    preflight --domain <d>      هل يصلح هذا الدومين للتفعيل؟ (rc 0 = نعم)
#    install [--binary|--url]    تثبيت المحرك (يُستدعى عند تفعيل أول دومين)
#    rotate-secret               تدوير السرّ المشترك بلا انقطاع
#    token --domain <d>          توكن يمسح كاش هذا الموقع وحده (لإضافة كاش نسق)
#    rotate-token                توكن إدارة جديد: يُبطل القديم وكل توكنات المواقع
#    kill-switch on|off          /etc/barq/disabled — تمرير كامل فوري بلا توليد
#
#  الوسائط كلها من قوائم ثابتة في BarqController، والدومين من قائمة دومينات
#  cPanel الفعلية — لا نص حر يصل إلى هنا أبدًا.
#
#  ملاحظة: التفعيل/التعطيل لكل دومين **ليس هنا**: هو صف barq_host_<domain> في
#  current_config ثم nginx_sync apply — كي يبقى المولّد المصدر الوحيد لكل ملف.
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/common.sh"

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=modules/barq/barq_lib.sh
source "$HERE/barq_lib.sh"
DISABLED="${RAAD_BARQ_DISABLED:-$BARQ_ETC/disabled}"
APACHECTL="${RAAD_APACHECTL:-/usr/sbin/apachectl}"

MODE="${1:-status}"; shift || true
DOMAIN=""; EXTRA=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --domain) DOMAIN="${2:-}"; shift 2 ;;
        on|off)   EXTRA+=("$1"); shift ;;
        *)        EXTRA+=("$1"); shift ;;
    esac
done

json_str() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }

secret_present() { [[ -n "$(read_secret)" ]]; }
admin_token_present() {
    local tok; tok="$(yaml_get admin_token)"
    [[ -n "$tok" && "$tok" != "CHANGE_ME" && ${#tok} -ge 32 ]]
}
engine_addr() { yaml_get serve_listen; }
apache_modules_ok() {
    local out
    out=$("$APACHECTL" -M 2>/dev/null || httpd -M 2>/dev/null || true)
    [[ -n "$out" ]] && grep -q setenvif_module <<< "$out" && grep -q headers_module <<< "$out"
}

do_status() {
    local running=false installed=false sec=false tok=false kill=false mods=false iso=false addr listening=false
    [[ -x "$BARQ_BIN" ]] && installed=true
    systemctl is-active --quiet barq-engine 2>/dev/null 9>&- && running=true
    secret_present && sec=true
    admin_token_present && tok=true
    barq_isolated && iso=true
    [[ -e "$DISABLED" ]] && kill=true
    apache_modules_ok && mods=true
    addr="$(engine_addr)"; addr="${addr:-127.0.0.1:7080}"
    # هل المنفذ مفتوح فعلًا؟ «الخدمة تعمل» لا يكفي — المستمع قد يكون مغلقًا بالإعداد
    if [[ "$addr" == unix:* ]]; then
        [[ $running == true && -S "${addr#unix:}" ]] && listening=true
    elif command -v ss >/dev/null 2>&1 && ss -ltn 2>/dev/null | grep -F "${addr##*:}" >/dev/null; then
        listening=true
    fi
    cat <<JSON
{
  "installed": $installed,
  "running": $running,
  "listening": $listening,
  "engine_addr": "$(json_str "$addr")",
  "secret_present": $sec,
  "admin_token_present": $tok,
  "rotating": $([[ -f "$BARQ_PREV" ]] && echo true || echo false),
  "isolated": $iso,
  "kill_switch": $kill,
  "apache_modules": $mods,
  "binary": "$(json_str "$BARQ_BIN")",
  "config": "$(json_str "$BARQ_YAML")"
}
JSON
}

# ملاحظات لا تمنع التفعيل، بأكواد ثابتة يترجمها BarqController (الواجهة تعرضها بعد التفعيل):
#   @@BARQ_NOTE@@ not_wordpress            الموقع ليس ووردبريس
#   @@BARQ_NOTE@@ no_nasaq                 لا إضافة «كاش نسق»: لا تحديث فوري، الصفحات تتحدث بالمدد
#   @@BARQ_NOTE@@ other_cache <الاسم>      إضافة كاش صفحات أخرى: مسحها لكاشها لا يصل إلى برق
# القراءة من مجلد العميل بصلاحياته (runuser) لا بصلاحيات root: المسارات ملكه وقد تكون روابط.
note() { printf '@@BARQ_NOTE@@ %s\n' "$*"; }
as_owner() {
    local user="$1"; shift
    if [[ $EUID -eq 0 && -n "$user" ]] && command -v runuser >/dev/null 2>&1; then
        runuser -u "$user" -- "$@"
    else
        "$@"
    fi
}
site_notes() {
    local line user docroot wpc ac name=""
    line=$(awk -F': ' -v d="$DOMAIN" '$1==d{print $2; exit}' "$RAAD_USERDATADOMAINS" 2>/dev/null)
    user=$(awk -F'==' '{print $1}' <<< "$line")
    docroot=$(awk -F'==' '{print $5}' <<< "$line")
    [[ -n "$user" && "$docroot" == /* ]] || return 0
    wpc="$docroot/wp-content"
    if ! as_owner "$user" test -f "$docroot/wp-config.php"; then
        note not_wordpress; return 0
    fi
    if ! as_owner "$user" test -d "$wpc/plugins/elmimar-cache" && ! as_owner "$user" test -d "$wpc/plugins/nasaq-cache"; then
        note no_nasaq
    fi
    ac="$wpc/advanced-cache.php"
    as_owner "$user" test -f "$ac" || return 0
    # كاش نسق نفسه (El Mimar Cache / ELMC) يتعاون مع برق — ليس تعارضًا
    as_owner "$user" grep -qiE 'El Mimar Cache|ELMC_|Nasaq' "$ac" 2>/dev/null && return 0
    case "$(as_owner "$user" head -c 65536 "$ac" 2>/dev/null | tr 'A-Z' 'a-z')" in
        *wp-rocket*|*wp_rocket*)        name="WP Rocket" ;;
        *litespeed*)                    name="LiteSpeed Cache" ;;
        *w3tc*|*"w3 total cache"*)      name="W3 Total Cache" ;;
        *wpcachehome*|*wp-super-cache*) name="WP Super Cache" ;;
        *wpfastestcache*|*"wp fastest cache"*) name="WP Fastest Cache" ;;
        *cache-enabler*|*cache_enabler*) name="Cache Enabler" ;;
        *breeze*)                       name="Breeze" ;;
        *sg-cachepress*|*speed-optimizer*) name="SiteGround Optimizer" ;;
        *hummingbird*)                  name="Hummingbird" ;;
        *comet*cache*)                  name="Comet Cache" ;;
        *swift*performance*)            name="Swift Performance" ;;
        *)                              name="advanced-cache.php" ;;
    esac
    note other_cache "$name"
}

# دومين صالح للتفعيل: موجود في /etc/userdatadomains، ليس نطاق خدمات cPanel،
# ووحدتا Apache موجودتان (وإلا لا إبطال بالوسوم — نرفض بدل التعطيل الصامت).
do_preflight() {
    [[ -n "$DOMAIN" ]] || { log_error "preflight يحتاج --domain"; return 2; }
    if [[ ! "$DOMAIN" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]]; then
        log_error "اسم دومين غير صالح: $DOMAIN"; return 2
    fi
    if [[ "$DOMAIN" =~ ^(cpanel|cpcalendars|cpcontacts|webdisk|webmail|whm|autodiscover|autoconfig)\. ]]; then
        log_error "نطاق خدمات cPanel لا يُفعَّل لبرق: $DOMAIN"; return 2
    fi
    if ! cpanel_list_active_domains | grep -xF "$DOMAIN" >/dev/null; then
        log_error "الدومين غير موجود في حسابات cPanel: $DOMAIN"; return 2
    fi
    # IP مخصص: المحرك يمرر MISS إلى Apache على mainip وحده، وvhost الحساب مربوط بـ IP
    # آخر ⇒ صفحة cPanel الافتراضية تُخزَّن للزوار. المولّد يتخطاه أيضًا (barq_decision).
    local dip main
    dip=$(awk -F': ' -v d="$DOMAIN" '$1==d{print $2; exit}' "$RAAD_USERDATADOMAINS" 2>/dev/null \
        | awk -F'==' '{print $6}' | sed 's/:[0-9]*$//')
    main="$(cpanel_get_main_ip)"
    if [[ -n "$dip" && "$dip" != "$main" ]]; then
        log_error "برق لا يدعم بعد الدومينات على IP مخصص ($DOMAIN على $dip، والمحرك يصل Apache على $main فقط)"
        return 1
    fi
    if ! apache_modules_ok; then
        log_error "mod_setenvif أو mod_headers غير محمَّل في Apache — بدونهما لا يعمل الإبطال بالوسوم إطلاقًا. ثبّت: dnf install ea-apache24-mod_setenvif ea-apache24-mod_headers ثم /scripts/rebuildhttpdconf && /scripts/restartsrv_httpd"
        return 1
    fi
    secret_present || { log_error "لا سرّ مشترك بعد — شغّل install أولًا"; return 1; }
    systemctl is-active --quiet barq-engine 2>/dev/null 9>&- || log_warn "محرك برق لا يعمل الآن — Apache سيخدم الموقع (fail-open) حتى يعمل"
    site_notes
    log_info "✔ برق: $DOMAIN صالح للتفعيل"
}

# تدوير السرّ بلا انقطاع. أي ترتيب آخر يفتح نافذة عدم تطابق:
#   1) السرّ القديم في secret.previous والجديد في barq.yaml (المحرك لا يقرؤه
#      قبل إعادة التشغيل: السرّ حقل غير حي حتى مع SIGHUP)
#   2) apply: Apache يقبل الاثنين ← 3) إعادة تشغيل المحرك: يرسل الجديد
#   4) حذف secret.previous ← apply: السرّ الجديد وحده
#  (ترتيب سابق طبّق قبل كتابة الجديد فقبل Apache القديم وحده، ثم أرسل المحرك
#   الجديد ← حلقات تحويل HTTPS حتى التطبيق الأخير.)
do_rotate() {
    secret_present || { log_error "لا سرّ حالي — شغّل install أولًا"; return 1; }
    local old new
    old="$(read_secret)"
    new="$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')"
    [[ ${#new} -ge 32 ]] || { log_error "تعذّر توليد سرّ جديد"; return 1; }
    write_prev "$old" || { log_error "تعذّرت كتابة $BARQ_PREV"; return 1; }

    backup_file "$BARQ_YAML" >/dev/null
    yaml_set serve_origin_secret "$new"
    if [[ "$(read_secret)" != "$new" ]]; then
        yaml_set serve_origin_secret "$old"; rm -f "$BARQ_PREV"
        log_error "تعذّرت كتابة السرّ الجديد — أُلغي التدوير"; return 1
    fi
    if ! "$SYNC" apply >/dev/null || ! apache_has_key "$(secret_scope)" "$new"; then
        # المحرك ما زال على القديم: نعيد السرّ القديم كي لا يأخذ الجديد عند أي إعادة تشغيل
        yaml_set serve_origin_secret "$old"; rm -f "$BARQ_PREV"
        log_error "فشل التطبيق أو رفض Apache السرّ الجديد — أُلغي التدوير والسرّ القديم ما زال ساريًا"; return 1
    fi

    systemctl restart barq-engine >/dev/null 2>&1 9>&- || log_warn "برق: تعذّرت إعادة تشغيل المحرك بعد التدوير"
    sleep 1

    rm -f "$BARQ_PREV"
    "$SYNC" apply >/dev/null || { log_error "فشل التطبيق النهائي — السرّ القديم ما زال مقبولًا"; return 1; }
    log_info "✔ برق: دُوِّر السرّ المشترك بلا انقطاع"
}

# توكن الموقع مشتق في المحرك من توكن الإدارة: لا يُخزَّن، ونطاقه الدومين وwww وحدهما.
# على stdout التوكن وحده (يُلصق في إعدادات كاش نسق).
do_token() {
    local d="${DOMAIN,,}" tok
    d="${d#www.}"
    if [[ ! "$d" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]]; then
        log_error "الاستخدام: raad barq token <domain>" >&2; return 2
    fi
    if ! engine_supports_isolation; then
        log_error "محرك برق المثبَّت لا يدعم توكن الموقع — حدّثه: raad barq install" >&2; return 1
    fi
    cpanel_list_active_domains | grep -xF -e "$d" -e "www.$d" >/dev/null \
        || log_warn "$d ليس في حسابات cPanel على هذا السيرفر — تأكد من الاسم" >&2
    tok="$("$BARQ_BIN" -config "$BARQ_YAML" -site-token "$d" 2>/dev/null)" && [[ -n "$tok" ]] \
        || { log_error "تعذّر اشتقاق التوكن — لا admin_token صالح في $BARQ_YAML" >&2; return 1; }
    printf '%s\n' "$tok"
}

# توكن الإدارة القديم كان يُكتب في قاعدة بيانات كل موقع، فمن قرأه يمسح كاش كل المواقع.
do_rotate_token() {
    local new
    [[ -f "$BARQ_YAML" ]] || { log_error "برق غير مثبَّت"; return 1; }
    new="$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')"
    [[ ${#new} -ge 32 ]] || { log_error "تعذّر توليد توكن جديد"; return 1; }
    backup_file "$BARQ_YAML" >/dev/null
    yaml_set admin_token "$new" admin_listen
    engine_restart
    engine_healthy || { log_error "برق: المحرك لم يعد سليمًا بعد تدوير التوكن — راجع $BARQ_YAML"; return 1; }
    log_info "✔ برق: توكن إدارة جديد. القديم وكل توكنات المواقع لم تعد تعمل"
    log_info "ضع في كل موقع يستعمل كاش نسق توكنه الجديد: raad barq token <domain>"
}

do_kill_switch() {
    local want="${EXTRA[0]:-}"
    case "$want" in
        on)  mkdir -p "$BARQ_ETC"; : > "$DISABLED"; chmod 0644 "$DISABLED"
             log_info "✔ برق: مفتاح الطوارئ مُفعَّل — المحرك يمرر كل شيء إلى Apache بلا كاش (بلا توليد ولا reload)" ;;
        off) rm -f "$DISABLED"; log_info "✔ برق: مفتاح الطوارئ مُطفأ — الكاش يعود" ;;
        *)   log_error "kill-switch يحتاج on أو off"; return 2 ;;
    esac
}

# مصدَر للاختبار (source): الدوال فقط بلا تنفيذ
[[ "${BASH_SOURCE[0]}" == "$0" ]] || return 0

case "$MODE" in
    status)        do_status ;;
    preflight)     do_preflight ;;
    install)       require_root; exec "$HERE/install_barq.sh" ${EXTRA[@]+"${EXTRA[@]}"} ;;
    rotate-secret) require_root; do_rotate ;;
    token)         require_root; do_token ;;
    rotate-token)  require_root; do_rotate_token ;;
    kill-switch)   require_root; do_kill_switch ;;
    *) log_error "الاستخدام: $0 status | preflight --domain <d> | install | rotate-secret | token --domain <d> | rotate-token | kill-switch on|off"; exit 2 ;;
esac
