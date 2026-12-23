#!/usr/bin/env bash
# داخل الحاوية: سيرفر بشكل cPanel — Apache على 8080/8443 بإعداد httpd.conf فيه سطور userdata،
# وحسابان (a.test وb.test) بصفحة CGI تطبع ما يراه Apache. بلا cPanel حقيقي.
set -euo pipefail
IP=$(hostname -I | awk '{print $1}')
mkdir -p /etc/apache2/conf /etc/apache2/conf.d/userdata /var/cpanel /certs /opt/raad
echo "$IP" > /var/cpanel/mainip
printf 'apache_port=0.0.0.0:8080\napache_ssl_port=0.0.0.0:8443\n' > /var/cpanel/cpanel.config
: > /var/cpanel/userdatadomains
C=/etc/apache2/conf/httpd.conf
cat > $C <<A
ServerRoot "/etc/httpd"
Include conf.modules.d/*.conf
Listen 8080
Listen 8443
User apache
Group apache
ServerName server.test
ErrorLog /var/log/httpd/error_log
LogFormat "%{%H:%M:%S}t.%{usec_frac}t %>s %{Host}i %U%q pid=%P edge=%{BARQ_EDGE}e" t
CustomLog /var/log/httpd/t.log t
TypesConfig /etc/mime.types
DirectoryIndex index.cgi
<Directory "/">
    AllowOverride None
    Require all denied
</Directory>
<Directory "/home">
    AllowOverride All
    Require all granted
    Options +ExecCGI
    AddHandler cgi-script .cgi
</Directory>
A
for u in a b; do
    d=$u.test; root=/home/$u/public_html; mkdir -p "$root" "/certs/$d"; chmod 755 "/home/$u"
    printf '%s.test: %s==%s==main==%s.test==%s==%s\n' $u $u $u $u "$root" "$IP" >> /var/cpanel/userdatadomains
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=$d" -addext "subjectAltName=DNS:$d,DNS:www.$d" \
        -keyout /certs/k -out /certs/c 2>/dev/null
    cat /certs/k /certs/c > "/certs/$d/combined"
    cat > "$root/index.cgi" <<'CGI'
#!/bin/bash
[[ $QUERY_STRING == *vary* ]] && printf 'Vary: X-Currency\r\n'
printf 'Content-Type: text/html\r\n\r\n'
echo "id=$(date +%s%N) host=$HTTP_HOST edge=${BARQ_EDGE:-} https=${HTTPS:-} stolen=${STOLEN:-}"
CGI
    chmod 755 "$root/index.cgi"
    for s in std ssl; do
        inc=/etc/apache2/conf.d/userdata/$s/2_4/$u/$d; mkdir -p "$inc"; echo "# cPanel" > "$inc/other.conf"
        [[ $s == std ]] && port=8080 || port=8443
        { echo "<VirtualHost $IP:$port>"; echo "    ServerName $d"; echo "    ServerAlias www.$d$([[ $u == a ]] && echo " *.a.test")"; echo "    DocumentRoot $root"
          [[ $s == ssl ]] && printf '    SSLEngine on\n    SSLCertificateFile /certs/%s/combined\n' "$d"
          echo "    Include \"$inc/*.conf\""; echo "</VirtualHost>"; } >> $C
    done
done
# صاحب الموقع a خبيث: يقرأ الهيدر السرّي من ‎.htaccess ويعرضه في صفحته
echo 'SetEnvIf Barq-Proof "(.*)" STOLEN=$1' > /home/a/public_html/.htaccess
# وكل موقع يفرض https كما يفعل ووردبريس: ضياع HTTPS=on يصير حلقة 301
for u in a b; do cat >> /home/$u/public_html/.htaccess <<'H'
RewriteEngine On
RewriteCond %{ENV:HTTPS} !=on
RewriteCond %{HTTPS} !=on
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
H
done
# prefork يحمّل mod_cgi. الافتراضي (event) يستعمل mod_cgid: وسيط يُقتل مع كل graceful، فالطلب الذي يصادفه
# يأخذ 503 «failed reading PID from cgi daemon» — عيب في صفحة الاختبار لا في الترقية
sed -i 's/^LoadModule mpm_event/#&/; s/^#LoadModule mpm_prefork/LoadModule mpm_prefork/' /etc/httpd/conf.modules.d/00-mpm.conf
mkdir -p /etc/systemd/system/httpd.service.d
printf '[Service]\nEnvironment=OPTIONS=-f\\x20/etc/apache2/conf/httpd.conf\n' > /etc/systemd/system/httpd.service.d/c.conf
printf '#!/bin/bash\n[[ $1 == configtest ]] && set -- -t\nexec /usr/sbin/httpd -f /etc/apache2/conf/httpd.conf "$@"\n' > /usr/local/bin/apachectl-test
chmod +x /usr/local/bin/apachectl-test
useradd -m site_a
mkdir -p /etc/csf && echo "exe:/usr/sbin/nginx" > /etc/csf/csf.pignore
cat > /env.sh <<'V'
export RAAD_INSTALL_DIR=/opt/raad RAAD_DATA_DIR=/opt/raad/data RAAD_LOG=/var/log/raad.log RAAD_IPV6=0
export RAAD_SNAPSHOTS_DIR=/opt/raad/snapshots RAAD_EA_REBUILD=/bin/true RAAD_APACHECTL=/usr/local/bin/apachectl-test
export RAAD_HTTPD_RELOAD="/usr/bin/systemctl reload httpd" RAAD_USERDATADOMAINS=/var/cpanel/userdatadomains
V
systemctl daemon-reload; systemctl start httpd
