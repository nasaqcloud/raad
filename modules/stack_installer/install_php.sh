#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/stack_installer/install_php.sh
#  تثبيت PHP (8.3 أو 8.4) عبر EasyApache 4 مع كل الإضافات اللازمة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

PHP_VERSION="${1:?Usage: $0 <8.3|8.4>}"

case "$PHP_VERSION" in
    8.3|8.4) ;;
    *) log_error "إصدار PHP غير مدعوم: $PHP_VERSION"; exit 1 ;;
esac

log_section "تثبيت PHP $PHP_VERSION عبر EasyApache 4"

PHP_SHORT="${PHP_VERSION//./}"
PKG_PREFIX="ea-php${PHP_SHORT}"

# ── الحزم الأساسية اللازمة لأي موقع ووردبريس ────────────────────────────
PACKAGES=(
    "${PKG_PREFIX}"
    "${PKG_PREFIX}-php-fpm"
    "${PKG_PREFIX}-php-cli"
    "${PKG_PREFIX}-php-common"
    "${PKG_PREFIX}-php-opcache"
    "${PKG_PREFIX}-php-mysqlnd"
    "${PKG_PREFIX}-php-pdo"
    "${PKG_PREFIX}-php-gd"
    "${PKG_PREFIX}-php-imagick"
    "${PKG_PREFIX}-php-intl"
    "${PKG_PREFIX}-php-mbstring"
    "${PKG_PREFIX}-php-xml"
    "${PKG_PREFIX}-php-xmlrpc"
    "${PKG_PREFIX}-php-curl"
    "${PKG_PREFIX}-php-zip"
    "${PKG_PREFIX}-php-bcmath"
    "${PKG_PREFIX}-php-sodium"
    "${PKG_PREFIX}-php-redis"
    "${PKG_PREFIX}-php-memcached"
    "${PKG_PREFIX}-php-imap"
)

log_info "تثبيت ${#PACKAGES[@]} حزمة لـ PHP $PHP_VERSION..."

if command -v dnf &>/dev/null; then
    dnf install -y "${PACKAGES[@]}" 2>&1 | tee -a "$RAAD_LOG"
elif command -v yum &>/dev/null; then
    yum install -y "${PACKAGES[@]}" 2>&1 | tee -a "$RAAD_LOG"
else
    log_error "لا يوجد مدير حزم مدعوم (dnf/yum)"
    exit 1
fi

FPM_SVC="${PKG_PREFIX}-php-fpm"
systemctl enable "$FPM_SVC"
systemctl start  "$FPM_SVC" || { log_error "فشل تشغيل $FPM_SVC"; exit 1; }

log_info "PHP $PHP_VERSION مثبت وFPM يعمل ✔"

# ── إعداد FPM pool أساسي ────────────────────────────────────────────────
FPM_POOL="/opt/cpanel/${PKG_PREFIX}/root/etc/php-fpm.d/www.conf"
if [[ -f "$FPM_POOL" ]]; then
    backup_file "$FPM_POOL"
    # Enable status page
    sed -i 's/^;pm.status_path/pm.status_path/' "$FPM_POOL"
    sed -i "s|^pm.status_path.*|pm.status_path = /fpm-status-${PHP_VERSION}|" "$FPM_POOL"
    systemctl reload "$FPM_SVC"
    log_info "FPM status page: /fpm-status-${PHP_VERSION}"
fi

log_info "✔ تثبيت PHP $PHP_VERSION اكتمل"
