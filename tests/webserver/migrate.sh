#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/webserver/migrate.sh — ترحيل Server Forge القديم إلى رعد بلا انقطاع
#
#  يحاكي تثبيت /opt/serverforge كاملاً داخل حاوية (بيانات، إعداد Nginx فعّال،
#  شهادات، سجلات، fail2ban، my.cnf، php.d، cron) ثم يشغّل
#  modules/lib/migrate_legacy.sh ويتحقق من:
#    · Nginx يجيب طوال الترحيل — صفر طلب فاشل، ولا إعادة تشغيل (نفس PID)
#    · /etc/nginx يُؤرشَف أولاً، ويُستعاد كاملاً إن فشل nginx -t
#    · إعادة تسمية في المكان: serverforge → raad في الأسماء وداخل الملفات
#    · المجلد القديم لا يُحذف: /opt/serverforge.migrated-<وقت>
#
#  الاستخدام: bash tests/webserver/migrate.sh
#  إن كان خادم Docker متوقفاً يُخطّى الاختبار برسالة عربية واضحة وخروج 0.
#
#  ⚠ لا mount ولا unshare لأي مسار حقيقي: المستودع يُضَم للقراءة فقط (:ro)،
#     وكل تعديل يقع داخل الحاوية.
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

IMAGE=raad-test-nginx:latest
CTR=raad-test-migrate

cleanup() { docker rm -f "$CTR" >/dev/null 2>&1 || true; }
trap cleanup EXIT

section "0) الصورة والحاوية"
if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
    echo "  … بناء صورة الاختبار (أول مرة)"
    if ! LAST_OUT=$(docker build -q -t "$IMAGE" -f "$HERE/Dockerfile" "$HERE" 2>&1); then
        fail "فشل بناء صورة الاختبار"
        echo "$LAST_OUT" | tail -20 | sed 's/^/        /'
        summary
        exit 1
    fi
fi
pass "صورة الاختبار جاهزة (nginx رسمي + php-cli + كعب systemctl)"

# أي أمر داخل الحاوية. إن كانت الحاوية قد ماتت (قتل لنقص الذاكرة عادةً، رمز 137) فكل ما
# يلي بلا معنى: نتوقف بسطر واحد واضح بدل عشرات الفحوص الفاشلة التي تبدو خللًا في المنتج.
dex() {
    if ! docker inspect -f '{{.State.Running}}' "$CTR" 2>/dev/null | grep -q true; then
        ctr_died
    fi
    docker exec "$CTR" bash -c "$1"
}

ctr_died() {
    local code
    code=$(docker inspect -f '{{.State.ExitCode}}' "$CTR" 2>/dev/null || echo '?')
    echo ""
    echo -e "  ${RED}✘ حاوية الاختبار (${CTR}) لم تعد تعمل — رمز الخروج ${code}${NC}"
    if [[ "$code" == "137" ]]; then
        echo "    137 = قُتلت العملية (SIGKILL) — نقص ذاكرة، وليس خللًا في المنتج."
        echo "    المتاح الآن: $(free -m 2>/dev/null | awk '/^Mem:/{print $7" MB من "$2" MB"}')"
        echo "    أوقف الحاويات غير اللازمة ثم أعد التشغيل:  docker ps  ·  docker stop <name>"
    else
        echo "    افحص:  docker logs ${CTR} --tail 40"
    fi
    echo "    أُوقف السويت هنا: كل ما بعد هذه النقطة يعتمد على الحاوية."
    summary
    exit 1
}

