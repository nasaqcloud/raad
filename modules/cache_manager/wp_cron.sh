#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/wp_cron.sh — cron حقيقي بدل wp-cron المرتبط بالزيارات
#
#    wp_cron.sh real <domain>   يضيف المهمة، ويشغّلها مرة، ثم يوقف القديم في wp-config.php
#    wp_cron.sh undo <domain>   يزيل سطر wp-config.php ثم المهمة (ما أضافه رعد فقط)
#
#  الترتيب مقصود: الموقع لا يبقى لحظة بلا مشغّل لمهامه. أي فشل يعيد ما سبقه.
#
#  الأمان: كل قراءة وكتابة داخل مجلد الموقع **بهوية صاحبه** لا بـ root (رابط رمزي مزروع لا يصل إلا
#  لما يملكه)، والمهمة في crontab الحساب نفسه. النسخة المؤقتة من wp-config.php خارج الموقع (0600).
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"
[[ -n "${RAAD_WP_CRON_TEST:-}" ]] || require_root

ACTION="${1:-}"; DOMAIN="${2:-}"
RUNUSER="${RAAD_RUNUSER:-runuser}"
CRONTAB="${RAAD_CRONTAB_BIN:-crontab}"
PHP_PREFIX="${RAAD_PHP_PREFIX:-/opt/cpanel}"
HOME_RE="${RAAD_HOME_RE:-/home[0-9]*}"
AWK_BLOCK="$(dirname "$0")/../security_hardener/wp_config_block.awk"
BEGIN='/* ══ BEGIN Raad (رعد) — مهام ووردبريس ══ */'
END='/* ══ END Raad cron ══ */'

