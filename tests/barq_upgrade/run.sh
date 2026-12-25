#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/barq_upgrade/run.sh — برق على systemd حقيقي مع Nginx وApache وRedis:
#    upgrade  برق 0.11.2 مشترك (رعد القديم) ← رعد الجديد ← المحرك الجديد معزولًا، وزوار طوال الوقت
#    fresh    تثبيت جديد معزول من أول تشغيل، ثم الإزالة
#
#  RAAD_OLD_DIR=<رعد 3.1.1> BARQ_OLD=<محرك 0.11.2> BARQ_NEW=<محرك 0.12> tests/barq_upgrade/run.sh [upgrade|fresh]
#  KV=valkey يجرّب Valkey بدل Redis · KEEP=1 يُبقي الحاوية للفحص
# ══════════════════════════════════════════════════════════════════════════════
# shellcheck disable=SC2034  # المتغيّرات تُقرأ داخل شروط check() عبر eval
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; RAAD_NEW_DIR="$(cd "$HERE/../.." && pwd)"
WHAT="${1:-upgrade}"; NAME="raad-barq-$WHAT-${KV:-redis}-test${RUN_ID:-}"
: "${BARQ_NEW:?}"; [[ "$WHAT" == fresh ]] || : "${BARQ_OLD:?}" "${RAAD_OLD_DIR:?}"
PASS=0; FAIL=0; KVCLI="${KV:-redis}-cli"
check() { if eval "$2"; then PASS=$((PASS+1)); echo "  ✔ $1"; else FAIL=$((FAIL+1)); echo "  ✘ $1"; [[ -n "${OUT:-}" ]] && tail -n 15 <<< "$OUT" | sed 's/^/      /'; fi; }
ex()  { docker exec "$NAME" bash -c "source /env.sh 2>/dev/null; $*"; }
as()  { local u=$1; shift; docker exec -u "$u" "$NAME" bash -c "$*"; }
get() { ex "curl -sk --max-time 10 --resolve $1:443:127.0.0.1 --resolve $1:80:127.0.0.1 $2://$1${3:-/}"; }
yaml() { ex "sed -n 's/^ *$1: *\"\\{0,1\\}\\([^\" ]*\\).*/\\1/p' /etc/barq/barq.yaml | head -1"; }
trap 'docker rm -f "$NAME" >/dev/null 2>&1' EXIT

IMG="raad-barq-upgrade-${KV:=redis}"
docker build -q --build-arg KV="$KV" -t "$IMG" "$HERE" >/dev/null || exit 1
MOUNTS=(-v "$RAAD_NEW_DIR:/src/new:ro" -v "$BARQ_NEW:/src/barq-new:ro")
[[ "$WHAT" == fresh ]] || MOUNTS+=(-v "$RAAD_OLD_DIR:/src/old:ro" -v "$BARQ_OLD:/src/barq-old:ro")
docker rm -f "$NAME" >/dev/null 2>&1
docker run -d --name "$NAME" --privileged --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
    --tmpfs /run --tmpfs /run/lock "${MOUNTS[@]}" "$IMG" >/dev/null || exit 1
for _ in $(seq 1 40); do [[ "$(docker exec "$NAME" systemctl is-system-running 2>/dev/null)" =~ ^(running|degraded)$ ]] && break; sleep 0.5; done
OUT=$(docker exec -i "$NAME" bash -s < "$HERE/setup.sh" 2>&1); check "تجهيز سيرفر بشكل cPanel" "[[ $? -eq 0 ]]"

put_raad() { ex "mkdir -p /opt/raad/data /opt/raad/snapshots; for d in modules config templates lib bin data; do [[ -d /src/$1/\$d ]] && cp -a /src/$1/\$d /opt/raad/; done; cp /src/$1/VERSION /opt/raad/; echo '{\"barq\": true}' > /opt/raad/config/webserver.json; echo nginx_apache > /opt/raad/data/current_pattern"; }
hosts_on() { ex 'php -r '"'"'$p=new PDO("sqlite:/opt/raad/data/metrics.db");$p->exec("CREATE TABLE IF NOT EXISTS current_config (key TEXT PRIMARY KEY, value TEXT, updated_at TEXT)");foreach(["a.test","b.test"] as $d){$p->exec("INSERT OR REPLACE INTO current_config VALUES (\"barq_host_$d\",\"1\",\"\")");}'"'"; }
SYNC=/opt/raad/modules/webserver_composer/nginx_sync.sh
INSTALL=/opt/raad/modules/barq/install_barq.sh
CTL=/opt/raad/modules/barq/barq_ctl.sh

