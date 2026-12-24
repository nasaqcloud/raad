#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/webserver/run.sh — اختبار طبقة Nginx على Apache و Nginx حقيقيين (Docker)
#
#  هذا هو الاختبار الوحيد الذي يثبت أن رعد لا يعطّل مواقع العملاء: كل تأكيد
#  هنا طلب HTTP فعلي عبر Nginx حقيقي إلى Apache حقيقي بشكل cPanel.
#
#  الاستخدام: bash tests/webserver/run.sh
#  إن كان خادم Docker متوقفاً يُخطّى الاختبار برسالة عربية واضحة وخروج 0.
#
#  ⚠ لا mount ولا unshare ولا chroot لأي مسار حقيقي. المستودع يُضَم للحاوية
#     للقراءة فقط (:ro)، وكل ما يُحذف مسار ثابت تحت مجلد mktemp -d.
# ══════════════════════════════════════════════════════════════════════════════
# متغيّرات تُقرأ داخل شروط check() عبر eval — لا يراها shellcheck
# shellcheck disable=SC2034
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
# shellcheck source=tests/webserver/lib.sh
source "$HERE/lib.sh"

require_single_instance
require_docker_or_skip
if ! detect_compose; then
    skip "لا docker compose ولا docker-compose — تُخطّى اختبارات الحاويات"
    summary
    exit 0
fi

WORK="$(mktemp -d "${TMPDIR:-/tmp}/raad-ws-test.XXXXXX")"
export RAAD_REPO="$REPO"
export RAAD_TEST_FIXTURES="$HERE/fixtures"
export RAAD_TEST_WORK="$WORK"

NGX=10.77.0.20          # عنوان حاوية Nginx على الشبكة المشتركة
APACHE_SHARED=10.77.0.10
APACHE_DEDICATED=10.77.1.10

cleanup() {
    "${COMPOSE[@]}" -f "$HERE/docker-compose.yml" down -v --remove-orphans >/dev/null 2>&1 || true
    # مسار ثابت من mktemp -d فقط — لا توسيع متغيّرات غير محدودة
    [[ -n "${WORK:-}" && "$WORK" == /tmp/raad-ws-test.* ]] && rm -rf "$WORK"
    [[ -n "${WORK:-}" && "$WORK" == "${TMPDIR:-/tmp}"/raad-ws-test.* ]] && rm -rf "$WORK"
}
trap cleanup EXIT

section "0) تهيئة البيئة: شهادات بشكل cPanel + تشغيل الحاويات"
make_certs "$WORK/certs" alpha.test beta.test
check "شهادة alpha.test (ملف combined بشكل cPanel)" '[[ -s "$WORK/certs/alpha.test/combined" ]]'
check "شهادة beta.test" '[[ -s "$WORK/certs/beta.test/combined" ]]'
check "شهادة اسم السيرفر mycpanel.pem" '[[ -s "$WORK/certs/hostname/mycpanel.pem" ]]'
check "شهادة تالفة (بلا مفتاح) لاختبار التخطي بتحذير" \
    '[[ -s "$WORK/certs/badcert.test/combined" ]] && ! grep -q "PRIVATE KEY" "$WORK/certs/badcert.test/combined"'

echo "  … بناء وتشغيل الحاويات (قد يأخذ دقيقة في أول مرة)"
if ! LAST_OUT=$("${COMPOSE[@]}" -f "$HERE/docker-compose.yml" up -d --build 2>&1); then
    fail "فشل تشغيل الحاويات"
    echo "$LAST_OUT" | tail -25 | sed 's/^/        /'
    summary
    exit 1
fi
pass "الحاويات تعمل (apache + nginx + client)"

dex()  { docker exec raad-test-nginx bash -c "$1"; }
dapa() { docker exec raad-test-apache bash -c "$1"; }
dcli() { docker exec raad-test-client bash -c "$1"; }

# ── تجهيز /opt/raad داخل الحاوية من المستودع المضموم للقراءة فقط ──────────────
dex 'rm -rf /opt/raad && mkdir -p /opt/raad && cp -a /opt/raad-src/. /opt/raad/ &&
     mkdir -p /opt/raad/data /opt/raad/snapshots /opt/raad/config /etc/ssl/raad &&
     chmod 700 /opt/raad/data /opt/raad/snapshots' >/dev/null 2>&1
cat > "$WORK/raad-env.sh" <<'ENVSH'
export RAAD_INSTALL_DIR=/opt/raad
export RAAD_DATA_DIR=/opt/raad/data
export RAAD_SNAPSHOTS_DIR=/opt/raad/snapshots
export RAAD_LOG=/var/log/raad.log
export RAAD_HTTPD_CONF=/raad-fixtures/httpd.conf
export RAAD_CPANEL_CONFIG=/raad-fixtures/cpanel.config
export RAAD_MAINIP_FILE=/raad-fixtures/mainip
export RAAD_MEMINFO=/raad-fixtures/meminfo
export RAAD_USERDATADOMAINS=/raad-fixtures/userdatadomains
export RAAD_HOSTNAME_PEM_DIR=/var/cpanel/ssl/apache_tls/hostname
export RAAD_SSL_DIR=/etc/ssl/raad
export RAAD_NGINX_DIR=/etc/nginx
export RAAD_NGINX_CACHE_DIR=/var/cache/nginx
export RAAD_EMPTY_ROOT=/var/lib/raad/empty
export RAAD_IPV6=0
ENVSH
docker cp "$WORK/raad-env.sh" raad-test-nginx:/raad-env.sh >/dev/null
docker cp "$HERE/fixtures/bot_db.php" raad-test-nginx:/bot_db.php >/dev/null
dex 'echo nginx_apache > /opt/raad/data/current_pattern' >/dev/null

SYNC='source /raad-env.sh; bash /opt/raad/modules/webserver_composer/nginx_sync.sh'
GEN='source /raad-env.sh; php /opt/raad/modules/webserver_composer/nginx_sync.php'

# settings <json> — يكتب config/webserver.json داخل الحاوية
settings() { echo "$1" > "$WORK/webserver.json"; docker cp "$WORK/webserver.json" raad-test-nginx:/opt/raad/config/webserver.json >/dev/null; }
DEFAULTS='{"cache_size_mb":512,"client_max_body_mb":256,"worker_connections":4096}'

# botdb <init|enable <slug>|disable <slug>|clear|dump> — صفوف bot_* في current_config
# (المولّد يقرؤها في نمط auto عبر RAAD_METRICS_DB الذي يصدّره nginx_sync.sh)
botdb() { dex "php /bot_db.php $*"; }

# sync_env <K=V> <mode> — apply بمتغيّر بيئة إضافي (لبوابة ملف الحظر المفقود)
sync_env() {
    LAST_OUT=$(docker exec -e "$1" raad-test-nginx bash -c "$SYNC $2" 2>&1)
    SYNC_RC=$?
    return 0
}

# sync <mode> — يشغّل nginx_sync.sh ويحفظ المخرجات ورمز الخروج
sync() { LAST_OUT=$(dex "$SYNC $1" 2>&1); SYNC_RC=$?; return 0; }

# ── مساعدات HTTP ──────────────────────────────────────────────────────────────
REQ_N=0
RESP=""
# http <host> <path> [curl args…] — كل طلب بمعامل فريد كي لا يخدعنا كاش Nginx
# (المفتاح يضم $request_uri) عند عدّ أسطر سجل Apache.
http() {
    local host="$1" path="$2"; shift 2
    REQ_N=$((REQ_N+1))
    local sep='?'; [[ "$path" == *'?'* ]] && sep='&'
    RESP=$(dcli "curl -s -i --max-time 10 -H 'Host: ${host}' $* 'http://${NGX}${path}${sep}rn=${REQ_N}'" 2>&1)
}
# httpx <host> <path> [curl args…] — نفس المسار بلا كسر كاش (لاختبارات HIT)
httpx() {
    local host="$1" path="$2"; shift 2
    RESP=$(dcli "curl -s -i --max-time 10 -H 'Host: ${host}' $* 'http://${NGX}${path}'" 2>&1)
}
# https <host> <path> [curl args…] — SNI حقيقي بلا DNS (--resolve)
https() {
    local host="$1" path="$2"; shift 2
    RESP=$(dcli "curl -sk -i --max-time 10 --resolve '${host}:443:${NGX}' $* 'https://${host}${path}'" 2>&1)
}
code() { head -1 <<< "$RESP" | awk '{print $2}'; }
hdr()  { sed -n '1,/^\r\{0,1\}$/p' <<< "$RESP" | grep -i "^$1:" | head -1 | sed 's/^[^:]*: *//' | tr -d '\r'; }
body() { sed -n '/^\r\{0,1\}$/,$p' <<< "$RESP" | tail -n +2; }
alog() { dapa 'wc -l < /var/log/apache-raad.log' 2>/dev/null | tr -d ' \r'; }