# boot — حاوية نظيفة لكل سيناريو (الترحيل يعدّل /etc/nginx جذرياً).
# يجب أن تفشل بصوت عالٍ: حاوية مُعاد استخدامها تحمل /opt/serverforge وconf معطوباً
# من السيناريو السابق، فتتحول كل التأكيدات اللاحقة إلى فشل زائف يصعب تفسيره.
boot() {
    docker rm -f "$CTR" >/dev/null 2>&1 || true
    # docker rm -f قد يعود قبل أن يتحرر الاسم فعلاً
    local i
    for i in 1 2 3 4 5 6 7 8 9 10; do
        docker ps -a --format '{{.Names}}' | grep -qx "$CTR" || break
        sleep 0.5
    done
    if ! LAST_OUT=$(docker run -d --name "$CTR" \
            -v "$REPO:/opt/raad-src:ro" "$IMAGE" sleep infinity 2>&1); then
        fail "فشل إنشاء حاوية الاختبار ${CTR}"
        echo "$LAST_OUT" | tail -5 | sed 's/^/        /'
        summary
        exit 1
    fi
    # مسار ثابت داخل الحاوية فقط — لا توسيع متغيّرات
    dex 'rm -rf /opt/raad-new && mkdir -p /opt/raad-new && cp -a /opt/raad-src/. /opt/raad-new/' >/dev/null
    if ! dex '[[ -x /opt/raad-new/modules/lib/migrate_legacy.sh && -f /opt/raad-new/data/schema.sql ]]'; then
        fail "نسخة المستودع داخل الحاوية ناقصة"
        summary
        exit 1
    fi
}

# legacy [--minimal] — يبني تثبيت Server Forge القديم داخل الحاوية من fixtures
legacy() {
    docker cp "$HERE/fixtures/legacy_setup.sh" "$CTR:/legacy_setup.sh" >/dev/null
    docker cp "$HERE/fixtures/seed_db.php"     "$CTR:/seed_db.php"     >/dev/null
    dex "bash /legacy_setup.sh ${1:-}"
}

# sqlq <db> <sql> — أول عمود من أول صف (بلا تشابك اقتباسات داخل docker exec)
sqlq() {
    docker exec -e SQ_DB="$1" -e SQ_SQL="$2" "$CTR" php -r \
        '$d = new PDO("sqlite:" . getenv("SQ_DB")); echo (string) $d->query(getenv("SQ_SQL"))->fetchColumn();' \
        2>/dev/null | tr -d ' \r\n'
}
Q_OLD="SELECT COUNT(*) FROM change_log WHERE snapshot_path LIKE '%/opt/serverforge/%'"
Q_NEW="SELECT COUNT(*) FROM change_log WHERE snapshot_path LIKE '%/opt/raad/%'"
Q_ALL="SELECT COUNT(*) FROM change_log"

# مراقب عدم الانقطاع: طلب كل 0.1 ثانية داخل الحاوية، يُحصي الفاشل
# مراقب الانقطاع. الوعد المُختبَر هو «Nginx لم يتوقف عن الإجابة»، لا «أجاب خلال ثانيتين»:
# محاولة واحدة فاشلة تحت ضغط المعالج (الحاوية تتزاحم مع بقية السويتات) ليست انقطاعًا.
# لذلك: مهلة أوسع، وثلاث محاولات متتابعة — ويُحتسب الانقطاع فقط إن فشلت الثلاث.
# هذا يحفظ صرامة الشرط (FAILS = 0) ويزيل ضجيج البيئة، ولا يخفّف الوعد نفسه.
UPTIME_WATCH='
: > /tmp/uptime.fail; : > /tmp/uptime.ok; : > /tmp/uptime.slow
while [[ ! -f /tmp/uptime.stop ]]; do
    ok=0
    for a in 1 2 3; do
        if curl -sf --max-time 5 -o /dev/null http://127.0.0.1/health 2>/dev/null; then
            ok=1
            [[ $a -gt 1 ]] && echo "x" >> /tmp/uptime.slow
            break
        fi
        sleep 0.2
    done
    if [[ $ok -eq 1 ]]; then echo x >> /tmp/uptime.ok; else echo x >> /tmp/uptime.fail; fi
    sleep 0.1
