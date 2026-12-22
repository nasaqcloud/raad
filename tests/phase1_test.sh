#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/phase1_test.sh — اختبارات سلوكية لإصلاحات 3.1.1 (المرحلة 1)
#  تشغّل السكربتات الحقيقية على نسخة في مجلد مؤقت ببدائل لأدوات النظام: لا root ولا cPanel.
#  يطبع «PASS <الاسم>» أو «FAIL <الاسم>» — يقرؤه tests/test_modules.sh.
# ══════════════════════════════════════════════════════════════════════════════
# المتغيّرات تُقرأ داخل شروط ok بـ eval
# shellcheck disable=SC2034
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1
T=$(mktemp -d); SRV=""
trap '[[ -n "$SRV" ]] && kill "$SRV" 2>/dev/null; rm -rf -- "$T"' EXIT
ok() { if eval "$2"; then echo "PASS $1"; else echo "FAIL $1"; fi; }

cp -r modules dashboard "$T/"; mkdir -p "$T/data" "$T/snap"
export RAAD_INSTALL_DIR="$T" RAAD_SNAPSHOTS_DIR="$T/snap" RAAD_LOG=/dev/null LOGF="$T/calls"
WC="$T/modules/webserver_composer"

# ── التراجع عن تبديل النمط ───────────────────────────────────────────────────
cp "$T/modules/lib/common.sh" "$T/common.orig"
cat >> "$T/modules/lib/common.sh" <<'S'
require_root() { :; }; require_command() { :; }; require_no_proxy_conflict() { :; }; ensure_nginx_installed() { :; }
service_running() { return 0; }
apache_ensure_remoteip() { :; }
cpanel_get_apache_ports() { cat "$RAAD_INSTALL_DIR/ports"; }
cpanel_set_apache_ports() { echo "$1 $2" > "$RAAD_INSTALL_DIR/ports"; echo "ports $1" >> "$LOGF"; }
apache_restart() { echo "apache_restart" >> "$LOGF"; }
apache_service_enable() { :; }
verify_all_domains() { return "${VERIFY_RC:-1}"; }
systemctl() { echo "systemctl $*" >> "$LOGF"; }
S
cat > "$WC/nginx_sync.sh" <<'S'
#!/usr/bin/env bash
echo "sync $1" >> "$LOGF"
case "$1" in
    enable)  [[ "${SYNC_FAIL:-0}" == 0 ]] || exit 1; touch "$RAAD_INSTALL_DIR/raad.conf" ;;
    disable) rm -f "$RAAD_INSTALL_DIR/raad.conf" ;;
esac
S
chmod +x "$WC/nginx_sync.sh"
state() { echo "$1" > "$T/data/current_pattern"; echo "$2" > "$T/ports"; touch "$T/raad.conf"; : > "$LOGF"; }

state nginx_apache "0.0.0.0:8080 0.0.0.0:8443"
bash "$WC/apply_pattern_apache_only.sh" >/dev/null 2>&1; rc=$?
ok "apache_only: دومين فاشل ⇒ التراجع يعيد raad.conf والمزامنة ومنافذ Apache قبل تشغيل Nginx" \
   '[[ $rc -ne 0 && -f "$T/raad.conf" && "$(cat "$T/ports")" == "0.0.0.0:8080 0.0.0.0:8443" && "$(cat "$T/data/current_pattern")" == nginx_apache ]] &&
    [[ "$(grep -n "sync enable" "$LOGF" | cut -d: -f1)" -lt "$(grep -n "systemctl start nginx" "$LOGF" | cut -d: -f1)" ]]'

state nginx_apache "0.0.0.0:8080 0.0.0.0:8443"
SYNC_FAIL=1 bash "$WC/apply_pattern_apache_only.sh" >/dev/null 2>&1
ok "apache_only: تعذّرت إعادة إعداد Nginx ⇒ Apache يبقى على 80/443 ولا يُشغَّل Nginx" \
   '[[ "$(cat "$T/ports")" == "0.0.0.0:80 0.0.0.0:443" && "$(cat "$T/data/current_pattern")" == apache_only ]] && ! grep -q "systemctl start nginx" "$LOGF"'

state nginx_apache "0.0.0.0:8080 0.0.0.0:8443"
VERIFY_RC=0 bash "$WC/apply_pattern_apache_only.sh" >/dev/null 2>&1; rc=$?
ok "apache_only: النجاح يعطّل المزامنة ويسجّل النمط" \
   '[[ $rc -eq 0 && ! -f "$T/raad.conf" && "$(cat "$T/data/current_pattern")" == apache_only ]]'

