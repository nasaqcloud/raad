#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/apply_pattern_nginx_litespeed.sh
#  يُطبّق نمط: Nginx (Edge / SSL Termination) → OpenLiteSpeed (Backend :8088)
#  OLS يستمع على 8088 (HTTP) — Nginx يتلقى كل الطلبات ويمرّرها له
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

# ── التحقق من صلاحيات root ────────────────────────────────────────────────
require_root
require_no_proxy_conflict

# نمط تجريبي: يلغي أولًا مزامنة نمط nginx_apache كي لا يتعارض default_server الخاص به
"$(dirname "$0")/nginx_sync.sh" disable >/dev/null 2>&1 || true

log_section "تطبيق نمط الويب سيرفر: Nginx → OpenLiteSpeed"

# ── التحقق من وجود الأوامر والخدمات الضرورية ─────────────────────────────
ensure_nginx_installed
require_command sqlite3

# التحقق من أن OpenLiteSpeed مثبت
if [[ ! -f "/usr/local/lsws/bin/lshttpd" ]]; then
    log_error "OpenLiteSpeed غير مثبت — يرجى تشغيل install_litespeed.sh أولاً"
    exit 1
fi

# التحقق من أن OLS يعمل على المنفذ 8088 (HTTP)
OLS_PORT=8088
if ! ss -tlnp 2>/dev/null | grep ":${OLS_PORT}" >/dev/null; then
    log_warn "OpenLiteSpeed لا يستمع على المنفذ ${OLS_PORT} حالياً — قد يكون الخدمة متوقفة"
    log_info "جارٍ محاولة تشغيل lsws..."
    if ! systemctl start lsws; then
        log_error "فشل تشغيل OpenLiteSpeed على المنفذ ${OLS_PORT}"
        exit 1
    fi
fi

# ── اكتشاف إصدارات PHP المثبتة من cPanel/EA4 ────────────────────────────
log_info "اكتشاف إصدارات PHP من /opt/cpanel/ea-php*..."
PHP_VERSIONS=()
for php_dir in /opt/cpanel/ea-php*/; do
    # استخراج رقم الإصدار من اسم المجلد (مثل: ea-php82 → 82)
    ver_raw=$(basename "$php_dir" | grep -oP 'ea-php\K[0-9]+' || true)
    if [[ -n "$ver_raw" ]]; then
        # تحويل 82 → 8.2 للعرض (82→8.2, 83→8.3 ...)
        major="${ver_raw:0:1}"
        minor="${ver_raw:1}"
        PHP_VERSIONS+=("${major}.${minor}")
        log_info "  PHP مكتشف: ea-php${ver_raw} (${major}.${minor})"
    fi
done

