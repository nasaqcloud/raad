#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/wp_helper.sh — إضافة «Raad Cache Helper» لموقع ووردبريس
#
#    wp_helper.sh install <domain>   نسخها كـ MU-plugin (تعمل فورًا بلا تفعيل)
#    wp_helper.sh remove  <domain>
#    wp_helper.sh status  <domain>   installed | not_installed | not_wordpress
#
#  الإضافة تكتب طلب المسح في /var/spool/raad-purge، وخدمة raad-purge (root) تمسح.
#
#  الأمان: الكتابة في مجلد الموقع **بصلاحية صاحب الموقع** (runuser)، لا بـ root:
#  root يكتب في مجلد يملكه مستخدم = رابط رمزي يوجّه الكتابة إلى /etc. صاحب الموقع
#  لا يستطيع أن يكتب إلا حيث يستطيع أصلًا.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"
require_root

ACTION="${1:-}"
DOMAIN="${2:-}"
SRC="${RAAD_WP_HELPER_SRC:-${RAAD_INSTALL_DIR}/wordpress/raad-cache-helper/raad-cache-helper.php}"
RUNUSER="${RAAD_RUNUSER:-runuser}"

case "$ACTION" in install|remove|status) ;; *)
    log_error "الاستخدام: $0 install|remove|status <domain>"; exit 2 ;;
esac
if [[ ! "$DOMAIN" =~ ^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$ ]]; then
    log_error "دومين غير صالح: ${DOMAIN}"; exit 2
fi

USER_NAME=$(_cpanel_userdatadomains_field "$DOMAIN" 1 2>/dev/null || true)
DOCROOT=$(_cpanel_userdatadomains_field "$DOMAIN" 5 2>/dev/null || true)
if [[ -z "$USER_NAME" || -z "$DOCROOT" ]]; then
    log_error "الدومين ${DOMAIN} غير موجود في cPanel"; exit 1
fi
if [[ ! "$USER_NAME" =~ ^[a-z0-9_][a-z0-9_.-]*$ || "$USER_NAME" == root || "$USER_NAME" == nobody ]]; then
    log_error "مستخدم غير صالح لهذا الدومين: ${USER_NAME}"; exit 1
fi
# الجذر تحت /homeN/<user>/ فقط (HOMEMATCH: /home، /home2 …)
if [[ ! "$DOCROOT" =~ ^/home[0-9]*/"${USER_NAME}"(/|$) || "$DOCROOT" == *"/../"* || "$DOCROOT" == *"/./"* ]]; then
    log_error "جذر غير متوقع للدومين ${DOMAIN}: ${DOCROOT}"; exit 1
fi

DEST_DIR="${DOCROOT}/wp-content/mu-plugins"
DEST="${DEST_DIR}/raad-cache-helper.php"
as_user() { "$RUNUSER" -u "$USER_NAME" -- "$@"; }

is_wp() { as_user test -d "${DOCROOT}/wp-content" && { as_user test -f "${DOCROOT}/wp-config.php" || as_user test -f "$(dirname "$DOCROOT")/wp-config.php"; }; }

case "$ACTION" in
    status)
        if ! is_wp; then echo "status: not_wordpress"
        elif as_user test -f "$DEST"; then echo "status: installed"
        else echo "status: not_installed"; fi
        ;;
    install)
        is_wp || { log_error "${DOMAIN}: لا يوجد ووردبريس في ${DOCROOT}"; exit 1; }
        [[ -f "$SRC" ]] || { log_error "ملف الإضافة غير موجود: ${SRC}"; exit 1; }
        as_user mkdir -p "$DEST_DIR"
        # root يقرأ المصدر، وصاحب الموقع يكتب الوجهة (tmp ثم mv: لا ملف نصفي يحمّله ووردبريس)
        as_user bash -c 'umask 022; t="$1.raad-tmp.$$"; cat > "$t" && mv -f "$t" "$1"' _ "$DEST" < "$SRC"
        log_info "✔ ${DOMAIN}: Raad Cache Helper مثبّتة (${DEST})"
        [[ -d "${RAAD_PURGE_SPOOL:-/var/spool/raad-purge}" ]] \
            || log_warn "مجلد طلبات المسح غير موجود — أعد تثبيت رعد لإنشائه"
        ;;
    remove)
        as_user rm -f "$DEST"
        log_info "✔ ${DOMAIN}: Raad Cache Helper أُزيلت"
        ;;
esac