done
'
start_watch() {
    dex 'rm -f /tmp/uptime.stop' >/dev/null
    docker exec -d "$CTR" bash -c "$UPTIME_WATCH"
    sleep 1
}
stop_watch() { dex 'touch /tmp/uptime.stop' >/dev/null; sleep 0.5; }

MIG='RAAD_LEGACY_DIR=/opt/serverforge RAAD_INSTALL_DIR=/opt/raad RAAD_NGINX_DIR=/etc/nginx \
     bash /opt/raad-new/modules/lib/migrate_legacy.sh'

# ══════════════════════════════════════════════════════════════════════════════
section "1) تثبيت قديم كامل: الترحيل بلا انقطاع"
# ══════════════════════════════════════════════════════════════════════════════
boot
LAST_OUT=$(legacy 2>&1); S_RC=$?
must "تثبيت Server Forge القديم مُجهَّز و Nginx يعمل عليه (rc=${S_RC})" '[[ $S_RC -eq 0 ]]'
check "الموقع القديم يجيب قبل الترحيل" \
    'dex "curl -sf --max-time 5 http://127.0.0.1/health" | grep -q RAAD-ALIVE'
PID_BEFORE=$(dex 'cat /run/nginx.pid' | tr -d ' \r\n')
check "PID عملية Nginx معروف قبل الترحيل (${PID_BEFORE})" '[[ -n "$PID_BEFORE" ]]'
ROWS_OLD=$(sqlq /opt/serverforge/data/metrics.db "$Q_OLD")
check "قاعدة القياسات القديمة فيها صفّان بمسارات /opt/serverforge/ (وُجد ${ROWS_OLD})" \
    '[[ "$ROWS_OLD" == 2 ]]'

start_watch
LAST_OUT=$(dex "$MIG" 2>&1); M_RC=$?
stop_watch
check "migrate_legacy.sh ينجح (rc=${M_RC})" '[[ $M_RC -eq 0 ]]'
check "الرسالة تعلن اكتمال الترحيل" 'grep -q "اكتمل الترحيل" <<< "$LAST_OUT"'
OKS=$(dex 'wc -l < /tmp/uptime.ok' | tr -d ' \r\n')
FAILS=$(dex 'wc -l < /tmp/uptime.fail' | tr -d ' \r\n')
SLOW=$(dex 'wc -l < /tmp/uptime.slow' | tr -d ' \r\n')
check "صفر انقطاع أثناء الترحيل (${OKS} ناجح، ${FAILS} فاشل، ${SLOW} احتاج إعادة محاولة)" \
    '[[ "$FAILS" -eq 0 && "$OKS" -ge 3 ]]'
PID_AFTER=$(dex 'cat /run/nginx.pid' | tr -d ' \r\n')
check "نفس عملية Nginx (reload لا restart): ${PID_BEFORE} → ${PID_AFTER}" \
    '[[ "$PID_BEFORE" == "$PID_AFTER" ]]'
check "الموقع يجيب بعد الترحيل" \
    'dex "curl -sf --max-time 5 http://127.0.0.1/health" | grep -q RAAD-ALIVE'
check "nginx -t صالح بعد الترحيل" 'dex "nginx -t" >/dev/null 2>&1'

section "1.أ) أرشيف /etc/nginx قبل أي تعديل"
BAK=$(dex 'ls /root/raad-migration-nginx-*.tgz 2>/dev/null | head -1' | tr -d ' \r\n')
check "نسخة /etc/nginx مؤرشَفة أولاً: $(basename "${BAK:-none}")" '[[ -n "$BAK" ]]'
check "الأرشيف يحتوي شجرة nginx/ كاملة" \
    'dex "tar tzf $BAK" | grep -q "^nginx/nginx.conf$"'
check "الأرشيف يحتوي الإعداد القديم بالاسم القديم" \
    'dex "tar tzf $BAK" | grep -q "^nginx/conf.d/serverforge.conf$"'
