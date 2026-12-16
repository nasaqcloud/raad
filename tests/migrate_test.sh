#!/usr/bin/env bash
# shellcheck disable=SC2034 # المتغيرات تُقرأ داخل ok عبر eval
# ══════════════════════════════════════════════════════════════════════════════
#  tests/migrate_test.sh — الانتقال من Engintron/ea-nginx (modules/migrate/migrate.sh)
#  على جذر وهمي بأوامر بديلة: لا root، لا cPanel، لا شبكة.
#  يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MIG="$REPO/modules/migrate/migrate.sh"

ok() { if eval "$2"; then echo "PASS $1"; else echo "FAIL $1"; fi; }

# مجلد مؤقت يسمح بالتنفيذ (cPanel يركّب /tmp بـ noexec)
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT

# build_engintron <root> <apache_http_port>
build_engintron() {
    local R="$1" port="$2" S="$1/stubs"
    mkdir -p "$R"/{opt/engintron/app,var/cpanel/apps,usr/local/cpanel/whostmgr/docroot/cgi,usr/local/sbin,usr/local/cpanel/bin} \
             "$R"/etc/{nginx/conf.d,nginx/utilities,chkserv.d,csf} "$R"/var/cache/nginx/{engintron_dynamic,engintron_static} \
             "$R"/opt/raad/data "$R"/run "$S" "$R/scripts" "$R/etc/ssl/engintron"
    printf 'APP_PATH="/opt/engintron"\nAPP_VERSION="2.13"\n' > "$R/opt/engintron/engintron.sh"
    echo 'name=engintron' > "$R/opt/engintron/app/engintron.conf"
    echo '<?php // engintron' > "$R/opt/engintron/app/engintron.php"
    echo 'name=engintron' > "$R/var/cpanel/apps/engintron.conf"
    ln -s /opt/engintron/app/engintron.php "$R/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php"
    ln -s /opt/engintron/engintron.sh "$R/usr/local/sbin/engintron"
    printf 'SHELL=/bin/bash\n\n* * * * * root /etc/nginx/utilities/https_vhosts.sh > /dev/null 2>&1\n17 3 * * * root /usr/bin/other-job\n' > "$R/etc/crontab"
    echo 'user nginx; # engintron' > "$R/etc/nginx/nginx.conf"
    echo 'types {}' > "$R/etc/nginx/mime.types"
    echo 'proxy_cache engintron;' > "$R/etc/nginx/common_http.conf"
    echo '# my engintron rules' > "$R/etc/nginx/custom_rules"
    echo '#!/bin/sh' > "$R/etc/nginx/utilities/https_vhosts.sh"
    echo 'server { listen 80 default_server; }' > "$R/etc/nginx/conf.d/default.conf"
    echo 'server { listen 443 ssl; }' > "$R/etc/nginx/conf.d/default_https.conf"
    echo 'service[httpd]=8080,GET / HTTP/1.0,HTTP/1..,' > "$R/etc/chkserv.d/httpd"
    echo 'service[nginx]=80,GET / HTTP/1.0,HTTP/1..,killall -TERM nginx' > "$R/etc/chkserv.d/nginx"
    printf 'httpd:1\nnginx:1\n' > "$R/etc/chkserv.d/chkservd.conf"
    echo 'exe:/usr/sbin/nginx' > "$R/etc/csf/csf.pignore"
    echo 'cert' > "$R/etc/ssl/engintron/a.pem"
    echo 'x' > "$R/var/cache/nginx/engintron_dynamic/f"
    printf 'apache_port=0.0.0.0:%s\napache_ssl_port=0.0.0.0:%s\n' "$port" "$([[ $port == 80 ]] && echo 443 || echo 8443)" > "$R/var/cpanel/cpanel.config"
    echo apache_only > "$R/opt/raad/data/current_pattern"
    touch "$R/nginx.active"

    # ── أوامر بديلة ──
    cat > "$S/systemctl" <<EOF
#!/usr/bin/env bash
echo "systemctl \$*" >> "$R/calls"
case "\$1" in
  is-active) [[ "\${@: -1}" == nginx && -f "$R/nginx.active" ]] && exit 0; [[ "\${@: -1}" == httpd ]] && exit 0; exit 3 ;;
  start|restart) [[ "\${@: -1}" == nginx ]] && touch "$R/nginx.active"; exit 0 ;;
  *) exit 0 ;;
esac
EOF
    cat > "$S/nginx" <<EOF