isolated_checks() {
    echo "▸ العزل كما يراه حساب عادي على السيرفر"
    check "المنفذ 7080 مغلق" '! ex "ss -ltn | grep -q :7080"'
    check "المستخدم العادي لا يفتح socket المحرك" '! as site_a "curl -s --max-time 3 --unix-socket /run/barq-front/serve.sock http://b.test/" >/dev/null 2>&1'
    check "ولا nobody ولا apache" '! as nobody "test -w /run/barq-front/serve.sock" && ! as apache "test -w /run/barq-front/serve.sock"'
    check "ولا يفتح مخزن برق" '! as site_a "$KVCLI -s /run/barq-store/store.sock ping" 2>&1 | grep -q PONG'
    get a.test https >/dev/null; OUT=$(ex "curl -skI -X GET --resolve a.test:443:127.0.0.1 https://a.test/")
    check "Nginx يخدم من المحرك (X-Barq HIT)" 'grep -qiE "^x-barq[a-z-]*: *HIT" <<< "$OUT"'
    OUT=$(get a.test https "/?n=$RANDOM"); PROOF=$(sed -n 's/.*stolen=\([^ ]*\).*/\1/p' <<< "$OUT")
    check "a.test: BARQ_EDGE وHTTPS وصلا إلى الموقع" '[[ "$OUT" == *"edge=1 https=on"* ]]'
    check "صاحب a.test يقرأ إثبات موقعه، وهو مشتق لا السرّ نفسه" '[[ ${#PROOF} -eq 64 && "$PROOF" != "$(yaml serve_origin_secret)" ]]'
    OUT=$(ex "curl -s -H 'Host: b.test' -H 'X-Forwarded-Proto: https' -H 'Barq-Proof: $PROOF' http://\$(cat /var/cpanel/mainip):8080/")
    check "الإثبات نفسه على b.test لا يفيد شيئًا" '[[ "$OUT" != *edge=1* ]]'
    OUT=$(ex "curl -s -H 'Host: a.test' -H 'X-Forwarded-Proto: https' -H 'Barq-Proof: $PROOF' http://\$(cat /var/cpanel/mainip):8080/")
    check "(الشاهد: الإثبات صحيح على a.test)" '[[ "$OUT" == *edge=1* ]]'
    OUT=$(ex "curl -skD - -o /dev/null --resolve a.test:443:127.0.0.1 https://a.test/?v=$RANDOM"); check "لا Vary: Barq-Proof ولا السرّ في رد الزائر" '! grep -qi "barq-proof" <<< "$OUT"'
    echo "▸ توكن الموقع"
    TOK=$(ex "$CTL token --domain a.test 2>/dev/null"); ADM=$(yaml admin_token)
    check "الأمر يطبع التوكن وحده" '[[ "$TOK" =~ ^site\.[0-9a-f]{64}\.a\.test$ ]]'
    api() { ex "curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Authorization: Bearer $1' -H 'Content-Type: application/json' -d '{\"urls\":[\"https://$2/\"]}' http://127.0.0.1:7070/purge/url"; }
    check "يمسح a.test" '[[ "$(api "$TOK" a.test)" == 20[02] ]]'
    before=$(get b.test https); api "$TOK" b.test >/dev/null; sleep 0.5
    check "ولا يمسح b.test" '[[ "$(get b.test https)" == "$before" ]]'
    check "السجلات بلا سرّ ولا توكن" '! ex "cat /var/log/raad.log /var/log/barq/*.log" | grep -qF -e "$(yaml serve_origin_secret)" -e "$ADM" -e "$TOK"'
}

