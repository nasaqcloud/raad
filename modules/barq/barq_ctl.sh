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
source "$(dirname "$0")/../lib/common.sh"

HERE="$(cd "$(dirname "$0")" && pwd)"
BARQ_ETC="${RAAD_BARQ_ETC:-/etc/barq}"
BARQ_YAML="${RAAD_BARQ_YAML:-$BARQ_ETC/barq.yaml}"
BARQ_PREV="${RAAD_BARQ_SECRET_PREV:-$BARQ_ETC/secret.previous}"
BARQ_BIN="${RAAD_BARQ_BIN:-/usr/local/bin/barq-engine}"
DISABLED="${RAAD_BARQ_DISABLED:-$BARQ_ETC/disabled}"
APACHECTL="${RAAD_APACHECTL:-/usr/sbin/apachectl}"
SYNC="${HERE}/../webserver_composer/nginx_sync.sh"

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
    if ! apache_modules_ok; then
        log_error "mod_setenvif أو mod_headers غير محمَّل في Apache — بدونهما لا يعمل الإبطال بالوسوم إطلاقًا. ثبّت: dnf install ea-apache24-mod_setenvif ea-apache24-mod_headers ثم /scripts/rebuildhttpdconf && /scripts/restartsrv_httpd"
        return 1
    fi
    secret_present || { log_error "لا سرّ مشترك بعد — شغّل install أولًا"; return 1; }
    systemctl is-active --quiet barq-engine 2>/dev/null 9>&- || log_warn "محرك برق لا يعمل الآن — Apache سيخدم الموقع (fail-open) حتى يعمل"
    log_info "✔ برق: $DOMAIN صالح للتفعيل"
}

# تدوير السرّ بلا انقطاع. أي ترتيب آخر يفتح نافذة عدم تطابق:
#   1) السرّ القديم في secret.previous ← apply: Apache يقبل الاثنين
#   2) السرّ الجديد في barq.yaml ← إعادة تشغيل المحرك (مفتاح إعادة تشغيل لا SIGHUP)
#   3) حذف secret.previous ← apply: السرّ الجديد وحده
do_rotate() {
    secret_present || { log_error "لا سرّ حالي — شغّل install أولًا"; return 1; }
    local old new
    old="$(read_secret)"
    new="$(head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n')"
    printf '%s\n' "$old" > "$BARQ_PREV"
    chown root:barq "$BARQ_PREV" 2>/dev/null || true
    chmod 0640 "$BARQ_PREV"
    "$SYNC" apply >/dev/null || { rm -f "$BARQ_PREV"; log_error "فشل التطبيق — أُلغي التدوير"; return 1; }

    backup_file "$BARQ_YAML" >/dev/null
    sed -i "s|^\( *\)serve_origin_secret:.*|\1serve_origin_secret: \"$new\"|" "$BARQ_YAML"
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

case "$MODE" in
    status)        do_status ;;
    preflight)     do_preflight ;;
    install)       require_root; exec "$HERE/install_barq.sh" ${EXTRA[@]+"${EXTRA[@]}"} ;;
    rotate-secret) require_root; do_rotate ;;
    kill-switch)   require_root; do_kill_switch ;;
    *) log_error "الاستخدام: $0 status | preflight --domain <d> | install | rotate-secret | kill-switch on|off"; exit 2 ;;
esac
