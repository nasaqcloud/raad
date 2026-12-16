#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/stack_installer/install_nginx.sh
#  تثبيت Nginx وإعداداته الأساسية
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

log_section "تثبيت Nginx"

PKG=yum
command -v dnf &>/dev/null && PKG=dnf

# من المستودع الرسمي nginx.org (stable) كما يفعل Engintron: نسخة AppStream الافتراضية على
# EL8 هي 1.14 القديمة. module_hotfixes يسمح بتجاوز وحدة nginx في AppStream.
if ! rpm -q nginx &>/dev/null; then
    if [[ ! -f /etc/yum.repos.d/nginx.repo ]]; then
        cat > /etc/yum.repos.d/nginx.repo <<'REPO'
[nginx-stable]
name=nginx stable repo
baseurl=https://nginx.org/packages/centos/$releasever/$basearch/
gpgcheck=1
enabled=1
gpgkey=https://nginx.org/keys/nginx_signing.key
module_hotfixes=true
priority=1
REPO
        log_info "أُضيف مستودع nginx.org الرسمي (stable)"
    fi
    [[ "$PKG" == dnf ]] && dnf -y module disable nginx >/dev/null 2>&1 || true
    "$PKG" install -y nginx 2>&1 | tee -a "$RAAD_LOG"
else
    log_info "Nginx مثبت مسبقًا: $(nginx -v 2>&1)"
fi

# ── الإعداد الأساسي ────────────────────────────────────────────────────────
NGINX_CONF="/etc/nginx/nginx.conf"
NGINX_BAK=$(backup_file "$NGINX_CONF") || { log_error "فشل backup لـ nginx.conf"; exit 1; }
NEW_CONF=$(mktemp "${NGINX_CONF}.sf.XXXXXX")
trap 'rm -f "$NEW_CONF"' EXIT

# ملاحظات:
#  - log_format "combined" مُعرَّف مسبقاً داخل Nginx — إعادة تعريفه خطأ قاتل
#  - limit_req_zone تُعرَّف في conf.d/raad-zones.conf فقط (nginx_ensure_sf_zones)
#  - fastcgi_cache_path يُعرَّف في conf.d/raad-fastcgi-cache.conf فقط
#    (configure_fastcgi_cache.sh) — تعريف نفس المسار مرتين خطأ قاتل
cat > "$NEW_CONF" <<'NGINX_CONF'
user nginx;
worker_processes auto;
worker_rlimit_nofile 65535;
error_log /var/log/nginx/error.log warn;
pid /run/nginx.pid;

# موديولات ديناميكية لحزم التوزيعة (nginx-mod-*) — كما في nginx.conf الأصلي
include /usr/share/nginx/modules/*.conf;
include /etc/nginx/raad/main.d/*.conf;

events {
    worker_connections 4096;
    multi_accept on;
    use epoll;
}

http {
    include /etc/nginx/mime.types;
    default_type application/octet-stream;

    sendfile on;
    tcp_nopush on;
    tcp_nodelay on;
    keepalive_timeout 65;
    types_hash_max_size 2048;
    server_tokens off;
    # proxy_params.conf يُدرَج على مستوى http و location — جدول ترويسات أكبر يمنع تحذير nginx -t
    proxy_headers_hash_max_size 1024;
    proxy_headers_hash_bucket_size 128;

    gzip on;
    gzip_vary on;
    gzip_proxied any;
    gzip_comp_level 6;
    gzip_types text/plain text/css application/json application/javascript
               text/xml application/xml image/svg+xml;

    include /etc/nginx/conf.d/*.conf;
}
NGINX_CONF

chmod 644 "$NEW_CONF"
mv -f "$NEW_CONF" "$NGINX_CONF"
nginx_ensure_sf_zones
nginx_ensure_sf_snippets
# $raad_ua (استثناء /.well-known/ من حظر البوتات) — سياق http، قبل أي nginx -t
nginx_ensure_bot_maps

# ── اختبار قبل التشغيل — تراجع عند الفشل ─────────────────────────────────
if ! nginx -t; then
    log_error "إعداد Nginx الجديد غير صالح — جارٍ التراجع"
    [[ -n "$NGINX_BAK" ]] && restore_specific_backup "$NGINX_BAK" "$NGINX_CONF"
    exit 1
fi

systemctl enable nginx
# تحذير: على cPanel يستمع Apache على 80/443 افتراضياً — Nginx يُشغَّل فعلياً
# على المنافذ العامة عبر أحد أنماط webserver_composer (تنقل Apache لـ 8080/8443)
if ! systemctl start nginx; then
    log_warn "تعذّر تشغيل Nginx الآن (غالباً المنفذ 80 مشغول بـ Apache) — سيُشغَّل عند تطبيق نمط ويب سيرفر"
fi

log_info "✔ Nginx مثبت ومُعَد"