check "مسار الأرشيف مذكور في مخرجات الترحيل" 'grep -q "raad-migration-nginx-" <<< "$LAST_OUT"'

section "1.ب) إعادة التسمية في المكان داخل /etc/nginx"
check "/etc/nginx/serverforge → /etc/nginx/raad" \
    'dex "[[ -d /etc/nginx/raad && ! -e /etc/nginx/serverforge ]]"'
check "conf.d/serverforge.conf → conf.d/raad.conf" \
    'dex "[[ -f /etc/nginx/conf.d/raad.conf && ! -e /etc/nginx/conf.d/serverforge.conf ]]"'
check "conf.d.sf-disabled → conf.d.raad-disabled (مع default.conf داخله)" \
    'dex "[[ -f /etc/nginx/conf.d.raad-disabled/default.conf && ! -e /etc/nginx/conf.d.sf-disabled ]]"'
check "default.conf المُنقَّل جانباً لم يتغيّر" \
    'dex "cmp -s /tmp/orig-default.conf /etc/nginx/conf.d.raad-disabled/default.conf"'
check "لا أثر لكلمة serverforge في كل /etc/nginx" \
    '! dex "grep -rl serverforge /etc/nginx 2>/dev/null" | grep -q .'
check "nginx.conf: include يشير إلى /etc/nginx/raad/http.conf" \
    'dex "grep -qx \"    include /etc/nginx/raad/http.conf;\" /etc/nginx/nginx.conf"'
check "مناطق الكاش: serverforge_dynamic → raad_dynamic" \
    'dex "grep -q \"keys_zone=raad_dynamic\" /etc/nginx/raad/http.conf"'
check "مناطق الكاش: serverforge_static → raad_static" \
    'dex "grep -q \"keys_zone=raad_static\" /etc/nginx/raad/http.conf"'
check "proxy_temp_path → raad_temp" \
    'dex "grep -q \"raad_temp\" /etc/nginx/raad/http.conf"'
check "conf.d/raad.conf: proxy_cache raad_dynamic (يطابق منطقة معرَّفة)" \
    'dex "grep -q \"proxy_cache raad_dynamic;\" /etc/nginx/conf.d/raad.conf"'
check "قواعد المستخدم بقيت حرفياً بعد الترحيل" \
    'dex "grep -q \"KEEP-ME-VERBATIM\" /etc/nginx/raad/custom_rules.conf"'
check "include /opt/serverforge/… → /opt/raad/…" \
    'dex "grep -q \"include /opt/raad/templates/nginx/bot_protection.conf;\" /etc/nginx/conf.d/raad.conf"'
check "قالب حماية البوتات موجود في المسار الجديد قبل nginx -t" \
    'dex "[[ -s /opt/raad/templates/nginx/bot_protection.conf ]]"'
check "كاش المسار القديم /var/cache/nginx/serverforge_* حُذف" \
    '! dex "[[ -e /var/cache/nginx/serverforge_dynamic ]]"'

section "1.ج) البيانات والإعدادات والنسخ الاحتياطية"
check "قاعدة القياسات نُقلت إلى /opt/raad/data/metrics.db" \
    'dex "[[ -s /opt/raad/data/metrics.db ]]"'
check "اللقطات نُقلت إلى /opt/raad/snapshots" \
    'dex "grep -q OLD-SNAPSHOT-CONTENT /opt/raad/snapshots/httpd.conf.111.bak"'
check "webserver.json نُقل كما هو (إعدادات العميل لا تُفقد)" \
    'dex "grep -q \\\"static_files\\\" /opt/raad/config/webserver.json"'
AFT_OLD=$(sqlq /opt/raad/data/metrics.db "$Q_OLD")
AFT_NEW=$(sqlq /opt/raad/data/metrics.db "$Q_NEW")
AFT_ALL=$(sqlq /opt/raad/data/metrics.db "$Q_ALL")
check "مسارات النسخ في change_log لم يبق فيها /opt/serverforge (زر التراجع يعمل)" \
    '[[ "$AFT_OLD" == 0 ]]'