for f in 0 1; do
    state nginx_apache "0.0.0.0:8080 0.0.0.0:8443"
    SYNC_FAIL=$f bash "$WC/apply_pattern_nginx_apache.sh" >/dev/null 2>&1; rc=$?
    ok "nginx_apache مُعاد تطبيقه وفشل ($([[ $f == 1 ]] && echo التوليد || echo الفحص)) ⇒ المزامنة باقية وNginx يعمل" \
       '[[ $rc -ne 0 && -f "$T/raad.conf" ]] && ! grep -q "sync disable" "$LOGF" && [[ "$(grep "systemctl [a-z]* nginx" "$LOGF" | tail -1)" == "systemctl start nginx" ]]'
done

state apache_only "0.0.0.0:80 0.0.0.0:443"
bash "$WC/apply_pattern_nginx_apache.sh" >/dev/null 2>&1
ok "nginx_apache أول مرة وفشل ⇒ تراجع كامل إلى Apache" \
   '[[ ! -f "$T/raad.conf" && "$(cat "$T/ports")" == "0.0.0.0:80 0.0.0.0:443" && "$(cat "$T/data/current_pattern")" == apache_only ]]'
cp "$T/common.orig" "$T/modules/lib/common.sh"
echo "require_root() { :; }" >> "$T/modules/lib/common.sh"
cp modules/webserver_composer/nginx_sync.sh "$WC/nginx_sync.sh"

# ── MySQL: إعادة التشغيل الثانية بعد فشل الأولى ──────────────────────────────
cat > "$T/sc" <<'S'
#!/usr/bin/env bash
s="$RAAD_INSTALL_DIR/db.up"
case "$1" in
    is-active) [[ "${3:-}" == mariadb && -f "$s" ]] ;;
    restart)   echo "restart $2" >> "$LOGF"; if [[ -f "$RAAD_INSTALL_DIR/bad" ]]; then rm -f "$s"; exit 1; fi; touch "$s" ;;
esac
S
chmod +x "$T/sc"; touch "$T/db.up" "$T/bad"; : > "$LOGF"
RAAD_SYSTEMCTL="$T/sc" bash -c 'source "$1/modules/lib/common.sh"; source "$1/modules/lib/my_cnf.sh"; mc_alive() { [[ -f "$1/db.up" || -f "$RAAD_INSTALL_DIR/db.up" ]]; }
    mc_restart_verified; rm -f "$RAAD_INSTALL_DIR/bad"; mc_restart_verified' _ "$T" >/dev/null 2>&1
ok "MySQL: فشل التشغيل بالإعداد الجديد ⇒ إعادة تشغيل ثانية بعد الاستعادة والقاعدة تعود" \
   '[[ -f "$T/db.up" && "$(grep -c "restart mariadb" "$LOGF")" == 2 ]]'

echo old > "$T/my.cnf"; chmod 0644 "$T/my.cnf"
bash -c 'source "$1/modules/lib/common.sh"; b=$(backup_file "$1/my.cnf" 2>/dev/null); echo new > "$1/my.cnf"; restore_specific_backup "$b" "$1/my.cnf"' _ "$T" >/dev/null 2>&1
ok "استعادة ملف قائم تُبقي صلاحياته (my.cnf بـ 0600 لا يقرؤه MySQL)" \
   '[[ "$(cat "$T/my.cnf")" == old && "$(stat -c %a "$T/my.cnf")" == 644 ]]'

# ── wp-config.php ────────────────────────────────────────────────────────────
me=$(id -un); mkdir -p "$T/w/a" "$T/w/b"
printf '<?php\ndefine("DB_NAME","x");\n/* That'"'"'s all, stop editing! */\nrequire_once ABSPATH . "wp-settings.php";\n' > "$T/w/a/wp-config.php"
echo "SECRET" > "$T/secret"; ln -s "$T/secret" "$T/w/b/wp-config.php"
printf 'a.test: %s==root==main==a.test==%s==1.1.1.1:80\nb.test: %s==root==main==b.test==%s==1.1.1.1:80\n' "$me" "$T/w/a" "$me" "$T/w/b" > "$T/udd"
RAAD_USERDATADOMAINS="$T/udd" bash "$T/modules/security_hardener/apply_baseline.sh" apply --items wp_config > "$T/wp.out" 2>&1
ok "wp-config: الموقع السليم يُعدَّل، والوصلة الرمزية لا يصل محتواها إلى أي نسخة" \
   'grep -q DISALLOW_FILE_EDIT "$T/w/a/wp-config.php" && php -l "$T/w/a/wp-config.php" >/dev/null &&
    [[ "$(cat "$T/secret")" == SECRET && -L "$T/w/b/wp-config.php" ]] && ! grep -rqs SECRET "$T/snap"'