# ══════════════════════════════════════════════════════════════════════════════
section "1) Apache الأساس: يعمل بشكل cPanel على 8080/8443 وسجله يُعدّ"
# ══════════════════════════════════════════════════════════════════════════════
A0=$(dcli "curl -s -o /dev/null -w '%{http_code}' --max-time 10 -H 'Host: alpha.test' http://${APACHE_SHARED}:8080/")
check "Apache يجيب مباشرة على ${APACHE_SHARED}:8080 (رمز ${A0})" '[[ "$A0" == 200 ]]'
B0=$(dcli "curl -s --max-time 10 -H 'Host: beta.test' http://${APACHE_DEDICATED}:8080/ -o /dev/null -w '%{http_code}'")
check "Apache يجيب على IP الخاص ${APACHE_DEDICATED}:8080 (رمز ${B0})" '[[ "$B0" == 200 ]]'
L1=$(alog); dcli "curl -s -o /dev/null --max-time 10 -H 'Host: alpha.test' http://${APACHE_SHARED}:8080/" >/dev/null; L2=$(alog)
check "سجل Apache يزيد سطراً لكل طلب يصل إليه (${L1} → ${L2})" '[[ $((L2-L1)) -eq 1 ]]'
check "لا دومين اختبار في /etc/hosts للعميل (لا DNS في أي تأكيد لاحق)" \
    '! dcli "grep -qE \"alpha.test|beta.test\" /etc/hosts"'

# ══════════════════════════════════════════════════════════════════════════════
section "2) التوليد و nginx -t و idempotency و state/fingerprint"
# ══════════════════════════════════════════════════════════════════════════════
settings "$DEFAULTS"
sync apply
check "nginx_sync.sh apply ينجح (rc=${SYNC_RC})" '[[ $SYNC_RC -eq 0 ]]'
check "apply يطبع ملخّص الدومينات" 'grep -q "دومين HTTP" <<< "$LAST_OUT"'
LAST_OUT=$(dex 'nginx -t' 2>&1); T_RC=$?
check "nginx -t ينجح على الإعداد المولَّد" '[[ $T_RC -eq 0 ]]'
for f in nginx.conf raad/http.conf raad/proxy_common.conf raad/proxy_dynamic.conf \
         raad/proxy_static.conf raad/locations.conf raad/ssl_common.conf \
         raad/backends.map raad/ssl_hosts.map raad/docroots.map raad/xmlrpc_absent.map conf.d/raad.conf; do
    check "ملف مُدار مكتوب: /etc/nginx/$f" "dex '[[ -f /etc/nginx/$f ]]'"
done
check "custom_rules.conf أُنشئ من القالب" 'dex "[[ -f /etc/nginx/raad/custom_rules.conf ]]"'
check "cloudflare.conf منسوخ" 'dex "[[ -f /etc/nginx/raad/cloudflare.conf ]]"'

# apply يشغّل Nginx بنفسه: النمط مفعّل والخدمة كانت متوقفة (فرع svc start nginx)
sleep 1
check "apply شغّل Nginx بنفسه (النمط مفعّل والخدمة كانت متوقفة)" 'dex "[[ -s /run/nginx.pid ]]"'
check "Nginx يستمع على 80 ويجيب 200" \
    'dcli "curl -s -o /dev/null -w \"%{http_code}\" --max-time 10 -H \"Host: alpha.test\" http://'"$NGX"'/" | grep -qx 200'

sync apply
check "apply ثانٍ: لا تغيير (idempotent)" '[[ $SYNC_RC -eq 0 ]] && grep -q "مطابق — لا تغيير" <<< "$LAST_OUT"'
sync apply
check "apply ثالث: ما زال بلا تغيير" 'grep -q "مطابق — لا تغيير" <<< "$LAST_OUT"'

STATE=$(dex "$SYNC status" 2>/dev/null)
S="$STATE"; export S
S_GET() { php -r '$j=json_decode(getenv("S"),true)?:[];echo is_scalar($j[getenv("K")]??"")?($j[getenv("K")]??""):json_encode($j[getenv("K")]);'; }
check "status يعيد JSON صالحاً" "php -r 'json_decode(getenv(\"S\"),true,8,JSON_THROW_ON_ERROR);' 2>/dev/null"
check "state: result = ok" '[[ "$(K=result S_GET)" == ok ]]'
check "state: pattern_active = true" '[[ "$(K=pattern_active S_GET)" == 1 ]]'
check "state: nginx_version غير فارغ ($(K=nginx_version S_GET))" '[[ -n "$(K=nginx_version S_GET)" ]]'
HH=$(K=http_hosts S_GET); HV=$(K=https_vhosts S_GET)
check "state: http_hosts = ${HH} (كل أسماء vhosts على 8080/8443)" '[[ "$HH" -ge 10 ]]'
check "state: https_vhosts = ${HV} (alpha + beta + shared-cert)" '[[ "$HV" -ge 2 ]]'
check "state: static_files = proxy (الافتراضي)" '[[ "$(K=static_files S_GET)" == proxy ]]'
FP=$(dex "$GEN fingerprint" 2>/dev/null | tr -d '\r\n ')
check "fingerprint غير فارغ ويطابق cert_fingerprint في state" \
    '[[ -n "$FP" && "$FP" == "$(K=cert_fingerprint S_GET)" ]]'
FP2=$(dex "$GEN fingerprint" 2>/dev/null | tr -d '\r\n ')
check "fingerprint مستقرّ بين نداءين" '[[ "$FP" == "$FP2" ]]'
check "المولّد لا يترك أي resolver (لا DNS إطلاقاً)" \
    '! dex "grep -rqE \"^[[:space:]]*resolver \" /etc/nginx/raad /etc/nginx/conf.d/raad.conf /etc/nginx/nginx.conf"'
check "شهادة badcert.test غير موجودة في الإعداد (تُخطّى بتحذير)" \
    '! dex "grep -q badcert.test /etc/nginx/conf.d/raad.conf"'

# ══════════════════════════════════════════════════════════════════════════════
section "3) التوجيه بلا DNS: catch-all على 80 و backends.map لكل IP حساب"
# ══════════════════════════════════════════════════════════════════════════════
BMAP=$(dex 'cat /etc/nginx/raad/backends.map')
check "backends.map: alpha.test → ${APACHE_SHARED}" "grep -qx 'alpha.test ${APACHE_SHARED};' <<< \"\$BMAP\""
check "backends.map: www.alpha.test و mail.alpha.test و parked-alias.test" \
    "grep -qx 'www.alpha.test ${APACHE_SHARED};' <<< \"\$BMAP\" && grep -qx 'mail.alpha.test ${APACHE_SHARED};' <<< \"\$BMAP\" && grep -qx 'parked-alias.test ${APACHE_SHARED};' <<< \"\$BMAP\""
check "backends.map: beta.test → ${APACHE_DEDICATED} (IP خاص لا IP السيرفر)" \
    "grep -qx 'beta.test ${APACHE_DEDICATED};' <<< \"\$BMAP\""
check "conf.d/raad.conf: خادم واحد فقط بـ listen 80 default_server" \
    '[[ $(dex "grep -c \"listen 80 default_server\" /etc/nginx/conf.d/raad.conf") -eq 1 ]]'

http alpha.test /
check "alpha.test → 200 من vhost alpha" '[[ "$(code)" == 200 ]] && [[ "$(hdr X-Apache-Vhost)" == alpha ]]'
check "alpha.test: المحتوى من جذر alpha" 'grep -q ALPHA-HOME <<< "$(body)"'
http beta.test /
check "beta.test → vhost beta (أي: وُجِّه إلى ${APACHE_DEDICATED} لا ${APACHE_SHARED})" \
    '[[ "$(code)" == 200 ]] && [[ "$(hdr X-Apache-Vhost)" == beta ]]'
check "beta.test: المحتوى من جذر beta" 'grep -q BETA-HOME <<< "$(body)"'
http www.beta.test /
check "www.beta.test (alias) → vhost beta" '[[ "$(hdr X-Apache-Vhost)" == beta ]]'
http nossl.test /
check "nossl.test → vhost nossl" '[[ "$(hdr X-Apache-Vhost)" == nossl ]]'
http parked-alias.test /
check "parked-alias.test (دومين مُركَن) → vhost alpha" '[[ "$(hdr X-Apache-Vhost)" == alpha ]]'
http never-synced.test /
check "دومين غير معروف → catch-all إلى IP السيرفر لا 404 (رمز $(code))" \
    '[[ "$(code)" == 200 ]] && [[ "$(hdr X-Apache-Vhost)" == default ]]'
http alpha.test /
check "X-Real-IP المُرسَل إلى Apache هو IP العميل الحقيقي (10.77.0.30)" \
    '[[ "$(hdr X-Apache-RealIp)" == 10.77.0.30 ]]'
check "Apache يرى IP العميل بعد mod_remoteip لا IP Nginx" \
    '[[ "$(hdr X-Apache-Client)" == 10.77.0.30 ]]'
