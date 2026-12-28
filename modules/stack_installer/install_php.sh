#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/stack_installer/install_php.sh
#  تثبيت PHP (8.2 إلى 8.5) عبر EasyApache 4 مع كل الإضافات اللازمة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

PHP_VERSION="${1:?Usage: $0 <8.2|8.3|8.4|8.5>}"

case "$PHP_VERSION" in
    8.2|8.3|8.4|8.5) ;;
    *) log_error "إصدار PHP غير مدعوم: $PHP_VERSION"; exit 1 ;;
esac

log_section "تثبيت PHP $PHP_VERSION عبر EasyApache 4"

PHP_SHORT="${PHP_VERSION//./}"
PKG_PREFIX="ea-php${PHP_SHORT}"

# ── الحزم الأساسية اللازمة لأي موقع ووردبريس ────────────────────────────
REQUIRED=("${PKG_PREFIX}" "${PKG_PREFIX}-php-cli" "${PKG_PREFIX}-php-common" "${PKG_PREFIX}-php-mysqlnd")
WANTED=()
for ext in fpm opcache pdo gd exif fileinfo intl mbstring xml curl zip iconv bcmath soap sodium posix sockets calendar memcached imap; do
    WANTED+=("${PKG_PREFIX}-php-${ext}")
done

command -v dnf &>/dev/null || { log_error "dnf غير موجود"; exit 1; }

# حزمة واحدة غير موجودة تجعل dnf يرفض الطلب كله: imap خرجت من PHP 8.4، وimagick وredis من PECL لا من المستودع
AVAILABLE=$(LC_ALL=C dnf -q repoquery --available --qf '%{name}\n' "${PKG_PREFIX}" "${PKG_PREFIX}-php-*" 2>/dev/null | sort -u) || AVAILABLE=""
for p in "${REQUIRED[@]}"; do
    grep -qx "$p" <<< "$AVAILABLE" || { log_error "PHP ${PHP_VERSION} غير متاح في مستودع EasyApache 4 (${p}) — لم يتغيّر شيء"; exit 1; }
done
PACKAGES=("${REQUIRED[@]}")
for p in "${WANTED[@]}"; do
    if grep -qx "$p" <<< "$AVAILABLE"; then PACKAGES+=("$p"); else log_info "غير متاحة لهذا الإصدار، تُركت: ${p}"; fi
done

log_info "تثبيت ${#PACKAGES[@]} حزمة لـ PHP $PHP_VERSION..."
dnf install -y "${PACKAGES[@]}" 2>&1 | tee -a "$RAAD_LOG"

# الخدمة لا تعمل بلا pool واحد على الأقل، وcPanel ينشئ الـ pools حين تفعّل PHP-FPM لموقع.
# سيرفر لا يستخدم PHP-FPM: لا نشغّله ولا نعتبر ذلك فشلًا
FPM_SVC="${PKG_PREFIX}-php-fpm"
if compgen -G "/opt/cpanel/${PKG_PREFIX}/root/etc/php-fpm.d/*.conf" >/dev/null; then
    systemctl enable "$FPM_SVC"
    systemctl start  "$FPM_SVC" || { log_error "فشل تشغيل $FPM_SVC"; exit 1; }
    log_info "PHP $PHP_VERSION مثبت وFPM يعمل ✔"
else
    log_info "PHP $PHP_VERSION مثبت ✔ (PHP-FPM لا يعمل: لا موقع يستخدمه على هذا الإصدار)"
fi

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
