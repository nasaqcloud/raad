#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/configure_brotli.sh
#  تفعيل ضغط Brotli في Nginx إلى جانب gzip (ngx_brotli)
#  الاستخدام: configure_brotli.sh <on|off>
#
#  AUDIT §5.1: Brotli غير مذكور إطلاقاً في configure_fastcgi_cache.sh أو
#  القوالب — يقلّل حجم النقل 15-20% إضافية عن gzip لمحتوى نصي.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

MODE="${1:-on}"
case "$MODE" in
    on|off) ;;
    *) log_error "قيمة غير صحيحة: '$MODE'. الخيارات: on|off"; exit 1 ;;
esac

log_section "ضبط Brotli Compression — الوضع: $MODE"

require_command nginx

NGINX_CONF_D="/etc/nginx/conf.d"
NGINX_CONF="/etc/nginx/nginx.conf"
BROTLI_CONF="${NGINX_CONF_D}/raad-brotli.conf"
MODULES_CONF="${NGINX_CONF_D}/raad-brotli-modules.conf"
# load_module في السياق الرئيسي: ملف مستقل يُضمَّن من nginx.conf، لأن nginx.conf يُعاد توليده
# بالكامل في نمط nginx_apache (nginx_sync) فأي سطر يُضاف إليه مباشرة يضيع
MAIN_D="/etc/nginx/raad/main.d"
MAIN_D_CONF="${MAIN_D}/brotli.conf"
MAIN_D_INCLUDE="include ${MAIN_D}/*.conf;"
# مسارات الموديولات الديناميكية المعروفة (nginx.org: /usr/lib64 ؛ التوزيعة: /usr/share)
NGINX_MODULES_DIRS=(/usr/lib64/nginx/modules /usr/share/nginx/modules /usr/lib/nginx/modules)

# سطر load_module أضافه هذا السكربت (مسار مطلق لموديول brotli)
RAAD_LOAD_RE='^load_module .*/ngx_http_brotli_(filter|static)_module\.so;'

reload_or_rollback() {
    if ! nginx -t 2>/dev/null; then
        log_error "خطأ في إعداد Nginx بعد تعديل Brotli — جارٍ التراجع"
        nginx -t 2>&1 | tail -5 >&2 || true
        restore_tracked_files
        exit 1
    fi
    if systemctl is-active --quiet nginx 2>/dev/null; then
        systemctl reload nginx || {
            log_error "فشل reload Nginx — جارٍ التراجع"
            restore_tracked_files
            nginx -t 2>/dev/null && systemctl reload nginx 2>/dev/null || true
            exit 1
        }
    fi
}

track_file "$NGINX_CONF"    || { log_error "فشل backup لـ nginx.conf"; exit 1; }
track_file "$BROTLI_CONF"   || { log_error "فشل backup"; exit 1; }
track_file "$MODULES_CONF"  || { log_error "فشل backup"; exit 1; }
track_file "$MAIN_D_CONF"   || { log_error "فشل backup"; exit 1; }

# ── إيقاف: إزالة الإعداد وأسطر load_module التي أضفناها ─────────────────
if [[ "$MODE" == "off" ]]; then
    rm -f "$BROTLI_CONF" "$MODULES_CONF" "$MAIN_D_CONF"
    # أسطر قديمة من إصدارات سابقة كانت تُضاف أعلى nginx.conf مباشرة
    sed -i -E "\#${RAAD_LOAD_RE}#d" "$NGINX_CONF"
    reload_or_rollback
    log_info "✔ Brotli: مُعطَّل"
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('brotli_enabled', '0')" \
        2>/dev/null || true
    exit 0
fi

# ── التحقق من توفّر موديول ngx_brotli ─────────────────────────────────────
# find_brotli_so <filter|static> → المسار المطلق للموديول الديناميكي إن وُجد
find_brotli_so() {
    local kind="$1" d
    for d in "${NGINX_MODULES_DIRS[@]}"; do
        if [[ -f "${d}/ngx_http_brotli_${kind}_module.so" ]]; then
            echo "${d}/ngx_http_brotli_${kind}_module.so"
            return 0
        fi
    done
    return 1
}

# مُضمَّن ستاتيكياً (--add-module=...brotli) → لا حاجة لـ load_module
BROTLI_STATIC=0
if nginx -V 2>&1 | grep -E -- '--add-module=[^ ]*brotli' >/dev/null; then
    BROTLI_STATIC=1