check "X-Server-Powered-By: Raad (nasaqcloud.com)" \
    '[[ "$(hdr X-Server-Powered-By)" == "Raad (nasaqcloud.com)" ]]'
http alpha.test /nginx_status
check "‎/nginx_status ممنوع من الخارج (allow 127.0.0.1)" '[[ "$(code)" == 403 ]]'

# ══════════════════════════════════════════════════════════════════════════════
section "4) HTTPS: vhost لكل دومين، SNI إلى Apache:8443"
# ══════════════════════════════════════════════════════════════════════════════
check "ssl_hosts.map يحتوي alpha.test و beta.test" \
    'dex "grep -qx \"alpha.test 1;\" /etc/nginx/raad/ssl_hosts.map" && dex "grep -qx \"beta.test 1;\" /etc/nginx/raad/ssl_hosts.map"'
check "خادم HTTPS افتراضي واحد (شهادة اسم السيرفر)" \
    '[[ $(dex "grep -c \"listen 443 ssl.*default_server\" /etc/nginx/conf.d/raad.conf") -ge 1 ]]'
https alpha.test /
check "https://alpha.test → 200 عبر SNI (لا DNS: --resolve)" '[[ "$(code)" == 200 ]]'
check "Apache يرى الاتصال HTTPS (proxy إلى 8443 لا 8080)" '[[ "$(hdr X-Apache-Https)" == on ]]'
check "https alpha.test → vhost alpha الصحيح" '[[ "$(hdr X-Apache-Vhost)" == alpha ]]'
https beta.test /
check "https://beta.test → vhost beta على IP الخاص" \
    '[[ "$(code)" == 200 ]] && [[ "$(hdr X-Apache-Vhost)" == beta ]] && [[ "$(hdr X-Apache-Https)" == on ]]'
https shared-cert.test /
check "https://shared-cert.test (يشارك شهادة alpha) → 200" '[[ "$(code)" == 200 ]]'
https www.alpha.test /
check "https://www.alpha.test → vhost alpha" '[[ "$(hdr X-Apache-Vhost)" == alpha ]]'
CERT_CN=$(dcli "echo | openssl s_client -connect ${NGX}:443 -servername alpha.test 2>/dev/null | openssl x509 -noout -subject 2>/dev/null")
check "المصافحة تُقدّم شهادة alpha.test لاسم alpha.test" '[[ "$CERT_CN" == *alpha.test* ]]'
CERT_DEF=$(dcli "echo | openssl s_client -connect ${NGX}:443 -servername nossl.test 2>/dev/null | openssl x509 -noout -subject 2>/dev/null")
check "اسم بلا شهادة → الخادم الافتراضي بشهادة اسم السيرفر (لا انهيار)" \
    '[[ "$CERT_DEF" == *server.test* ]]'

# ══════════════════════════════════════════════════════════════════════════════
section "5) الكاش: لا يُخزَّن أي رد خاص، و X-Raad-Cache يعكس الحالة"
# ══════════════════════════════════════════════════════════════════════════════
httpx alpha.test /cacheable.html
C1=$(hdr X-Raad-Cache)
httpx alpha.test /cacheable.html
C2=$(hdr X-Raad-Cache)
check "صفحة عادية: MISS ثم HIT (${C1} → ${C2})" '[[ "$C1" == MISS && "$C2" == HIT ]]'
httpx alpha.test /set-cookie/
S1=$(hdr X-Raad-Cache); httpx alpha.test /set-cookie/; S2=$(hdr X-Raad-Cache)
check "رد فيه Set-Cookie لا يُخزَّن أبداً (${S1} → ${S2})" \
    '[[ -n "$(hdr Set-Cookie)" && "$S2" != HIT ]]'
httpx alpha.test /private-cc/
P1=$(hdr X-Raad-Cache); httpx alpha.test /private-cc/; P2=$(hdr X-Raad-Cache)
check "رد Cache-Control: private لا يُخزَّن (${P1} → ${P2})" '[[ "$P2" != HIT ]]'
httpx alpha.test /nostore-cc/
N1=$(hdr X-Raad-Cache); httpx alpha.test /nostore-cc/; N2=$(hdr X-Raad-Cache)
check "رد Cache-Control: no-store لا يُخزَّن (${N1} → ${N2})" '[[ "$N2" != HIT ]]'
httpx alpha.test /cacheable.html "-H 'Authorization: Basic cmFhZDpyYWFk'"
check "طلب فيه Authorization → BYPASS (لا يقرأ ولا يكتب الكاش)" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
httpx alpha.test /wp-admin/
check "‎/wp-admin → BYPASS" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
httpx alpha.test /wp-login.php
check "‎/wp-login.php → BYPASS (مع حد المحاولات)" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
httpx alpha.test / "-H 'Cookie: wordpress_logged_in_abc=1'"
check "كوكي تسجيل دخول ووردبريس → BYPASS" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
httpx alpha.test / "-H 'Cookie: woocommerce_items_in_cart=1'"
check "كوكي سلة WooCommerce → BYPASS" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
httpx alpha.test / "-H 'Cookie: wordpress_test_cookie=WP+Cookie+check'"
check "كوكي wordpress_test_cookie (زائر غير مسجَّل) لا يُعطِّل الكاش" \
    '[[ "$(hdr X-Raad-Cache)" != BYPASS ]]'
httpx cpanel.alpha.test /
check "نطاق خدمات cPanel لا يُكاش أبداً (BYPASS)" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
httpx alpha.test /style.css
SC1=$(hdr X-Raad-Cache); httpx alpha.test /style.css; SC2=$(hdr X-Raad-Cache)
check "ملف ثابت عبر Apache: MISS ثم HIT في كاش الملفات الثابتة (${SC1} → ${SC2})" \
    '[[ "$SC1" == MISS && "$SC2" == HIT ]]'
httpx alpha.test /style.css "-H 'Authorization: Basic cmFhZDpyYWFk'"
check "ملف ثابت بطلب مصادقة (مجلد محمي) → BYPASS" '[[ "$(hdr X-Raad-Cache)" == BYPASS ]]'
POST=$(dcli "curl -s -i --max-time 10 -X POST -H 'Host: alpha.test' 'http://${NGX}/cacheable.html'")
check "‎POST لا يُخزَّن (proxy_cache_methods GET HEAD)" \
    '! grep -qi "^X-Raad-Cache: HIT" <<< "$POST"'
check "لا proxy_ignore_headers تتجاهل Set-Cookie في الإعداد المولَّد" \
    '! dex "grep -rn proxy_ignore_headers /etc/nginx/raad/" | grep -qi set-cookie'

# ══════════════════════════════════════════════════════════════════════════════
section "6) ACME: /.well-known/acme-challenge لا يُحجب ولا يُحوَّل في أي نمط"
# ══════════════════════════════════════════════════════════════════════════════
acme_ok() {
    local label="$1"
    http alpha.test /.well-known/acme-challenge/raad-token
    check "ACME سليم — ${label} (رمز $(code))" \
        '[[ "$(code)" == 200 ]] && grep -q raad-acme-token-value <<< "$(body)"'
}
acme_ok "الإعداد الافتراضي"
for mode in serve strict; do
    settings "${DEFAULTS%\}}, \"static_files\":\"$mode\"}"
    sync apply; acme_ok "static_files=$mode"
done
# bot_protection صار ثلاثي الحالة (auto|on|off) — "on" تجاوز صريح يُدرِج الملف
settings "${DEFAULTS%\}}, \"force_https\":true, \"hsts\":true, \"block_xmlrpc\":true, \"bot_protection\":\"on\"}"
sync apply
check "apply ينجح مع force_https + hsts + block_xmlrpc + bot_protection" '[[ $SYNC_RC -eq 0 ]]'
acme_ok "force_https + hsts مفعّلان (لا 301 على ACME)"
check "ACME لا يُحوَّل 301 مع force_https" '[[ "$(code)" != 301 ]]'
http alpha.test /
check "force_https: دومين له شهادة يُحوَّل 301 إلى https" \
    '[[ "$(code)" == 301 ]] && [[ "$(hdr Location)" == https://alpha.test/* ]]'
http nossl.test /
check "force_https: دومين بلا شهادة لا يُحوَّل (لا كسر موقع)" '[[ "$(code)" == 200 ]]'
https alpha.test /
check "hsts: ترويسة Strict-Transport-Security على HTTPS" \
    '[[ "$(hdr Strict-Transport-Security)" == max-age=31536000 ]]'