#!/usr/bin/env bash
echo "nginx \$*" >> "$R/calls"
[[ -f "$R/nginx_t_fail" ]] && exit 1
exit 0
EOF
    # كـ rpm الحقيقي: عند غياب الحزمة يطبع النص على stdout ويخرج بـ 1
    printf '#!/usr/bin/env bash\necho "package ${!#} is not installed"\nexit 1\n' > "$S/rpm"
    cat > "$S/sync" <<EOF
#!/usr/bin/env bash
echo "sync \$* noreload=\${RAAD_SYNC_NO_RELOAD:-0}" >> "$R/calls"
if [[ "\$1" == enable ]]; then
    mkdir -p "$R/etc/nginx/raad" "$R/etc/nginx/conf.d"
    echo 'user nginx; # raad' > "$R/etc/nginx/nginx.conf"
    echo '# raad' > "$R/etc/nginx/raad/http.conf"
    echo '# raad' > "$R/etc/nginx/conf.d/raad.conf"
    echo '* * * * * root sync cron' > "$R/etc/cron.d-raad-nginx"
    echo 'service[nginx]=80,GET / HTTP/1.0,HTTP/1..,systemctl restart nginx' > "$R/etc/chkserv.d/nginx"
    [[ -f "$R/sync_fail" ]] && exit 1
fi
exit 0
EOF
    cat > "$S/verify" <<EOF
#!/usr/bin/env bash
[[ -f "$R/verify_fail" ]] && exit 1
exit 0
EOF
    cat > "$S/apply" <<EOF
#!/usr/bin/env bash
echo "apply_nginx_apache" >> "$R/calls"
[[ -f "$R/apply_fail" ]] && exit 1
echo nginx_apache > "$R/opt/raad/data/current_pattern"
exit 0
EOF
    for b in register_appconfig unregister_appconfig; do
        printf '#!/usr/bin/env bash\necho "%s $*" >> "%s/calls"\n' "$b" "$R" > "$R/usr/local/cpanel/bin/$b"
    done
    printf '#!/usr/bin/env bash\necho "restartsrv_chkservd" >> "%s/calls"\n' "$R" > "$R/scripts/restartsrv_chkservd"
    printf '#!/usr/bin/env bash\necho "restartsrv_httpd $*" >> "%s/calls"\n' "$R" > "$R/scripts/restartsrv_httpd"
    # بديل apache_ensure_remoteip: يكتب ملف رعد إن طُلب (remoteip_write)
    cat > "$S/remoteip" <<EOF
#!/usr/bin/env bash
if [[ -f "$R/remoteip_write" ]]; then
    mkdir -p "$R/etc/apache2/conf.d"
    echo 'RemoteIPInternalProxy 127.0.0.1' > "$R/etc/apache2/conf.d/raad-remoteip.conf"