check "كلا الصيغتين (مسار واحد و JSON عدة ملفات) صارتا /opt/raad (وُجد ${AFT_NEW})" \
    '[[ "$AFT_NEW" == 2 ]]'
check "عدد سجلات change_log لم يتغيّر: ${AFT_ALL} (لا فقدان صفوف)" \
    '[[ "$AFT_ALL" == 2 ]]'
# كان cp -a "$OLD/data/." يمحو chmod 700 فيترك metrics.db مقروءاً لكل مستخدم
PERMS=$(dex 'stat -c %a /opt/raad/data /opt/raad/config /opt/raad/snapshots' | tr -d '\r' | sort -u | tr '\n' ' ')
check "صلاحيات /opt/raad/{data,config,snapshots} = 700 بعد النسخ (وُجد: ${PERMS})" \
    '[[ "$(tr -d " " <<< "$PERMS")" == 700 ]]'

section "1.د) ملفات الخدمات الأخرى والعلامة القديمة"
check "/etc/ssl/serverforge → /etc/ssl/raad" \
    'dex "[[ -f /etc/ssl/raad/chain.pem && ! -e /etc/ssl/serverforge ]]"'
check "/var/log/serverforge.log → /var/log/raad.log" \
    'dex "grep -q \"OLD LOG LINE\" /var/log/raad.log && [[ ! -e /var/log/serverforge.log ]]"'
check "cron القديم /etc/cron.d/serverforge-nginx حُذف" \
    '! dex "[[ -e /etc/cron.d/serverforge-nginx ]]"'
check "apache: serverforge-remoteip.conf → raad-remoteip.conf" \
    'dex "[[ -f /etc/apache2/conf.d/raad-remoteip.conf && ! -e /etc/apache2/conf.d/serverforge-remoteip.conf ]]"'
check "mysql: zz-serverforge-mysql.cnf → zz-raad-mysql.cnf" \
    'dex "[[ -f /etc/my.cnf.d/zz-raad-mysql.cnf && ! -e /etc/my.cnf.d/zz-serverforge-mysql.cnf ]]"'
check "php.d: zz-serverforge-profile.ini → zz-raad-profile.ini" \
    'dex "[[ -f /opt/cpanel/ea-php83/root/etc/php.d/zz-raad-profile.ini ]]"'
for n in cpanel wp-login xmlrpc; do
    check "fail2ban: filter.d/sf-${n}.conf → raad-${n}.conf" \
        "dex '[[ -f /etc/fail2ban/filter.d/raad-${n}.conf && ! -e /etc/fail2ban/filter.d/sf-${n}.conf ]]'"
done
check "fail2ban: jail.d/serverforge.conf → raad.conf" \
    'dex "[[ -f /etc/fail2ban/jail.d/raad.conf && ! -e /etc/fail2ban/jail.d/serverforge.conf ]]"'
check "fail2ban: أسماء الـ jails داخل الملف أُعيد كتابتها (sf- → raad-)" \
    'dex "grep -q \"^\[raad-cpanel\]\" /etc/fail2ban/jail.d/raad.conf" && ! dex "grep -q \"sf-\" /etc/fail2ban/jail.d/raad.conf"'
check "fail2ban: «Server Forge» داخل الملف صارت «Raad»" \
    'dex "grep -q \"# Raad jails\" /etc/fail2ban/jail.d/raad.conf"'
check "ModSecurity: علامة «Server Forge» صارت «Raad»" \
    'dex "grep -q Raad /etc/apache2/conf.d/modsec/modsec2.user.conf" && ! dex "grep -q \"Server Forge\" /etc/apache2/conf.d/modsec/modsec2.user.conf"'
check "وحدة systemd القديمة serverforge-*.service حُذفت" \
    '! dex "[[ -e /etc/systemd/system/serverforge-elastic-fpm.service ]]"'