# الحظر وحماية البوتات بلا force_https: التحويل 301 يسبق كل location فيحجب النتيجة
settings "${DEFAULTS%\}}, \"block_xmlrpc\":true, \"bot_protection\":\"on\"}"
sync apply
http alpha.test /xmlrpc.php
check "block_xmlrpc: /xmlrpc.php → 403" '[[ "$(code)" == 403 ]]'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "bot_protection: زاحف مستنزف → 403" '[[ "$(code)" == 403 ]]'
http alpha.test / "-H 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/128.0'"
check "bot_protection: متصفح عادي لا يُحجب" '[[ "$(code)" == 200 ]]'
http alpha.test /.well-known/acme-challenge/raad-token "-H 'User-Agent: Bytespider'"
# لم يكن هذا التأكيد يقبل 403 عن قصد بل عن عجز: «if» على مستوى server كان يحجب
# ACME فعلاً لأي UA محظور. صار الاستثناء بنيوياً (خريطة $raad_ua) فصار 200 إلزامياً.
check "bot_protection وACME: التحقق لا يُحجب أبداً (AutoSSL لا تتوقف) — رمز $(code)" \
    '[[ "$(code)" == 200 ]] && grep -q raad-acme-token-value <<< "$(body)"'
settings "$DEFAULTS"; sync apply
http alpha.test /xmlrpc.php
check "block_xmlrpc معطّل افتراضياً: /xmlrpc.php يعود لـ Apache" \
    '[[ "$(code)" == 200 && -n "$(hdr X-Apache-Vhost)" ]]'

# ══════════════════════════════════════════════════════════════════════════════
section "7) WebSocket و Cloudflare real_ip"
# ══════════════════════════════════════════════════════════════════════════════
http alpha.test / "-H 'Upgrade: websocket' -H 'Connection: Upgrade'"
check "ترقية WebSocket تمر إلى Apache كما هي" '[[ "$(hdr X-Apache-Upgrade)" == websocket ]]'
http alpha.test /
check "طلب عادي: لا ترويسة Upgrade مُختلقة" '[[ -z "$(hdr X-Apache-Upgrade)" || "$(hdr X-Apache-Upgrade)" == "(null)" ]]'
CF=$(dex 'cat /etc/nginx/raad/cloudflare.conf')
check "cloudflare.conf: real_ip_header CF-Connecting-IP" \
    'grep -qx "real_ip_header CF-Connecting-IP;" <<< "$CF"'
check "cloudflare.conf: set_real_ip_from لنطاقات Cloudflare فقط (≥ 20 نطاقاً)" \
    '[[ $(grep -c "^set_real_ip_from " <<< "$CF") -ge 20 ]]'
check "cloudflare.conf مُضمَّن في http.conf" \
    'dex "grep -q raad/cloudflare.conf /etc/nginx/raad/http.conf"'
http alpha.test / "-H 'CF-Connecting-IP: 203.0.113.9'"
check "CF-Connecting-IP من مصدر غير موثوق يُتجاهل (لا انتحال IP)" \
    '[[ "$(hdr X-Apache-Client)" == 10.77.0.30 ]]'
# real_ip الفعلي: نفس التوجيهات لكن بنطاق شبكة الاختبار — عبر custom_rules.conf
dex 'printf "set_real_ip_from 10.77.0.0/16;\nreal_ip_header CF-Connecting-IP;\n" > /etc/nginx/raad/custom_rules.conf' >/dev/null
# custom_rules.conf ليس من MANAGED_FILES، فـ apply يقول «لا تغيير» ولا يُعيد التحميل
dex 'nginx -t && nginx -s reload' >/dev/null 2>&1; sleep 1
http alpha.test / "-H 'CF-Connecting-IP: 203.0.113.9'"
check "real_ip من مصدر موثوق: Apache يرى 203.0.113.9 (آلية Cloudflare تعمل)" \
    '[[ "$(hdr X-Apache-Client)" == 203.0.113.9 ]]'
check "X-Real-IP المُرسَل إلى Apache هو IP الزائر الحقيقي" \
    '[[ "$(hdr X-Apache-RealIp)" == 203.0.113.9 ]]'
dex 'cp /opt/raad/templates/nginx/custom_rules.conf /etc/nginx/raad/custom_rules.conf' >/dev/null
dex 'nginx -t && nginx -s reload' >/dev/null 2>&1; sleep 1

# ══════════════════════════════════════════════════════════════════════════════
section "8) التراجع: custom_rules.conf معطوب لا يُسقط Nginx أبداً"
# ══════════════════════════════════════════════════════════════════════════════
GOOD_CONF=$(dex 'cat /etc/nginx/conf.d/raad.conf | md5sum')
dex 'printf "raad_this_is_not_a_valid_directive;\n" > /etc/nginx/raad/custom_rules.conf' >/dev/null
# تغيير إعداد كي لا يكون apply «بلا تغيير» فيتخطى nginx -t
settings "${DEFAULTS%\}}, \"gzip_level\":7}"
sync apply
check "apply يفشل بسبب قاعدة معطوبة (rc=${SYNC_RC} ≠ 0)" '[[ $SYNC_RC -ne 0 ]]'
check "الرسالة تقول إنه استعاد آخر إعداد سليم" \
    'grep -q "استعادة آخر إعداد سليم" <<< "$LAST_OUT"'
check "Nginx لم يسقط: ما زال يجيب 200 على alpha.test" \
    'dcli "curl -s -o /dev/null -w \"%{http_code}\" --max-time 10 -H \"Host: alpha.test\" http://'"$NGX"'/" | grep -qx 200'
check "Nginx ما زال يقدّم آخر إعداد سليم (gzip_level لم يُطبَّق)" \
    '[[ "$(dex "cat /etc/nginx/conf.d/raad.conf | md5sum")" == "$GOOD_CONF" ]]'
check "ملفات /etc/nginx المُدارة أُعيدت لآخر نسخة سليمة" \
    '! dex "grep -q gzip_comp_level.*7 /etc/nginx/nginx.conf"'
S=$(dex "$SYNC status"); export S
check "state: result = error مع نص الخطأ" \
    '[[ "$(K=result S_GET)" == error && -n "$(K=error S_GET)" ]]'
check "state: القيم الفعلية لآخر توليد ناجح تبقى معروضة" '[[ -n "$(K=effective S_GET)" ]]'
dex 'cp /opt/raad/templates/nginx/custom_rules.conf /etc/nginx/raad/custom_rules.conf' >/dev/null
sync apply
check "بعد إصلاح القاعدة: apply ينجح والتعافي كامل (rc=${SYNC_RC})" '[[ $SYNC_RC -eq 0 ]]'
check "gzip_level=7 طُبِّق الآن" 'dex "grep -q \"gzip_comp_level   7\" /etc/nginx/nginx.conf"'
http alpha.test /
check "الموقع يعمل بعد التعافي" '[[ "$(code)" == 200 ]] && [[ "$(hdr X-Apache-Vhost)" == alpha ]]'
S=$(dex "$SYNC status"); export S
check "state رجع إلى ok" '[[ "$(K=result S_GET)" == ok ]]'
settings "$DEFAULTS"; sync apply

# ══════════════════════════════════════════════════════════════════════════════
section "9) static_files: proxy مطابق للافتراضي بايتاً ببايت"
# ══════════════════════════════════════════════════════════════════════════════
dex "$GEN generate /tmp/g_default >/tmp/g_default.json" >/dev/null 2>&1
settings "${DEFAULTS%\}}, \"static_files\":\"proxy\"}"
dex "$GEN generate /tmp/g_proxy >/tmp/g_proxy.json" >/dev/null 2>&1
# نعيد الافتراضي قبل التوليد الأول: الترتيب يهم لأن الإعدادات ملف واحد
settings "$DEFAULTS"
dex "$GEN generate /tmp/g_default2 >/tmp/g_default2.json" >/dev/null 2>&1
LAST_OUT=$(dex 'diff -r /tmp/g_default2 /tmp/g_proxy' 2>&1); D_RC=$?
check "static_files=proxy ⇒ مخرجات مطابقة تماماً لغياب الإعداد" '[[ $D_RC -eq 0 ]]'
check "الوضع الافتراضي لا يُضمّن docroots.map (لا تغيير سلوك بعد التحديث)" \
    '! dex "grep -q raad_docroot /tmp/g_default2/raad/http.conf"'
check "docroots.map تُكتب مع ذلك في كل الأنماط (ثبات الملفات المُدارة)" \
    'dex "[[ -f /tmp/g_default2/raad/docroots.map ]]"'
for m in serve strict; do
    settings "${DEFAULTS%\}}, \"static_files\":\"$m\"}"
    dex "$GEN generate /tmp/g_$m >/tmp/g_$m.json" >/dev/null 2>&1
    check "${m}: docroots.map مُضمَّنة عبر map \$raad_docroot" \
        "dex 'grep -q raad_docroot /tmp/g_$m/raad/http.conf'"
    check "${m}: خريطة \$raad_docroot_known موجودة (strict لا يرد 404 لدومين مجهول)" \
        "dex 'grep -q raad_docroot_known /tmp/g_$m/raad/http.conf'"