ok "wp-config: النسخة الاحتياطية 0600 وتُبلَّغ للواجهة بالصيغة المتفق عليها" \
   'b=$(sed -nE "s#^@@RAAD_BACKUP@@ ([^ ]+) $T/w/a/wp-config.php\$#\1#p" "$T/wp.out"); [[ -f "$b" && "$(stat -c %a "$b")" == 600 ]] && ! grep -q DISALLOW "$b"'
ok "wp-config: لا فتح للمسار بهوية root (cp/awk/sed/php على \$cfg)" \
   '! grep -vE "^\s*#" modules/security_hardener/apply_baseline.sh | grep -qE "backup_file \"\\\$cfg\"|(awk|sed|-l|cat) .*\"\\\$cfg\" *(>|2>|\\\\|\$)"'

# ── تدوير السرّ وRedis ───────────────────────────────────────────────────────
OLD=OLDSECRET_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
printf 'engine:\n  serve_origin_secret: "%s"\n' "$OLD" > "$T/barq.yaml"
mkdir -p "$T/ud/std/2_4/u/d.test"; echo "SetEnvIf Barq-Proof \"^$OLD\$\"" > "$T/ud/std/2_4/u/d.test/barq.conf"
printf '#!/bin/sh\nexit 0\n' > "$T/sync0"; chmod +x "$T/sync0"; : > "$LOGF"
( export RAAD_BARQ_SYNC="$T/sync0" RAAD_BARQ_YAML="$T/barq.yaml" RAAD_BARQ_SECRET_PREV="$T/prev" RAAD_APACHE_USERDATA="$T/ud"
  # shellcheck source=/dev/null
  source "$T/modules/barq/barq_ctl.sh" status
  systemctl() { echo "systemctl $*" >> "$LOGF"; }; sleep() { :; }
  do_rotate ) >/dev/null 2>&1; rc=$?
ok "rotate-secret: Apache لم يأخذ السرّ الجديد (apply نجح) ⇒ يُلغى التدوير ولا يُعاد تشغيل المحرك" \
   '[[ $rc -ne 0 ]] && grep -qF "\"$OLD\"" "$T/barq.yaml" && ! grep -q "restart barq-engine" "$LOGF" && [[ ! -e "$T/prev" ]]'

redis_sync() { # <القيمة الحالية> → القيمة بعد المزامنة
    printf 'store:\n  redis: "%s"\n' "$1" > "$T/r.yaml"
    bash -c 'source "$1/modules/lib/common.sh"; raad_redis_password() { echo "pé#"; }; barq_sync_redis_url "$1/r.yaml"' _ "$T" >/dev/null 2>&1
    sed -n 's/^  redis: "\(.*\)"$/\1/p' "$T/r.yaml"
}
P='redis://:p%C3%A9%23@127.0.0.1:6379'
ok "Redis: عنوان المدير (socket، منفذ، خادم، مستخدم ACL) لا يُمَس" \
   'for u in unix:///run/valkey.sock redis://127.0.0.1:6380/0 redis://10.0.0.5:6379/2 redis://barq:pw@127.0.0.1:6379/2; do [[ "$(redis_sync "$u")" == "$u" ]] || return 1; done'
ok "Redis: الفارغ والقاعدة 0 ⇒ /2، وقاعدة اختارها المدير تبقى، وكلمة المرور تُرمَّز بايتًا بايتًا" \
   '[[ "$(redis_sync "")" == "$P/2" && "$(redis_sync redis://127.0.0.1:6379/0)" == "$P/2" && "$(redis_sync redis://:x@127.0.0.1:6379/5)" == "$P/5" ]]'

# ── المسح يصل إلى برق ────────────────────────────────────────────────────────
cat > "$T/api.py" <<'PY'
import http.server, sys
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(s):
        b = s.rfile.read(int(s.headers['Content-Length'])).decode()
        ok = s.headers.get('Authorization') == 'Bearer ' + 'T' * 40
        open(sys.argv[1], 'a').write(f"{s.path} {b}\n")
        s.send_response(200 if ok else 401); s.end_headers(); s.wfile.write(b'{}')
    def log_message(s, *a): pass