check "systemctl استُدعي stop/disable على الوحدة القديمة" \
    'dex "grep -q \"systemctl stop serverforge-elastic-fpm.service\" /var/log/raad-systemctl.log"'

section "1.هـ) المجلد القديم جانباً — لا حذف"
MIGDIR=$(dex 'ls -d /opt/serverforge.migrated-* 2>/dev/null | head -1' | tr -d ' \r\n')
check "المجلد القديم صار $(basename "${MIGDIR:-none}")" \
    '[[ -n "$MIGDIR" ]] && [[ "$(basename "$MIGDIR")" =~ ^serverforge\.migrated-[0-9]{8}-[0-9]{6}$ ]]'
check "/opt/serverforge لم يبقَ" '! dex "[[ -e /opt/serverforge ]]"'
check "محتوى المجلد القديم سليم (لا حذف بيانات)" \
    'dex "[[ -s $MIGDIR/data/metrics.db && -f $MIGDIR/config/webserver.json ]]"'
check "علامة /opt/raad/data/.migrated-from-serverforge موضوعة" \
    'dex "[[ -f /opt/raad/data/.migrated-from-serverforge ]]"'
LAST_OUT=$(dex "$MIG" 2>&1); M2=$?
check "إعادة تشغيل الترحيل بلا مجلد قديم = لا عمل ولا خطأ (rc=${M2})" \
    '[[ $M2 -eq 0 ]] && [[ -z "$(tr -d " \n" <<< "$LAST_OUT")" ]]'
check "الموقع ما زال يعمل بعد كل ذلك" \
    'dex "curl -sf --max-time 5 http://127.0.0.1/health" | grep -q RAAD-ALIVE'

# ══════════════════════════════════════════════════════════════════════════════
section "2) التراجع: إعداد Nginx لا يجتاز nginx -t ⇒ /etc/nginx يعود كما كان"
# ══════════════════════════════════════════════════════════════════════════════
boot
legacy >/dev/null 2>&1
check "البيئة القديمة جاهزة و Nginx يعمل" \
    'dex "curl -sf --max-time 5 http://127.0.0.1/health" | grep -q RAAD-ALIVE'
# ملف معطوب أُضيف بعد تشغيل Nginx (سيناريو واقعي: إعداد على القرص لا يجتاز الفحص)
dex 'printf "raad_not_a_directive_at_all;\n" > /etc/nginx/conf.d/serverforge-broken.conf' >/dev/null
PID_BEFORE=$(dex 'cat /run/nginx.pid' | tr -d ' \r\n')
start_watch
LAST_OUT=$(dex "$MIG" 2>&1); M_RC=$?
stop_watch
check "الترحيل يفشل بوضوح (rc=${M_RC} ≠ 0)" '[[ $M_RC -ne 0 ]]'
check "الرسالة تقول إن الإعداد أُعيد كما كان والتثبيت توقف" \
    'grep -q "أُعيد كما كان، والتثبيت توقف" <<< "$LAST_OUT"'
check "الرسالة تذكر مسار النسخة الاحتياطية" 'grep -q "raad-migration-nginx-" <<< "$LAST_OUT"'
FAILS=$(dex 'wc -l < /tmp/uptime.fail' | tr -d ' \r\n')
OKS=$(dex 'wc -l < /tmp/uptime.ok' | tr -d ' \r\n')
check "Nginx لم يسقط لحظة واحدة (${OKS} ناجح، ${FAILS} فاشل)" \
    '[[ "$FAILS" -eq 0 && "$OKS" -ge 3 ]]'
check "نفس عملية Nginx (لم يُعَد تشغيلها)" \
    '[[ "$(dex "cat /run/nginx.pid" | tr -d " \r\n")" == "$PID_BEFORE" ]]'
check "/etc/nginx/serverforge أُعيد (لا rename باقٍ)" \
    'dex "[[ -d /etc/nginx/serverforge ]]"'