done
DMAP=$(dex 'cat /etc/nginx/raad/docroots.map' 2>/dev/null || true)
settings "${DEFAULTS%\}}, \"static_files\":\"serve\"}"; sync apply
DMAP=$(dex 'cat /etc/nginx/raad/docroots.map')
check "docroots.map: alpha.test → /home/alpha/public_html" \
    'grep -qx "alpha.test /home/alpha/public_html;" <<< "$DMAP"'
check "docroots.map: beta.test → /home/beta/public_html" \
    'grep -qx "beta.test /home/beta/public_html;" <<< "$DMAP"'
check "docroots.map: nomap.test مُستثنى (جذره خارج /home)" \
    '! grep -q "^nomap.test " <<< "$DMAP"'
check "docroots.map: نطاقات خدمات cPanel مُستثناة" \
    '! grep -qE "^(cpanel|webmail|whm)" <<< "$DMAP"'
S=$(dex "$SYNC status"); export S
check "state: docroots_skipped يشرح سبب استثناء nomap.test" \
    '[[ "$(K=docroots_skipped S_GET)" == *nomap.test* ]]'

# ══════════════════════════════════════════════════════════════════════════════
section "10) static_files: الأنماط الثلاثة بعدّ أسطر سجل Apache"
# ══════════════════════════════════════════════════════════════════════════════
# apache_delta <host> <path> → يضبط AD (زيادة سجل Apache) و RESP
apache_delta() {
    local host="$1" path="$2"; shift 2
    local before after
    before=$(alog)
    http "$host" "$path" "$@"
    sleep 0.4
    after=$(alog)
    AD=$((after-before))
}

# هدف مملوك لـ root داخل الحاوية؛ الرابط نفسه في fixtures بمالك المستودع
dex 'mkdir -p /srv/raad-test && echo RAAD-OTHER-OWNER > /srv/raad-test/other.png && chmod -R a+rX /srv/raad-test' >/dev/null
LINK_UID=$(dex 'stat -c %u /home/alpha/public_html/linked-other-owner.png')
for mode in proxy serve strict; do
    settings "${DEFAULTS%\}}, \"static_files\":\"$mode\"}"
    sync apply
    check "[$mode] apply ينجح و nginx -t سليم" '[[ $SYNC_RC -eq 0 ]] && dex "nginx -t" >/dev/null 2>&1'

    apache_delta alpha.test /exists.png
    case "$mode" in
        proxy)
            check "[proxy] ملف موجود: 200 ويمر عبر Apache (Δسجل=${AD})" \
                '[[ "$(code)" == 200 && $AD -eq 1 && -n "$(hdr X-Apache-Vhost)" ]]' ;;
        serve|strict)
            check "[$mode] ملف موجود: 200 من قرص الموقع بلا لمس Apache (Δسجل=${AD})" \
                '[[ "$(code)" == 200 && $AD -eq 0 && -z "$(hdr X-Apache-Vhost)" ]]'
            check "[$mode] المحتوى هو الملف الحقيقي من القرص" \
                'grep -q RAAD-STATIC-EXISTS-ON-DISK <<< "$(body)"' ;;
    esac

    apache_delta alpha.test /missing-image.png
    case "$mode" in
        proxy|serve)
            check "[$mode] ملف مفقود يكمل إلى Apache كما اليوم (Δسجل=${AD}، رمز $(code))" \
                '[[ $AD -eq 1 && "$(code)" == 404 && -n "$(hdr X-Apache-Vhost)" ]]' ;;
        strict)
            check "[strict] ملف مفقود: 404 من Nginx وسجل Apache لم يزد (Δسجل=${AD})" \
                '[[ "$(code)" == 404 && $AD -eq 0 && -z "$(hdr X-Apache-Vhost)" ]]' ;;
    esac

    # دومين لا نعرف جذره: يجب أن يسلك سلوك proxy دائماً ولا يرى 404 من Nginx
    apache_delta nomap.test /missing-image.png
    check "[$mode] دومين مجهول الجذر: يكمل إلى Apache دائماً (Δسجل=${AD})" \
        '[[ $AD -eq 1 && -n "$(hdr X-Apache-Vhost)" ]]'
    apache_delta nomap.test /exists.png
    check "[$mode] دومين مجهول الجذر: الملف الموجود أيضاً عبر Apache (Δسجل=${AD})" \
        '[[ "$(code)" == 200 && $AD -eq 1 && "$(hdr X-Apache-Vhost)" == nomap ]]'

    # PHP تحت uploads: لا يُقدَّم من القرص أبداً
    apache_delta alpha.test /uploads/shell.php
    check "[$mode] .php تحت uploads يذهب إلى Apache/PHP لا يُقدَّم من القرص (Δسجل=${AD})" \
        '[[ $AD -ge 1 && -n "$(hdr X-Apache-Vhost)" ]]'

    # روابط رمزية: الهدف لمالك الرابط نفسه يُقدَّم، ولمالك آخر لا يُقدَّم من القرص
    if [[ "$mode" != proxy ]]; then
        apache_delta alpha.test /linked-same-owner.png
        check "[$mode] رابط إلى ملف لنفس المالك: من القرص (رمز $(code)، Δسجل=${AD})" \
            '[[ "$(code)" == 200 && $AD -eq 0 ]] && grep -q RAAD-STATIC-EXISTS-ON-DISK <<< "$(body)"'
        if [[ "$LINK_UID" == 0 ]]; then
            skip "[$mode] رابط لمالك آخر: ملفات الاختبار مملوكة لـ root هنا"
        else
            apache_delta alpha.test /linked-other-owner.png
            check "[$mode] رابط إلى ملف لمالك آخر: لا يُقدَّم من القرص (رمز $(code)، Δسجل=${AD})" \
                '[[ "$(code)" != 200 ]] && ! grep -q RAAD-OTHER-OWNER <<< "$(body)"'
        fi
    fi

    # ملفات مخفية
    http alpha.test /.env
    case "$mode" in
        proxy)
            check "[proxy] /.env يعتمد على .htaccess في Apache (رمز $(code))" \
                '[[ -n "$(code)" ]]' ;;
        serve|strict)
            check "[$mode] /.env مرفوض من Nginx (403) ولا يُقرأ من القرص" \
                '[[ "$(code)" == 403 ]] && ! grep -q raad-secret <<< "$(body)"'
            http alpha.test /.htaccess
            check "[$mode] /.htaccess مرفوض كذلك" '[[ "$(code)" == 403 ]]' ;;
    esac

    # ACME في كل نمط (مكرّر عن قصد: انكسار AutoSSL يعني توقف الشهادات)
    http alpha.test /.well-known/acme-challenge/raad-token
    check "[$mode] ACME يعمل (رمز $(code))" \
        '[[ "$(code)" == 200 ]] && grep -q raad-acme-token-value <<< "$(body)"'

    # الصفحات الديناميكية لا تتأثر بأي نمط
    http alpha.test /
    check "[$mode] الصفحة الرئيسية ما زالت من Apache" \
        '[[ "$(code)" == 200 && "$(hdr X-Apache-Vhost)" == alpha ]]'
done
settings "$DEFAULTS"; sync apply

# ══════════════════════════════════════════════════════════════════════════════
section "11) دورة cron حقيقية ببيئة دنيا (فخ PATH بلا /usr/sbin)"
# ══════════════════════════════════════════════════════════════════════════════
# cron يشغّل بـ PATH=/usr/bin:/bin فقط، وnginx في /usr/sbin. بلا PATH من common.sh
# يعود `nginx -v` فارغاً فيولّد المولّد صيغة HTTP/2 قديمة → إعداد مختلف كل دورة.
check "بيئة cron الدنيا: nginx غير موجود على PATH=/usr/bin:/bin" \
    '! dex "env -i PATH=/usr/bin:/bin bash -c \"command -v nginx\"" >/dev/null 2>&1'
CRON_ENV="env -i PATH=/usr/bin:/bin HOME=/root SHELL=/bin/sh"
LAST_OUT=$(docker exec raad-test-nginx bash -c "$CRON_ENV bash -c 'set -a; . /raad-env.sh; set +a; bash /opt/raad/modules/webserver_composer/nginx_sync.sh apply'" 2>&1); C_RC=$?
check "apply من بيئة cron الدنيا ينجح (rc=${C_RC})" '[[ $C_RC -eq 0 ]]'
check "لم تُطبع «تعذّر تشغيل nginx -v» (PATH في common.sh أنقذها)" \
    '! grep -q "تعذّر تشغيل nginx -v" <<< "$LAST_OUT"'
check "الإعداد الناتج من بيئة cron صالح (nginx -t)" 'dex "nginx -t" >/dev/null 2>&1'
S=$(dex "$SYNC status"); export S
check "state بعد دورة cron: result = ok وnginx_version غير فارغ" \
    '[[ "$(K=result S_GET)" == ok && -n "$(K=nginx_version S_GET)" ]]'