case "$ACTION" in real|undo) ;; *) echo "الاستخدام: wp_cron.sh real|undo <domain>" >&2; exit 2 ;; esac
[[ $# -eq 2 && "$DOMAIN" =~ ^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$ ]] || { echo "دومين غير صالح" >&2; exit 2; }

USER_NAME=$(_cpanel_userdatadomains_field "$DOMAIN" 1 2>/dev/null || true)
DOCROOT=$(_cpanel_userdatadomains_field "$DOMAIN" 5 2>/dev/null || true)
[[ -n "$USER_NAME" && -n "$DOCROOT" ]] || { log_error "الدومين ${DOMAIN} غير موجود في cPanel"; exit 1; }
[[ "$USER_NAME" =~ ^[a-z0-9_][a-z0-9_.-]*$ && "$USER_NAME" != root && "$USER_NAME" != nobody ]] || { log_error "مستخدم غير صالح لهذا الدومين"; exit 1; }
# محارف المسار ضيقة: يدخل في سطر crontab (‏% فيه محرف خاص)
[[ "$DOCROOT" =~ ^${HOME_RE}/"${USER_NAME}"(/[A-Za-z0-9._/-]*)?$ && "$DOCROOT" != *..* ]] || { log_error "جذر غير متوقع للدومين ${DOMAIN}"; exit 1; }

as_user() { "$RUNUSER" -u "$USER_NAME" -- "$@"; }
TMP=$(umask 077; mktemp -d "${TMPDIR:-/tmp}/raad-wpcron.XXXXXX") || exit 1
trap 'rm -rf -- "$TMP"' EXIT

if as_user test -f "${DOCROOT}/wp-config.php"; then CFG="${DOCROOT}/wp-config.php"
elif as_user test -f "${DOCROOT}/wp-settings.php" && as_user test -f "$(dirname "$DOCROOT")/wp-config.php"; then CFG="$(dirname "$DOCROOT")/wp-config.php"
else log_error "${DOMAIN}: لا يوجد ووردبريس في ${DOCROOT}"; exit 1; fi

read_cfg()  { as_user timeout 10 head -c 1048577 -- "$CFG" > "$1" 2>/dev/null && [[ -s "$1" && $(stat -c %s "$1") -le 1048576 ]]; }
write_cfg() { as_user /bin/sh -c 'cat > "$1"' sh "$CFG" < "$1"; }
as_user test -L "$CFG" && { log_error "${DOMAIN}: wp-config.php رابط رمزي — لم يتغير شيء"; exit 1; }
read_cfg "$TMP/orig" || { log_error "${DOMAIN}: تعذّرت قراءة wp-config.php"; exit 1; }

TAG="# raad-wp-cron ${DOMAIN}"
get_cron() {
    # «no crontab for user» ليست خطأ؛ أي فشل آخر يوقفنا قبل أن نكتب قائمة ناقصة فوق مهام العميل
    local rc=0
    "$CRONTAB" -u "$USER_NAME" -l > "$1" 2> "$TMP/err" || rc=$?
    (( rc == 0 )) && return 0
    grep -qi 'no crontab' "$TMP/err" && { : > "$1"; return 0; }
    return 1
}
has_cron() { grep -F -- "$TAG" "$1" | grep -qE -- "${DOMAIN//./\\.}\$"; }
drop_line() { awk -v t="$TAG" '!(length($0) >= length(t) && substr($0, length($0)-length(t)+1) == t)' "$1"; }
set_cron() { "$CRONTAB" -u "$USER_NAME" "$1" && get_cron "$TMP/check" && [[ "$(<"$TMP/check")" == "$(<"$1")" ]]; }

PHP_VER=$(cpanel_get_php_version_for_domain "$DOMAIN")
PHP="${RAAD_PHP_BIN:-${PHP_PREFIX}/ea-php${PHP_VER//./}/root/usr/bin/php}"
[[ -x "$PHP" ]] || { log_error "لم يُعثر على PHP ${PHP_VER} لهذا الموقع (${PHP})"; exit 1; }

# replace_cfg <الجديد>: فحص الصياغة، ثم الكتابة، ثم قراءتها ثانية؛ وأي فشل يعيد الأصل
replace_cfg() {
    "$PHP" -l "$1" >/dev/null 2>&1 || { log_error "${DOMAIN}: wp-config.php بعد التعديل غير سليم — لم يُكتب شيء"; return 1; }
    mkdir -p "$RAAD_SNAPSHOTS_DIR"
    local bak; bak=$(umask 077; mktemp "${RAAD_SNAPSHOTS_DIR}/wp-config.php.$(date +%s).XXXXXX.bak") && cat "$TMP/orig" > "$bak" \
        || { log_error "تعذّر حفظ نسخة احتياطية — لم يُكتب شيء"; return 1; }
    log_info "نسخة احتياطية: ${bak}"
    if write_cfg "$1" && read_cfg "$TMP/after" && cmp -s "$1" "$TMP/after"; then return 0; fi
    write_cfg "$TMP/orig" || log_error "تعذّرت استعادة wp-config.php — النسخة: ${bak}"
    log_error "${DOMAIN}: لم تكتمل كتابة wp-config.php — استُعيد الأصل"
    return 1
}

if [[ "$ACTION" == real ]]; then
    grep -qF "$BEGIN" "$TMP/orig" && { log_info "${DOMAIN}: مفعّل من قبل — لا شيء لفعله"; exit 0; }
    if sed -e 's#/\*.*\*/##g' -e 's#^[[:space:]]*//.*$##' -e 's/^[[:space:]]*#.*$//' "$TMP/orig" | grep -qE "define[[:space:]]*\([[:space:]]*['\"]DISABLE_WP_CRON['\"]"; then
        log_error "${DOMAIN}: wp-config.php يعرّف DISABLE_WP_CRON بنفسه — عدّله يدوياً"; exit 1
    fi
    get_cron "$TMP/cron" || { log_error "تعذّرت قراءة مهام cron للحساب ${USER_NAME} — لم يتغير شيء"; exit 1; }

    log_info "تشغيل المهام مرة للتأكد…"
    rc=0
    ( cd / && as_user timeout 300 /bin/sh -c 'cd "$1" && exec "$2" -q wp-cron.php' sh "$DOCROOT" "$PHP" ) >/dev/null 2>&1 || rc=$?
    (( rc == 0 )) || { log_error "فشل تشغيل wp-cron.php بـ PHP ${PHP_VER} (رمز ${rc}) — لم يتغير شيء"; exit 1; }

    # مهمة موجودة لهذا الموقع (أضافها صاحبه): لا نكررها، يكفي إيقاف القديم
    added=0
    if grep -vE '^[[:space:]]*#' "$TMP/cron" | grep -E 'wp-cron\.php|cron[[:space:]]+event[[:space:]]+run' \
         | grep -qE -- "$(sed 's/[.]/\\./g' <<<"$DOCROOT")([\"'[:space:];]|/wp-cron\.php|/?\$)"; then
        log_info "وُجدت مهمة cron لهذا الموقع — نُبقيها كما هي"
    else
        { cat "$TMP/cron"; [[ -s "$TMP/cron" && -n "$(tail -c1 "$TMP/cron")" ]] && echo
          echo "*/5 * * * * cd ${DOCROOT} && ${PHP} -q wp-cron.php >/dev/null 2>&1 ${TAG}"; } > "$TMP/cron.new"
        set_cron "$TMP/cron.new" || { "$CRONTAB" -u "$USER_NAME" "$TMP/cron" 2>/dev/null; log_error "تعذّرت إضافة مهمة cron — لم يتغير شيء"; exit 1; }
        added=1
        log_info "أُضيفت مهمة كل 5 دقائق في cron الحساب ${USER_NAME}"
    fi
    { echo "$BEGIN"; echo "if ( ! defined( 'DISABLE_WP_CRON' ) ) { define( 'DISABLE_WP_CRON', true ); }"; echo "$END"; } > "$TMP/blk"
    if ! awk -v b="$BEGIN" -v e="$END" -f "$AWK_BLOCK" "$TMP/blk" "$TMP/orig" > "$TMP/new" || [[ ! -s "$TMP/new" ]] || ! replace_cfg "$TMP/new"; then
        (( added )) && { set_cron "$TMP/cron" || log_error "تعذّر حذف المهمة المضافة — احذفها من cPanel » Cron Jobs"; }
        exit 1
    fi
    log_info "✔ ${DOMAIN}: المهام المجدولة تعمل بـ cron حقيقي"
    log_info "للتراجع: ${0} undo ${DOMAIN}"
else
    if grep -qF "$BEGIN" "$TMP/orig"; then
        # الكتلة، والسطر الفارغ الذي أضافته بعدها
        awk -v b="$BEGIN" -v e="$END" 'index($0,b){s=1} !s{ if (j && $0=="") {j=0; next} j=0; print } index($0,e){s=0; j=1}' "$TMP/orig" > "$TMP/new"
        [[ -s "$TMP/new" ]] && replace_cfg "$TMP/new" || exit 1
    fi
    get_cron "$TMP/cron" || { log_error "تعذّرت قراءة مهام cron — احذف المهمة من cPanel » Cron Jobs"; exit 1; }
    if has_cron "$TMP/cron"; then
        drop_line "$TMP/cron" > "$TMP/cron.new"
        set_cron "$TMP/cron.new" || { log_error "تعذّر حذف مهمة cron — احذفها من cPanel » Cron Jobs"; exit 1; }
    fi
    log_info "✔ ${DOMAIN}: عاد wp-cron المعتاد"
fi
exit 0