fi
exit 0
EOF
    chmod +x "$S"/* "$R"/usr/local/cpanel/bin/* "$R"/scripts/*
}

mig() { # mig <root> <args...>
    local R="$1"; shift
    RAAD_SYS_ROOT="$R" RAAD_MIGRATE_TEST=1 RAAD_LOG=/dev/null RAAD_INSTALL_DIR="$R/opt/raad" \
    RAAD_CPANEL_CONFIG_PATH="$R/var/cpanel/cpanel.config" RAAD_SYSTEMCTL="$R/stubs/systemctl" \
    RAAD_NGINX_BIN="$R/stubs/nginx" RAAD_RPM="$R/stubs/rpm" RAAD_DNF="${RAAD_DNF:-false}" RAAD_MIGRATE_SYNC="$R/stubs/sync" \
    RAAD_MIGRATE_APPLY="$R/stubs/apply" RAAD_MIGRATE_APPLY_AO="$R/stubs/apply" RAAD_MIGRATE_VERIFY="$R/stubs/verify" \
    RAAD_MIGRATE_REMOTEIP="$R/stubs/remoteip" RAAD_MIGRATE_LOCK="$R/lock" RAAD_NGINX_CACHE_DIR="$R/var/cache/nginx" \
        bash "$MIG" "$@"
}

# بصمة الحالة القابلة للاستعادة (كل ما يجب أن يعود حرفيًا بعد التراجع)
snap() {
    local R="$1"
    ( cd "$R" && find etc/nginx opt/engintron etc/chkserv.d etc/csf etc/crontab var/cpanel/apps \
          usr/local/cpanel/whostmgr/docroot/cgi usr/local/sbin etc/ssl/engintron opt/raad/data/current_pattern etc/apache2 \
          \( -type f -o -type l \) 2>/dev/null | sort | while read -r f; do
            if [[ -L "$f" ]]; then echo "$f -> $(readlink "$f")"; else echo "$f $(md5sum < "$f" | cut -c1-12)"; fi
        done )
}

# ── 1) الكشف والخطة: قراءة فقط ───────────────────────────────────────────────
R="$T/detect"; build_engintron "$R" 8080
D=$(mig "$R" detect 2>/dev/null)
ok "detect: المصدر engintron" 'grep -qx "source=engintron" <<< "$D"'
ok "detect: إصدار Engintron من engintron.sh" 'grep -qx "engintron_version=2.13" <<< "$D"'
ok "detect: Apache على 8080 ⇒ تسليم مباشر (handover=1)" 'grep -qx "handover=1" <<< "$D"'
ok "detect: لا عوائق" 'grep -qx "blockers=" <<< "$D"'
ok "detect: ea-nginx غير مثبّت ⇒ الإصدار فارغ (لا نص rpm «is not installed»)" 'grep -qx "ea_nginx_version=" <<< "$D"'
S0=$(snap "$R")
mig "$R" plan >/dev/null 2>&1
mig "$R" run engintron >/dev/null 2>&1; RC=$?
ok "run بلا --yes: خطة فقط (رمز 2) ولم يتغير شيء" '[[ $RC -eq 2 && "$(snap "$R")" == "$S0" ]]'
ok "plan لا يغيّر شيئًا" '[[ "$(snap "$R")" == "$S0" ]]'

# ── 2) تسليم ناجح ───────────────────────────────────────────────────────────
R="$T/ok"; build_engintron "$R" 8080
OUT=$(mig "$R" run engintron --yes 2>&1); RC=$?
BKD=$(ls -d "$R"/opt/raad/backups/migrate-*-engintron 2>/dev/null | head -1)
ok "تسليم Engintron: نجح (رمز 0)" '[[ $RC -eq 0 ]]'
ok "النمط صار nginx_apache" '[[ "$(cat "$R/opt/raad/data/current_pattern")" == nginx_apache ]]'
ok "Engintron أُلغي تسجيله من WHM (unregister_appconfig engintron)" 'grep -qx "unregister_appconfig engintron" "$R/calls" && [[ ! -e "$R/var/cpanel/apps/engintron.conf" ]]'
ok "واجهة Engintron والأمر المختصر أُزيلا" '[[ ! -e "$R/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php" && ! -L "$R/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php" && ! -L "$R/usr/local/sbin/engintron" ]]'
ok "سطر cron الخاص بـ Engintron حُذف وبقي غيره" '! grep -q https_vhosts "$R/etc/crontab" && grep -q other-job "$R/etc/crontab"'
ok "/opt/engintron نُقل إلى النسخة الاحتياطية (لا حذف)" '[[ ! -e "$R/opt/engintron" && -f "$BKD/opt-engintron/engintron.sh" ]]'
ok "ملفات Engintron في /etc/nginx نُقلت للنسخة (custom_rules محفوظة)" '[[ ! -e "$R/etc/nginx/common_http.conf" && ! -e "$R/etc/nginx/utilities" && -f "$BKD/etc-nginx-engintron/custom_rules" ]]'
ok "conf.d/default*.conf الخاصة بـ Engintron نُقلت (لا تعود عند تعطيل رعد)" '[[ ! -e "$R/etc/nginx/conf.d/default.conf" && -f "$BKD/etc-nginx-engintron/conf.d/default_https.conf" ]]'
ok "ملفات nginx الأصلية (mime.types) بقيت" '[[ -f "$R/etc/nginx/mime.types" ]]'
ok "nginx_sync enable شُغّل بلا reload (RAAD_SYNC_NO_RELOAD=1)" 'grep -qx "sync enable noreload=1" "$R/calls"'
ok "Nginx أُعيد تشغيله مرة واحدة بعد التوليد (reload لا ينقل منافذ Engintron)" '[[ $(grep -c "^systemctl restart nginx$" "$R/calls") -eq 1 ]] && awk "/^sync enable/{s=NR} /^systemctl restart nginx/{r=NR} END{exit !(s && r && s<r)}" "$R/calls"'
ok "لا «reload nginx» في الانتقال إطلاقًا" '! grep -q "systemctl reload nginx" "$R/calls"'
ok "لا إعادة تشغيل لـ Apache في التسليم" '! grep -qE "systemctl (restart|stop) httpd|restartsrv_httpd" "$R/calls"'
ok "mod_remoteip لم يتغير ⇒ لا إعادة تحميل لـ Apache إطلاقًا" '! grep -q "restartsrv_httpd" "$R/calls"'
ok "منافذ Apache لم تُلمس" 'grep -qx "apache_port=0.0.0.0:8080" "$R/var/cpanel/cpanel.config"'
ok "كاش Engintron القديم حُذف" '[[ ! -e "$R/var/cache/nginx/engintron_dynamic" ]]'
ok "نسخة /etc/nginx كاملة (tar) + manifest" '[[ -s "$BKD/etc-nginx.tar.gz" && -s "$BKD/manifest.env" ]] && grep -qx "method=handover" "$BKD/manifest.env"'
ok "migration.json: ok / handover" 'grep -q "\"result\":\"ok\"" "$R/opt/raad/data/migration.json" && grep -q "\"method\":\"handover\"" "$R/opt/raad/data/migration.json"'
ok "النسخة الاحتياطية 0700" '[[ "$(stat -c %a "$BKD")" == 700 ]]'

# ── 3) العودة بعد النجاح: restore ⇒ Engintron كما كان حرفيًا ──────────────────
R2="$T/ok-ref"; build_engintron "$R2" 8080; REF=$(snap "$R2" | sed "s#$R2##g")
: > "$R/calls"
mig "$R" restore "$BKD" >/dev/null 2>&1; RC=$?
ok "restore: نجح" '[[ $RC -eq 0 ]]'
ok "restore: Engintron وملفاته وإعداد Nginx والـ cron عادت حرفيًا" '[[ "$(snap "$R" | sed "s#$R##g")" == "$REF" ]]'
ok "restore: أعاد تسجيل Engintron في WHM" 'grep -q "register_appconfig .*/opt/engintron/app/engintron.conf" "$R/calls"'
ok "restore: Hooks رعد أُزيلت (hooks_off)" 'grep -q "^sync hooks_off" "$R/calls"'
ok "restore: Nginx أُعيد تشغيله بإعداد Engintron (لا reload)" '[[ $(grep -c "^systemctl restart nginx$" "$R/calls") -eq 1 ]] && ! grep -q "systemctl reload nginx" "$R/calls"'