if [[ "$WHAT" == upgrade ]]; then
    echo "▸ البداية: رعد القديم وبرق 0.11.2"
    put_raad old; hosts_on
    OUT=$(ex "rm -f /etc/nginx/conf.d/*.conf; $SYNC apply && systemctl start nginx && $INSTALL --binary /src/barq-old && $SYNC apply" 2>&1); check "التثبيت القديم" "[[ $? -eq 0 ]]"
    LOG_OLD=$(ex "stat -c %U /var/log/barq/engine.log")
    OUT=$(get a.test https); check "الموقع يعمل عبر برق القديم" '[[ "$OUT" == *"edge=1 https=on"* ]]'
    check "(الشاهد: السرّ المشترك مكشوف قبل الترقية)" '[[ "$OUT" == *"stolen=$(yaml serve_origin_secret)"* ]]'
    OUT=$(ex "bash -c 'cp -a /src/new/modules/. /tmp/m/ 2>/dev/null || { mkdir /tmp/m; cp -a /src/new/modules/. /tmp/m/; }; cp /tmp/m/barq/install_barq.sh /tmp/m/barq/barq_lib.sh /opt/raad/modules/barq/; $INSTALL --binary /src/barq-new; rc=\$?; cp /src/old/modules/barq/install_barq.sh /opt/raad/modules/barq/; rm /opt/raad/modules/barq/barq_lib.sh; exit \$rc'" 2>&1); rc=$?
    check "برق الجديد على رعد القديم يُرفض ولا يغيّر شيئًا" '[[ $rc -ne 0 && "$OUT" == *3.2.0* ]] && ! ex "/usr/local/bin/barq-engine -h 2>&1 | grep -q site-token"'

    # زوار بلا توقف طوال الترقية: كل طلب صفحة جديدة (MISS) أو من الكاش
    ex 'cat > /probe.sh <<"P"
#!/bin/bash
i=0; while [[ ! -e /stop ]]; do i=$((i+1)); for h in a b; do for q in / "/?p=$i"; do
r=$(curl -sk --max-time 10 --resolve $h.test:443:127.0.0.1 -w " code=%{http_code}" "https://$h.test$q" | tr "\n" " "); echo "$(date +%T.%N) $h $q $r"; done; done; sleep 0.05; done
P
chmod +x /probe.sh'; docker exec -d "$NAME" bash -c '/probe.sh > /probe.log 2>&1'

    echo "▸ تحديث رعد وحده (المحرك القديم باقٍ)"
    put_raad new; OUT=$(ex "$SYNC apply" 2>&1); check "nginx_sync apply برعد الجديد" "[[ $? -eq 0 ]]"
    OUT=$(get a.test https "/?n=$RANDOM"); check "برق 0.11.2 يعمل مع رعد الجديد" '[[ "$OUT" == *"edge=1 https=on"* ]]'

    echo "▸ ترقية تفشل في منتصفها (المحرك لا يستطيع فتح الـ socket)"
    ex 'cp /etc/barq/barq.yaml /yaml.orig; mkdir -p /run/barq-front/serve.sock'
    OUT=$(ex "$INSTALL --binary /src/barq-new" 2>&1); rc=$?
    check "المثبِّت يعلن الفشل" '[[ $rc -ne 0 && "$OUT" == *"يعود الإعداد السابق"* ]]'
    check "barq.yaml عاد كما كان، ولا ملف انتقال باقٍ" 'ex "cmp -s /yaml.orig /etc/barq/barq.yaml && ! test -e /etc/barq/secret.previous"'
    OUT=$(get a.test https "/?n=$RANDOM"); check "وبرق يعمل بالإعداد القديم" '[[ "$OUT" == *"edge=1 https=on"* ]] && ex "ss -ltn | grep -q :7080"'
    ex 'rmdir /run/barq-front/serve.sock'

    echo "▸ تحديث برق"
    SECRET=$(yaml serve_origin_secret)
    GR='grep -c "Graceful restart requested\|Doing graceful restart" /var/log/httpd/error_log'; G0=$(ex "$GR")
    OUT=$(ex "$INSTALL --binary /src/barq-new" 2>&1); rc=$?; check "التثبيت الجديد نجح" '[[ $rc -eq 0 ]]'
    G1=$(ex "$GR"); check "Apache أُعيد تحميله مرتين فقط ($((G1-G0)))" '[[ $((G1-G0)) -eq 2 ]]'
    sleep 2; ex 'touch /stop'; sleep 0.5
    N=$(ex 'wc -l < /probe.log'); OUT=$(ex 'grep -v "code=200" /probe.log'); check "$N طلب زائر أثناء الترقية: كلها 200" '[[ -z "$OUT" && $N -gt 50 ]]'
    OUT=$(ex 'grep -v "https=on" /probe.log'); check "وكلها https=on (لا حلقة 301)" '[[ -z "$OUT" ]]'
    check "السرّ نفسه، ولا ملف انتقال باقٍ" '[[ "$(yaml serve_origin_secret)" == "$SECRET" ]] && ! ex "test -e /etc/barq/secret.previous"'
    OUT=$(ex "curl -s -H 'Host: b.test' -H 'X-Forwarded-Proto: https' -H 'Barq-Proof: $SECRET' http://\$(cat /var/cpanel/mainip):8080/")
    check "السرّ المشترك القديم لم يعد مقبولًا" '[[ "$OUT" != *edge=1* ]]'
    check "engine.log من التثبيت القديم صار ملك barq" '[[ "$LOG_OLD" == root && "$(ex "stat -c %U /var/log/barq/engine.log")" == barq ]]'
    OUT=$(ex "$INSTALL --binary /src/barq-new" 2>&1); check "إعادة التثبيت بلا تغيير تنجح" "[[ $? -eq 0 ]]"