CRON_CONF=$(dex 'md5sum /etc/nginx/conf.d/raad.conf' | awk '{print $1}')
LAST_OUT=$(docker exec raad-test-nginx bash -c "$CRON_ENV bash -c 'set -a; . /raad-env.sh; set +a; bash /opt/raad/modules/webserver_composer/nginx_sync.sh apply'" 2>&1)
check "دورة cron ثانية: بلا تغيير (لا إعداد يتبدّل كل 15 ثانية)" \
    'grep -q "مطابق — لا تغيير" <<< "$LAST_OUT" || [[ "$(dex "md5sum /etc/nginx/conf.d/raad.conf" | awk "{print \$1}")" == "$CRON_CONF" ]]'
# النمط cron نفسه: حلقة 4×15 ثانية — نقطعها بعد الدورة الأولى ونفحص الأثر
dex 'rm -f /opt/raad/data/webserver_state.json' >/dev/null
docker exec raad-test-nginx bash -c "$CRON_ENV timeout 20 bash -c 'set -a; . /raad-env.sh; set +a; bash /opt/raad/modules/webserver_composer/nginx_sync.sh cron'" >/dev/null 2>&1
S=$(dex "$SYNC status"); export S
check "النمط cron نفسه يكتب حالة ok خلال أول دورة" '[[ "$(K=result S_GET)" == ok ]]'
dex 'echo apache_only > /opt/raad/data/current_pattern' >/dev/null
LAST_OUT=$(docker exec raad-test-nginx bash -c "timeout 10 bash -c 'set -a; . /raad-env.sh; set +a; bash /opt/raad/modules/webserver_composer/nginx_sync.sh cron'" 2>&1); CR2=$?
check "cron ينهي فوراً إن كان النمط غير مفعّل (rc=${CR2})" '[[ $CR2 -eq 0 ]]'
dex 'echo nginx_apache > /opt/raad/data/current_pattern' >/dev/null

# ══════════════════════════════════════════════════════════════════════════════
section "12) purge و enable/disable: استعادة إعداد Nginx الأصلي"
# ══════════════════════════════════════════════════════════════════════════════
httpx alpha.test /cacheable.html >/dev/null; httpx alpha.test /cacheable.html >/dev/null
check "الكاش فيه ملفات قبل المسح" '[[ $(dex "find /var/cache/nginx/raad_dynamic -type f | wc -l") -ge 1 ]]'
sync purge
check "purge ينجح ويمسح كاش Nginx (rc=${SYNC_RC})" \
    '[[ $SYNC_RC -eq 0 ]] && [[ $(dex "find /var/cache/nginx/raad_dynamic -type f | wc -l") -eq 0 ]]'
httpx alpha.test /cacheable.html
check "بعد المسح: أول طلب MISS لا HIT" '[[ "$(hdr X-Raad-Cache)" == MISS ]]'

# default.conf من حزمة nginx الرسمية موجود قبل enable
check "default.conf من صورة nginx الرسمية موجود قبل enable" \
    'dex "[[ -f /etc/nginx/conf.d/default.conf ]]"'
DEF_MD5=$(dex 'md5sum /etc/nginx/conf.d/default.conf' | awk '{print $1}')
sync enable
check "enable ينجح (rc=${SYNC_RC})" '[[ $SYNC_RC -eq 0 ]]'
check "enable ينقل default.conf جانباً لا يحذفه" \
    'dex "[[ -f /etc/nginx/conf.d.raad-disabled/default.conf ]]" && ! dex "[[ -f /etc/nginx/conf.d/default.conf ]]"'
check "enable يثبّت cron في /etc/cron.d/raad-nginx" 'dex "[[ -f /etc/cron.d/raad-nginx ]]"'
check "الموقع يعمل بعد enable" \
    'dcli "curl -s -o /dev/null -w \"%{http_code}\" --max-time 10 -H \"Host: alpha.test\" http://'"$NGX"'/" | grep -qx 200'
sync disable
check "disable ينجح (rc=${SYNC_RC})" '[[ $SYNC_RC -eq 0 ]]'
check "disable يستعيد default.conf كما كان بالضبط" \
    'dex "[[ -f /etc/nginx/conf.d/default.conf ]]" && [[ "$(dex "md5sum /etc/nginx/conf.d/default.conf" | awk "{print \$1}")" == "$DEF_MD5" ]]'
check "disable يحذف conf.d/raad.conf" '! dex "[[ -f /etc/nginx/conf.d/raad.conf ]]"'
check "disable يحذف /etc/cron.d/raad-nginx" '! dex "[[ -f /etc/cron.d/raad-nginx ]]"'
check "disable يزيل مجلد conf.d.raad-disabled الفارغ" \
    '! dex "[[ -d /etc/nginx/conf.d.raad-disabled ]]"'
check "disable لا يترك Nginx بإعداد غير صالح (nginx -t)" 'dex "nginx -t" >/dev/null 2>&1'
check "disable: قواعد المستخدم custom_rules.conf تبقى (لا تُمس)" \
    'dex "[[ -f /etc/nginx/raad/custom_rules.conf ]]"'
# سلوك موثَّق: disable يستعيد conf.d فقط. nginx.conf المولَّد و/etc/nginx/raad
# يبقيان (أضرّهما صفر: لا default_server ولا vhost بعد حذف conf.d/raad.conf،
# وnginx -t يمر). سكربت النمط البديل هو من ينقل المنافذ ويعيد Apache إلى 80.
check "disable يُبقي nginx.conf المولَّد و/etc/nginx/raad (سلوك مقصود، لا يكسر شيئاً)" \
    'dex "grep -q \"مولَّد تلقائيًا\" /etc/nginx/nginx.conf" && dex "[[ -d /etc/nginx/raad ]]"'
check "بعد disable لا يبقى أي default_server من رعد" \
    '! dex "grep -rq \"listen 80 default_server\" /etc/nginx/conf.d/"'
S=$(dex "$SYNC status"); export S
check "disable يضبط state إلى skipped" '[[ "$(K=result S_GET)" == skipped ]]'
# استعادة النمط للتحقق النهائي
sync enable
check "enable بعد disable يعيد كل شيء ويترك الموقع يعمل" \
    '[[ $SYNC_RC -eq 0 ]] && dcli "curl -s -o /dev/null -w \"%{http_code}\" --max-time 10 -H \"Host: alpha.test\" http://'"$NGX"'/" | grep -qx 200'

# ══════════════════════════════════════════════════════════════════════════════
section "13) شهادة تالفة: تُخطّى بتحذير ولا تُسقط Nginx"
# ══════════════════════════════════════════════════════════════════════════════
LAST_OUT=$(dex "source /raad-env.sh; RAAD_HTTPD_CONF=/raad-fixtures/httpd-badcert.conf php /opt/raad/modules/webserver_composer/nginx_sync.php generate /tmp/g_bad" 2>&1)
check "التوليد ينجح رغم وجود دومين بشهادة تالفة" '[[ -n "$LAST_OUT" ]]'
check "الملخّص فيه تحذير «تُخطي HTTPS» لـ badcert.test" \
    '[[ "$LAST_OUT" == *"تُخطي HTTPS"* && "$LAST_OUT" == *badcert.test* ]]'
check "badcert.test لا يظهر كـ vhost HTTPS" '! dex "grep -q \"server_name badcert.test\" /tmp/g_bad/conf.d/raad.conf"'
check "badcert.test ما زال في backends.map (HTTP يعمل)" \
    'dex "grep -qx \"badcert.test 10.77.0.10;\" /tmp/g_bad/raad/backends.map"'
check "الإعداد المولَّد بشهادة تالفة يجتاز nginx -t" \
    'dex "cp -a /tmp/g_bad/nginx.conf /tmp/gb.conf && sed -i \"s#include /etc/nginx/raad/#include /tmp/g_bad/raad/#; s#include /etc/nginx/conf.d/\\*.conf#include /tmp/g_bad/conf.d/raad.conf#\" /tmp/gb.conf && nginx -t -c /tmp/gb.conf" >/dev/null 2>&1'

# ══════════════════════════════════════════════════════════════════════════════
section "14) حماية البوتات: auto يتبع الفئات، on/off تجاوز، وملف مفقود لا يُسقط Nginx"
# ══════════════════════════════════════════════════════════════════════════════
# مفتاح واحد لميزة واحدة: bot_protection ∈ {auto, on, off}. ترتيب الأولوية في
# bot_decision(): (1) ملف مفقود/فارغ ⇒ لا إدراج أبداً، (2) off، (3) on، (4) auto
# حسب صفوف bot_* المحفوظة. الإدراج يُقاس هنا بطلب HTTP حقيقي لا بقراءة ملف فقط.
LOC=/etc/nginx/raad/locations.conf
BOT_CONF=/opt/raad/templates/nginx/bot_protection.conf
botdb init >/dev/null 2>&1