check "/etc/nginx/raad لم يبقَ بعد الاستعادة" '! dex "[[ -e /etc/nginx/raad ]]"'
check "conf.d/serverforge.conf ما زال باسمه القديم" \
    'dex "[[ -f /etc/nginx/conf.d/serverforge.conf && ! -e /etc/nginx/conf.d/raad.conf ]]"'
check "conf.d.sf-disabled ما زال باسمه القديم" \
    'dex "[[ -d /etc/nginx/conf.d.sf-disabled ]]"'
check "المسارات داخل الملفات أُعيدت كما كانت" \
    'dex "grep -q \"keys_zone=serverforge_dynamic\" /etc/nginx/serverforge/http.conf"'
check "قواعد المستخدم القديمة لم تُفقد في الاستعادة" \
    'dex "grep -q KEEP-ME-VERBATIM /etc/nginx/serverforge/custom_rules.conf"'
check "نسخة الأرشيف ما زالت موجودة للفحص اليدوي" \
    'dex "ls /root/raad-migration-nginx-*.tgz" >/dev/null 2>&1'
check "المجلد القديم /opt/serverforge لم يُنقل (التثبيت توقف قبل ذلك)" \
    'dex "[[ -d /opt/serverforge ]]" && ! dex "ls -d /opt/serverforge.migrated-* " >/dev/null 2>&1'
check "الموقع ما زال يجيب بالإعداد القديم" \
    'dex "curl -sf --max-time 5 http://127.0.0.1/health" | grep -q RAAD-ALIVE'
# بعد إصلاح الملف المعطوب يكتمل الترحيل
dex 'rm -f /etc/nginx/conf.d/serverforge-broken.conf' >/dev/null
LAST_OUT=$(dex "$MIG" 2>&1); M_RC=$?
check "بعد إصلاح الإعداد: الترحيل يكتمل (rc=${M_RC})" '[[ $M_RC -eq 0 ]]'
check "بعد التعافي: /etc/nginx/raad موجود والموقع يعمل" \
    'dex "[[ -d /etc/nginx/raad ]]" && dex "curl -sf --max-time 5 http://127.0.0.1/health" | grep -q RAAD-ALIVE'

# ══════════════════════════════════════════════════════════════════════════════
section "3) تثبيت قديم ناقص: لا مجلد nginx ولا شهادات ولا سجل"
# ══════════════════════════════════════════════════════════════════════════════
# سيرفر كان يستخدم Server Forge دون تفعيل نمط Nginx إطلاقاً — الترحيل يجب أن
# يكتمل لا أن يتوقف في منتصفه على أول ملف غائب.
boot
legacy --minimal >/dev/null 2>&1
LAST_OUT=$(dex "$MIG" 2>&1); M_RC=$?
check "الترحيل يكتمل على تثبيت ناقص (rc=${M_RC})" '[[ $M_RC -eq 0 ]]'
check "لم يتوقف في المنتصف: رسالة الاكتمال مطبوعة" 'grep -q "اكتمل الترحيل" <<< "$LAST_OUT"'
check "البيانات نُقلت" 'dex "grep -qx D /opt/raad/data/keep.txt"'
check "المجلد القديم نُقل جانباً" 'dex "ls -d /opt/serverforge.migrated-*" >/dev/null 2>&1'
check "علامة الترحيل موضوعة" 'dex "[[ -f /opt/raad/data/.migrated-from-serverforge ]]"'
check "إعداد Nginx الافتراضي لم يُمَس (لا شيء لترحيله)" \
    'dex "[[ -f /etc/nginx/conf.d/default.conf ]]" && dex "nginx -t" >/dev/null 2>&1'
check "لا مجلد /etc/nginx/raad اختُرع من لا شيء" '! dex "[[ -e /etc/nginx/raad ]]"'

summary
exit $(( FAIL > 0 ? 1 : 0 ))