# ── 4) فشل nginx -t في إعداد رعد ⇒ تراجع تلقائي إلى ما كان حرفيًا ───────────
R="$T/fail-sync"; build_engintron "$R" 8080; S0=$(snap "$R"); touch "$R/sync_fail"
mig "$R" run engintron --yes >/dev/null 2>&1; RC=$?
ok "فشل التوليد: الرمز 1" '[[ $RC -eq 1 ]]'
ok "فشل التوليد: كل شيء عاد حرفيًا (Nginx، Engintron، cron، chkservd، csf، النمط)" '[[ "$(snap "$R")" == "$S0" ]]'
ok "فشل التوليد: Engintron أعيد تسجيله" 'grep -q "^register_appconfig" "$R/calls"'
ok "فشل التوليد: Nginx لم يُلمس (ما زال على إعداد Engintron في الذاكرة — لا reload ولا restart)" '! grep -qE "systemctl (reload|restart|stop|start) nginx" "$R/calls"'
ok "فشل التوليد: migration.json = failed" 'grep -q "\"result\":\"failed\"" "$R/opt/raad/data/migration.json"'

# ── 4.ب) إعداد mod_remoteip جديد: graceful فقط، والتراجع يزيله ───────────────
R="$T/remoteip"; build_engintron "$R" 8080; touch "$R/remoteip_write"
mig "$R" run engintron --yes >/dev/null 2>&1; RC=$?
ok "mod_remoteip تغيّر ⇒ Apache graceful مرة واحدة (لا إعادة تشغيل كاملة)" '[[ $RC -eq 0 ]] && [[ $(grep -c "^restartsrv_httpd --graceful$" "$R/calls") -eq 1 ]] && ! grep -qE "^restartsrv_httpd *$|systemctl (restart|stop) httpd" "$R/calls"'
R="$T/remoteip-fail"; build_engintron "$R" 8080; touch "$R/remoteip_write" "$R/verify_fail"; S0=$(snap "$R")
mig "$R" run engintron --yes >/dev/null 2>&1; RC=$?
ok "فشل بعد كتابة mod_remoteip: التراجع يحذف ملف رعد من Apache أيضًا" '[[ $RC -eq 1 && "$(snap "$R")" == "$S0" && ! -e "$R/etc/apache2/conf.d/raad-remoteip.conf" ]]'