check "ملف الحظر المشحون موجود وفيه قواعد فعلية" \
    'dex "[[ -s '"$BOT_CONF"' ]]" && [[ $(dex "grep -cvE \"^[[:space:]]*(#|$)\" '"$BOT_CONF"'") -ge 3 ]]'

bot_state() { S=$(dex "$SYNC status"); export S; }
bot_get() { K="bot_protection" php -r '$j=json_decode(getenv("S"),true)?:[];$b=$j["bot_protection"]??[];echo json_encode($b,JSON_UNESCAPED_UNICODE);'; }

# ── 14.أ auto بلا أي فئة محفوظة ⇒ لا إدراج (الوضع بعد التحديث: لا شيء يتغير) ──
botdb clear >/dev/null
settings "$DEFAULTS"          # bot_protection غائب ⇒ الافتراضي auto
sync apply
check "[auto/بلا فئات] apply ينجح" '[[ $SYNC_RC -eq 0 ]]'
check "[auto/بلا فئات] لا سطر include لملف الحظر" \
    '! dex "grep -q bot_protection.conf '"$LOC"'"'
check "[auto/بلا فئات] السبب موثَّق في locations.conf" \
    'dex "grep -q \"# حماية البوتات:\" '"$LOC"'" && dex "grep -q \"لم تُحفظ أي فئة\" '"$LOC"'"'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[auto/بلا فئات] الزاحف يمرّ إلى Apache (لا حظر)" \
    '[[ "$(code)" == 200 && "$(hdr X-Apache-Vhost)" == alpha ]]'
bot_state
check "[auto/بلا فئات] state: mode=auto و include=false" \
    '[[ "$(bot_get)" == *"\"mode\":\"auto\""* && "$(bot_get)" == *"\"include\":false"* ]]'

# ── 14.ب auto + فئة مُفعّلة محفوظة ⇒ إدراج (المسار الحقيقي للمستخدم) ──────────
botdb enable ai >/dev/null
sync apply
check "[auto/فئة مُفعّلة] apply ينجح" '[[ $SYNC_RC -eq 0 ]]'
check "[auto/فئة مُفعّلة] سطر include أُضيف من المولّد" \
    'dex "grep -qx \"include '"$BOT_CONF"';\" '"$LOC"'"'
check "[auto/فئة مُفعّلة] السبب يقول «تابع التبويب» ويذكر الفئة" \
    'dex "grep -q \"تابع التبويب\" '"$LOC"'" && dex "grep -q \"ai\" '"$LOC"'"'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[auto/فئة مُفعّلة] زاحف مستنزف → 403" '[[ "$(code)" == 403 ]]'
http alpha.test / "-H 'User-Agent: GPTBot/1.0'"
check "[auto/فئة مُفعّلة] زاحف ذكاء اصطناعي → 403" '[[ "$(code)" == 403 ]]'
http alpha.test / "-H 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/128.0'"
check "[auto/فئة مُفعّلة] متصفح عادي لا يُحجب" '[[ "$(code)" == 200 ]]'
http alpha.test / "-H 'User-Agent: Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'"
check "[auto/فئة مُفعّلة] Googlebot الشرعي لا يُحجب" '[[ "$(code)" == 200 ]]'
http alpha.test / "-H 'User-Agent: Mozilla/5.0 (compatible; Applebot/0.1)'"
check "[auto/فئة مُفعّلة] Applebot (بحث) لا يُحجب — applebot-extended وحده محظور" \
    '[[ "$(code)" == 200 ]]'
bot_state
check "[auto/فئة مُفعّلة] state: include=true و categories_enabled=1" \
    '[[ "$(bot_get)" == *"\"include\":true"* && "$(bot_get)" == *"\"categories_enabled\":1"* ]]'

# ── 14.ج فئة محفوظة لكن مطفأة ⇒ لا إدراج، والفارق عن «لم تُحفظ» ظاهر ─────────
botdb disable ai >/dev/null
sync apply
check "[auto/فئة مطفأة] لا إدراج" '! dex "grep -q bot_protection.conf '"$LOC"'"'
check "[auto/فئة مطفأة] السبب يفرّقها عن «لم تُحفظ أي فئة»" \
    'dex "grep -q \"كل الفئات مطفأة\" '"$LOC"'"'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[auto/فئة مطفأة] الزاحف يمرّ" '[[ "$(code)" == 200 ]]'

# ── 14.د off يغلب الفئات المُفعّلة (تجاوز صريح) ───────────────────────────────
botdb enable ai >/dev/null
settings "${DEFAULTS%\}}, \"bot_protection\":\"off\"}"
sync apply
check "[off] apply ينجح" '[[ $SYNC_RC -eq 0 ]]'
check "[off] لا إدراج رغم وجود فئة مُفعّلة" '! dex "grep -q bot_protection.conf '"$LOC"'"'
check "[off] السبب يقول «مطفأ دائماً» تجاوز يغلب الفئات" \
    'dex "grep -q \"مطفأ دائماً\" '"$LOC"'"'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[off] الزاحف يمرّ رغم تفعيل الفئة" '[[ "$(code)" == 200 ]]'
bot_state
check "[off] state يحمل تحذيراً أن الحظر مولَّد وغير سارٍ" \
    '[[ "$(K=warnings php -r "\$j=json_decode(getenv(\"S\"),true)?:[];echo json_encode(\$j[\"warnings\"]??[],JSON_UNESCAPED_UNICODE);")" == *"لم تُدرَج"* ]]'

# ── 14.هـ on يتجاوز غياب الفئات ──────────────────────────────────────────────
botdb clear >/dev/null
settings "${DEFAULTS%\}}, \"bot_protection\":\"on\"}"
sync apply
check "[on] إدراج رغم عدم حفظ أي فئة" \
    'dex "grep -qx \"include '"$BOT_CONF"';\" '"$LOC"'"'
check "[on] السبب يقول «مُفعّل دائماً» تجاوز صريح" \
    'dex "grep -q \"مُفعّل دائماً\" '"$LOC"'"'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[on] الزاحف يُحظر 403" '[[ "$(code)" == 403 ]]'

# ── 14.و قيمة بوليانية قديمة محفوظة تُهاجر ولا تُسقط التوليد ────────────────
settings "${DEFAULTS%\}}, \"bot_protection\":true}"
sync apply
check "[bool قديم true] apply ينجح ويُهاجر إلى on (إدراج)" \
    '[[ $SYNC_RC -eq 0 ]] && dex "grep -q bot_protection.conf '"$LOC"'"'
settings "${DEFAULTS%\}}, \"bot_protection\":false}"
sync apply
check "[bool قديم false] يُهاجر إلى auto وبلا فئات ⇒ لا إدراج" \
    '[[ $SYNC_RC -eq 0 ]] && ! dex "grep -q bot_protection.conf '"$LOC"'"'
settings "${DEFAULTS%\}}, \"bot_protection\":\"nonsense\"}"
sync apply
check "[قيمة غير صالحة] تُرفض إلى الافتراضي مع تحذير، والتوليد يستمر" \
    '[[ $SYNC_RC -eq 0 ]] && dex "nginx -t" >/dev/null 2>&1'

# ── 14.ز بوابة الملف المفقود/الفارغ تغلب on — وnginx لا يسقط ────────────────
# include لملف غير موجود يجعل nginx -t يفشل فلا يُقلع الخادم إطلاقاً.
settings "${DEFAULTS%\}}, \"bot_protection\":\"on\"}"
sync_env RAAD_BOT_CONF=/opt/raad/templates/nginx/does-not-exist.conf apply
check "[ملف مفقود + on] apply ينجح ولا يُدرِج شيئاً" \
    '[[ $SYNC_RC -eq 0 ]] && ! dex "grep -q does-not-exist '"$LOC"'"'
check "[ملف مفقود + on] السبب يشرح أن include لملف مفقود يُسقط Nginx" \
    'dex "grep -q \"غير موجود\" '"$LOC"'"'
check "[ملف مفقود + on] nginx -t ما زال سليماً والموقع يعمل" \
    'dex "nginx -t" >/dev/null 2>&1'
http alpha.test /
check "[ملف مفقود + on] الموقع يجيب 200 (لم يسقط Nginx)" '[[ "$(code)" == 200 ]]'
dex 'printf "# ترويسة تعليقات فقط بلا أي قاعدة\n#\n" > /tmp/bot-hdr-only.conf' >/dev/null
sync_env RAAD_BOT_CONF=/tmp/bot-hdr-only.conf apply
check "[ملف تعليقات فقط + on] لا إدراج (لا شيء يحظره)" \
    '! dex "grep -q bot-hdr-only '"$LOC"'"'
check "[ملف تعليقات فقط + on] السبب يقول ترويسة تعليقات بلا قاعدة" \
    'dex "grep -q \"ترويسة تعليقات\" '"$LOC"'"'