h = http.server.HTTPServer(('127.0.0.1', 0), H)
open(sys.argv[2], 'w').write(str(h.server_port)); h.serve_forever()
PY
python3 "$T/api.py" "$T/api.log" "$T/port" & SRV=$!
for _ in $(seq 50); do [[ -s "$T/port" ]] && break; sleep 0.1; done
printf 'engine:\n  admin_listen: 127.0.0.1:%s\n  admin_token: "%s"\n' "$(cat "$T/port")" "$(printf 'T%.0s' {1..40})" > "$T/b.yaml"
mkdir -p "$T/ngx"; export RAAD_NGINX_CACHE_DIR="$T/ngx" RAAD_BARQ_YAML="$T/b.yaml" RAAD_WS_STATE="$T/ws.json"
echo '{"barq":{"active":["d.test"]}}' > "$T/ws.json"
cp_php() { php "$T/modules/cache_manager/cache_purge.php" "$@"; }
cp_php url "https://d.test/%D8%A3/" "https://d.test/blog/*" >/dev/null 2>&1; r1=$?
cp_php domain d.test >/dev/null 2>&1; r2=$?; cp_php barq >/dev/null 2>&1; r3=$?
ok "المسح (رابط، بادئة، دومين، الكل) يصل إلى محرك برق" \
   '[[ $r1$r2$r3 == 000 ]] && grep -q "^/purge/url .*https://d.test/%D8%A3/" "$T/api.log" && grep -q "%d8%a3" "$T/api.log" &&
    [[ "$(grep -cxF "/purge/all {\"host\":\"d.test\"}" "$T/api.log")" == 2 ]] && grep -qxF "/purge/all {\"host\":\"www.d.test\"}" "$T/api.log" && grep -qxF "/purge/all {}" "$T/api.log"'
mkdir -p "$T/spool"; : > "$T/api.log"
printf '%s:x:%s:1::/:/bin/sh\n' "$me" "$(id -u)" > "$T/passwd"; printf 'd.test: %s==root==main==d.test==/x==1.1.1.1:80\n' "$me" > "$T/udd2"
echo '{"urls":["https://d.test/a/","https://other.test/a/"],"hosts":["other.test"]}' > "$T/spool/1.json"
RAAD_PURGE_SPOOL="$T/spool" RAAD_USERDATADOMAINS="$T/udd2" RAAD_PURGE_STATE="$T/ps" RAAD_PASSWD="$T/passwd" cp_php spool >/dev/null 2>&1
ok "طلب ووردبريس يصل إلى برق لدومينات صاحبه فقط" \
   'grep -q "https://d.test/a/" "$T/api.log" && ! grep -q "other.test" "$T/api.log"'
kill "$SRV"; wait "$SRV" 2>/dev/null; SRV=""
cp_php barq >/dev/null 2>&1; r1=$?; echo '{"barq":{"active":[]}}' > "$T/ws.json"; cp_php barq >/dev/null 2>&1; r2=$?
RAAD_BARQ_YAML="$T/none" cp_php domain d.test >/dev/null 2>&1; r3=$?
ok "محرك متوقف: خطأ إن كان دومين يمر عليه، ولا خطأ بلا دومين أو بلا برق" '[[ $r1$r2$r3 == 100 ]]'

# ── ملفات Apache لبرق: سطر Include لا يظهر أبدًا ⇒ لا إعادة تحميل كل دورة ─────
S="$T/st/barq-apache"; mkdir -p "$S/std/2_4/u/x.test"; echo r > "$S/std/2_4/u/x.test/barq.conf"
echo "std/2_4/u/x.test/barq.conf" > "$S/manifest.txt"; echo "# لا Include" > "$T/httpd.conf"
printf '#!/bin/sh\nexit 0\n' > "$T/true"; chmod +x "$T/true"
ba() { RAAD_APACHE_USERDATA="$T/ud2" RAAD_HTTPD_CONF="$T/httpd.conf" RAAD_EA_REBUILD="$T/true" RAAD_APACHECTL="$T/true" RAAD_HTTPD_RELOAD="$T/true" \
    bash "$T/modules/barq/barq_apache.sh" "$1" "$T/st" >/dev/null 2>&1; }
ba check; r1=$?; ba apply; r2=$?; ba check; r3=$?
echo changed > "$S/std/2_4/u/x.test/barq.conf"; ba check; r4=$?
ok "barq_apache: Include غائب بعد rebuild ⇒ check يستقر، وتغيّر المحتوى يُكتشف" '[[ $r1$r2$r3$r4 == 1001 ]]'