# ── 5) فشل فحص الدومينات بعد التسليم ⇒ تراجع ───────────────────────────────
R="$T/fail-verify"; build_engintron "$R" 8080; S0=$(snap "$R"); touch "$R/verify_fail"
mig "$R" run --yes >/dev/null 2>&1; RC=$?
ok "فشل فحص الدومينات (auto): تراجع كامل" '[[ $RC -eq 1 && "$(snap "$R")" == "$S0" ]]'
ok "فشل فحص الدومينات: Nginx أُعيد تشغيله مرتين (إلى رعد ثم عودة إلى Engintron) بلا reload" '[[ $(grep -c "^systemctl restart nginx$" "$R/calls") -eq 2 ]] && ! grep -q "systemctl reload nginx" "$R/calls"'

# ── 6) Engintron معطَّل (Apache على 80): طريق النمط المعتاد ──────────────────
R="$T/disabled"; build_engintron "$R" 80
mig "$R" run engintron --yes >/dev/null 2>&1; RC=$?
ok "Engintron معطَّل: يستعمل apply_pattern_nginx_apache (لا تسليم)" '[[ $RC -eq 0 ]] && grep -qx apply_nginx_apache "$R/calls" && ! grep -q "^sync enable" "$R/calls"'
R="$T/disabled-fail"; build_engintron "$R" 80; S0=$(snap "$R"); touch "$R/apply_fail"
mig "$R" run engintron --yes >/dev/null 2>&1; RC=$?
ok "Engintron معطَّل + فشل النمط: تراجع كامل" '[[ $RC -eq 1 && "$(snap "$R")" == "$S0" ]]'

# ── 7) العوائق ──────────────────────────────────────────────────────────────
R="$T/none"; build_engintron "$R" 8080; rm -rf "$R/opt/engintron" "$R/var/cpanel/apps/engintron.conf" "$R/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php"
mig "$R" run --yes >/dev/null 2>&1; RC=$?
ok "لا Engintron ولا ea-nginx: يرفض ولا يغيّر شيئًا" '[[ $RC -eq 1 && ! -d "$R/opt/raad/backups" ]]'
R="$T/both"; build_engintron "$R" 8080; mkdir -p "$R/etc/nginx/ea-nginx"
mig "$R" run --yes >/dev/null 2>&1; RC=$?
ok "Engintron و ea-nginx معًا: يرفض" '[[ $RC -eq 1 && ! -d "$R/opt/raad/backups" ]]'
R="$T/lsws"; build_engintron "$R" 8080; mkdir -p "$R/usr/local/lsws/conf"; touch "$R/usr/local/lsws/conf/license.key"
mig "$R" run --yes >/dev/null 2>&1; RC=$?
ok "LiteSpeed Enterprise: يرفض" '[[ $RC -eq 1 && ! -d "$R/opt/raad/backups" ]]'
R="$T/already"; build_engintron "$R" 8080; echo nginx_apache > "$R/opt/raad/data/current_pattern"
mig "$R" run --yes >/dev/null 2>&1; RC=$?
ok "نمط رعد مفعّل أصلًا: يرفض" '[[ $RC -eq 1 && ! -d "$R/opt/raad/backups" ]]'
R="$T/wrong"; build_engintron "$R" 8080
mig "$R" run ea-nginx --yes >/dev/null 2>&1; RC=$?
ok "طلب ea-nginx والمثبّت Engintron: يرفض" '[[ $RC -eq 1 && ! -d "$R/opt/raad/backups" ]]'
mig "$R" restore /etc >/dev/null 2>&1; RC=$?
ok "restore يرفض مسارًا خارج مجلد النسخ" '[[ $RC -eq 1 ]]'

# ── 8) ea-nginx: إزالة لا تمس حزمًا أخرى ───────────────────────────────────
R="$T/ea"; build_engintron "$R" 81
rm -rf "$R/opt/engintron" "$R/var/cpanel/apps/engintron.conf" "$R/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php"
mkdir -p "$R/etc/nginx/ea-nginx"; echo '{}' > "$R/etc/nginx/ea-nginx/settings.json"
cat > "$R/stubs/rpm" <<'EOF'
#!/usr/bin/env bash
case "$*" in
  "-q ea-nginx"|"-q --qf %{VERSION} ea-nginx") echo 1.26.2; exit 0 ;;
  "-qa --qf %{NAME}\n") printf 'ea-nginx\nea-nginx-http2\nea-apache24\n'; exit 0 ;;
  *) exit 1 ;;
