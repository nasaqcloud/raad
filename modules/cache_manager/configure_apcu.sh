#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/configure_apcu.sh
#  ضبط APCu فعلياً (كان مُدرَجاً في الوصف التسويقي فقط دون سكربت ضبط حقيقي)
#  الاستخدام: configure_apcu.sh [php_version|auto]
#
#  AUDIT §5.1: APCu مذكورة في "الكاش الخماسي" لكن مثبّت الإضافات القديم كان
#  يثبّتها فقط كامتداد بدون أي ضبط فعلي لـ apc.shm_size أو apc.enable_cli.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

TARGET_VERSION="${1:-auto}"

log_section "ضبط APCu — الهدف: $TARGET_VERSION"

# ── حساب apc.shm_size بناءً على ذاكرة السيرفر ─────────────────────────────
TOTAL_RAM_MB=$(free -m | awk '/Mem:/{print $2}')

if   [[ $TOTAL_RAM_MB -lt 2048  ]]; then APC_SHM="32M"
elif [[ $TOTAL_RAM_MB -lt 4096  ]]; then APC_SHM="64M"
elif [[ $TOTAL_RAM_MB -lt 8192  ]]; then APC_SHM="128M"
elif [[ $TOTAL_RAM_MB -lt 16384 ]]; then APC_SHM="256M"
else                                      APC_SHM="512M"; fi

log_info "RAM=${TOTAL_RAM_MB}MB → apc.shm_size=${APC_SHM}"

apply_for_version() {
    local ver="$1"
    local ver_nodot="${ver//./}"
    local ea_prefix="ea-php${ver_nodot}"
    local php_root="/opt/cpanel/${ea_prefix}"

    if [[ ! -d "$php_root" ]]; then
        log_warn "PHP ${ver} غير مثبَّت — تخطي"
        return 0
    fi

    # التحقق من أن امتداد APCu مثبَّت فعلياً قبل كتابة إعداد له
    local ext_dir_check
    ext_dir_check=$("${php_root}/root/usr/bin/php" -m 2>/dev/null | grep -ix apcu || true)
    if [[ -z "$ext_dir_check" ]]; then
        log_warn "PHP ${ver}: امتداد APCu غير مثبَّت — لا حزمة له في مستودع cPanel، ثبّته من WHM ⇐ Module Installers (PECL)"
        return 0
    fi

    local ini_dir="${php_root}/root/etc/php.d"
    mkdir -p "$ini_dir"
    local ini_file="${ini_dir}/zz-raad-apcu.ini"

    backup_file "$ini_file" >/dev/null || return 1
    cat > "$ini_file" <<EOF
; Raad — APCu Tuning (auto-generated)
apc.enabled=1
apc.shm_size=${APC_SHM}
apc.ttl=7200
apc.entries_hint=8096
apc.enable_cli=1
apc.slam_defense=1
apc.gc_ttl=3600
EOF
    chmod 644 "$ini_file"
    log_info "PHP ${ver}: كتب $ini_file (shm_size=${APC_SHM})"

    local fpm_svc="${ea_prefix}-php-fpm"
    if systemctl is-active --quiet "$fpm_svc" 2>/dev/null; then
        systemctl reload "$fpm_svc" && log_info "  ${fpm_svc} reload ✔" || \
            log_warn "  فشل reload ${fpm_svc}"
    fi
}

if [[ "$TARGET_VERSION" == "auto" ]]; then
    FOUND=0
    for phpdir in /opt/cpanel/ea-php*/; do
        [[ -d "$phpdir" ]] || continue
        ver=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9])([0-9]+)$/\1.\2/p')  # ea-php83 → 8.3؛ sed لا يفشل عند عدم التطابق
        [[ -z "$ver" ]] && continue
        apply_for_version "$ver"
        FOUND=$(( FOUND + 1 ))
    done
    [[ $FOUND -eq 0 ]] && { log_error "لم يُعثر على أي إصدار PHP مثبَّت!"; exit 1; }
else
    apply_for_version "$TARGET_VERSION"
fi

sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('apcu_shm_size', '${APC_SHM}')" \
    2>/dev/null || true

log_info "✔ APCu مضبوط فعلياً (لم يعد وصفاً تسويقياً بدون تنفيذ)"
exit 0
