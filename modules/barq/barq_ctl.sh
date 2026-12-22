#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/barq/barq_ctl.sh — واجهة موديول برق للوحة (CommandRunner)
#
#    status                      JSON: حالة المحرك والسرّ ووحدات Apache والدومينات
#    preflight --domain <d>      هل يصلح هذا الدومين للتفعيل؟ (rc 0 = نعم)
#    install [--binary|--url]    تثبيت المحرك (يُستدعى عند تفعيل أول دومين)
#    rotate-secret               تدوير السرّ المشترك بلا انقطاع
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
BARQ_ETC="${RAAD_BARQ_ETC:-/etc/barq}"
BARQ_YAML="${RAAD_BARQ_YAML:-$BARQ_ETC/barq.yaml}"
BARQ_PREV="${RAAD_BARQ_SECRET_PREV:-$BARQ_ETC/secret.previous}"
BARQ_BIN="${RAAD_BARQ_BIN:-/usr/local/bin/barq-engine}"
DISABLED="${RAAD_BARQ_DISABLED:-$BARQ_ETC/disabled}"
APACHECTL="${RAAD_APACHECTL:-/usr/sbin/apachectl}"
APACHE_UD="${RAAD_APACHE_USERDATA:-/etc/apache2/conf.d/userdata}"
SYNC="${RAAD_BARQ_SYNC:-${HERE}/../webserver_composer/nginx_sync.sh}"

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

secret_present() {
    [[ -f "$BARQ_YAML" ]] && grep -qE '^\s*serve_origin_secret:\s*"?[A-Za-z0-9_-]{32,128}"?\s*$' "$BARQ_YAML"
}
admin_token_present() {
    local tok
    tok=$(sed -n 's/^\s*admin_token:\s*"\?\([^"#[:space:]]*\)"\?.*$/\1/p' "$BARQ_YAML" 2>/dev/null | head -1)
    [[ -n "$tok" && "$tok" != "CHANGE_ME" && ${#tok} -ge 32 ]]
}
read_secret() {
    sed -n 's/^\s*serve_origin_secret:\s*"\?\([A-Za-z0-9_-]\{32,128\}\)"\?\s*$/\1/p' "$BARQ_YAML" 2>/dev/null | head -1
}
engine_addr() {
    sed -n 's/^\s*serve_listen:\s*"\?\([^"]*\)"\?\s*$/\1/p' "$BARQ_YAML" 2>/dev/null | head -1
}
apache_modules_ok() {
    local out
    out=$("$APACHECTL" -M 2>/dev/null || httpd -M 2>/dev/null || true)
    [[ -n "$out" ]] && grep -q setenvif_module <<< "$out" && grep -q headers_module <<< "$out"
}

do_status() {
    local running=false installed=false sec=false tok=false kill=false mods=false addr listening=false
    [[ -x "$BARQ_BIN" ]] && installed=true
    systemctl is-active --quiet barq-engine 2>/dev/null 9>&- && running=true
    secret_present && sec=true
    admin_token_present && tok=true
    [[ -e "$DISABLED" ]] && kill=true
    apache_modules_ok && mods=true
    addr="$(engine_addr)"; addr="${addr:-127.0.0.1:7080}"
    # هل المنفذ مفتوح فعلًا؟ «الخدمة تعمل» لا يكفي — المستمع قد يكون مغلقًا بالإعداد
    if command -v ss >/dev/null 2>&1 && ss -ltn 2>/dev/null | grep -F "${addr##*:}" >/dev/null; then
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
set_secret() {
    sed -i "s|^\( *\)serve_origin_secret:.*|\1serve_origin_secret: \"$1\"|" "$BARQ_YAML"
}
# هل يحمل كل ملف Apache لبرق هذا السرّ؟ nginx_sync apply ينجح ولو رفض Apache ملفات برق
# (barq_apache.sh يتراجع ولا يُسقط apply)، فرمز خروجه لا يكفي قبل تبديل سرّ المحرك.
apache_has_secret() {
    local f
    for f in "$APACHE_UD"/std/2_4/*/*/barq.conf "$APACHE_UD"/ssl/2_4/*/*/barq.conf; do
        [[ -f "$f" ]] || continue
        grep -qF -- "$1" "$f" || return 1
    done
}
do_rotate() {
    secret_present || { log_error "لا سرّ حالي — شغّل install أولًا"; return 1; }
    local old new
    old="$(read_secret)"
    new="$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')"
    [[ ${#new} -ge 32 ]] || { log_error "تعذّر توليد سرّ جديد"; return 1; }
    ( umask 027; printf '%s\n' "$old" > "$BARQ_PREV" ) || { log_error "تعذّرت كتابة $BARQ_PREV"; return 1; }
    chown root:barq "$BARQ_PREV" 2>/dev/null || true
    chmod 0640 "$BARQ_PREV"

    backup_file "$BARQ_YAML" >/dev/null
    set_secret "$new"
    if [[ "$(read_secret)" != "$new" ]]; then
        set_secret "$old"; rm -f "$BARQ_PREV"
        log_error "تعذّرت كتابة السرّ الجديد — أُلغي التدوير"; return 1
    fi
    if ! "$SYNC" apply >/dev/null || ! apache_has_secret "$new"; then
        # المحرك ما زال على القديم: نعيد السرّ القديم كي لا يأخذ الجديد عند أي إعادة تشغيل
        set_secret "$old"; rm -f "$BARQ_PREV"
        log_error "فشل التطبيق أو رفض Apache السرّ الجديد — أُلغي التدوير والسرّ القديم ما زال ساريًا"; return 1
    fi

    systemctl restart barq-engine >/dev/null 2>&1 9>&- || log_warn "برق: تعذّرت إعادة تشغيل المحرك بعد التدوير"
    sleep 1

    rm -f "$BARQ_PREV"
    "$SYNC" apply >/dev/null || { log_error "فشل التطبيق النهائي — السرّ القديم ما زال مقبولًا"; return 1; }
    log_info "✔ برق: دُوِّر السرّ المشترك بلا انقطاع"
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
    kill-switch)   require_root; do_kill_switch ;;
    *) log_error "الاستخدام: $0 status | preflight --domain <d> | install | rotate-secret | kill-switch on|off"; exit 2 ;;
esac
