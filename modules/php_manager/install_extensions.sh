#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/php_manager/install_extensions.sh
#  تثبيت امتدادات PHP المطلوبة عبر EasyApache 4 (ea-php)
#  الاستخدام: install_extensions.sh <php_version> [ext1] [ext2] ...
#             أو: install_extensions.sh auto   (يثبّت المجموعة الأساسية على كل الإصدارات)
#
#  C3 FIX: الملف لم يكن موجوداً رغم إدراجه في ALLOWED_SCRIPTS
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

PHP_VERSION="${1:?Usage: $0 <php_version|auto> [extensions...]}"
shift || true

log_section "تثبيت امتدادات PHP — الإصدار: $PHP_VERSION"

# ── اكتشاف مدير الحزم ─────────────────────────────────────────────────────
if command -v dnf &>/dev/null; then PKG="dnf"
elif command -v yum &>/dev/null;  then PKG="yum"
else log_error "مدير حزم غير مدعوم"; exit 1; fi

# ── قائمة الامتدادات الأساسية المُوصَى بها لـ cPanel/WordPress ─────────────
# تُركَّب حسب الأولوية (ضرورية → موصى بها → اختيارية)
CORE_EXTENSIONS=(
    "mbstring"       # معالجة النصوص متعدد البايتات (WordPress ضروري)
    "json"           # JSON encoding/decoding (مدمج في PHP 8.x لكن يُفعَّل)
    "xml"            # معالجة XML
    "dom"            # DOM API
    "curl"           # HTTP requests
    "openssl"        # تشفير SSL (WordPress HTTPS ضروري)
    "mysqli"         # MySQL Native Driver
    "pdo_mysql"      # PDO MySQL
    "gd"             # معالجة الصور
    "imagick"        # ImageMagick (أقوى من gd)
    "zip"            # ضغط ZIP
    "intl"           # دعم اللغات الدولية
    "opcache"        # OPcache (تسريع PHP)
)

RECOMMENDED_EXTENSIONS=(
    "redis"          # Redis object cache
    "memcached"      # Memcached (بديل)
    "apcu"           # APCu in-memory cache
    "soap"           # SOAP web services
    "xmlrpc"         # XML-RPC (قد يكون مُدمجاً)
    "sodium"         # Modern cryptography
    "bcmath"         # أرقام كبيرة (WooCommerce)
    "exif"           # بيانات الصور (WordPress Media)
)

# ── دالة: تثبيت امتدادات لإصدار محدد ────────────────────────────────────
install_for_version() {
    local ver="$1"
    local -a extensions=("${@:2}")
    local ver_nodot="${ver//./}"
    local ea_prefix="ea-php${ver_nodot}"

    # التحقق من وجود الإصدار
    if [[ ! -d "/opt/cpanel/${ea_prefix}" ]]; then
        log_warn "PHP ${ver} غير مثبَّت (/opt/cpanel/${ea_prefix} غير موجود) — تخطي"
        return 0
    fi

    log_info "تثبيت امتدادات PHP ${ver}..."
    local installed=0 failed=0

    for ext in "${extensions[@]}"; do
        local pkg_name="${ea_prefix}-php-${ext}"
        # محاولة تثبيت الحزمة
        if "$PKG" install -y "$pkg_name" 2>/dev/null; then
            log_info "  ✔ ${ext}"
            installed=$(( installed + 1 ))
        else
            # بعض الامتدادات اسمها مختلف في ea4
            local alt_pkg="${ea_prefix}-php${ver_nodot}-${ext}"
            if "$PKG" install -y "$alt_pkg" 2>/dev/null; then
                log_info "  ✔ ${ext} (alt pkg)"
                installed=$(( installed + 1 ))
            else
                log_warn "  ✗ ${ext} — غير متوفرة أو مثبَّتة بالفعل"
                failed=$(( failed + 1 ))
            fi
        fi
    done

    log_info "PHP ${ver}: ${installed} امتداد مثبَّت، ${failed} غير متاحة"

    # Reload FPM بعد التثبيت
    local fpm_svc="${ea_prefix}-php-fpm"
    if systemctl is-active --quiet "$fpm_svc" 2>/dev/null; then
        systemctl reload "$fpm_svc" && log_info "  ${fpm_svc} reload ✔" || \
            log_warn "  فشل reload ${fpm_svc}"
    fi
}

# ── وضع: تثبيت تلقائي على كل الإصدارات المثبَّتة ──────────────────────────
if [[ "$PHP_VERSION" == "auto" ]]; then
    log_info "وضع تلقائي — تثبيت على كل إصدارات PHP المثبَّتة"
    FOUND=0
    for phpdir in /opt/cpanel/ea-php*/; do
        [[ -d "$phpdir" ]] || continue
        ver=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9])([0-9]+)$/\1.\2/p')  # ea-php83 → 8.3؛ sed لا يفشل عند عدم التطابق
        [[ -z "$ver" ]] && continue
        install_for_version "$ver" "${CORE_EXTENSIONS[@]}"
        install_for_version "$ver" "${RECOMMENDED_EXTENSIONS[@]}"
        FOUND=$(( FOUND + 1 ))
    done
    [[ $FOUND -eq 0 ]] && log_error "لم يُعثر على أي إصدار PHP مثبَّت!" && exit 1
    log_info "✔ التثبيت اكتمل على $FOUND إصدار PHP"
    exit 0
fi

# ── وضع: إصدار محدد + امتدادات محددة أو الافتراضية ──────────────────────
if [[ $# -gt 0 ]]; then
    # امتدادات مُحددة من سطر الأوامر
    EXTENSIONS=("$@")
else
    # المجموعة الافتراضية
    EXTENSIONS=("${CORE_EXTENSIONS[@]}" "${RECOMMENDED_EXTENSIONS[@]}")
fi

install_for_version "$PHP_VERSION" "${EXTENSIONS[@]}"

log_info "✔ تثبيت امتدادات PHP ${PHP_VERSION} اكتمل"
exit 0
