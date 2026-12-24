# Raad — Nginx vhost template: Nginx Only (PHP-FPM مباشر)
# يُستخدم في النمط B: Nginx فقط → PHP-FPM مباشرة (لا Apache)
# المتغيرات: ${DOMAIN} ${DOCROOT} ${PHP_FPM_SOCKET}
# مثال: PHP_FPM_SOCKET = /opt/cpanel/ea-php83/run/php-fpm/www.sock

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

    # ── SSL ────────────────────────────────────────────────────────────────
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
    add_header X-Frame-Options          "SAMEORIGIN"                     always;
    add_header X-Content-Type-Options   "nosniff"                        always;
    add_header X-XSS-Protection         "1; mode=block"                  always;
    add_header Referrer-Policy          "strict-origin-when-cross-origin" always;
    add_header Strict-Transport-Security "max-age=63072000; includeSubDomains; preload" always;
    add_header Permissions-Policy       "geolocation=(), camera=(), microphone=()" always;

    # ── Gzip ────────────────────────────────────────────────────────────────
    gzip              on;
    gzip_types        text/plain text/css application/json application/javascript text/xml application/xml application/xml+rss text/javascript image/svg+xml;
    gzip_min_length   256;
    gzip_comp_level   5;
    gzip_vary         on;

    # ── Brotli (يُفعَّل عند تشغيل configure_brotli.sh — يعمل جنباً إلى جنب مع
    #    gzip؛ المتصفحات التي لا تدعمه تستخدم gzip تلقائياً عبر Accept-Encoding)
    # إعداد الموديول والتوجيهات يُدار عالمياً عبر:
    #   /etc/nginx/conf.d/raad-brotli.conf (يُنشَأ بواسطة configure_brotli.sh)

    # ── الملفات الثابتة ─────────────────────────────────────────────────────
    location ~* \.(jpg|jpeg|png|gif|webp|avif|svg|ico|css|js|woff|woff2|ttf|eot|otf|mp4|webm|pdf|zip)$ {
        expires 30d;
        add_header Cache-Control "public, immutable";
        add_header Vary "Accept-Encoding";
        access_log off;
        try_files $uri =404;
    }

    # ── الأمان ──────────────────────────────────────────────────────────────
    location ~* /\.(git|env|htaccess|htpasswd|svn|DS_Store) {
        deny all; return 404;
    }
    location ~* /(wp-config\.php|xmlrpc\.php|readme\.html|license\.txt) {
        deny all; return 404;
    }
    location ~* /wp-content/uploads/.*\.(php|phtml|pl|py|jsp|sh|cgi)$ {
        deny all; return 403;
    }

    # ── Rate Limiting ────────────────────────────────────────────────────────
    location = /wp-login.php {
        limit_req zone=wp_login burst=5 nodelay;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass  unix:${PHP_FPM_SOCKET};
    }

    # ── WordPress Permalinks ─────────────────────────────────────────────────
    location / {
        try_files $uri $uri/ /index.php?$args;
    }

    # ── PHP عبر FPM مباشرة (بدون Apache) ────────────────────────────────────
    location ~ \.php$ {
        # H3-safe: تمرير $request_uri كاملاً لـ FPM
        try_files      $fastcgi_script_name =404;
        include        fastcgi_params;
        fastcgi_param  SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param  PATH_INFO       $fastcgi_path_info;
        fastcgi_param  HTTPS           on;
        fastcgi_pass   unix:${PHP_FPM_SOCKET};
        fastcgi_index  index.php;
        fastcgi_read_timeout 120s;
        fastcgi_buffer_size  128k;
        fastcgi_buffers      256 16k;
        fastcgi_busy_buffers_size 256k;
        # FastCGI Cache: الملف فارغ حتى يُفعَّل عبر configure_fastcgi_cache.sh
        # (على مستوى location PHP فقط — لا يمس wp-admin/login بفضل $raad_skip_cache)
        include /etc/nginx/raad/fastcgi_cache.conf;
    }

    # Logs
    access_log /var/log/nginx/${DOMAIN}.access.log combined buffer=32k flush=5s;
    error_log  /var/log/nginx/${DOMAIN}.error.log warn;
}
