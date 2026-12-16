#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/configure_fastcgi_cache.sh
#  ضبط FastCGI Page Cache في Nginx (يتخطّى PHP للزوار العاديين)
#  الاستخدام: configure_fastcgi_cache.sh <medium|high|maxturbo>
#
#  C3 FIX: هذا الملف لم يكن موجوداً رغم إدراجه في ALLOWED_SCRIPTS وset_cache_level.sh
#  C4 FIX: أي خطأ يُوقف التنفيذ (set -euo pipefail) — لا || true صامت
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

LEVEL="${1:?Usage: $0 <off|medium|high|maxturbo>}"
case "$LEVEL" in
    off|medium|high|maxturbo) ;;
    *) log_error "مستوى غير صحيح: '$LEVEL'. الخيارات: off|medium|high|maxturbo"; exit 1 ;;
esac

log_section "ضبط Nginx FastCGI Cache — المستوى: $LEVEL"

# ── التحقق من Nginx ───────────────────────────────────────────────────────
require_command nginx

NGINX_CONF_D="/etc/nginx/conf.d"
# إعداد http{} فقط (fastcgi_cache_path + maps) — يُدرَج عالمياً عبر conf.d
CACHE_CONF="${NGINX_CONF_D}/raad-fastcgi-cache.conf"
# توجيهات مستوى location — تُدرَج فقط من location PHP داخل vhosts (nginx-only):
#   include /etc/nginx/raad/fastcgi_cache.conf;
# (سابقاً كانت في conf.d فتُطبَّق على http{} كله، بما فيه Cache-Control: public لـ wp-admin)
SNIPPET_CONF="$RAAD_NGINX_FCGI_SNIPPET"
# ملفات قديمة من إصدارات سابقة كانت تُدرَج عالمياً — تُزال
LEGACY_CONFS=("${NGINX_CONF_D}/raad-fcgi-params.conf" "${NGINX_CONF_D}/raad-fcgi-ttl.conf")

nginx_ensure_sf_snippets
track_file "$CACHE_CONF"   || { log_error "فشل النسخ الاحتياطي"; exit 1; }
track_file "$SNIPPET_CONF" || { log_error "فشل النسخ الاحتياطي"; exit 1; }
for legacy in "${LEGACY_CONFS[@]}"; do
    track_file "$legacy" || { log_error "فشل النسخ الاحتياطي"; exit 1; }
    rm -f "$legacy"
done

# ── اختبار وإعادة تحميل Nginx — تراجع عن كل الملفات عند الفشل ────────────
apply_and_reload() {
    if ! nginx -t 2>/dev/null; then
        log_error "خطأ في إعداد Nginx بعد تعديل FastCGI Cache — جارٍ التراجع"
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

# ── Level: OFF — تعطيل الكاش (الـ snippet يبقى موجوداً وفارغاً لأن vhosts تُدرجه) ──
if [[ "$LEVEL" == "off" ]]; then
    rm -f "$CACHE_CONF"
    echo "# Raad — FastCGI Cache (معطَّل — يُفعَّل عبر configure_fastcgi_cache.sh)" > "$SNIPPET_CONF"
    apply_and_reload
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('fastcgi_cache_level', 'off')" \
        2>/dev/null || true
    log_info "✔ FastCGI Cache: مُعطَّل"
    exit 0
fi

# ── حساب حجم الكاش من الذاكرة والـ disk ──────────────────────────────────
TOTAL_RAM_MB=$(free -m | awk '/Mem:/{print $2}')
AVAIL_DISK_GB=$(df -BG /var/cache 2>/dev/null | tail -1 | awk '{print $4}' | tr -d 'G' || echo "10")
[[ "$AVAIL_DISK_GB" =~ ^[0-9]+$ ]] || AVAIL_DISK_GB=10

# حجم الكاش (على القرص) والـ TTL حسب المستوى
case "$LEVEL" in
    medium)    CACHE_SIZE="512m"  ; TTL_DEFAULT=120 ;;
    high)      CACHE_SIZE="1024m" ; TTL_DEFAULT=300 ;;
    maxturbo)  CACHE_SIZE="2048m" ; TTL_DEFAULT=600 ;;
esac

# keys_zone = ذاكرة مشتركة (RAM) للمفاتيح فقط (~8000 مفتاح لكل 1MB) — وليست حجم
# الكاش نفسه؛ سابقاً كانت = CACHE_SIZE (حتى 2GB من RAM محجوزة بلا داعٍ)
if   [[ $TOTAL_RAM_MB -lt 2048 ]]; then KEYS_ZONE="32m"
elif [[ $TOTAL_RAM_MB -lt 8192 ]]; then KEYS_ZONE="64m"
else                                     KEYS_ZONE="128m"; fi