fi

FILTER_SO=$(find_brotli_so filter || true)

# ── محاولة تثبيت الموديول الديناميكي إن لم يكن متوفراً ────────────────────
if [[ $BROTLI_STATIC -eq 0 && -z "$FILTER_SO" ]]; then
    log_info "موديول Brotli غير مكتشَف — محاولة تثبيت nginx-module-brotli..."
    if command -v dnf &>/dev/null; then
        dnf install -y nginx-module-brotli 2>&1 | tee -a "$RAAD_LOG" || true
    elif command -v yum &>/dev/null; then
        yum install -y nginx-module-brotli 2>&1 | tee -a "$RAAD_LOG" || true
    fi
    FILTER_SO=$(find_brotli_so filter || true)
fi

if [[ $BROTLI_STATIC -eq 0 && -z "$FILTER_SO" ]]; then
    log_warn "تعذّر تثبيت/إيجاد موديول ngx_brotli على هذا التوزيع."
    log_warn "Brotli يتطلب حزمة 'nginx-module-brotli' (متوفرة على nginx.org repo لمعظم توزيعات RHEL/CentOS)."
    log_error "Brotli لم يُفعَّل — gzip وحده يعمل. (الخروج بفشل كي لا تقول الواجهة «مُفعَّل» كذبًا)"
    exit 3
fi

# ── تحميل الموديولات (load_module يجب أن يكون في السياق الرئيسي أعلى nginx.conf) ──
if [[ $BROTLI_STATIC -eq 0 ]]; then
    STATIC_SO=$(find_brotli_so static || true)
    # لا نُضيف إن كان مُحمَّلاً مسبقاً (مثلاً عبر /usr/share/nginx/modules/*.conf)
    if ! grep -qs "ngx_http_brotli_filter_module" "$NGINX_CONF" /usr/share/nginx/modules/*.conf /etc/nginx/modules-enabled/*.conf; then
        mkdir -p "$MAIN_D"
        {
            echo "# Raad — Brotli (مسار مطلق للموديول)"
            echo "load_module ${FILTER_SO};"
            [[ -n "$STATIC_SO" ]] && echo "load_module ${STATIC_SO};"
        } > "$MAIN_D_CONF"
        # nginx.conf من nginx_sync يضمّن main.d أصلًا؛ غيره (install_nginx/أنماط أخرى) نضيف له السطر مرة واحدة
        if ! grep -qF "$MAIN_D_INCLUDE" "$NGINX_CONF"; then
            sed -i "1i ${MAIN_D_INCLUDE}" "$NGINX_CONF"
        fi
        log_info "load_module لـ Brotli في ${MAIN_D_CONF}"
    fi
    cat > "$MODULES_CONF" <<'MODULES'
# Raad — Brotli dynamic modules
# ملاحظة: load_module يجب أن يكون في السياق الرئيسي (خارج http{})؛ لذلك
# أسطر load_module في /etc/nginx/raad/main.d/brotli.conf وليس في هذا الملف
MODULES
else
    STATIC_SO="builtin"
fi

# ── إعداد Brotli (يُضمَّن داخل http{} عبر conf.d/*.conf) ──────────────────
{
    echo "# Raad — Brotli Compression (يعمل جنباً إلى جنب مع gzip)"
    echo "# المتصفحات التي لا تدعم Brotli ستستخدم gzip تلقائياً عبر Accept-Encoding"
    echo "brotli              on;"
    # brotli_static متاح فقط مع موديول static
    [[ -n "$STATIC_SO" ]] && echo "brotli_static       on;"
    echo "brotli_comp_level   6;"
    echo "brotli_min_length   256;"
    echo "brotli_types        text/plain text/css application/json application/javascript"
    echo "                     text/xml application/xml application/xml+rss text/javascript"
    echo "                     image/svg+xml application/x-font-ttf font/opentype;"
} > "$BROTLI_CONF"

log_info "ملف الإعداد جاهز: $BROTLI_CONF"

# ── اختبار وإعادة تحميل — تراجع كامل (nginx.conf + conf.d) عند الفشل ─────
reload_or_rollback

sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('brotli_enabled', '1')" \
    2>/dev/null || true

log_info "✔ Brotli Compression مُفعَّل إلى جانب gzip"
exit 0
