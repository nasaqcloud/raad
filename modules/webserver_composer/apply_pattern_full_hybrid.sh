#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/apply_pattern_full_hybrid.sh — TICKET-010
#  Full Hybrid: Nginx (SSL/Static) → Varnish (Cache) → Apache (PHP)
#  للمواقع ذات الحركة العالية جداً
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root
require_no_proxy_conflict

# نمط تجريبي: يلغي أولًا مزامنة نمط nginx_apache كي لا يتعارض default_server الخاص به
"$(dirname "$0")/nginx_sync.sh" disable >/dev/null 2>&1 || true

log_section "تطبيق نمط: Full Hybrid (Nginx → Varnish → Apache)"

# التحقق من وجود Varnish
if ! command -v varnishd &>/dev/null; then
    log_warn "Varnish غير مثبت — يُثبَّت الآن..."
    if command -v dnf &>/dev/null; then
        dnf install -y varnish 2>/dev/null || { log_error "فشل تثبيت Varnish"; exit 1; }
    fi
fi

ensure_nginx_installed
require_command httpd

# منافذ Apache الحالية (للتراجع) — تُقرأ من cpanel.config وليس من httpd.conf
read -r OLD_APACHE_PORT OLD_APACHE_SSL_PORT < <(cpanel_get_apache_ports)
PORTS_CHANGED=0

# ── التراجع الكامل ────────────────────────────────────────────────────────
rollback_all() {
    log_warn "جارٍ التراجع الكامل..."
    restore_tracked_files
    if [[ $PORTS_CHANGED -eq 1 ]]; then
        # Nginx أولاً لتحرير 80/443 قبل أن يعود إليها Apache
        if nginx -t 2>/dev/null; then
            systemctl reload nginx 2>/dev/null || systemctl stop nginx 2>/dev/null || true
        else
            systemctl stop nginx 2>/dev/null || true
        fi
        cpanel_set_apache_ports "$OLD_APACHE_PORT" "$OLD_APACHE_SSL_PORT" || log_error "فشل استعادة منافذ Apache — تدخل يدوي مطلوب"
        apache_restart || log_error "فشل إعادة تشغيل Apache بعد التراجع"
    else
        nginx -t 2>/dev/null && systemctl reload nginx 2>/dev/null || true
    fi
}

track_file /etc/nginx/nginx.conf || { log_error "فشل backup لـ nginx.conf"; exit 1; }

# mod_remoteip: IP العميل الحقيقي خلف Nginx → Varnish (حزمة EA4 + ملف conf.d)
apache_ensure_remoteip || { rollback_all; exit 1; }

# Varnish → يستمع على 8090، يُوجِّه لـ Apache 8080
# Varnish backend = IP الرئيسي للسيرفر: vhosts Apache في cPanel مربوطة بـ IP الحساب
# (127.0.0.1 يصل للـ vhost الافتراضي). قيد: حسابات بـ IP مخصّص مختلف لا تُخدَم صحيحاً هنا
APACHE_BACKEND_IP=$(cpanel_get_main_ip)
track_file /etc/varnish/default.vcl || { rollback_all; exit 1; }
cat > /etc/varnish/default.vcl <<VCL
vcl 4.0;
backend default {
    .host = "${APACHE_BACKEND_IP}";
    .port = "8080";
    .connect_timeout = 5s;
    .first_byte_timeout = 60s;
    .between_bytes_timeout = 30s;
}
sub vcl_recv {
    # لا تُخزِّن الطلبات المصادَق عليها أو ذات الجلسات
    if (req.http.Authorization) { return (pass); }
    if (req.http.Cookie ~ "wordpress_logged_in|wordpress_sec_|wp-postpass|woocommerce_|comment_author|PHPSESSID") {
        return (pass);
    }
    if (req.method != "GET" && req.method != "HEAD") { return (pass); }
}
sub vcl_backend_response {
    # الرد الخاص لا يُخزَّن أبدًا: Set-Cookie، أو Cache-Control private/no-store/no-cache،
    # أو max-age=0، أو Vary: *. سابقًا كان ttl=120s يُفرض على كل رد قبل هذه الفحوص.
    if (beresp.http.Set-Cookie ||
        beresp.http.Cache-Control ~ "(?i)(private|no-store|no-cache|max-age=0)" ||
        beresp.http.Vary == "*") {
        set beresp.ttl = 120s;
        set beresp.uncacheable = true;
        return (deliver);
    }
    # مدة المصدر (Cache-Control/Expires) هي المرجع؛ 120s فقط لرد بلا أي إشارة
    if (!beresp.http.Cache-Control && !beresp.http.Expires) {
        set beresp.ttl = 120s;
    }
    set beresp.grace = 30s;
}
VCL