esac
EOF
cat > "$R/stubs/dnf" <<EOF
#!/usr/bin/env bash
echo "dnf \$*" >> "$R/calls"
if [[ "\$1" == remove && "\$2" == --assumeno ]]; then
  printf 'Dependencies resolved.\n====\n Package  Arch  Version  Repository  Size\n====\nRemoving:\n ea-nginx  x86_64  1.26.2  @cpanel  2 M\nRemoving dependent packages:\n ea-nginx-http2  x86_64  1.0  @cpanel  1 k\n%s\n\nTransaction Summary\n' "\$(cat "$R/extra_dep" 2>/dev/null)"
  exit 1
fi
# preun الخاص بـ ea-nginx يعيد Apache إلى منافذه الأصلية
if [[ "\$1" == -y && "\$2" == remove ]]; then
  sed -i 's/^apache_port=.*/apache_port=0.0.0.0:80/; s/^apache_ssl_port=.*/apache_ssl_port=0.0.0.0:443/' "$R/var/cpanel/cpanel.config"
fi
exit 0
EOF
chmod +x "$R/stubs/dnf" "$R/stubs/rpm"
D=$(RAAD_DNF="$R/stubs/dnf" mig "$R" detect 2>/dev/null)
ok "detect: المصدر ea-nginx" 'grep -qx "source=ea-nginx" <<< "$D"'
ok "detect: إصدار ea-nginx من rpm" 'grep -qx "ea_nginx_version=1.26.2" <<< "$D"'
echo ' cpanel-perl  x86_64  5.36  @cpanel  9 M' > "$R/extra_dep"
S0=$(snap "$R")
RAAD_DNF="$R/stubs/dnf" mig "$R" run ea-nginx --yes >/dev/null 2>&1; RC=$?
ok "ea-nginx: إزالة تجرّ حزمة غير ea-nginx ⇒ يرفض قبل أي تغيير" '[[ $RC -eq 1 && "$(snap "$R")" == "$S0" ]] && ! grep -q "dnf -y remove" "$R/calls"'
rm -f "$R/extra_dep"; : > "$R/calls"
RAAD_DNF="$R/stubs/dnf" mig "$R" run ea-nginx --yes >/dev/null 2>&1; RC=$?
ok "ea-nginx: يزيل حزم ea-nginx وحدها (لا ea-apache24)" 'grep -qx "dnf -y remove ea-nginx ea-nginx-http2" "$R/calls"'
ok "ea-nginx: إعداده القديم محفوظ (settings.json) ثم تفعيل نمط رعد" '[[ $RC -eq 0 ]] && ls "$R"/opt/raad/backups/migrate-*-ea-nginx/files/ea-settings.json >/dev/null 2>&1 && grep -qx apply_nginx_apache "$R/calls"'
ok "ea-nginx: Apache على 80 و/etc/nginx القديم محفوظ في النسخة" 'grep -qx "apache_port=0.0.0.0:80" "$R/var/cpanel/cpanel.config" && ls -d "$R"/opt/raad/backups/migrate-*-ea-nginx/etc-nginx-leftover/ea-nginx >/dev/null 2>&1'
ok "ea-nginx: ثبّت nginx من nginx.org" 'grep -qx "dnf -y install nginx" "$R/calls"'
# فشل نمط رعد بعد الإزالة ⇒ يعيد ea-nginx وإعداده
R3="$R"; : > "$R3/calls"; rm -rf "$R3/opt/raad/backups"
mkdir -p "$R3/etc/nginx/ea-nginx"; echo '{"x":1}' > "$R3/etc/nginx/ea-nginx/settings.json"
echo apache_only > "$R3/opt/raad/data/current_pattern"
sed -i 's/^apache_port=.*/apache_port=0.0.0.0:81/; s/^apache_ssl_port=.*/apache_ssl_port=0.0.0.0:444/' "$R3/var/cpanel/cpanel.config"
touch "$R3/apply_fail"
RAAD_DNF="$R3/stubs/dnf" mig "$R3" run ea-nginx --yes >/dev/null 2>&1; RC=$?
ok "ea-nginx + فشل نمط رعد: تراجع يعيد تثبيت ea-nginx وإعداده" '[[ $RC -eq 1 ]] && grep -qx "dnf -y install ea-nginx ea-nginx-http2" "$R3/calls" && [[ -f "$R3/etc/nginx/ea-nginx/settings.json" ]] && grep -q "\"result\":\"failed\"" "$R3/opt/raad/data/migration.json"'

echo "DONE"