else
    echo "▸ تثبيت جديد"
    put_raad new; hosts_on
    OUT=$(ex "rm -f /etc/nginx/conf.d/*.conf; $INSTALL --binary /src/barq-new && $SYNC apply && systemctl start nginx" 2>&1); check "التثبيت" "[[ $? -eq 0 ]]"
    check "Redis العام لم يُشغَّل" '! ex "systemctl is-active -q redis || systemctl is-active -q valkey"'
fi
isolated_checks
check "CSF: عمليات برق مستثناة مرة واحدة" '[[ "$(ex "grep -c barq /etc/csf/csf.pignore")" == 2 ]]'

echo "▸ المخزن"
check "بلا منفذ، والمخزن نشط" 'ex "systemctl is-active -q barq-store"'
# حد فوق المستعمل الآن بـ 150KB فقط، ثم 400 صفحة جديدة: يمتلئ بصفحات فعلية لا بحد أصغر من استهلاك الخادم فارغًا
ex 'kv="'$KVCLI' -s /run/barq-store/store.sock"; u=$($kv info memory | sed -n "s/^used_memory:\([0-9]*\).*/\1/p"); $kv config set maxmemory $((u + 150000))' >/dev/null
C=$(ex 'for i in $(seq 1 400); do curl -sk -o /dev/null -w "%{http_code}\n" --resolve a.test:443:127.0.0.1 "https://a.test/?full=$i"; done | sort | uniq -c | xargs')
check "المخزن ممتلئ: 400 طلب كلها 200 ($C)" '[[ "$C" == "400 200" ]]'
OUT=$(ex "$KVCLI -s /run/barq-store/store.sock info all | grep -iE 'errorstat_OOM|^used_memory:|^maxmemory:|^evicted_keys'")
U=$(sed -n 's/^used_memory:\([0-9]*\).*/\1/p' <<< "$OUT"); M=$(sed -n 's/^maxmemory:\([0-9]*\).*/\1/p' <<< "$OUT")
check "(الشاهد: المخزن بلغ حده فعلًا ($U من $M)، ولم يطرد شيئًا من نفسه)" '(( U * 10 >= M * 8 )) && grep -q "evicted_keys:0" <<< "$OUT"'
B=$(get a.test https); check "والمسح ما زال مقبولًا" '[[ "$(api "$TOK" a.test)" == 20[02] ]]'
sleep 0.5; check "والصفحة تغيّرت بعده" '[[ "$(get a.test https)" != "$B" ]]'
ex "systemctl restart barq-store" ; sleep 1
check "بعد إعادة تشغيل المخزن: الموقع 200 والمحرك سليم" '[[ "$(get a.test https)" == *id=* ]] && ex "curl -s http://127.0.0.1:7070/health" | grep -q "\"status\":\"ok\""'

echo "▸ تدوير السجلات"
OUT=$(ex "logrotate -f /etc/logrotate.d/barq" 2>&1); check "logrotate ينجح على سجلات برق" "[[ $? -eq 0 ]]"
check "engine.log دُوِّر، والملف الجديد فارغ وملك barq" 'ex "ls /var/log/barq/engine.log[.-]* >/dev/null && ! test -s /var/log/barq/engine.log && test \$(stat -c %U /var/log/barq/engine.log) = barq"'
ex "systemctl restart barq-engine"; sleep 2
check "والمحرك يكتب فيه بعد التدوير، والمالك باقٍ" 'ex "test -s /var/log/barq/engine.log && test \$(stat -c %U /var/log/barq/engine.log) = barq"'
OUT=$(ex "logrotate -f /etc/logrotate.d/barq" 2>&1); check "وتدوير ثانٍ ينجح" "[[ $? -eq 0 ]]"

