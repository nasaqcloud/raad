#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  fixtures/legacy_setup.sh — يبني تثبيت «Server Forge» قديماً كاملاً داخل حاوية
#  الاختبار، ثم يشغّل Nginx عليه. يُشغَّل داخل الحاوية فقط (migrate.sh ينسخه).
#
#  الاستخدام (داخل الحاوية): bash /legacy_setup.sh [--minimal]
#    --minimal: سيرفر كان يستخدم Server Forge دون تفعيل نمط Nginx إطلاقاً
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

MINIMAL=0
[[ "${1:-}" == "--minimal" ]] && MINIMAL=1

SRC=/opt/raad-new   # نسخة المستودع داخل الحاوية (قراءة فقط في الأصل)

# ── مجلد التثبيت القديم ───────────────────────────────────────────────────────
mkdir -p /opt/serverforge/data
if [[ $MINIMAL -eq 1 ]]; then
    echo D > /opt/serverforge/data/keep.txt
    nginx
    sleep 1
    exit 0
fi

mkdir -p /opt/serverforge/config /opt/serverforge/snapshots /opt/serverforge/templates/nginx
echo '{"microcache":true,"static_files":"serve","gzip_level":6}' > /opt/serverforge/config/webserver.json
echo 'OLD-SNAPSHOT-CONTENT' > /opt/serverforge/snapshots/httpd.conf.111.bak
# ملف حظر البوتات بشكله القديم (قبل استثناء /.well-known/): الفئات كانت تفحص
# $http_user_agent مباشرةً بلا أي خريطة. هكذا يبدو سيرفر حقيقي قبل الترحيل،
# وهو أيضاً ما يبقى بعد التحديث (install.sh لا يستبدل الملف المولَّد) — فوجوده
# هنا يثبت أن الترحيل والتحديث لا يكسران إعداداً قديماً لا يعرف $raad_ua.
sed 's/\$raad_ua/$http_user_agent/g' "$SRC/templates/nginx/bot_protection.conf" \
    > /opt/serverforge/templates/nginx/bot_protection.conf

# قاعدة القياسات القديمة: صفّان في change_log بمسارات تشير إلى المجلد القديم
php /seed_db.php

# ── إعداد Nginx قديم فعّال (نمط serverforge) ──────────────────────────────────
cp /etc/nginx/conf.d/default.conf /tmp/orig-default.conf
mkdir -p /etc/nginx/serverforge /etc/nginx/conf.d.sf-disabled /var/cache/nginx/serverforge_dynamic
mv /etc/nginx/conf.d/default.conf /etc/nginx/conf.d.sf-disabled/default.conf

cat > /etc/nginx/serverforge/http.conf <<'H'
proxy_cache_path /var/cache/nginx/serverforge_dynamic levels=1:2 keys_zone=serverforge_dynamic:8m max_size=64m;
proxy_cache_path /var/cache/nginx/serverforge_static  levels=1:2 keys_zone=serverforge_static:8m  max_size=64m;
proxy_temp_path  /var/cache/nginx/serverforge_temp;
H

cat > /etc/nginx/serverforge/custom_rules.conf <<'C'
# قواعد المستخدم القديمة — يجب أن تبقى حرفياً بعد الترحيل
add_header X-User-Rule "KEEP-ME-VERBATIM";
C

cat > /etc/nginx/conf.d/serverforge.conf <<'S'
server {
    listen 80 default_server;
    server_name _;
    include /etc/nginx/serverforge/custom_rules.conf;
    include /opt/serverforge/templates/nginx/bot_protection.conf;
    location = /health { return 200 "RAAD-ALIVE\n"; }
    location / {
        proxy_cache serverforge_dynamic;
        return 200 "SF-OK\n";
    }
}
S

cat > /etc/nginx/nginx.conf <<'N'
user nginx;
worker_processes 1;
pid /run/nginx.pid;
error_log /var/log/nginx/error.log warn;
events { worker_connections 1024; }
http {
    include      /etc/nginx/mime.types;
    default_type application/octet-stream;
    access_log   /var/log/nginx/access.log;
    include /etc/nginx/serverforge/http.conf;
    include /etc/nginx/conf.d/*.conf;
}
N
echo 'STALE-CACHE' > /var/cache/nginx/serverforge_dynamic/x

# ── ملفات الخدمات الأخرى بالاسم القديم ────────────────────────────────────────
mkdir -p /etc/ssl/serverforge /etc/apache2/conf.d/modsec /etc/my.cnf.d \
         /etc/fail2ban/jail.d /etc/fail2ban/filter.d /etc/cron.d \
         /opt/cpanel/ea-php83/root/etc/php.d /etc/systemd/system
echo 'OLD-SSL' > /etc/ssl/serverforge/chain.pem
echo 'RemoteIPHeader X-Forwarded-For' > /etc/apache2/conf.d/serverforge-remoteip.conf
echo 'SecRuleEngine On # Server Forge block' > /etc/apache2/conf.d/modsec/modsec2.user.conf
printf '[mysqld]\nkey_buffer_size = 16M\n' > /etc/my.cnf.d/zz-serverforge-mysql.cnf
printf 'opcache.enable = 1\n' > /opt/cpanel/ea-php83/root/etc/php.d/zz-serverforge-profile.ini
for n in cpanel wp-login xmlrpc; do
    printf '[Definition]\nfailregex = ^<HOST> .*$\n' > "/etc/fail2ban/filter.d/sf-${n}.conf"
done
printf '# Server Forge jails\n[sf-cpanel]\nfilter = sf-cpanel\n[sf-wp-login]\nfilter = sf-wp-login\n[sf-xmlrpc]\nfilter = sf-xmlrpc\n' \
    > /etc/fail2ban/jail.d/serverforge.conf
echo '* * * * * root /opt/serverforge/modules/webserver_composer/nginx_sync.sh cron' \
    > /etc/cron.d/serverforge-nginx
echo '[Unit]' > /etc/systemd/system/serverforge-elastic-fpm.service
echo 'OLD LOG LINE' > /var/log/serverforge.log

nginx -t
nginx
sleep 1