# تقليص حجم الكاش إن كان القرص صغيراً
if [[ "$AVAIL_DISK_GB" -lt 5 ]]; then
    CACHE_SIZE="256m"
    log_warn "مساحة القرص محدودة (${AVAIL_DISK_GB}GB متاحة) — تقليص cache_size إلى 256m"
fi

CACHE_PATH="/var/cache/nginx/raad"
mkdir -p "$CACHE_PATH"
chmod 700 "$CACHE_PATH"
chown nginx:nginx "$CACHE_PATH" 2>/dev/null || \
    chown www-data:www-data "$CACHE_PATH" 2>/dev/null || true

log_info "مسار الكاش: $CACHE_PATH | الحجم: $CACHE_SIZE | keys_zone: $KEYS_ZONE | TTL: ${TTL_DEFAULT}s"

# ── كتابة إعداد FastCGI Cache (سياق http{}) ───────────────────────────────
cat > "$CACHE_CONF" <<NGINX_CACHE
# Raad — FastCGI Page Cache — Level: ${LEVEL}
# يتخطّى PHP بالكامل للزوار العاديين (لا cookies تسجيل دخول، لا سلة تسوّق)
# التعريف الوحيد لمسار الكاش (install_nginx.sh لم يعد يعرّفه)

fastcgi_cache_path ${CACHE_PATH}
    levels=1:2
    keys_zone=RAAD_FCGI:${KEYS_ZONE}
    max_size=${CACHE_SIZE}
    inactive=60m
    use_temp_path=off;

# متغيّر: هل ينبغي تخطّي الكاش؟
map \$http_cookie \$raad_cache_skip {
    default                     0;
    "~wordpress_logged_in"      1;    # مستخدم ووردبريس مسجّل الدخول
    "~woocommerce_items_in_cart" 1;   # سلة تسوّق نشطة
    "~wp_woocommerce_session_"  1;    # جلسة WooCommerce
    "~comment_author_"          1;    # معلّق معروف
    "~wp-postpass_"             1;    # صفحة محمية بكلمة مرور
}

map \$request_uri \$raad_cache_skip_uri {
    default                     0;
    "~/wp-admin"                1;    # لوحة ووردبريس
    "~/wp-login\.php"           1;    # صفحة تسجيل الدخول
    "~/wp-cron\.php"            1;    # Cron ووردبريس
    "~/xmlrpc\.php"             1;
    "~/wp-json/"                1;    # REST API
}

# الكاش فقط لـ GET/HEAD — أي طريقة أخرى (POST...) تتخطّاه
# (سابقاً: fastcgi_cache_bypass \$request_method = قيمة غير فارغة دائماً → تخطٍّ دائم)
map \$request_method \$raad_cache_skip_method {
    default                     1;
    GET                         0;
    HEAD                        0;
}

# المحصّلة: 0 فقط إن لم يطلب أي شرط التخطّي
map "\$raad_cache_skip_method\$raad_cache_skip\$raad_cache_skip_uri" \$raad_skip_cache {
    default                     1;
    "000"                       0;
}
NGINX_CACHE

# ── snippet مستوى location (يُدرَج من location PHP فقط) ─────────────────
cat > "$SNIPPET_CONF" <<PARAMS
# Raad — FastCGI Cache (location PHP) — Level: ${LEVEL}
fastcgi_cache           RAAD_FCGI;
fastcgi_cache_key       "\$scheme\$request_method\$host\$request_uri";
fastcgi_cache_use_stale error timeout invalid_header updating http_500 http_503;
fastcgi_cache_lock      on;
fastcgi_cache_lock_timeout 5s;
fastcgi_cache_background_update on;
fastcgi_cache_valid 200 301 302 ${TTL_DEFAULT}s;
fastcgi_cache_valid 404          30s;

# تخطّي الكاش عند الضرورة
fastcgi_cache_bypass    \$raad_skip_cache;
fastcgi_no_cache        \$raad_skip_cache;
# ملاحظة: لا add_header هنا عمداً — أي add_header داخل location يُلغي وراثة
# ترويسات الأمان (HSTS/X-Frame-Options...) المعرّفة على مستوى server
PARAMS

log_info "ملفات FastCGI Cache جاهزة"

apply_and_reload

# ── تخزين حالة التفعيل ────────────────────────────────────────────────────
sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('fastcgi_cache_level', '${LEVEL}')" \
    2>/dev/null || true

log_info "✔ FastCGI Cache (${LEVEL}) جاهز — Zone: RAAD_FCGI | Path: ${CACHE_PATH} | Size: ${CACHE_SIZE}"
log_info "  يعمل على vhosts نمط nginx_only (include ${SNIPPET_CONF} داخل location PHP)"
exit 0
