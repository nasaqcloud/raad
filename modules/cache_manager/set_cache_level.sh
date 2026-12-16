#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/set_cache_level.sh
#  يضبط مستوى الكاش: off | light | medium | high | maxturbo
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

LEVEL="${1:?Usage: $0 <off|light|medium|high|maxturbo>}"

case "$LEVEL" in
    off|light|medium|high|maxturbo) ;;
    *) log_error "مستوى غير صحيح: '$LEVEL'. الخيارات: off|light|medium|high|maxturbo"; exit 1 ;;
esac

log_section "ضبط مستوى الكاش: $LEVEL"

# ── إصدارات PHP المثبتة فعلاً (لا 8.3/8.4 ثابتة) ─────────────────────────
PHP_SHORTS=()
for phpdir in /opt/cpanel/ea-php*/; do
    [[ -d "${phpdir}root/etc/php.d" ]] || continue
    short=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9]+)$/\1/p')
    [[ -n "$short" ]] && PHP_SHORTS+=("$short")
done
[[ ${#PHP_SHORTS[@]} -eq 0 ]] && log_warn "لم يُعثر على أي إصدار PHP من EA4 — إعدادات OPcache لن تُطبَّق"

# اسم الملف يُرتَّب بعد zz-raad-profile.ini كي لا يُلغي البروفايل إعدادات الكاش
# (الاسم السابق zz-raad-cache.ini كان يُحمَّل قبله فيُتجاهَل opcache.enable=0)
CACHE_INI_NAME="zz-raad-zcache.ini"
LEGACY_CACHE_INI_NAME="zz-raad-cache.ini"

reload_fpm() {
    local fpm_svc="ea-php${1}-php-fpm"
    if systemctl is-active --quiet "$fpm_svc" 2>/dev/null; then
        systemctl reload "$fpm_svc" || log_warn "فشل reload ${fpm_svc}"
    fi
}

FCGI_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_fastcgi_cache.sh"

# ── Level: OFF — تعطيل كل الكاش ──────────────────────────────────────────
if [[ "$LEVEL" == "off" ]]; then
    for short in "${PHP_SHORTS[@]}"; do
        php_d="/opt/cpanel/ea-php${short}/root/etc/php.d"
        rm -f "${php_d}/${LEGACY_CACHE_INI_NAME}"
        printf '; Raad Cache — Level: off\nopcache.enable=0\n' > "${php_d}/${CACHE_INI_NAME}"
        # جلسات Redis يجب أن تُزال قبل إيقاف Redis وإلا فشل session_start في كل المواقع
        rm -f "${php_d}/zz-raad-redis-session.ini"
        # تطبيق فعلي: PHP-FPM يقرأ php.d فقط عند الإقلاع/reload
        reload_fpm "$short"
    done
    if [[ -x "$FCGI_SCRIPT" ]] && command -v nginx &>/dev/null; then
        "$FCGI_SCRIPT" off || log_warn "تعذّر تعطيل FastCGI Cache"
    fi
    systemctl stop redis 2>/dev/null || true
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('cache_level', 'off')" 2>/dev/null || true
    log_info "الكاش: معطَّل"
    exit 0
fi

# ── Level: LIGHT — OPcache فقط ────────────────────────────────────────────
apply_opcache() {
    local mem="${1:-128}" files="${2:-10000}" ts="${3:-1}" short
    for short in "${PHP_SHORTS[@]}"; do
        local php_d="/opt/cpanel/ea-php${short}/root/etc/php.d"
        rm -f "${php_d}/${LEGACY_CACHE_INI_NAME}"
        cat > "${php_d}/${CACHE_INI_NAME}" <<EOF
; Raad Cache — Level: ${LEVEL}
opcache.enable=1
opcache.memory_consumption=${mem}
opcache.max_accelerated_files=${files}
opcache.validate_timestamps=${ts}
opcache.revalidate_freq=10
opcache.save_comments=1
EOF
        reload_fpm "$short"
    done
}

case "$LEVEL" in
  light)
    apply_opcache 128 10000 1
    # مستوى أدنى من السابق: FastCGI Cache (إن كان مفعّلاً) يُعطَّل كي يطابق الوصف
    if [[ -x "$FCGI_SCRIPT" ]] && command -v nginx &>/dev/null; then
        "$FCGI_SCRIPT" off || log_warn "تعذّر تعطيل FastCGI Cache"
    fi
    log_info "OPcache فقط (128MB) — مُطبَّق"
    ;;

  medium)
    apply_opcache 256 20000 1
    # C4 FIX: لا || true صامت — فشل السكربت يوقف التنفيذ
    if [[ -x "$FCGI_SCRIPT" ]]; then
        "$FCGI_SCRIPT" "medium" || { log_error "configure_fastcgi_cache.sh فشل"; exit 1; }
        log_info "OPcache (256MB) + FastCGI Cache — مُطبَّق"
    else
        log_warn "configure_fastcgi_cache.sh غير موجود — OPcache فقط سيُطبَّق (مستوى medium سيكون ناقصاً)"
        log_info "OPcache (256MB) فقط — مُطبَّق (تحذير: FastCGI Cache غير مُفعَّل)"
    fi
    ;;

  high)
    apply_opcache 512 40000 1
    REDIS_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_redis.sh"
    APCU_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_apcu.sh"
    if [[ -x "$FCGI_SCRIPT" ]]; then
        "$FCGI_SCRIPT" "high" || { log_error "configure_fastcgi_cache.sh فشل"; exit 1; }
    else
        log_warn "configure_fastcgi_cache.sh غير موجود — تخطي"
    fi
    if [[ -x "$REDIS_SCRIPT" ]]; then
        "$REDIS_SCRIPT" || { log_error "configure_redis.sh فشل"; exit 1; }
    else
        log_warn "configure_redis.sh غير موجود — تخطي"
    fi
    # AUDIT §5.1: APCu كانت مذكورة في الوصف التسويقي فقط دون ضبط فعلي
    if [[ -x "$APCU_SCRIPT" ]]; then
        "$APCU_SCRIPT" "auto" || log_warn "configure_apcu.sh فشل — لن يوقف تفعيل بقية المستوى"
    else
        log_warn "configure_apcu.sh غير موجود — تخطي"
    fi
    log_info "OPcache (512MB) + FastCGI + Redis + APCu — مُطبَّق"
    ;;

  maxturbo)
    apply_opcache 512 40000 0  # timestamps=0 لأقصى أداء
    REDIS_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_redis.sh"
    APCU_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_apcu.sh"
    if [[ -x "$FCGI_SCRIPT" ]]; then
        "$FCGI_SCRIPT" "maxturbo" || { log_error "configure_fastcgi_cache.sh فشل"; exit 1; }
    else
        log_warn "configure_fastcgi_cache.sh غير موجود — تخطي"
    fi
    if [[ -x "$REDIS_SCRIPT" ]]; then
        "$REDIS_SCRIPT" || { log_error "configure_redis.sh فشل"; exit 1; }
    else
        log_warn "configure_redis.sh غير موجود — تخطي"
    fi
    if [[ -x "$APCU_SCRIPT" ]]; then
        "$APCU_SCRIPT" "auto" || log_warn "configure_apcu.sh فشل — لن يوقف تفعيل بقية المستوى"
    else
        log_warn "configure_apcu.sh غير موجود — تخطي"
    fi
    log_warn "MaxTurbo: opcache.validate_timestamps=0 — أي تعديل PHP يتطلب reload يدوي"
    log_info "All Cache Layers: OPcache + FastCGI + Redis + APCu — مُطبَّق فعلياً (وليس وصفاً تسويقياً فقط)"
    ;;
esac

# حفظ المستوى الحالي
sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('cache_level', '${LEVEL}')" 2>/dev/null || true

log_info "✔ مستوى الكاش '${LEVEL}' مُطبَّق بنجاح"
exit 0