systemctl enable varnish

# C5 FIX: تعديل منفذ Varnish ليتطابق مع ما يتوقعه Nginx (8090) — الافتراضي 6081 يسبّب 502
if [[ -f /etc/varnish/varnish.params ]]; then
    track_file /etc/varnish/varnish.params || { rollback_all; exit 1; }
    # RHEL/AlmaLinux/CloudLinux: تعديل VARNISH_LISTEN_ADDRESS و VARNISH_LISTEN_PORT
    sed -i \
        -e 's|^VARNISH_LISTEN_ADDRESS=.*|VARNISH_LISTEN_ADDRESS=127.0.0.1|' \
        -e 's|^VARNISH_LISTEN_PORT=.*|VARNISH_LISTEN_PORT=8090|' \
        /etc/varnish/varnish.params
    # إضافة المتغيّر إن لم يكن موجوداً
    grep -q '^VARNISH_LISTEN_PORT' /etc/varnish/varnish.params || \
        echo 'VARNISH_LISTEN_PORT=8090' >> /etc/varnish/varnish.params
    grep -q '^VARNISH_LISTEN_ADDRESS' /etc/varnish/varnish.params || \
        echo 'VARNISH_LISTEN_ADDRESS=127.0.0.1' >> /etc/varnish/varnish.params
else
    # إن لم يوجد varnish.params (نظم أحدث): إنشاء override لـ systemd
    mkdir -p /etc/systemd/system/varnish.service.d
    track_file /etc/systemd/system/varnish.service.d/raad-port.conf || { rollback_all; exit 1; }
    cat > /etc/systemd/system/varnish.service.d/raad-port.conf << 'VARNISH_OVERRIDE'
[Service]
ExecStart=
ExecStart=/usr/sbin/varnishd -a 127.0.0.1:8090 -f /etc/varnish/default.vcl -s malloc,256m
VARNISH_OVERRIDE
    systemctl daemon-reload
fi

systemctl restart varnish || { log_error "فشل تشغيل Varnish"; rollback_all; exit 1; }

# Nginx → يستمع 80/443، يُوجِّه لـ Varnish 8090
CONF_D="/etc/nginx/conf.d"
while IFS= read -r domain; do
    [[ -z "$domain" ]] && continue
    export DOMAIN="$domain"
    export DOCROOT; DOCROOT=$(cpanel_get_docroot "$domain")

    track_file "${CONF_D}/${domain}.conf" || { rollback_all; exit 1; }
    cat > "${CONF_D}/${domain}.conf" <<VHOST
server {
    listen 80; server_name ${DOMAIN} www.${DOMAIN};
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl http2; server_name ${DOMAIN} www.${DOMAIN};
    ssl_certificate     /var/cpanel/ssl/apache_tls/${DOMAIN}/combined;
    ssl_certificate_key /var/cpanel/ssl/apache_tls/${DOMAIN}/combined;

    # الملفات الثابتة → مباشرة من Nginx
    root ${DOCROOT};
    # رابط رمزي مالكه غير مالك هدفه لا يُقدَّم من القرص (العزل بين الحسابات)
    disable_symlinks if_not_owner;
    location ~* \.(jpg|jpeg|png|gif|webp|css|js|woff2?|ico|svg)$ {
        expires 30d; add_header Cache-Control "public, immutable"; access_log off;
        try_files \$uri =404;
    }
    # كل ما عدا → Varnish
    location / {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host \$host;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto \$scheme;
    }
}
VHOST
    log_info "  vhost (full-hybrid): $domain"
done <<< "$(cpanel_list_active_domains)"

# اختبار Nginx قبل لمس منافذ Apache
nginx -t || { rollback_all; exit 1; }

# Apache → 8080/8443 بطريقة cPanel (apache_port + rebuildhttpdconf) — تعديل
# Listen في httpd.conf مباشرة يضيع عند أول إعادة توليد من cPanel
PORTS_CHANGED=1
cpanel_set_apache_ports "0.0.0.0:8080" "0.0.0.0:8443" || { rollback_all; exit 1; }
apache_restart || { log_error "فشل restart Apache"; rollback_all; exit 1; }

systemctl enable nginx 2>/dev/null || true
systemctl reload-or-restart nginx || { log_error "فشل تشغيل Nginx"; rollback_all; exit 1; }

verify_all_domains || {
    rollback_all
    systemctl restart varnish 2>/dev/null || true
    exit 1
}

echo "full_hybrid" > "${RAAD_INSTALL_DIR}/data/current_pattern"
log_info "✔ نمط Full Hybrid طُبِّق (Nginx → Varnish:8090 → Apache:8080)"
