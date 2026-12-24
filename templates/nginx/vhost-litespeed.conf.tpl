# Raad — Nginx vhost template: Nginx → OpenLiteSpeed
# يُستخدم في النمط E: Nginx (edge SSL :443) → OLS (backend :8088)
# الملفات الثابتة يُخدمها Nginx، كل شيء آخر يذهب لـ OLS
# المتغيرات: ${DOMAIN} ${DOCROOT}

server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN} www.${DOMAIN};
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    # HTTP/3 (QUIC) اختياري — لتفعيله: modules/webserver_composer/enable_http3.sh on
    server_name ${DOMAIN} www.${DOMAIN};

    # ── SSL (مُدار من cPanel AutoSSL) ──────────────────────────────────────
    ssl_certificate     /var/cpanel/ssl/apache_tls/${DOMAIN}/combined;
    ssl_certificate_key /var/cpanel/ssl/apache_tls/${DOMAIN}/combined;
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_ciphers         ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384;
    ssl_prefer_server_ciphers off;
    ssl_session_cache   shared:SSL:10m;
    ssl_session_timeout 1d;
    ssl_stapling        on;
    ssl_stapling_verify on;

    root  ${DOCROOT};
    # رابط رمزي مالكه غير مالك هدفه لا يُقدَّم من القرص (العزل بين الحسابات)
    disable_symlinks if_not_owner;
    index index.php index.html;

    # ── Bot/AI Crawler Protection ──────────────────────────────────────────
    include /opt/raad/templates/nginx/bot_protection.conf;

    # ── Security Headers ────────────────────────────────────────────────────
    add_header X-Frame-Options          "SAMEORIGIN"                      always;
    add_header X-Content-Type-Options   "nosniff"                         always;
    add_header X-XSS-Protection         "1; mode=block"                   always;
    add_header Referrer-Policy          "strict-origin-when-cross-origin" always;
    add_header Strict-Transport-Security "max-age=63072000; includeSubDomains; preload" always;

    # ── Gzip (لـ static assets قبل إرسالها) ─────────────────────────────────
    gzip on;
    gzip_types text/plain text/css application/json application/javascript text/xml image/svg+xml;
    gzip_min_length 256;
    gzip_vary on;

    # ── Brotli (يُفعَّل عند تشغيل configure_brotli.sh — إعداد عالمي عبر
    #    /etc/nginx/conf.d/raad-brotli.conf، يعمل جنباً إلى جنب مع gzip)

    # ── الأمان: حظر الملفات الحساسة ────────────────────────────────────────
    location ~* /\.(git|env|htaccess|htpasswd|svn|DS_Store) {
        deny all; return 404;
    }
    location ~* /(wp-config\.php|readme\.html|license\.txt) {
        deny all; return 404;
    }
    location ~* /wp-content/uploads/.*\.(php|phtml|pl|py|jsp|sh|cgi)$ {
        deny all; return 403;
    }

    # ── Rate Limiting على wp-login ─────────────────────────────────────────
    location = /wp-login.php {
        limit_req zone=wp_login burst=5 nodelay;
        proxy_pass http://openlitespeed_backend;
        include /etc/nginx/conf.d/proxy_params.conf;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_no_cache   1;
        proxy_cache_bypass 1;
    }

    # ── الملفات الثابتة — Nginx يُخدمها مباشرة (تتجاوز OLS) ────────────────
    # فقط الملفات الموجودة فعلاً، وإلا تُعاد لـ OLS
    location ~* \.(jpg|jpeg|png|gif|webp|avif|svg|ico|css|js|woff|woff2|ttf|eot|otf|mp4|webm|pdf|zip)$ {
        expires 30d;
        add_header Cache-Control "public, immutable";
        add_header Vary "Accept-Encoding";
        access_log off;
        try_files $uri @ols_backend;
    }

    # ── كل الطلبات الأخرى → OpenLiteSpeed ─────────────────────────────────
    # لا try_files هنا: "try_files $uri" كان يُخدِّم ملفات .php كنص خام (كشف الكود المصدري)
    location / {
        proxy_pass         http://openlitespeed_backend;
        # المهلات مُعرَّفة في proxy_params.conf — تكرارها هنا خطأ "directive is duplicate"
        include            /etc/nginx/conf.d/proxy_params.conf;
        # منع OLS من إعادة ضغط ما ضغطه Nginx بالفعل
        proxy_set_header   Accept-Encoding "";
    }

    location @ols_backend {
        proxy_pass         http://openlitespeed_backend;
        # المهلات وX-Forwarded-* مُعرَّفة في proxy_params.conf — تكرارها هنا خطأ "directive is duplicate"
        include            /etc/nginx/conf.d/proxy_params.conf;
        # منع OLS من إعادة ضغط ما ضغطه Nginx بالفعل
        proxy_set_header   Accept-Encoding "";
    }

    # Logs
    access_log /var/log/nginx/${DOMAIN}.access.log combined buffer=32k flush=5s;
    error_log  /var/log/nginx/${DOMAIN}.error.log warn;
}