if [[ ${#PHP_VERSIONS[@]} -eq 0 ]]; then
    log_warn "لم تُعثر على إصدارات PHP من EA4 — سيُستخدم 8.3 كإعداد احتياطي"
    PHP_VERSIONS=("8.3")
fi

# ── المسارات الرئيسية ─────────────────────────────────────────────────────
NGINX_CONF="/etc/nginx/nginx.conf"
NGINX_CONF_D="/etc/nginx/conf.d"
PROXY_CONF="${NGINX_CONF_D}/raad-litespeed-proxy.conf"

# ── نسخة احتياطية لإعداد Nginx الرئيسي ───────────────────────────────────
# AUDIT FIX (Critical 1.2): أُزيلت كلمة `local` هنا لأنها كانت مستخدَمة خارج
# أي دالة Bash (المستوى الأعلى للسكربت) — وهذا غير صالح نحوياً في Bash ويوقف
# السكربت فوراً بخطأ "local: can only be used in a function" تحت
# `set -euo pipefail`، قبل حتى إنشاء نسخة احتياطية من nginx.conf.
# NGINX_BAK يبقى متغيّراً عاماً عمداً لأن دالة rollback_nginx أدناه تعتمد عليه.
log_info "إنشاء نسخة احتياطية لـ nginx.conf..."
NGINX_BAK=$(backup_file "$NGINX_CONF") || { log_error "فشل backup لـ nginx.conf"; exit 1; }
log_info "النسخة الاحتياطية: $NGINX_BAK"

# ── دالة التراجع الكاملة ─────────────────────────────────────────────────
rollback_nginx() {
    log_warn "جارٍ التراجع عن إعدادات Nginx..."

    # استعادة nginx.conf الأصلي
    if [[ -n "$NGINX_BAK" && -f "$NGINX_BAK" ]]; then
        restore_specific_backup "$NGINX_BAK" "$NGINX_CONF" \
            || log_error "فشل استعادة $NGINX_CONF"
    fi

    # حذف ملف الـ proxy config الذي أنشأناه
    if [[ -f "$PROXY_CONF" ]]; then
        rm -f "$PROXY_CONF" && log_info "تم حذف $PROXY_CONF" \
            || log_warn "تعذّر حذف $PROXY_CONF"
    fi

    # إعادة تشغيل Nginx بالإعداد المستعاد
    if nginx -t 2>/dev/null; then
        systemctl reload nginx && log_info "Nginx أُعيد تحميله بالإعداد الأصلي" \
            || log_error "فشل reload Nginx بعد التراجع"
    else
        log_error "إعداد Nginx الأصلي يحتوي أخطاء — قد يحتاج تدخل يدوي"
    fi

    log_error "تم التراجع — يرجى مراجعة السجل: $RAAD_LOG"
}

# ── الخطوة 1: إنشاء ملف Nginx Proxy Config ──────────────────────────────
log_info "إنشاء $PROXY_CONF..."

# حذف الملف القديم إن وُجد لضمان البداية النظيفة
if [[ -f "$PROXY_CONF" ]]; then
    rm -f "$PROXY_CONF"
    log_info "تم حذف النسخة القديمة من $PROXY_CONF"
fi

cat > "$PROXY_CONF" << 'NGINX_PROXY_CONF'
# ════════════════════════════════════════════════════════════════════════════
#  Raad — Nginx → OpenLiteSpeed Reverse Proxy
#  يُنشئ هذا الملف تلقائياً بواسطة apply_pattern_nginx_litespeed.sh
#  لا تعدّله يدوياً — قد يُستبدل عند التحديث
# ════════════════════════════════════════════════════════════════════════════

# ── Upstream: OpenLiteSpeed على المنفذ 8088 ────────────────────────────────
upstream openlitespeed_backend {
    server 127.0.0.1:8088;

    # إعادة الاتصال عند فشل الطلب
    keepalive 64;
}

# ── Server Block: HTTP على المنفذ 80 → Proxy لـ OLS ──────────────────────
server {
    listen      80;
    listen      [::]:80;
    server_name _;

    # إعداد حجم الطلبات
    client_max_body_size 256m;
    client_body_buffer_size 128k;

    # ── مرور كل الطلبات لـ OpenLiteSpeed ─────────────────────────────────
    location / {
        proxy_pass         http://openlitespeed_backend;

        # رؤوس HTTP الضرورية لـ OLS
        proxy_set_header   Host              $host;
        proxy_set_header   X-Real-IP         $remote_addr;
        proxy_set_header   X-Forwarded-For   $proxy_add_x_forwarded_for;
        proxy_set_header   X-Forwarded-Proto $scheme;
        proxy_set_header   Connection        "";

        # المهلات
        proxy_connect_timeout   30s;
        proxy_send_timeout      120s;
        proxy_read_timeout      120s;

        # إعداد الـ buffer
        proxy_buffering         on;
        proxy_buffer_size       16k;
        proxy_buffers           8 32k;
        proxy_busy_buffers_size 64k;

        # HTTP/1.1 للـ keepalive مع OLS
        proxy_http_version  1.1;
    }

    # ── الملفات الثابتة: يُخدِّمها Nginx مباشرة (أداء أعلى) ────────────
    location ~* \.(jpg|jpeg|png|gif|webp|svg|ico|css|js|woff2?|ttf|eot|otf)$ {
        # محاولة التقديم المباشر، ثم إرسال لـ OLS إن لم يوجد محلياً
        try_files $uri @ols_backend;
        expires       30d;
        add_header    Cache-Control "public, immutable";
        access_log    off;
    }

    # ── Backend للملفات الثابتة التي لم تُجَد محلياً ──────────────────
    location @ols_backend {
        proxy_pass       http://openlitespeed_backend;
        proxy_set_header Host             $host;
        proxy_set_header X-Real-IP        $remote_addr;
        proxy_set_header X-Forwarded-For  $proxy_add_x_forwarded_for;
        proxy_read_timeout 120s;
    }

    # ── إخفاء الملفات الحساسة ────────────────────────────────────────────
    location ~ /\. {
        deny all;
        return 404;
    }

    # ── صفحة حالة Nginx (داخلية فقط) ────────────────────────────────────
    location /nginx-status {
        stub_status on;
        access_log  off;
        allow       127.0.0.1;
        deny        all;
    }
}
NGINX_PROXY_CONF

log_info "✔ تم كتابة $PROXY_CONF"

# ── الخطوة 2: التحقق من صحة إعداد Nginx ─────────────────────────────────
log_info "اختبار إعداد Nginx (nginx -t)..."
if ! nginx -t 2>/dev/null; then
    log_error "إعداد Nginx يحتوي أخطاء — جارٍ التراجع..."
    rollback_nginx
    exit 1
fi
log_info "✔ إعداد Nginx صحيح"

# ── الخطوة 3: إعادة تحميل Nginx ──────────────────────────────────────────
log_info "إعادة تحميل Nginx..."
if ! systemctl reload nginx; then
    log_error "فشل reload Nginx — جارٍ التراجع..."
    rollback_nginx
    exit 1
fi
log_info "✔ Nginx أُعيد تحميله بنجاح"

# ── الخطوة 4: التحقق من الدومينات (Rollback إن فشل) ──────────────────────
log_info "التحقق من صحة الدومينات عبر HTTP..."
if ! verify_all_domains; then
    log_error "فشل التحقق من الدومينات — جارٍ التراجع الكامل..."
    rollback_nginx
    exit 1
fi
log_info "✔ جميع الدومينات تستجيب بشكل صحيح"

# ── الخطوة 5: حفظ النمط الحالي في SQLite ────────────────────────────────
log_info "حفظ نمط nginx_litespeed في metrics.db..."
if ! sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('webserver_pattern', 'nginx_litespeed')"; then
    log_warn "تعذّر حفظ النمط في metrics.db — النمط مُطبَّق لكن المقياس لم يُسجَّل"
fi

# ── ملخص ما بعد التطبيق ───────────────────────────────────────────────────
log_info "────────────────────────────────────────────────────"
log_info "ملخص النمط المطبَّق:"
log_info "  المستمع: Nginx على :80 (HTTP)"
log_info "  Backend: OpenLiteSpeed على :8088 (HTTP)"
log_info "  إنهاء SSL: يُدار من Nginx (يمكن إضافة :443 لاحقاً)"
log_info "  إصدارات PHP المكتشفة: ${PHP_VERSIONS[*]}"
log_info "  ملف الـ proxy: $PROXY_CONF"
log_info "────────────────────────────────────────────────────"

log_info "✔ نمط Nginx → OpenLiteSpeed طُبِّق بنجاح"
exit 0