dex 'printf "" > /tmp/bot-empty.conf' >/dev/null
sync_env RAAD_BOT_CONF=/tmp/bot-empty.conf apply
check "[ملف فارغ + on] لا إدراج والسبب «فارغ»" \
    '! dex "grep -q bot-empty '"$LOC"'" && dex "grep -q \"فارغ\" '"$LOC"'"'

# ── 14.ح تفعيل فئة من apply_bot_protection.sh يُظهر السطر فعلاً ──────────────
# الخطأ الأصلي: السكربت كان يكتب ملف الحظر صحيحاً وNginx لا يُدرِجه أبداً.
botdb clear >/dev/null
settings "$DEFAULTS"
sync apply
check "[قبل التفعيل] لا إدراج" '! dex "grep -q bot_protection.conf '"$LOC"'"'
botdb enable ai >/dev/null
LAST_OUT=$(dex "$SYNC apply" 2>&1)
check "[بعد حفظ فئة] المزامنة أظهرت سطر include بلا تدخل يدوي" \
    'dex "grep -qx \"include '"$BOT_CONF"';\" '"$LOC"'"'
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[بعد حفظ فئة] الحظر سارٍ فعلاً على الشبكة" '[[ "$(code)" == 403 ]]'
botdb clear >/dev/null
settings "$DEFAULTS"; sync apply
http alpha.test / "-H 'User-Agent: Bytespider'"
check "[بعد إطفاء كل الفئات] الحظر رُفع فعلاً" '[[ "$(code)" == 200 ]]'

# ── 14.ط /.well-known/ لا يُحجب بأي فئة ولا بأي User-Agent (AutoSSL لا تتوقف) ──
# ملف الحظر مُدرَج على مستوى server، وأي «if» هناك يُنفَّذ في طور rewrite قبل
# اختيار أي location ⇒ «location ^~ /.well-known/» لا يستطيع إلغاء حظراً وقع قبله.
# لو طابق مُتحقِّق شهادة يوماً نمطاً في أي فئة لفشل تحقق AutoSSL بصمت ولانتهت
# شهادات كل المواقع. الاستثناء يأتي من خريطة $raad_ua في سياق http، ولا يُطفأ.
# كل تأكيد أدناه طلب HTTP حقيقي، ونثبت أنه وصل Apache فعلاً بفارق سطر سجله.
botdb enable ai >/dev/null
settings "${DEFAULTS%\}}, \"bot_protection\":\"on\"}"
sync apply
check "[14.ط] ملف الحظر مُدرَج فعلاً قبل مصفوفة الاستثناء" \
    '[[ $SYNC_RC -eq 0 ]] && dex "grep -qx \"include '"$BOT_CONF"';\" '"$LOC"'"'
check "[14.ط] خريطة \$raad_ua مكتوبة في سياق http (conf.d = كل الأنماط)" \
    'dex "[[ -s /etc/nginx/conf.d/raad-bot-maps.conf ]]" &&
     dex "grep -q \"map .uri .raad_ua\" /etc/nginx/conf.d/raad-bot-maps.conf"'
# عدّ الأسطر داخل الحاوية بأنماط بلا توسيع على المضيف ([$] لا $ مباشرة)
botc_if_total() { dex 'grep -cE "^if \(" '"$BOT_CONF" | tr -d ' \r'; }
botc_if_raad()  { dex 'grep -cE "^if \([$]raad_ua[ =~]" '"$BOT_CONF" | tr -d ' \r'; }
botc_if_raw()   { dex 'grep -cE "^if \([$]http_user_agent" '"$BOT_CONF" | tr -d ' \r'; }
check "[14.ط] كل فئة في الملف المُدرَج تفحص \$raad_ua ولا واحدة تفحص \$http_user_agent" \
    '[[ "$(botc_if_total)" -ge 6 ]] && [[ "$(botc_if_total)" == "$(botc_if_raad)" ]] &&
     [[ "$(botc_if_raw)" == 0 ]]'
check "[14.ط] nginx -t سليم مع الخريطة + ملف الحظر معاً" 'dex "nginx -t" >/dev/null 2>&1'

# acme_exempt <وصف الفئة> <معاملات curl لترويسة UA محظور>
# يثبت لكل فئة: حظر فعلي على مسار عادي، ومرور كامل إلى Apache على مسارَي
# /.well-known/ (تحقق الشهادة وsecurity.txt)، وأن /foo/.well-known/x ليس مستثنى.
acme_exempt() {
    local label="$1" ua="$2" l0 l1
    http alpha.test / "$ua"
    check "[14.ط/${label}] محظور فعلاً على مسار عادي (رمز $(code))" '[[ "$(code)" == 403 ]]'

    l0=$(alog)
    http alpha.test /.well-known/acme-challenge/raad-token "$ua"
    l1=$(alog)
    check "[14.ط/${label}] acme-challenge يمرّ 200 بمحتواه (رمز $(code))" \
        '[[ "$(code)" == 200 ]] && grep -q raad-acme-token-value <<< "$(body)"'
    check "[14.ط/${label}] acme-challenge وصل Apache فعلاً (سجله زاد ${l0} → ${l1})" \
        '[[ $((l1-l0)) -ge 1 ]] && [[ -n "$(hdr X-Apache-Vhost)" ]]'

    l0=$(alog)
    http alpha.test /.well-known/security.txt "$ua"
    l1=$(alog)
    check "[14.ط/${label}] security.txt يمرّ 200 (well-known كلها لا acme وحدها)" \
        '[[ "$(code)" == 200 ]] && grep -q "security@alpha.test" <<< "$(body)"'
    check "[14.ط/${label}] security.txt وصل Apache فعلاً (${l0} → ${l1})" \
        '[[ $((l1-l0)) -ge 1 ]] && [[ -n "$(hdr X-Apache-Vhost)" ]]'

    http alpha.test /foo/.well-known/x "$ua"
    check "[14.ط/${label}] /foo/.well-known/x ليس مستثنى — ما زال 403 (رمز $(code))" \
        '[[ "$(code)" == 403 ]]'
    # الشاهد الفاصل: /x.well-known/y يحتوي «.well-known» ولا يبدأ بها، وليس ملفاً
    # مخفياً فلا يمسّه «location ~ /\.» — فـ403 هنا يعني حظر البوت وحده، و200
    # لمتصفح عادي يثبت أن الملف يُخدَم فعلاً. خريطة غير مُثبَّتة بـ ^ كانت تستثنيه.
    http alpha.test /x.well-known/y "$ua"
    check "[14.ط/${label}] /x.well-known/y (يحتوي .well-known ولا يبدأ بها) محظور (رمز $(code))" \
        '[[ "$(code)" == 403 ]]'
}

# الفئات الثماني كما في apply_bot_protection.sh — كل فئة بزاحف من قائمتها هي
acme_exempt "محركات صينية"      "-H 'User-Agent: Baiduspider/2.0'"
acme_exempt "زواحف AI"          "-H 'User-Agent: GPTBot/1.0'"
acme_exempt "SEO عدوانية"       "-H 'User-Agent: AhrefsBot/7.0'"
acme_exempt "Spam/Scrapers"     "-H 'User-Agent: BLEXBot/1.0 barkrowler'"
acme_exempt "فواحص ثغرات"       "-H 'User-Agent: sqlmap/1.7'"
acme_exempt "Content Scrapers"  "-H 'User-Agent: HTTrack 3.0'"
# فئة «User-Agent فارغ»: curl يحذف الترويسة كلياً بـ «-H 'User-Agent:'»
acme_exempt "User-Agent فارغ"   "-H 'User-Agent:'"

# ومتصفح عادي يبقى غير محظور في كل الحالات (لا نحتفل باستثناء يكسر الحظر نفسه)
http alpha.test / "-H 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/128.0'"
check "[14.ط] متصفح عادي: 200 على المسار العادي (الحظر لم يُلغَ)" '[[ "$(code)" == 200 ]]'
http alpha.test /x.well-known/y "-H 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/128.0'"
check "[14.ط] متصفح عادي: /x.well-known/y يجيب 200 بمحتواه (فـ403 أعلاه حظر لا 404)" \
    '[[ "$(code)" == 200 ]] && grep -q raad-decoy-wellknown-value <<< "$(body)"'
# الفئات مستقلة كما كانت: إطفاء الإدراج يرفع الحظر ويُبقي well-known عاملة
botdb clear >/dev/null
settings "$DEFAULTS"; sync apply
http alpha.test / "-H 'User-Agent: GPTBot/1.0'"
check "[14.ط] بعد رفع الإدراج: الزاحف يمرّ (الاستثناء لم يغيّر منطق الإدراج)" \
    '[[ "$(code)" == 200 ]]'
http alpha.test /.well-known/acme-challenge/raad-token "-H 'User-Agent: GPTBot/1.0'"
check "[14.ط] وACME ما زال يعمل بلا حظر أصلاً" \
    '[[ "$(code)" == 200 ]] && grep -q raad-acme-token-value <<< "$(body)"'

summary
exit $(( FAIL > 0 ? 1 : 0 ))