echo "▸ التدوير والحالة"
OUT=$(ex "$CTL rotate-secret" 2>&1); check "rotate-secret ينجح" "[[ $? -eq 0 ]]"
OUT=$(get b.test https "/?n=$RANDOM"); check "الموقع بعد التدوير: edge وhttps" '[[ "$OUT" == *"edge=1 https=on"* ]]'
OUT=$(ex "$CTL status"); check "status: isolated وlistening" 'python3 -c "import json,sys; d=json.load(sys.stdin); sys.exit(not (d[\"isolated\"] and d[\"listening\"]))" <<< "$OUT"'
OUT=$(ex "$CTL rotate-token" 2>&1); check "rotate-token ينجح" "[[ $? -eq 0 ]]"
check "توكن الموقع القديم لم يعد يعمل" '[[ "$(api "$TOK" a.test)" == 401 ]]'
docker restart "$NAME" >/dev/null; for _ in $(seq 1 30); do sleep 1; ex "systemctl is-active -q barq-engine && systemctl is-active -q barq-store" && break; done
check "بعد إقلاع السيرفر: المحرك والمخزن يعملان والـ socket موجود" 'ex "test -S /run/barq-front/serve.sock && test -S /run/barq-store/store.sock"'

if [[ "$WHAT" == fresh ]]; then
    echo "▸ أسماء لا يعرفها برق، وVary، والإزالة"
    ex "systemctl is-active -q httpd || systemctl start httpd; systemctl is-active -q nginx || systemctl start nginx"
    ex "$SYNC apply" >/dev/null 2>&1
    OUT=$(ex "curl -sk -D - --resolve shop.a.test:443:127.0.0.1 https://shop.a.test/")
    check "اسم بحرف بدل (*.a.test) يُخدَم من Apache مباشرة: 200 وhttps بلا برق" '[[ "$OUT" == *"host=shop.a.test edge= https=on"* ]] && ! grep -qi "^x-barq" <<< "$OUT"'
    get b.test https "/?vary=1" >/dev/null; sleep 0.5
    ex 'echo 0.12.0-test > /opt/raad/modules/barq/VERSION'; ADDON=/opt/raad/modules/cache_manager/barq_addon.sh
    OUT=$(ex "bash $ADDON status" 2>&1); check "status يعرض الموقع الذي لا يُخزَّن بسبب Vary، والعزل" '[[ "$OUT" == *"b.test (Vary: "* && "$OUT" == *"عزل المواقع: مفعَّل"* ]]'
    OUT=$(ex "bash $ADDON token b.test" 2>/dev/null); check "raad barq token يمرّ عبر الإضافة" '[[ "$OUT" =~ ^site\.[0-9a-f]{64}\.b\.test$ ]]'
    ex 'php -r '"'"'(new PDO("sqlite:/opt/raad/data/metrics.db"))->exec("DELETE FROM current_config");'"'"; ex "$SYNC apply" >/dev/null 2>&1
    OUT=$(ex "bash $ADDON remove --purge" 2>&1); check "remove --purge ينجح" "[[ $? -eq 0 ]]"
    OUT=$(ex 'ls -d /etc/barq /run/barq-front /run/barq-store /var/lib/barq-store /var/cache/barq /etc/systemd/system/barq-* /usr/local/bin/barq-engine 2>/dev/null; id barq 2>/dev/null; pgrep -af "barq"')
    check "واستثناء CSF أُزيل، وما ليس لبرق بقي" '[[ "$(ex "cat /etc/csf/csf.pignore")" == "exe:/usr/sbin/nginx" ]]'
    check "لا ملف ولا خدمة ولا مستخدم ولا عملية باقية" '[[ -z "$OUT" ]]'
    OUT=$(get a.test https); check "والموقع يعمل من Apache" '[[ "$OUT" == *"https=on"* ]]'
fi

echo "══ PASS: $PASS | FAIL: $FAIL"
[[ -n "${KEEP:-}" ]] && trap - EXIT
[[ $FAIL -eq 0 ]]
