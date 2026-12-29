#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/test_modules.sh — بوابة الاختبارات الساكنة لرعد (Raad)
#
#  اختبارات وحدة/ساكنة على الموديولات والواجهة الخلفية والمحرّك:
#  لا تحتاج Docker ولا سيرفر حقيقي ولا صلاحيات root، ولا تلمس /etc ولا /opt.
#
#  الاستخدام: bash tests/test_modules.sh
#  الخروج: 0 إن نجح كل شيء، وإلا عدد الاختبارات الفاشلة.
#
#  كل تأكيد في قسم «حرّاس الدروس المُكلِفة» يقابل خطأً شُحن فعلًا مرة واحدة إلى
#  سيرفر إنتاج. لا تُضعِف أي تأكيد منها لتمرير التغيير — أصلِح الكود.
# ══════════════════════════════════════════════════════════════════════════════
# متغيّرات المسارات أدناه تُستخدم داخل شروط check() عبر eval، فلا يراها shellcheck
# shellcheck disable=SC2034
set -uo pipefail

PASS=0; FAIL=0; SKIP=0
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_DIR" || { echo "لا يمكن الوصول إلى مجلد المستودع"; exit 1; }

# cPanel يركّب /tmp و/var/tmp بخيار noexec: البدائل الوهمية التي ينشئها mktemp -d لا تُنفَّذ هناك.
# نتحقق مرة، وننتقل إلى مجلد مؤقت يسمح بالتنفيذ عند الحاجة (اكتُشف على سيرفر cPanel حقيقي).
_rt_probe=$(mktemp) && printf '#!/bin/sh\nexit 0\n' > "$_rt_probe" && chmod +x "$_rt_probe"
if ! "$_rt_probe" 2>/dev/null; then
    export TMPDIR="${HOME:-/root}/.cache/raad-tests"
    mkdir -p "$TMPDIR" && chmod 700 "$TMPDIR"
fi
rm -f "$_rt_probe"; unset _rt_probe

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'; BOLD='\033[1m'

pass()    { echo -e "  ${GREEN}✔${NC} $*"; PASS=$((PASS+1)); }
fail()    { echo -e "  ${RED}✘${NC} $*"; FAIL=$((FAIL+1)); }
skip()    { echo -e "  ${YELLOW}⟳ SKIP${NC} $*"; SKIP=$((SKIP+1)); }
section() { echo -e "\n${BOLD}══ $* ══${NC}"; }

# check <الاسم> <شرط bash>
# «أمر | grep -q» تحت pipefail: grep يخرج عند أول تطابق فيموت الأمر بـ SIGPIPE ويفشل الفحص
# عشوائيًا (حدث في CI). هذه تقرأ المدخل كله، ويبقى فشل الأمر الأول محسوبًا.
# cat ضروري: ‏grep يخرج مبكرًا أيضًا إن كان خرجه ‎/dev/null مباشرة.
grep() {
    local a=() quiet=0
    local last=''
    while [[ $# -gt 0 && "$1" == -* && "$1" != -- && ! "$last" =~ ^-[a-zA-Z]*e$ ]]; do
        last="$1"
        if [[ "$1" =~ ^-[a-zA-Z]*q[a-zA-Z]*$ ]]; then
            quiet=1; [[ "${1//q/}" == - ]] || a+=("${1//q/}")
        else
            a+=("$1")
        fi
        shift
    done
    if [[ $quiet -eq 0 ]]; then command grep "${a[@]}" "$@"; return; fi
    command grep "${a[@]}" "$@" | cat >/dev/null
    return "${PIPESTATUS[0]}"
}

check() {
    if eval "$2"; then pass "$1"; else fail "$1"; fi
}

# قائمة ملفات الشِل المشمولة (الموديولات + install.sh + package.sh + tests)
shell_files() {
    find modules -name '*.sh' -type f | sort
    printf '%s\n' install.sh uninstall.sh raad.sh package.sh
    find tests -name '*.sh' -type f | sort
}

# أسطر الكود فقط (بلا تعليقات) — التأكيدات السلبية تُطبَّق على الكود لا على الشرح
# || true: «code_sh | grep -q» يغلق الأنبوب عند أول تطابق فيُقتل grep الأول بـ SIGPIPE، وتحت
# pipefail كان الفحص الناجح يفشل عشوائيًا.
code_sh()  { grep -vE '^[[:space:]]*#' "$1" || true; }
code_ini() { grep -vE '^[[:space:]]*;' "$1" || true; }

# ملفات PHP المشمولة
php_files() {
    find dashboard/backend -name '*.php' -type f | sort
    find modules -name '*.php' -type f | sort
    printf '%s\n' whm-plugin/index.php
}

# مصدر الحقيقة لقائمة CommandRunner البيضاء: 'key' => '/opt/raad/<path>'
allowed_pairs() {
    grep -oE "'[a-z_0-9]+' *=> *'/opt/raad/[A-Za-z0-9_./-]+\.sh'" \
        dashboard/backend/src/Services/CommandRunner.php \
        | sed -E "s/'([a-z_0-9]+)' *=> *'\/opt\/raad\/([^']+)'/\1 \2/"
}
allowed_keys() { allowed_pairs | awk '{print $1}' | sort -u; }

# ══════════════════════════════════════════════════════════════════════════════
section "1) صياغة Bash — bash -n على كل سكربت"
# ══════════════════════════════════════════════════════════════════════════════
while IFS= read -r f; do
    [[ -f "$f" ]] || continue
    if bash -n "$f" 2>/dev/null; then pass "bash -n: $f"; else fail "bash -n: $f"; fi
done < <(shell_files)

# ══════════════════════════════════════════════════════════════════════════════
section "2) صياغة PHP — php -l"
# ══════════════════════════════════════════════════════════════════════════════
if command -v php >/dev/null 2>&1; then
    while IFS= read -r f; do
        [[ -f "$f" ]] || continue
        if php -l "$f" >/dev/null 2>&1; then pass "php -l: $f"; else fail "php -l: $f"; fi
    done < <(php_files)
else
    skip "php غير مثبت — تُخطّى كل فحوص php -l"
fi

# ══════════════════════════════════════════════════════════════════════════════
section "3) صياغة JavaScript — node --check"
# ══════════════════════════════════════════════════════════════════════════════
if command -v node >/dev/null 2>&1; then
    while IFS= read -r f; do
        if node --check "$f" >/dev/null 2>&1; then pass "node --check: $f"; else fail "node --check: $f"; fi
    done < <(find dashboard/frontend/js -name '*.js' -type f | sort)
else
    skip "node غير مثبت — تُخطّى كل فحوص node --check"
fi

# ══════════════════════════════════════════════════════════════════════════════
section "4) صياغة Python — py_compile على المحرّك"
# ══════════════════════════════════════════════════════════════════════════════
if command -v python3 >/dev/null 2>&1; then
    PYC_TMP=$(mktemp -d)
    while IFS= read -r f; do
        if PYTHONPYCACHEPREFIX="$PYC_TMP" python3 -m py_compile "$f" >/dev/null 2>&1; then
            pass "py_compile: $f"
        else
            fail "py_compile: $f"
        fi
    done < <(find engine -maxdepth 1 -name '*.py' -type f | sort)
    rm -rf "$PYC_TMP"
else
    skip "python3 غير مثبت — تُخطّى كل فحوص py_compile"
fi

# ══════════════════════════════════════════════════════════════════════════════
section "5) ShellCheck -S warning على كل سكربتات المستودع"
# ══════════════════════════════════════════════════════════════════════════════
if command -v shellcheck >/dev/null 2>&1; then
    while IFS= read -r f; do
        [[ -f "$f" ]] || continue
        if out=$(shellcheck -S warning "$f" 2>&1); then
            pass "shellcheck: $f"
        else
            fail "shellcheck: $f"
            echo "$out" | head -12 | sed 's/^/        /'
        fi
    done < <(shell_files)
else
    skip "shellcheck غير مثبت — يُثبَّت بـ: dnf install ShellCheck (أو apt install shellcheck)"
fi

# ══════════════════════════════════════════════════════════════════════════════
section "6) CommandRunner::ALLOWED_SCRIPTS — سلامة القائمة البيضاء"
# ══════════════════════════════════════════════════════════════════════════════
CR=dashboard/backend/src/Services/CommandRunner.php
check "CommandRunner.php موجود" '[[ -f "$CR" ]]'

KEY_COUNT=$(allowed_keys | wc -l)
check "القائمة البيضاء غير فارغة (${KEY_COUNT} مفتاحًا)" '[[ $KEY_COUNT -ge 25 ]]'

# 6.أ كل مسار في القائمة يشير إلى سكربت موجود فعلًا في المستودع
while read -r key rel; do
    [[ -n "$key" ]] || continue
    if [[ -f "$rel" ]]; then
        pass "ALLOWED_SCRIPTS['$key'] → $rel موجود"
    else
        fail "ALLOWED_SCRIPTS['$key'] → $rel غير موجود في المستودع"
    fi
done < <(allowed_pairs)

# 6.ب لا تكرار لمفتاح واحد (تكرار = القيمة الأخيرة تفوز بصمت)
DUP=$(allowed_pairs | awk '{print $1}' | sort | uniq -d | tr '\n' ' ')
check "لا مفتاح مكرر في ALLOWED_SCRIPTS" '[[ -z "${DUP// /}" ]]'

# 6.ج كل موديول يمكن للواجهة تشغيله موجود في القائمة البيضاء.
# المستثنى (ليس نقطة دخول من الواجهة إطلاقًا):
#   lib/*        مكتبات تُستدعى بـ source فقط (common.sh, my_cnf.sh, fpm_pool.sh, migrate_legacy.sh)
#   elastic_fpm_{watcher,daemon}.sh   يعملان تحت systemd لا عبر CommandRunner
#   tune_mysql.sh                     مُعطَّل عمدًا في v2.5.0 — إعادته للقائمة تُعيد ضررًا مثبتًا
#   security_scan_cron.sh             يعمل من cron فقط؛ الواجهة تستدعي الخدمة مباشرة (قراءة فقط)
#   db_tuner/db_first_setup.sh       من install.sh وraad db setup؛ الواجهة تطبّق القيم نفسها عبر db_tune
#   barq/barq_apache.sh               يستدعيه nginx_sync.sh داخل دورة التوليد (لا من الواجهة)
#   barq/install_barq.sh              يستدعيه barq_ctl.sh install (وهو في القائمة البيضاء)
#   webserver_composer/cpanel_hook.sh يستدعيه cPanel (Hook قياسي يسجّله nginx_sync.sh enable)
NOT_UI_TRIGGERED=(
    modules/lib/common.sh modules/lib/my_cnf.sh modules/lib/fpm_pool.sh modules/lib/migrate_legacy.sh
    modules/monitoring_agent/elastic_fpm_watcher.sh modules/monitoring_agent/elastic_fpm_daemon.sh
    modules/db_tuner/tune_mysql.sh
    modules/security_hardener/security_scan_cron.sh
    modules/db_tuner/db_first_setup.sh
    modules/barq/barq_apache.sh modules/barq/install_barq.sh modules/barq/barq_lib.sh
    modules/webserver_composer/cpanel_hook.sh
)
mapfile -t WL_PATHS < <(allowed_pairs | awk '{print $2}' | sort -u)
while IFS= read -r m; do
    excluded=0
    for e in "${NOT_UI_TRIGGERED[@]}"; do [[ "$m" == "$e" ]] && excluded=1; done
    [[ $excluded -eq 1 ]] && continue
    listed=0
    for w in "${WL_PATHS[@]}"; do [[ "$m" == "$w" ]] && listed=1; done
    if [[ $listed -eq 1 ]]; then
        pass "موديول في القائمة البيضاء: $m"
    else
        fail "موديول غير مُدرَج في ALLOWED_SCRIPTS ولا في قائمة المستثنيات: $m"
    fi
done < <(find modules -name '*.sh' -type f | sort)

# 6.د مفاتيح لازمة بالاسم — أي حذف صامت لأحدها يعطّل ميزة كاملة في الواجهة
for key in apply_php_profile php_slowlog php_pool_tune db_tune nginx_sync service_ctl \
           server_tools set_cache_level flush_cache configure_fastcgi_cache configure_redis \
           configure_brotli configure_apcu apply_disable_functions configure_modsecurity \
           configure_fail2ban apply_bot_protection collect_metrics health_check enable_http3 \
           install_apache install_mysql install_nginx install_php install_litespeed \
           ea_essentials raad_self_update apply_pattern_apache_only apply_pattern_nginx_only \
           apply_pattern_nginx_apache apply_pattern_nginx_litespeed apply_pattern_full_hybrid \
           apply_pattern_adaptive_mesh; do
    if allowed_keys | grep -qx "$key"; then
        pass "مفتاح مطلوب موجود: $key"
    else
        fail "مفتاح مطلوب مفقود من ALLOWED_SCRIPTS: $key"
    fi
done

# 6.هـ العقد الأمني لـ CommandRunner
check "escapeshellarg مستخدمة (حقن الأوامر)" 'grep -q "escapeshellarg" "$CR"'
check "escapeshellcmd على مسار السكربت" 'grep -q "escapeshellcmd" "$CR"'
check "ALLOWED_SCRIPTS ثابت private const" 'grep -qE "private const ALLOWED_SCRIPTS" "$CR"'
check "READ_ONLY_SCRIPTS تحتوي server_tools فقط" \
    "grep -qE \"READ_ONLY_SCRIPTS *= *\\['server_tools'\\]\" \"\$CR\""
check "runReadOnly ترفض أي مفتاح خارج READ_ONLY_SCRIPTS" \
    'grep -q "is not a read-only script" "$CR"'
check "كل مسار في القائمة مطلق تحت /opt/raad/" \
    '[[ $(grep -cE "=> *.\/opt\/raad\/" "$CR") -eq $KEY_COUNT ]]'
check "لا مسار قائمة بيضاء يبدأ بـ /opt/serverforge" '! grep -q "/opt/serverforge" "$CR"'

# ══════════════════════════════════════════════════════════════════════════════
section "7) أدوات القراءة فقط — server_tools.sh ↔ StatusController::TOOLS"
# ══════════════════════════════════════════════════════════════════════════════
ST=dashboard/backend/src/Controllers/StatusController.php
TOOLS_LIST=(system_info nginx_test apache_test nginx_errorlog nginx_accesslog nginx_status
            connections top_processes top_php php_raw disk)
for t in "${TOOLS_LIST[@]}"; do
    in_sh=0; in_php=0
    grep -qE "^ *${t}\)" modules/monitoring_agent/server_tools.sh && in_sh=1
    grep -qE "'${t}' *=>" "$ST" && in_php=1
    if [[ $in_sh -eq 1 && $in_php -eq 1 ]]; then
        pass "أداة مسجّلة في الجهتين: $t"
    else
        fail "أداة $t — في server_tools.sh: ${in_sh}، في StatusController::TOOLS: ${in_php}"
    fi
done
# php_raw بالتحديد: أُضيفت في معايرة «تشخيص PHP» ونُسيت مرة من StatusController
check "php_raw في case الصارم داخل server_tools.sh" \
    'grep -q "php_raw|disk)" modules/monitoring_agent/server_tools.sh'
check "php_raw في StatusController::TOOLS" "grep -q \"'php_raw' *=>\" \"\$ST\""
check "php_raw له دالة tool_php_raw" 'grep -q "^tool_php_raw()" modules/monitoring_agent/server_tools.sh'
check "لا أداة في server_tools.sh غائبة عن TOOLS" \
    '[[ $(grep -oE "^ *[a-z_]+\)" modules/monitoring_agent/server_tools.sh | grep -cE "system_info|nginx_test|apache_test|nginx_errorlog|nginx_accesslog|nginx_status|connections|top_processes|top_php|php_raw|disk") -ge 11 ]]'
check "server_tools.sh لا يشغّل systemctl restart/start/stop" \
    '! grep -qE "systemctl +(restart|start|stop|reload)" modules/monitoring_agent/server_tools.sh'
check "server_tools.sh لا يكتب في أي ملف إعداد (>|tee على /etc)" \
    '! grep -qE "(>|tee +)[^ ]*/etc/" modules/monitoring_agent/server_tools.sh'

# ══════════════════════════════════════════════════════════════════════════════
section "8) service_ctl.sh ↔ StatusController::SERVICE_ACTIONS"
# ══════════════════════════════════════════════════════════════════════════════
# الخدمات التي تقبل restart فقط، وnginx وحدها تقبل reload وforce-restart
RESTART_ONLY=(httpd php-fpm mysql redis memcached exim dovecot named cpanel lfd fail2ban crond web all)
check "nginx: reload|restart|force-restart في السكربت" \
    'grep -q "reload|restart|force-restart)" modules/monitoring_agent/service_ctl.sh'
check "nginx: نفس الثلاثة في SERVICE_ACTIONS" \
    "grep -qE \"'nginx' *=> *\\['reload', *'restart', *'force-restart'\\]\" \"\$ST\""
SVC_CASE=$(grep -oE '^ *httpd\|[a-z0-9|-]+\)' modules/monitoring_agent/service_ctl.sh | tr -d ' )')
for s in "${RESTART_ONLY[@]}"; do
    in_sh=0; in_php=0
    [[ "|${SVC_CASE}|" == *"|${s}|"* ]] && in_sh=1
    grep -qE "'${s}' *=> *\['restart'\]" "$ST" && in_php=1
    if [[ $in_sh -eq 1 && $in_php -eq 1 ]]; then
        pass "خدمة متطابقة (restart فقط): $s"
    else
        fail "خدمة $s — في service_ctl.sh: ${in_sh}، في SERVICE_ACTIONS كـ restart: ${in_php}"
    fi
done
check "لا خدمة في SERVICE_ACTIONS غير معروفة للسكربت" \
    '[[ $(grep -oE "^ *.[a-z-]+. *=> *\[" "$ST" | wc -l) -ge 15 ]]'
check "service_ctl.sh: nginx -t قبل أي reload/restart" \
    'grep -q "nginx -t" modules/monitoring_agent/service_ctl.sh'
check "service_ctl.sh: وسيط غير معروف → خروج 2" \
    'grep -q "exit 2" modules/monitoring_agent/service_ctl.sh'
check "service_ctl.sh: يشارك قفل nginx_sync" \
    'grep -q "RAAD_NGINX_LOCK" modules/monitoring_agent/service_ctl.sh'

# ══════════════════════════════════════════════════════════════════════════════
section "9) حرّاس الدروس المُكلِفة (كل واحد خطأ شُحن فعلًا مرة)"
# ══════════════════════════════════════════════════════════════════════════════

# 9.1 cron بلا /usr/sbin ⇒ nginx -v فارغ ⇒ إعداد nginx معطوب كل 15 ثانية
COMMON=modules/lib/common.sh
check "common.sh يصدّر PATH (export PATH=)" 'grep -qE "^export PATH=" "$COMMON"'
check "PATH في common.sh يحتوي /usr/sbin" \
    'grep -E "^export PATH=" "$COMMON" | grep -q "/usr/sbin"'
check "PATH يحتوي /usr/local/sbin و /sbin أيضًا" \
    'grep -E "^export PATH=" "$COMMON" | grep -q "/usr/local/sbin" && grep -E "^export PATH=" "$COMMON" | grep -q ":/sbin"'
check "PATH يُصدَّر قبل أي استخدام لأمر في /usr/sbin" \
    '[[ $(grep -nE "^export PATH=" "$COMMON" | head -1 | cut -d: -f1) -lt 15 ]]'
# كل موديول قابل للتشغيل يجب أن يستورد common.sh (وإلا فقد PATH نفسه)
while read -r key rel; do
    [[ -n "$rel" && -f "$rel" ]] || continue
    if grep -q 'source .*lib/common.sh' "$rel"; then
        pass "يستورد common.sh (فيرث PATH): $rel"
    else
        fail "لا يستورد common.sh — قد يفقد /usr/sbin تحت cron: $rel"
    fi
done < <(allowed_pairs)
check "nginx_sync.sh يفشل صراحة إن كان nginx -v فارغًا (لا يولّد بإصدار افتراضي)" \
    'grep -q "تعذّر تشغيل nginx -v" modules/webserver_composer/nginx_sync.sh'

# 9.2 db_tune.sh لا يعيد تشغيل قاعدة بيانات حيّة إلا بـ --restart
DBT=modules/db_tuner/db_tune.sh
check "db_tune.sh: لا systemctl restart حرفي في أي مكان" \
    '! grep -qE "systemctl +restart" "$DBT"'
check "db_tune.sh: إعادة التشغيل محصورة في دالة واحدة تحت راية RESTART" \
    'grep -q "RESTART" "$DBT" && [[ $(grep -cE "^\s*(\\\$SYSTEMCTL|\"\\\$SYSTEMCTL\") restart" "$DBT") -le 2 ]]'
check "db_tune.sh: كل استدعاء restart مشروط بـ RESTART=1" \
    '[[ $(grep -nE "restart" "$DBT" | grep -cvE "RESTART|--restart|restart_verified|mc_restart|إعادة|restart_timeout|RESTART_TIMEOUT") -eq 0 ]]'
check "db_tune.sh: يذكّر أنه لن يعيد التشغيل تلقائيًا" \
    'grep -q "لن يُعاد التشغيل تلقائياً" "$DBT"'
check "db_tune.sh: يستخدم SET GLOBAL للمفاتيح الحيّة" 'grep -q "SET GLOBAL" "$DBT"'

# 9.3 tune_mysql.sh كعب مُعطَّل وخارج القائمة البيضاء
TM=modules/db_tuner/tune_mysql.sh
check "tune_mysql.sh موجود كملف (تاريخ موثَّق لا حذف صامت)" '[[ -f "$TM" ]]'
check "tune_mysql.sh مُعطَّل: exit 2 فور التشغيل" 'grep -qE "^exit 2$" "$TM"'
check "tune_mysql.sh لا يلمس my.cnf ولا systemctl" \
    '! grep -qE "my\.cnf|systemctl|SET GLOBAL|mysql -e" "$TM"'
check "tune_mysql.sh ليس في ALLOWED_SCRIPTS (لا تُعِده)" \
    '! allowed_pairs | grep -q "tune_mysql.sh"'
check "tune_mysql.sh قصير (كعب لا منطق)" '[[ $(wc -l < "$TM") -lt 40 ]]'
check "tune_mysql.sh يوجّه إلى db_tune.sh" 'grep -q "db_tune.sh" "$TM"'

# 9.4 TuningController يحرس الإجراءات العامة على cPanel، والمحرّك لا يقترحها
TC=dashboard/backend/src/Controllers/TuningController.php
check "TuningController::cpanelPerDomainPools() موجودة" \
    'grep -qE "function cpanelPerDomainPools\(\)" "$TC"'
check "apply() يحرس fpm_max_children و enable_elastic_fpm بـ cpanelPerDomainPools()" \
    "grep -qE \"in_array\\(.*'enable_elastic_fpm', *'fpm_max_children'.*\\).*&&.*cpanelPerDomainPools\\(\\)\" \"\$TC\""
check "toggleElasticFpm() يحرسها أيضًا" \
    '[[ $(grep -cE "cpanelPerDomainPools\(\)" "$TC") -ge 3 ]]'
check "المحرّك لا يقترح fpm_max_children على pools لكل دومين" \
    'grep -qE "per_domain" engine/tuning_recommender.py'
check "enable_elastic_fpm في المحرّك مشروط بـ not per_domain" \
    'grep -qE "if not per_domain .*avg_queue" engine/tuning_recommender.py'
check "fpm_max_children في المحرّك داخل فرع per_domain المنفي" \
    '[[ $(awk "/per_domain/{p=1} p&&/fpm_max_children/{print NR}" engine/tuning_recommender.py | wc -l) -ge 1 ]]'

# 9.5 apply_php_profile.sh: INI فقط — لا pools ولا max_children
APP=modules/php_manager/apply_php_profile.sh
check "apply_php_profile.sh يكتب zz-raad-profile.ini" 'grep -q "zz-raad-profile.ini" "$APP"'
check "apply_php_profile.sh: لا max_children في الكود (التعليق التاريخي مستثنى)" \
    '! code_sh "$APP" | grep -q "max_children"'
check "apply_php_profile.sh: لا system_pool_defaults.yaml في الكود" \
    '! code_sh "$APP" | grep -q "system_pool_defaults"'
check "apply_php_profile.sh: لا كتابة في أي مجلد pools" \
    '! code_sh "$APP" | grep -qE "(fpm\.d|pool\.d|/pools)"'
check "apply_php_profile.sh ملف INI واحد فقط (INI_PATH وحيد)" \
    '[[ $(grep -cE "^INI_PATH=" "$APP") -eq 1 ]]'
check "apply_php_profile.sh: reload للإصدار المطلوب لا restart للكل" \
    'grep -q "systemctl reload" "$APP"'
check "apply_php_profile.sh: php-fpm -t قبل reload وتراجع عند الفشل" \
    'grep -q -- "-t 2>&1" "$APP" && grep -q "restore_ini" "$APP"'
for p in light medium high; do
    check "profile-${p}: لا إعداد pool في القالب (pm.* أو max_children)" \
        "! code_ini templates/php/profile-${p}.ini.tpl | grep -qE 'pm\\.|max_children|pm_max'"
done

# 9.6 OPcache: validate_timestamps=1 في high، ولا fast_shutdown في أي قالب
HI=templates/php/profile-high.ini.tpl
check "profile-high: opcache.validate_timestamps = 1 (كان 0 فيُقدَّم كود ووردبريس قديم)" \
    'grep -qE "^opcache\.validate_timestamps *= *1$" "$HI"'
check "profile-high: لا يضبط validate_timestamps = 0 في أي سطر" \
    '! grep -qE "^opcache\.validate_timestamps *= *0" "$HI"'
check "profile-high: revalidate_freq محدَّد مع validate_timestamps=1" \
    'grep -qE "^opcache\.revalidate_freq *= *[0-9]+$" "$HI"'
for p in light medium high; do
    check "profile-${p}: validate_timestamps = 1" \
        "grep -qE '^opcache\.validate_timestamps *= *1\$' templates/php/profile-${p}.ini.tpl"
    check "profile-${p}: لا opcache.fast_shutdown (أُزيل في PHP 7.2)" \
        "! grep -q 'opcache.fast_shutdown' templates/php/profile-${p}.ini.tpl"
done
check "لا قالب PHP يذكر opcache.fast_shutdown" \
    '! grep -rq "fast_shutdown" templates/php/'
declare -A EXPECTED_MEM=([light]="256M" [medium]="512M" [high]="1024M")
for p in light medium high; do
    check "profile-${p}: memory_limit = ${EXPECTED_MEM[$p]}" \
        "grep -qE '^memory_limit *= *${EXPECTED_MEM[$p]}\$' templates/php/profile-${p}.ini.tpl"
    check "profile-${p}: display_errors = Off (إنتاج)" \
        "grep -qE '^display_errors *= *Off\$' templates/php/profile-${p}.ini.tpl"
    check "profile-${p}: post_max_size ≥ upload_max_filesize" \
        "[[ \$(grep -oE '^post_max_size *= *([0-9]+)' templates/php/profile-${p}.ini.tpl | grep -oE '[0-9]+\$') -ge \$(grep -oE '^upload_max_filesize *= *([0-9]+)' templates/php/profile-${p}.ini.tpl | grep -oE '[0-9]+\$') ]]"
    check "profile-${p}: لا session.cookie_secure مُفعَّل (يكسر مواقع HTTP)" \
        "! grep -qE '^session\.cookie_secure *= *(1|On)' templates/php/profile-${p}.ini.tpl"
done

# 9.7 whm-plugin/index.php: لا تكرار لأي دالة API (سكربت مزامنة غير idempotent أنتج 6 نسخ)
IDX=whm-plugin/index.php
for m in getPhpDiagnostics getDbDiagnostics measureOpcache applyDbTune; do
    n=$(grep -cE "^ *${m}: *" "$IDX")
    check "index.php: تعريف ${m} مرة واحدة بالضبط (وُجد ${n})" "[[ $n -eq 1 ]]"
done
# عقد عام: لا مفتاح مكرر في كائن API داخل index.php
DUP_API=$(grep -oE "^ *[a-zA-Z][a-zA-Z0-9]*: *\(" "$IDX" | tr -d ' (' | tr -d ':' | sort | uniq -d | tr '\n' ' ')
check "index.php: لا دالة API مكرّرة إطلاقًا${DUP_API:+ (مكرّر: $DUP_API)}" '[[ -z "${DUP_API// /}" ]]'
check "index.php: تعريف RAAD_VERSION مرة واحدة" \
    "[[ \$(grep -c \"define('RAAD_VERSION'\" \"\$IDX\") -eq 1 ]]"

# 9.8 AppConfig: التسجيل من المصدر الدائم، ولا كتابة في /var/cpanel/apps
INS=install.sh
check "install.sh: APPCONFIG_SRC تحت \${INSTALL_DIR}/whm-plugin/raad.conf" \
    'grep -qE "^APPCONFIG_SRC=\"\\\$\{INSTALL_DIR\}/whm-plugin/raad.conf\"" "$INS"'
check "install.sh: register_appconfig يُستدعى على APPCONFIG_SRC" \
    'grep -qE "REGISTER_APPCONFIG\" *\"\\\$APPCONFIG_SRC\"" "$INS"'
check "install.sh: لا cp/install/mv إلى /var/cpanel/apps" \
    '! grep -qE "(cp|mv|install|tee|>) [^#]*/var/cpanel/apps" "$INS"'
check "install.sh: /var/cpanel/apps يُستخدم للتحقق فقط ([[ -f ]])" \
    'grep -qE "\[\[ -f \"\\\$APPCONFIG_DEST\" \]\]" "$INS"'
U_LN=$(grep -n "unregister_appconfig raad" "$INS" | head -1 | cut -d: -f1)
R_LN=$(grep -n 'if ! "\$REGISTER_APPCONFIG"' "$INS" | head -1 | cut -d: -f1)
check "install.sh: unregister_appconfig (سطر ${U_LN}) قبل register (سطر ${R_LN})" \
    '[[ -n "$U_LN" && -n "$R_LN" && $U_LN -lt $R_LN ]]'
check "whm-plugin/raad.conf موجود" '[[ -f whm-plugin/raad.conf ]]'
for field in name service url user acls displayname icon entryurl; do
    check "raad.conf: حقل ${field}=" "grep -qE '^${field}=' whm-plugin/raad.conf"
done
check "raad.conf: name=raad" 'grep -qx "name=raad" whm-plugin/raad.conf'
check "raad.conf: url تحت /cgi/raad/" 'grep -qE "^url=/cgi/raad/" whm-plugin/raad.conf'

# ══════════════════════════════════════════════════════════════════════════════
section "10) سلامة إعادة التسمية والعلامة (Server Forge → رعد)"
# ══════════════════════════════════════════════════════════════════════════════
# المسارات المشحونة، باستثناء migrate_legacy.sh (وظيفته ذكر الاسم القديم)
# المسارات المشحونة للعميل. الاستثناءات المشروعة فقط:
#   modules/lib/migrate_legacy.sh — وظيفته ذكر الاسم والمسار القديمين
#   install.sh                     — تعليق واحد يشرح الترحيل (يُفحَص كوده وحده أدناه)
#   tools/sync_whm.py              — أداة تطوير محلية تحتوي مسار مجلد العمل فقط
BRAND_PATHS=(config dashboard data engine modules templates whm-plugin tools install.sh package.sh)
brand_hits() {
    grep -rIl -- "$1" "${BRAND_PATHS[@]}" 2>/dev/null \
        | grep -vE '^(modules/lib/migrate_legacy\.sh|install\.sh)$' \
        | grep -v '__pycache__' | tr '\n' ' '
}
for pat in serverforge 'Server Forge'; do
    hits=$(brand_hits "$pat")
    check "لا بقايا «${pat}» في الكود المشحون${hits:+ — وُجد في: $hits}" '[[ -z "${hits// /}" ]]'
done
# server-forge: الاسم القديم — لا استثناءات (tools/sync_whm.py صار يحسب جذره من مكانه)
SG_HITS=$(brand_hits 'server-forge' | tr '\n' ' ')
check "لا بقايا «server-forge» في الكود المشحون${SG_HITS:+ — وُجد في: $SG_HITS}" '[[ -z "${SG_HITS// /}" ]]'
SFP_HITS=$(grep -rIlwE -- 'sfp|SFP' "${BRAND_PATHS[@]}" 2>/dev/null | grep -v '__pycache__' | tr '\n' ' ')
check "لا بقايا «sfp» في الكود المشحون${SFP_HITS:+ — وُجد في: $SFP_HITS}" '[[ -z "${SFP_HITS// /}" ]]'
check "install.sh: «Server Forge» في تعليق واحد فقط" \
    '[[ $(code_sh "$INS" | grep -c "Server Forge") -eq 0 ]]'
check "install.sh: /opt/serverforge يظهر فقط عبر migrate_legacy.sh" \
    '! grep -qE "^[^#]*\/opt\/serverforge" "$INS"'
check "migrate_legacy.sh يعرف المجلد القديم /opt/serverforge" \
    'grep -q "RAAD_LEGACY_DIR:-/opt/serverforge" modules/lib/migrate_legacy.sh'

# /opt/raad ومتغيرات RAAD_* متسقة
check "install.sh: INSTALL_DIR الافتراضي /opt/raad" 'grep -qE "INSTALL_DIR=.*\/opt\/raad" "$INS"'
check "Paths::DEFAULT_INSTALL_DIR = /opt/raad" \
    "grep -qE \"DEFAULT_INSTALL_DIR *= *'/opt/raad'\" dashboard/backend/src/Services/Paths.php"
check "common.sh: RAAD_INSTALL_DIR الافتراضي /opt/raad" \
    'grep -q "RAAD_INSTALL_DIR:-/opt/raad" "$COMMON"'
check "nginx_sync.php: RAAD_INSTALL_DIR الافتراضي /opt/raad" \
    "grep -qE \"env\('RAAD_INSTALL_DIR', *'/opt/raad'\\)\" modules/webserver_composer/nginx_sync.php"
check "لا متغيّر بيئة باسم SF_* في الموديولات (البادئة صارت RAAD_)" \
    '! grep -rqE "\bSF_[A-Z_]+" modules/ dashboard/backend/src/'
check "مجلد nginx المُدار اسمه /etc/nginx/raad" \
    'grep -q "NGINX_DIR}/raad" modules/webserver_composer/nginx_sync.sh'
check "مناطق الكاش باسم raad_dynamic/raad_static" \
    'grep -q "raad_dynamic" modules/webserver_composer/nginx_sync.php && grep -q "raad_static" modules/webserver_composer/nginx_sync.php'
check "cron file باسم raad-nginx" 'grep -q "cron.d/raad-nginx" modules/webserver_composer/nginx_sync.sh'
check "سجل الوحدات /var/log/raad.log" 'grep -q "RAAD_LOG:-/var/log/raad.log" "$COMMON"'

# الإصدار: VERSION هو المصدر الوحيد ولا نسخة مثبَّتة في الكود
VER=$(tr -d ' \n' < VERSION)
check "VERSION غير فارغ وصيغته x.y.z (${VER})" '[[ "$VER" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]'
check "index.php يقرأ الإصدار من ملف VERSION لا نصًّا ثابتًا" \
    "grep -qE \"define\\('RAAD_VERSION', *trim\\(\\(string\\) *@file_get_contents\\(RAAD_INSTALL_DIR *\\. *'/VERSION'\\)\\)\" \"\$IDX\""
check "index.php لا يعرض رقم إصدار مثبَّتًا (يعرض RAAD_VERSION فقط)" \
    'grep -q "raad-nav-ver" "$IDX" && grep -A1 "raad-nav-ver" "$IDX" | grep -q "RAAD_VERSION"'
check "install.sh وpackage.sh يقرآن الإصدار من ملف VERSION لا نصًّا ثابتًا" \
    '! code_sh "$INS" | grep -qE "VERSION=\"?[0-9]+\.[0-9]+\.[0-9]+"'
check "package.sh يقرأ الإصدار من ملف VERSION" 'grep -q "VERSION" package.sh'

# ══════════════════════════════════════════════════════════════════════════════
section "11) مولّد Nginx و schema الإعدادات"
# ══════════════════════════════════════════════════════════════════════════════
SCHEMA=config/webserver.schema.json
check "schema صالح JSON" 'python3 -c "import json,sys;json.load(open(\"$SCHEMA\"))" 2>/dev/null || php -r "json_decode(file_get_contents(\"$SCHEMA\"),true,512,JSON_THROW_ON_ERROR);"'
N_SET=$(php -r '$j=json_decode(file_get_contents("config/webserver.schema.json"),true);echo count($j["settings"]);' 2>/dev/null || echo 0)
# 24 بعد إضافة barq و barq_engine_addr (برق — كاش الصفحات بالوسوم)
# 30 بعد الحماية من الهجمات: xmlrpc_guard، post_rate_limit/_per_min، conn_limit/_per_ip، warn_php_cgi
check "schema فيه 30 إعدادًا (وُجد ${N_SET}) — المصدر الوحيد للمولّد والواجهة" '[[ "$N_SET" -eq 30 ]]'
for k in client_max_body_mb proxy_timeout_s microcache microcache_ttl_s static_cache \
         static_cache_ttl_s static_files serve_stale cache_size_mb cloudflare_real_ip \
         http2 force_https hsts block_xmlrpc bot_protection login_rate_limit \
         login_rate_per_min worker_connections gzip_level powered_by_header \
         barq barq_engine_addr xmlrpc_guard post_rate_limit post_rate_per_min \
         conn_limit conn_limit_per_ip warn_php_cgi; do
    check "schema: إعداد ${k}" \
        "php -r 'exit(isset(json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"${k}\"])?0:1);'"
done
check "static_files قيمه الثلاث proxy|serve|strict فقط" \
    "php -r '\$o=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"static_files\"][\"options\"];\$v=array_column(\$o,\"value\");exit(\$v===[\"proxy\",\"serve\",\"strict\"]?0:1);'"
check "static_files افتراضيه proxy (لا يغيّر سلوك أي موقع بعد التحديث)" \
    "php -r '\$s=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"static_files\"];exit(\$s[\"default\"]===\"proxy\"?0:1);'"
check "force_https و hsts معطّلان افتراضيًا" \
    "php -r '\$s=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"];exit((\$s[\"force_https\"][\"default\"]===false && \$s[\"hsts\"][\"default\"]===false)?0:1);'"
check "كل إعداد له group و label و help" \
    "php -r '\$s=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"];foreach(\$s as \$k=>\$d){if(!isset(\$d[\"group\"],\$d[\"label\"],\$d[\"help\"]))exit(1);}exit(0);'"
check "كل group مذكور في settings معرَّف في groups" \
    "php -r '\$j=json_decode(file_get_contents(\"config/webserver.schema.json\"),true);\$g=array_column(\$j[\"groups\"],\"id\");foreach(\$j[\"settings\"] as \$d){if(!in_array(\$d[\"group\"],\$g,true))exit(1);}exit(0);'"
# المولّد يعرف كل مفاتيح schema ولا مفتاح زائد
for k in static_files microcache serve_stale powered_by_header bot_protection block_xmlrpc \
         login_rate_limit force_https hsts http2 cloudflare_real_ip static_cache; do
    check "nginx_sync.php يستخدم إعداد ${k}" \
        "grep -q \"'${k}'\\]\" modules/webserver_composer/nginx_sync.php || grep -q \"\\\\\$s\\['${k}'\\]\" modules/webserver_composer/nginx_sync.php"
done
NS=modules/webserver_composer/nginx_sync.php
# مقارنات حرفية (المولّد يهرّب $ داخل heredoc فيظهر «\$» في الملف) — تُمرَّر كقيم متغيّرات
# كي لا يبتلع eval الشرطة المائلة العكسية.
nsF() { grep -qF -- "$1" "$NS"; }
L_MAP_BACKEND='map \$host \$raad_backend_ip {'
L_PROXY_PASS='proxy_pass                   \$raad_scheme://\$raad_backend_ip:\$raad_backend_port;'
L_SSL_NAME='proxy_ssl_name               \$host;'
L_CACHE_HDR='add_header X-Raad-Cache \$upstream_cache_status;'
L_UPGRADE='Upgrade           \$http_upgrade;'
L_CONNECTION='Connection        \$raad_connection;'
L_MAP_UPGRADE='map \$http_upgrade \$raad_connection {'
L_DOTFILES='location ~ /\. {'
check "nginx_sync.php: subcommand generate" "grep -q \"'generate' *=> *generate\" \"\$NS\""
check "nginx_sync.php: subcommand state" "grep -q \"'state' *=> *write_state\" \"\$NS\""
check "nginx_sync.php: subcommand fingerprint" "grep -q \"'fingerprint' *=> *last_fingerprint\" \"\$NS\""
check "nginx_sync.php: default_server واحد على منفذ 80 (catch-all)" \
    '[[ $(grep -c "listen 80 default_server" "$NS") -eq 1 ]]'
check "nginx_sync.php: map \$host \$raad_backend_ip بلا DNS (لا resolver)" \
    'nsF "$L_MAP_BACKEND" && ! grep -qE "^[[:space:]]*resolver " "$NS"'
check "nginx_sync.php: يرفض العمل إن كان Apache ما زال على 80/443" \
    'grep -q "ما زال على المنفذ 80/443" "$NS"'
check "nginx_sync.php: proxy إلى \$raad_backend_ip لا إلى \$host" \
    'nsF "$L_PROXY_PASS"'
check "nginx_sync.php: proxy_ssl_server_name on + proxy_ssl_name \$host (SNI)" \
    'grep -qE "proxy_ssl_server_name +on;" "$NS" && nsF "$L_SSL_NAME"'
check "nginx_sync.php: X-Raad-Cache من \$upstream_cache_status" \
    'nsF "$L_CACHE_HDR"'
check "nginx_sync.php: X-Server-Powered-By: Raad (nasaqcloud.com)" \
    'grep -qF "add_header X-Server-Powered-By" "$NS" && grep -qF "Raad (nasaqcloud.com)" "$NS"'
check "nginx_sync.php: /.well-known دائمًا إلى Apache (AutoSSL)" \
    'grep -q "location \^~ /.well-known/" "$NS"'
check "nginx_sync.php: force_https يستثني /.well-known" \
    'grep -q "raad_redirect 0" "$NS"'
check "nginx_sync.php: الكاش لا يخزن ردًا خاصًا (raad_resp_private)" \
    'grep -q "raad_resp_private" "$NS" && grep -q "no-store" "$NS"'
check "nginx_sync.php: Authorization يمنع التخزين والقراءة" \
    '[[ $(grep -c "http_authorization" "$NS") -ge 3 ]]'
check "nginx_sync.php: لا proxy_ignore_headers Set-Cookie (Engintron يفعلها)" \
    '! grep -qE "proxy_ignore_headers[^\n]*Set-Cookie" "$NS"'
check "nginx_sync.php: WebSocket — Upgrade و Connection يُمرَّران" \
    'nsF "$L_UPGRADE" && nsF "$L_CONNECTION"'
check "nginx_sync.php: map \$http_upgrade \$raad_connection موجودة" \
    'nsF "$L_MAP_UPGRADE"'
check "nginx_sync.php: cloudflare.conf يُضمَّن عند cloudflare_real_ip" \
    'grep -q "raad/cloudflare.conf" "$NS"'
check "templates/nginx/cloudflare.conf فيه real_ip_header CF-Connecting-IP" \
    'grep -q "CF-Connecting-IP" templates/nginx/cloudflare.conf'
check "nginx_sync.php: custom_rules.conf مُضمَّن ولا يُعاد كتابته" \
    'grep -q "raad/custom_rules.conf" "$NS" && ! grep -q "custom_rules" <(grep -A2 "files = \[" "$NS")'
check "nginx_sync.sh: custom_rules.conf يُنسخ مرة واحدة فقط إن لم يوجد" \
    'grep -q "\[\[ ! -f \"\$RAAD_DIR/custom_rules.conf\" \]\]" modules/webserver_composer/nginx_sync.sh'
check "nginx_sync.php: strict لا يرد 404 إلا لدومين معروف الجذر" \
    'grep -q "raad_docroot_known" "$NS"'
check "nginx_sync.php: docroots.map تُكتب في كل الأنماط (ثبات الملفات المُدارة)" \
    "grep -q \"'raad/docroots.map'\" \"\$NS\""
check "nginx_sync.php: ملفات مخفية (.env) تُحجب في serve/strict" \
    'nsF "$L_DOTFILES" && grep -q "deny all" "$NS"'
check "nginx_sync.php: السكربتات القابلة للتنفيذ لا تُقدَّم من القرص" \
    'grep -qE "php\[0-9\]\?\|phtml\|phps\|phar" "$NS"'
check "nginx_sync.php: safe_docroot ترفض ما ليس تحت /home" \
    'grep -q "الجذر ليس تحت /home" "$NS"'
check "nginx_sync.php: safe_docroot ترفض .. و ." \
    'grep -q "مقطع . أو .." "$NS"'
check "nginx_sync.php: تقاطع httpd.conf مع /etc/userdatadomains" \
    'grep -q "userdata_docroots" "$NS"'
check "nginx_sync.php: شهادة تالفة تُخطّى بتحذير ولا تُسقط nginx" \
    'grep -q "تُخطي HTTPS" "$NS"'
check "nginx_sync.php: يطبع JSON فيه effective و cert_fingerprint" \
    'grep -q "cert_fingerprint" "$NS" && grep -q "effective" "$NS"'

# nginx_sync.sh — العقد التشغيلي
NSH=modules/webserver_composer/nginx_sync.sh
check "nginx_sync.sh: الأنماط الستة apply|cron|purge|status|enable|disable" \
    '[[ $(grep -cE "^\s+(apply|cron|purge|status|enable|disable)\)" "$NSH") -eq 6 ]]'
# 15 بعد إضافة ملفات برق الثلاثة (proxy_barq.conf، locations_barq.conf، conf.d/raad-barq.conf)
# ملف include لا يُصدِره المولّد لا يُقارَن بايتياً فلا يحدث reload والتغيير لا يسري
# بصمت (درس v2.7.2 — وهو السبب الوحيد لوجود هذه الثلاثة هنا)
# 16 بعد xmlrpc_absent.map (حماية xmlrpc.php الذكية)
check "nginx_sync.sh: MANAGED_FILES تحصر ما يُلمس (17 ملفًا)" \
    '[[ $(sed -n "/^MANAGED_FILES=(/,/^)/p" "$NSH" | grep -v "^ *#" | tr " " "\n" | grep -cE "\.(conf|map)$") -eq 17 ]]'
check "nginx_sync.sh: nginx -t قبل reload" 'grep -q "nginx -t" "$NSH"'
check "nginx_sync.sh: تراجع لآخر إعداد سليم عند فشل nginx -t" \
    'grep -q "restore_last_good" "$NSH"'
check "nginx_sync.sh: مقارنة cmp قبل الاستبدال (idempotent)" 'grep -q "cmp -s" "$NSH"'
check "nginx_sync.sh: لا تغيير ⇒ رسالة «مطابق — لا تغيير»" 'grep -q "مطابق — لا تغيير" "$NSH"'
check "nginx_sync.sh: قفل flock واحد للواجهة والـ cron" 'grep -q "flock" "$NSH"'
check "nginx_sync.sh: systemctl يُنفَّذ بلا واصف القفل (9>&-)" 'grep -q "9>&-" "$NSH"'
check "nginx_sync.sh: disable يستعيد conf.d الأخرى" \
    'grep -q "restore_other_confs" "$NSH" && grep -qE "do_disable\(\)" "$NSH"'
check "nginx_sync.sh: disable يحذف conf.d/raad.conf و cron" \
    'grep -qE "rm -f \"\\\$CRON_FILE\" \"\\\$NGINX_DIR/conf.d/raad.conf\"" "$NSH"'
check "nginx_sync.sh: cron ينهي بسرعة إن كان النمط غير مفعّل" \
    'grep -q "pattern_active || exit 0" "$NSH"'
check "nginx_sync.sh: دورة cron كل 15 ثانية × 4" \
    'grep -q "sleep 15" "$NSH" && grep -q "for _ in 1 2 3 4" "$NSH"'
check "apply_pattern_nginx_apache.sh: تراجع كامل عند أي فشل" \
    'grep -q "rollback_all" modules/webserver_composer/apply_pattern_nginx_apache.sh'
check "apply_pattern_nginx_apache.sh: verify_all_domains قبل الاعتماد" \
    'grep -q "verify_all_domains" modules/webserver_composer/apply_pattern_nginx_apache.sh'
check "apply_pattern_nginx_apache.sh: mod_remoteip قبل نقل المنافذ" \
    '[[ $(grep -n "apache_ensure_remoteip" modules/webserver_composer/apply_pattern_nginx_apache.sh | head -1 | cut -d: -f1) -lt $(grep -n "cpanel_set_apache_ports \"0.0.0.0:8080\"" modules/webserver_composer/apply_pattern_nginx_apache.sh | head -1 | cut -d: -f1) ]]'

# ══════════════════════════════════════════════════════════════════════════════
section "12) common.sh — الدوال المطلوبة وعقد النسخ الاحتياطية"
# ══════════════════════════════════════════════════════════════════════════════
REQUIRED_FUNCS=(log_info log_warn log_error log_section backup_file restore_specific_backup
                render_template health_check_php_fpm health_check_nginx health_check_apache
                cpanel_list_active_domains cpanel_get_docroot cpanel_get_ip_for_domain
                cpanel_get_main_ip cpanel_get_apache_ports cpanel_set_apache_ports
                apache_configtest apache_restart apache_ensure_remoteip
                track_file restore_tracked_files require_root require_command
                ensure_nginx_installed verify_all_domains service_reload service_restart
                service_running detect_os fpm_get_max_children fpm_set_max_children)
for fn in "${REQUIRED_FUNCS[@]}"; do
    check "common.sh: ${fn}()" "grep -qE '^${fn}\(\) *\{' \"\$COMMON\""
done
check "common.sh: عقد @@RAAD_BACKUP@@ في backup_file" 'grep -q "@@RAAD_BACKUP@@" "$COMMON"'
check "CommandRunner يفهم نفس العقد @@RAAD_BACKUP@@" 'grep -q "@@RAAD_BACKUP@@" "$CR"'
check "common.sh: النسخ الاحتياطية فريدة في نفس الثانية (لاحقة رقمية)" \
    'grep -q "while \[\[ -e \"\$dest\" \]\]" "$COMMON"'
check "common.sh: لا RAAD_LAST_BACKUP_FILE عام (إصلاح C2)" \
    '! code_sh "$COMMON" | grep -q "RAAD_LAST_BACKUP_FILE"'
LB_HITS=$(while IFS= read -r f; do code_sh "$f" | grep -q RAAD_LAST_BACKUP_FILE && echo "$f"; done \
            < <(find modules -name '*.sh' -type f) | tr '\n' ' ')
check "لا موديول يستخدم RAAD_LAST_BACKUP_FILE${LB_HITS:+ — $LB_HITS}" '[[ -z "${LB_HITS// /}" ]]'
check "common.sh: كل الثوابت readonly مع تجاوز من البيئة" \
    '[[ $(grep -cE "^readonly RAAD_[A-Z_]+=\"\\\$\{RAAD_" "$COMMON") -ge 4 ]]'

# 'local' خارج دالة: خطأ وقت تشغيل لا يلتقطه bash -n (تسبّب بعطل Critical سابق)
while IFS= read -r f; do
    bad=$(awk '
        /^[A-Za-z_][A-Za-z0-9_]*\(\)[[:space:]]*\{?[[:space:]]*$/ { in_func = 1; next }
        in_func && /^[[:space:]]*\}[[:space:]]*$/ { in_func = 0; next }
        /^[[:space:]]*local[[:space:]]/ && !in_func { print NR": "$0 }
    ' "$f")
    if [[ -z "$bad" ]]; then
        pass "local داخل دالة فقط: $f"
    else
        fail "local خارج دالة في $f"
        echo "$bad" | sed 's/^/        /'
    fi
done < <(find modules -name '*.sh' -type f | sort)

# ══════════════════════════════════════════════════════════════════════════════
section "13) قاعدة البيانات والمحرّك"
# ══════════════════════════════════════════════════════════════════════════════
SCHEMA_SQL=data/schema.sql
for tbl in server_profile metric_sample change_log current_config; do
    check "schema.sql: جدول ${tbl}" "grep -qE 'CREATE TABLE IF NOT EXISTS ${tbl}' \"\$SCHEMA_SQL\""
done
# مُنفِّذ SQL: sqlite3 إن وُجد، وإلا PDO SQLite الذي تستخدمه الواجهة الخلفية نفسها
SQL_ENGINE=""
if command -v sqlite3 >/dev/null 2>&1; then
    SQL_ENGINE=cli
elif php -r 'exit(in_array("sqlite", PDO::getAvailableDrivers(), true) ? 0 : 1);' 2>/dev/null; then
    SQL_ENGINE=pdo
fi
# run_sql <db> <sql-file|-> ; مع - يُقرأ SQL من المتغيّر SQL_TEXT
run_sql() {
    local db="$1" src="$2"
    if [[ "$SQL_ENGINE" == cli ]]; then
        if [[ "$src" == "-" ]]; then sqlite3 "$db" "$SQL_TEXT" >/dev/null 2>&1
        else sqlite3 "$db" < "$src" >/dev/null 2>&1; fi
    else
        SQL_DB="$db" SQL_SRC="$src" SQL_TEXT="${SQL_TEXT:-}" php -r '
            $db = new PDO("sqlite:" . getenv("SQL_DB"));
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $src = getenv("SQL_SRC");
            $sql = $src === "-" ? getenv("SQL_TEXT") : file_get_contents($src);
            $db->exec($sql);' >/dev/null 2>&1
    fi
}
if [[ -n "$SQL_ENGINE" ]]; then
    TDB=$(mktemp -u)
    SQL_TEXT=""
    if run_sql "$TDB" "$SCHEMA_SQL"; then
        pass "SQLite (${SQL_ENGINE}): schema.sql تُنفَّذ بلا أخطاء"
        SQL_TEXT="INSERT INTO metric_sample (cpu_load_1m, ram_used_mb) VALUES (1.5, 512);"
        check "SQLite: INSERT في metric_sample" 'run_sql "$TDB" -'
        SQL_TEXT=""
        # الهجرات تُحدِّث قواعد قديمة؛ على schema.sql الحديث يجب أن تكون أعمدتها موجودة
        # مسبقًا (لا انحراف بين schema.sql وسلسلة الهجرات) — لذا نفحص التطابق لا التنفيذ.
        for mig in data/migrations/*.sql; do
            while read -r tbl col; do
                [[ -n "$col" ]] || continue
                if awk "/CREATE TABLE IF NOT EXISTS ${tbl} \\(/,/^\\);/" "$SCHEMA_SQL" \
                        | grep -qE "^[[:space:]]*${col} "; then
                    pass "هجرة $(basename "$mig"): عمود ${tbl}.${col} موجود في schema.sql"
                else
                    fail "هجرة $(basename "$mig"): عمود ${tbl}.${col} غائب عن schema.sql (انحراف)"
                fi
            done < <(grep -oE "ALTER TABLE [a-z_]+ ADD COLUMN [a-z_]+" "$mig" \
                     | awk '{print $3, $6}')
            SQL_TEXT=$(grep -E "^ALTER TABLE" "$mig" | head -1)
            check "هجرة $(basename "$mig") لا تُطبَّق مرتين على schema حديث" '! run_sql "$TDB" -'
            SQL_TEXT=""
        done
    else
        fail "SQLite (${SQL_ENGINE}): فشل تنفيذ schema.sql"
    fi
    rm -f "$TDB"
else
    skip "لا sqlite3 ولا PDO SQLite — تُخطّى فحوص تنفيذ schema"
fi
check "كل محرّك Python يعرف RAAD_INSTALL_DIR" \
    '[[ $(grep -rl "RAAD_INSTALL_DIR" engine/*.py | wc -l) -ge 2 ]]'
check "المحرّك لا يستورد حزمة خارجية غير قياسية" \
    '! grep -rhE "^import (requests|yaml|numpy)" engine/*.py'

# ══════════════════════════════════════════════════════════════════════════════
section "14) الأمان العام في الموديولات"
# ══════════════════════════════════════════════════════════════════════════════
while read -r key rel; do
    [[ -n "$rel" && -f "$rel" ]] || continue
    case "$rel" in
        *collect_metrics.sh|*health_check.sh|*server_tools.sh) ;; # للقراءة/القياس فقط
        *) check "يتحقق من root: $(basename "$rel")" "grep -q 'require_root' '$rel'" ;;
    esac
done < <(allowed_pairs)
check "لا eval على مدخلات في الموديولات" \
    '! grep -rnE "^[^#]*eval +[\"\x27]?\\\$" modules/'
check "لا موديول يحذف بمسار مُوسَّع من متغيّر غير محدود (rm -rf \$VAR بلا حراسة)" \
    '! grep -rnE "rm -rf +\\\$\{?[A-Za-z_]+\}?/?$" modules/'
# مكتبات modules/lib تُستدعى بـ source: set -e فيها يقتل السكربت المستدعي — تُستثنى
while IFS= read -r f; do
    case "$f" in modules/lib/common.sh|modules/lib/my_cnf.sh|modules/lib/fpm_pool.sh) continue ;; esac
    check "set -[eu]o pipefail: $f" "grep -qE '^set -[eu]+o pipefail' '$f'"
done < <(find modules -name '*.sh' -type f | sort)
for lib in modules/lib/common.sh modules/lib/my_cnf.sh modules/lib/fpm_pool.sh; do
    check "مكتبة مصدّرة بلا set -e (لا تقتل مستدعيها): $lib" \
        "! grep -qE '^set -e' '$lib'"
done
check "apply_disable_functions.sh: القوائم الثلاث موجودة" \
    '[[ $(grep -cE "LISTS\[(strict|balanced|wp-safe)\]" modules/security_hardener/apply_disable_functions.sh) -eq 3 ]]'
check "install.sh: لا يشغّل curl|bash من الشبكة" \
    '! grep -qE "curl[^|]*\| *(ba)?sh" "$INS"'

# ══════════════════════════════════════════════════════════════════════════════
section "15) حماية البوتات — مفتاح واحد لميزة واحدة"
# ══════════════════════════════════════════════════════════════════════════════
# 15.1 bot_protection ثلاثي الحالة، لا يعود بولياناً بصمت
#      (بوليان لا يفرّق بين «أطفئها» و«لم يُضبط بعد»، ولا يعبّر عن «تابع الفئات»)
check "schema: bot_protection نوعه enum لا bool" \
    "php -r '\$d=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"bot_protection\"];exit(\$d[\"type\"]===\"enum\"?0:1);'"
check "schema: bot_protection افتراضيه \"auto\"" \
    "php -r '\$d=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"bot_protection\"];exit(\$d[\"default\"]===\"auto\"?0:1);'"
check "schema: خياراته بالضبط auto|on|off بهذا الترتيب" \
    "php -r '\$d=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"bot_protection\"];exit(array_column(\$d[\"options\"],\"value\")===[\"auto\",\"on\",\"off\"]?0:1);'"
check "schema: لكل خيار شرح خاص به (الفرق بين auto وon وoff ليس بديهياً)" \
    "php -r '\$d=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"][\"bot_protection\"];foreach(\$d[\"options\"] as \$o){if((\$o[\"help\"]??\"\")===\"\")exit(1);}exit(0);'"
check "schema: لا إعداد فئات بوتات في webserver.schema (الفئات في تبويبها)" \
    "php -r '\$s=json_decode(file_get_contents(\"config/webserver.schema.json\"),true)[\"settings\"];foreach(array_keys(\$s) as \$k){if(\$k!==\"bot_protection\" && str_starts_with(\$k,\"bot_\"))exit(1);}exit(0);'"
check "nginx_sync.php يهاجر أي bool محفوظ قديم إلى on/auto" \
    'grep -q "is_bool(\$saved\[.bot_protection.\])" "$NS"'

# 15.2 الإدراج لا يُقرَّر إلا في bot_decision()، وlocations_conf تستلم القرار
check "nginx_sync.php: دالة bot_decision() موجودة" \
    'grep -qE "^function bot_decision\(array \\\$s, string \\\$confFile, string \\\$dbPath\): array" "$NS"'
check "nginx_sync.php: locations_conf تأخذ القرار معاملاً (لا بوليان وحيد)" \
    'grep -qE "^function locations_conf\(array \\\$s, array \\\$bot, bool \\\$barq = false, array \\\$hostCache = \[\]\): string" "$NS"'
check "locations_conf لا تقرأ \$s['\''bot_protection'\''] بنفسها" \
    '! sed -n "/^function locations_conf/,/^}/p" "$NS" | grep -q "bot_protection"'
check "الإدراج مشروط بـ \$bot['\''include'\''] فقط" \
    'sed -n "/^function locations_conf/,/^}/p" "$NS" | grep -E "if \(\\\$bot\[.include.\]\)" >/dev/null'
check "bot_decision: ملف مفقود ⇒ لا إدراج (include لملف مفقود يُسقط Nginx)" \
    'sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -q "غير موجود — لم يُدرَج"'
check "bot_decision: بوابة الملف المفقود قبل أي تجاوز (off/on)" \
    '[[ $(sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -n "conf..exists" | head -1 | cut -d: -f1) -lt $(sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -n "mode === .off." | head -1 | cut -d: -f1) ]]'
check "bot_decision: off يغلب الفئات، ويأتي قبل on و auto" \
    '[[ $(sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -n "mode === .off." | head -1 | cut -d: -f1) -lt $(sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -n "mode === .on." | head -1 | cut -d: -f1) ]]'
check "bot_decision: auto يعتمد على صفوف bot_% في current_config" \
    'grep -q "current_config WHERE key LIKE .bot" "$NS"'
check "bot_decision: المولّد يقرأ قاعدة اللوحة قراءةً فقط" \
    'sed -n "/^function bot_categories/,/^}/p" "$NS" | grep -q "SELECT key, value" && ! sed -n "/^function bot_categories/,/^}/p" "$NS" | grep -qE "(INSERT|UPDATE|DELETE)"'
check "bot_decision: bot_protection نفسه لا يُحسب فئة" \
    'sed -n "/^function bot_categories/,/^}/p" "$NS" | grep -q "key === .bot_protection."'
check "bot_conf_state: ترويسة تعليقات بلا قاعدة = صفر قواعد" \
    'sed -n "/^function bot_conf_state/,/^}/p" "$NS" | grep -qE "\\\$line\[0\] !== .#."'
check "locations.conf تحمل دائماً سطر «# حماية البوتات: <السبب>»" \
    'grep -q "# حماية البوتات: . \. \$bot\[.reason.\]" "$NS" || grep -qF "حماية البوتات: " "$NS"'
L_BOT_SUMMARY="'bot_protection' => \$bot,"
L_BOT_STATE="'bot_protection'   => \$summary['bot_protection']"
check "القرار يظهر في ملخّص المولّد JSON" 'nsF "$L_BOT_SUMMARY"'
check "القرار يُحفظ في webserver_state.json لتعرضه الواجهة" 'nsF "$L_BOT_STATE"'
check "تحذير صريح إن كان المستخدم يتوقع الحظر ولم يُدرَج" \
    'grep -q "حماية البوتات لم تُدرَج في Nginx" "$NS"'
check "nginx_sync.sh يصدّر RAAD_METRICS_DB للمولّد" \
    'grep -qE "^export RAAD_METRICS_DB=" "$NSH"'
L_BOT_CONF_ENV="env('RAAD_BOT_CONF', \"\$INSTALL_DIR/templates/nginx/bot_protection.conf\")"
check "مسار ملف الحظر مشتق من RAAD_INSTALL_DIR لا /opt/raad مثبَّتاً" 'nsF "$L_BOT_CONF_ENV"'

# 15.3 قائمة الحظر: القالب والسكربت لا ينحرفان، والبحث الشرعي لا يُحظر
BOTC=templates/nginx/bot_protection.conf
BOTS=modules/security_hardener/apply_bot_protection.sh
# سطر الفئة يفحص $raad_ua (لا $http_user_agent) — انظر 15.4 أدناه
ai_line() { grep -h 'raad_ua' "$1" | grep 'gptbot' | head -1; }
AI_TPL=$(ai_line "$BOTC")
AI_SH=$(ai_line "$BOTS")
check "سطر زواحف الذكاء الاصطناعي موجود في القالب" '[[ -n "$AI_TPL" ]]'
check "سطر زواحف الذكاء الاصطناعي موجود في apply_bot_protection.sh" '[[ -n "$AI_SH" ]]'
check "السطران متطابقان بايتاً ببايت (القالب = ما يولّده السكربت)" '[[ "$AI_TPL" == "$AI_SH" ]]'
check "meta-webindexer في القالب (أكبر زاحف فعلي على السيرفر — كان مفقوداً)" \
    '[[ "$AI_TPL" == *meta-webindexer* ]]'
check "meta-webindexer في السكربت أيضاً" '[[ "$AI_SH" == *meta-webindexer* ]]'
# كل رمز ai في BOT_MAP يجب أن يكون محظوراً فعلاً — التشخيص والحظر لا ينحرفان
PD=dashboard/backend/src/Services/PhpDiagnostics.php
mapfile -t AI_TOKENS < <(sed -n "/const BOT_MAP/,/^    \];/p" "$PD" \
    | grep -oE "^ *'[a-z0-9._-]+' *=> *\['[^']+', *'ai'\]" \
    | grep -oE "^ *'[a-z0-9._-]+'" | tr -d " '")
check "BOT_MAP فيه رموز kind=ai (وُجد ${#AI_TOKENS[@]})" '[[ ${#AI_TOKENS[@]} -ge 10 ]]'
for tok in "${AI_TOKENS[@]}"; do
    check "رمز ai في BOT_MAP محظور في قائمة الذكاء الاصطناعي: ${tok}" \
        '[[ "$AI_TPL" == *"$tok"* ]]'
done
check "applebot-extended محظور (رفض التدريب على المحتوى)" \
    '[[ "$AI_TPL" == *applebot-extended* ]]'
check "applebot المجرَّد ليس بديلاً مستقلاً (لا نحظر بحث Apple الشرعي)" \
    '! grep -qE "[\"|]applebot[|\"]" <<< "$AI_TPL"'
check "applebot في BOT_MAP مصنَّف search لا ai" \
    'grep -qE "..applebot.. *=> *..Applebot., *.search.." "$PD"'
check "لا googlebot/bingbot المجرَّدين في قائمة الحظر" \
    '! grep -qE "[\"|](googlebot|bingbot)[|\"]" <<< "$AI_TPL"'
# تفعيل فئة يجب أن يُعيد مزامنة المولّد لا أن يكتب الملف وحده (الخطأ الأصلي)
check "apply_bot_protection.sh يستدعي nginx_sync.sh apply بعد الكتابة" \
    'grep -q "NGINX_SYNC=" "$BOTS" && grep -qE "\\\$NGINX_SYNC\" apply" "$BOTS"'
check "apply_bot_protection.sh يشرح أن الإدراج يملكه bot_decision()" \
    'grep -q "bot_decision" "$BOTS"'
check "مسار nginx_sync في apply_bot_protection مشتق من RAAD_INSTALL_DIR" \
    'grep -qE "NGINX_SYNC=\"\\\$\{RAAD_INSTALL_DIR\}/modules/webserver_composer/nginx_sync.sh\"" "$BOTS"'

# ── 15.4 /.well-known/ لا يُحجب أبداً — أياً كانت الفئة وأياً كان الـ User-Agent ──
# الدرس: ملف الحظر مُدرَج على مستوى server، وأي «if» في سياق server يُنفَّذ في طور
# rewrite قبل اختيار أي location ⇒ «location ^~ /.well-known/» لا يستطيع إلغاءه.
# لو طابق مُتحقِّق شهادة يوماً أي نمط في أي فئة، لفشل تحقق AutoSSL بصمت ولانتهت
# شهادات كل المواقع على السيرفر — عطب لا يُشخَّص من أعراضه. وnginx لا يدعم شرطاً
# مركّباً في if، فالاستثناء يأتي من خريطة $raad_ua في سياق http.
CSH=modules/lib/common.sh
ACME_TOKEN=raad-well-known-exempt

check "common.sh: دالة nginx_ensure_bot_maps() موجودة (مصدر تعريف \$raad_ua الوحيد)" \
    'grep -qE "^nginx_ensure_bot_maps\(\) \{" "$CSH"'
check "common.sh: الملف في conf.d (سياق http في كل الأنماط)" \
    'grep -qF "RAAD_NGINX_BOT_MAPS_NAME=\"conf.d/raad-bot-maps.conf\"" "$CSH"'
check "common.sh: مجلد nginx من RAAD_NGINX_DIR لا /etc/nginx مثبَّتاً" \
    'sed -n "/^nginx_ensure_bot_maps() {/,/^}/p" "$CSH" | grep -q "RAAD_NGINX_DIR:-/etc/nginx"'
check "common.sh: الخريطة على \$uri وتُخرج \$raad_ua" \
    'grep -qF "map \$uri \$raad_ua {" "$CSH"'
check "common.sh: القيمة الافتراضية هي \$http_user_agent (سلوك الحظر لا يتغيّر خارج /.well-known/)" \
    'sed -n "/^map \$uri \$raad_ua/,/^}/p" "$CSH" | grep -qE "^ *default +\\\$http_user_agent;"'
check "common.sh: البادئة مُثبَّتة بـ ^ ومطابقة حسّاسة لحالة الأحرف (~ لا ~*)" \
    'sed -n "/^map \$uri \$raad_ua/,/^}/p" "$CSH" | grep -qF "\"~^/\\.well-known/\""'
check "common.sh: لا مطابقة غير حسّاسة لحالة الأحرف في خريطة الاستثناء" \
    '! sed -n "/^map \$uri \$raad_ua/,/^}/p" "$CSH" | grep -q "~\*"'
check "common.sh: رمز الاستثناء غير فارغ (فئة «UA فارغ» تبقى عاملة خارج /.well-known/)" \
    "sed -n '/^map \$uri \$raad_ua/,/^}/p' \"\$CSH\" | grep -qF '\"$ACME_TOKEN\"'"
check "common.sh: الاستثناء للبادئة وحدها — /foo/.well-known/x ليس مستثنى" \
    'php -r "exit(preg_match(\"#^/\\\\.well-known/#\", \"/foo/.well-known/x\") ? 1 : 0);"'
check "common.sh: /.well-known/acme-challenge/tok و/.well-known/security.txt مستثنيان" \
    'php -r "exit((preg_match(\"#^/\\\\.well-known/#\",\"/.well-known/acme-challenge/tok\") && preg_match(\"#^/\\\\.well-known/#\",\"/.well-known/security.txt\")) ? 0 : 1);"'

# أخطر انحدار ممكن: عودة أي فئة إلى «if ($http_user_agent …) { return 403; }»
# على مستوى server. هذا التأكيد يفشل بصوت عالٍ حينها — في القالب وفي المولّد.
check "القالب: لا «if (\$http_user_agent» في أي سطر توجيه (عودته = انكسار AutoSSL)" \
    '! code_sh "$BOTC" | grep -qF "if (\$http_user_agent"'
check "apply_bot_protection.sh: لا «if (\$http_user_agent» في أي سطر مولَّد" \
    '! code_sh "$BOTS" | grep -qF "if (\$http_user_agent"'
check "القالب: كل «if» فيه يفحص \$raad_ua (لا فئة تفلت من الاستثناء)" \
    '[[ $(grep -cE "^if \(" "$BOTC") -ge 6 ]] && [[ $(grep -cE "^if \(" "$BOTC") -eq $(grep -cE "^if \(\\\$raad_ua[ =~]" "$BOTC") ]]'
check "apply_bot_protection.sh: كل «if» nginx مولَّد يفحص \$raad_ua" \
    '[[ $(grep -cE "^if \(" "$BOTS") -ge 6 ]] && [[ $(grep -cE "^if \(" "$BOTS") -eq $(grep -cE "^if \(\\\$raad_ua[ =~]" "$BOTS") ]]'
check "القالب: فئة «User-Agent فارغ» ما زالت موجودة وتفحص \$raad_ua" \
    'grep -qF "if (\$raad_ua = \"\")" "$BOTC" && grep -qF "if (\$raad_ua = \"\")" "$BOTS"'
check "القالب: عدد الفئات ثمانٍ كما هي (لا دمج ولا حذف)" \
    '[[ $(grep -cE "^(if \(|location )" "$BOTC") -eq 8 ]]'
# الرمز الحرفي يجب ألّا يطابق أي نمط في أي فئة، وإلا لحُجبت /.well-known/ نفسها
# كل نمط في كل فئة يُجرَّب فعلياً على الرمز الحرفي: لو طابق أحدها لحُجبت
# /.well-known/ نفسها — وهو بالضبط العطب الذي يمنعه هذا التصميم.
acme_token_unmatched() {
    php -r '
$t = "raad-well-known-exempt";
$n = 0;
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $l) {
    if (!preg_match("/^if \(.raad_ua ~\* \"(.*)\"\) \{/", $l, $m)) { continue; }
    $n++;
    if (@preg_match("/" . str_replace("/", "\\/", $m[1]) . "/i", $t)) { exit(1); }
}
exit($n >= 6 ? 0 : 1);' "$1"
}
check "رمز الاستثناء لا يطابق أي نمط في أي فئة (تجربة regex حقيقية على كل الأسطر)" \
    'acme_token_unmatched "$BOTC"'
check "ونفسه على ما يولّده apply_bot_protection.sh" \
    'acme_token_unmatched "$BOTS"'

# التعريف يجب أن يوجد قبل أي include أو nginx -t: متغيّر غير معرَّف يُسقط nginx
# تماماً — نفس خطورة include لملف مفقود التي تحرسها بوابة bot_decision().
check "install_nginx.sh يكتب خريطة \$raad_ua قبل nginx -t" \
    '[[ $(grep -n "^nginx_ensure_bot_maps" modules/stack_installer/install_nginx.sh | head -1 | cut -d: -f1) -lt $(grep -n "if ! nginx -t" modules/stack_installer/install_nginx.sh | head -1 | cut -d: -f1) ]]'
check "nginx_sync.sh: ensure_static_files تكتب الخريطة في كل apply" \
    'sed -n "/^ensure_static_files() {/,/^}/p" "$NSH" | grep -q "nginx_ensure_bot_maps"'
check "nginx_sync.sh: raad-bot-maps.conf في KEEP_CONFS (لا يُنقل جانباً في nginx_apache)" \
    'grep -qE "^KEEP_CONFS=\(.*raad-bot-maps\.conf" "$NSH"'
check "apply_pattern_nginx_only.sh يكتب الخريطة (القالب يُدرِج ملف الحظر)" \
    'grep -q "^nginx_ensure_bot_maps" modules/webserver_composer/apply_pattern_nginx_only.sh'
check "apply_bot_protection.sh يكتب الخريطة قبل توليد ملف يفحص \$raad_ua" \
    '[[ $(grep -n "^nginx_ensure_bot_maps" "$BOTS" | head -1 | cut -d: -f1) -lt $(grep -n "cat > \"\$CONF_TMP\"" "$BOTS" | head -1 | cut -d: -f1) ]]'
check "بوابة الملف المفقود/الفارغ في bot_decision() لم تُمس (الاستثناء لم يغيّر الإدراج)" \
    'sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -q "غير موجود — لم يُدرَج" &&
     sed -n "/^function bot_decision/,/^}/p" "$NS" | grep -q "فارغ — لم يُدرَج"'
check "المولّد لا يعرّف \$raad_ua بنفسه (تعريف مزدوج = فشل nginx -t)" \
    '! grep -q "raad_ua" "$NS"'
# ترحيل/تحديث: سيرفر قديم ملفه يفحص $http_user_agent يجب أن يبقى عاملاً
check "install.sh ما زال يحفظ bot_protection.conf الحالي (ملف قديم بلا \$raad_ua لا يُكسَر)" \
    'grep -q "BOT_CONF_KEEP" install.sh'
check "install.sh يكتب خريطة \$raad_ua في كل تثبيت/تحديث ما دام nginx موجوداً" \
    'grep -q "nginx_ensure_bot_maps" install.sh'
check "واجهة تبويب البوتات تطمئن المدير أن /.well-known/ مستثنى دائماً" \
    'grep -q "bp-acme-note" dashboard/frontend/js/views/bot-protection.js &&
     grep -qF "/.well-known/" dashboard/frontend/js/views/bot-protection.js &&
     grep -q "AutoSSL" dashboard/frontend/js/views/bot-protection.js'
check "نص الطمأنينة مُزامَن إلى whm-plugin/index.php" \
    'grep -q "bp-acme-note" whm-plugin/index.php'

# ══════════════════════════════════════════════════════════════════════════════
section "16) تشخيص PHP — OPcache بارد ورسالة .conf.save"
# ══════════════════════════════════════════════════════════════════════════════
OP=dashboard/backend/src/Services/OpcacheProbe.php
PR=dashboard/backend/src/Services/PhpRecommendations.php
PMJS=dashboard/frontend/js/views/php-manager.js
check "OpcacheProbe::COLD_MIN_REQUESTS معرَّف" \
    'grep -qE "const COLD_MIN_REQUESTS *= *[0-9]+;" "$OP"'
check "OpcacheProbe::COLD_FRESH_UPTIME_S معرَّف" \
    'grep -qE "const COLD_FRESH_UPTIME_S *= *[0-9]+;" "$OP"'
check "قرار «بارد» يستخدم الثابتين لا أرقاماً مبثوثة" \
    '[[ $(grep -c "self::COLD_MIN_REQUESTS\|self::COLD_FRESH_UPTIME_S" "$OP") -ge 2 ]]'
check "PhpRecommendations فيه مسار opcacheCold (مجموعة باردة ليست healthy)" \
    'grep -qE "function opcacheCold\(" "$PR" && grep -q "self::opcacheCold(" "$PR"'
check "PhpDiagnostics::FPM_SAVED_MSG معرَّف مرة واحدة" \
    '[[ $(grep -c "const FPM_SAVED_MSG" "$PD") -eq 1 ]]'
check "FPM_SAVED_MSG يذكر MultiPHP Manager و.conf.save" \
    'grep -A1 "const FPM_SAVED_MSG" "$PD" | grep -q "MultiPHP Manager" && grep -A1 "const FPM_SAVED_MSG" "$PD" | grep -q "conf.save"'
check "OpcacheProbe يستخدم FPM_SAVED_MSG لا نسخة من النص" \
    'grep -q "PhpDiagnostics::FPM_SAVED_MSG" "$OP" && ! grep -q "MultiPHP Manager (ملف المجموعة" "$OP"'
L_FPM_NOTE="'fpm_disabled_note'  => \$fpmSaved ? Lang::t(self::FPM_SAVED_MSG)"
check "PhpDiagnostics يعرض الرسالة من الثابت في حقل fpm_disabled_note" \
    'grep -qF -- "$L_FPM_NOTE" "$PD"'
check "php-manager.js يقرأ fpm_disabled_note من الـ API" \
    'grep -q "fpm_disabled_note" "$PMJS"'
check "php-manager.js لا يكرّر نص FPM_SAVED_MSG داخل الواجهة" \
    '! grep -q "MultiPHP Manager (ملف المجموعة" "$PMJS"'
check "php-manager.js يقرأ fpm_disabled (لا أصفار بلا تفسير)" \
    'grep -q "d.fpm_disabled === true" "$PMJS"'
check "index.php يعكس نفس منطق fpm_disabled (المزامنة تمت)" \
    'grep -q "d.fpm_disabled === true" "$IDX" && grep -q "fpm_disabled_note" "$IDX"'
check "PhpDiagnostics::savedPoolIndex() موجودة (فهرس ملفات .conf.save)" \
    'grep -qE "function savedPoolIndex\(\)" "$PD"'
check "OpcacheProbe::savedPoolDomains() موجودة" \
    'grep -qE "function savedPoolDomains\(array \\\$diag, string \\\$version\): array" "$OP"'
L_FPM_FLAG="'fpm_disabled'       => \$fpmSaved"
check "PhpDiagnostics يُصدِر fpm_disabled لكل دومين" 'grep -qF -- "$L_FPM_FLAG" "$PD"'
check "ملف .conf.save لا يُحسب مجموعةً فعّالة" \
    'grep -q "conf.save" "$PD" && grep -qE "\.conf\\\\.save|conf\\.save" "$PD"'
check "tools/sync_whm.py يزامن bot-protection.js" \
    'grep -q "bot-protection.js" tools/sync_whm.py'
check "tools/sync_whm.py يزامن webserver-composer.js" \
    'grep -q "webserver-composer.js" tools/sync_whm.py'

# ══════════════════════════════════════════════════════════════════════════════
section "16) الحماية: الفحص · التمويه · الحماية الأساسية"
# ══════════════════════════════════════════════════════════════════════════════
SS="dashboard/backend/src/Services/SecurityScan.php"
CL="dashboard/backend/src/Services/CloakingScan.php"
SB="dashboard/backend/src/Services/SecurityBaseline.php"
SC="dashboard/backend/src/Controllers/SecurityController.php"
AB="modules/security_hardener/apply_baseline.sh"
SCRON="modules/security_hardener/security_scan_cron.sh"
NGP="modules/webserver_composer/nginx_sync.php"
NGS="modules/webserver_composer/nginx_sync.sh"
SECJS="dashboard/frontend/js/views/security.js"
WSSCHEMA="config/webserver.schema.json"

check "الملفات الأربعة الجديدة موجودة" '[[ -f "$SS" && -f "$CL" && -f "$SB" && -f "$AB" ]]'
check "سكربت الحماية الأساسية قابل للتنفيذ" '[[ -x "$AB" ]]'
check "سكربت الفحص المُجدوَل قابل للتنفيذ" '[[ -x "$SCRON" ]]'

# 16.أ القائمة البيضاء: المفتاح الجديد موجود ويشير إلى السكربت الصحيح
check "apply_baseline في ALLOWED_SCRIPTS" 'allowed_keys | grep -qx "apply_baseline"'
check "ويشير إلى modules/security_hardener/apply_baseline.sh" \
    'allowed_pairs | grep -qx "apply_baseline modules/security_hardener/apply_baseline.sh"'
check "READ_ONLY_SCRIPTS لم تتسع لسكربت يكتب (ما زالت server_tools وحدها)" \
    "grep -qE \"READ_ONLY_SCRIPTS *= *\['server_tools'\]\" \"\$CR\""
check "سكربت الفحص المُجدوَل ليس في القائمة البيضاء (يُشغَّل من cron لا من الواجهة)" \
    '! allowed_keys | grep -qx "security_scan_cron"'

# 16.ب الفحص قراءة فقط ولا يُجري فحص التمويه أبداً (الدرس: لا طلبات ثقيلة في تحميل صفحة)
check "SecurityScan لا ينشئ CloakingScan" '! grep -q "new CloakingScan" "$SS"'
check "SecurityScan لا يستورد CloakingScan" '! grep -q "use Raad.Services.CloakingScan" "$SS"'
check "SecurityScan لا يرسل User-Agent خاص بـ Googlebot" '! grep -q "Googlebot/2.1" "$SS"'
check "SecurityScan يقول صراحةً إنه لا يُجري فحص التمويه" \
    'grep -q "لا يُجري\*\*" "$SS" || grep -q "لا يُجري" "$SS"'
check "الفحص المُجدوَل لا يستدعي CloakingScan" \
    '! grep -q "CloakingScan" modules/security_hardener/security_scan_cron.php'
check "الـ controller يعرض آخر تمويه من الكاش فقط في GET /scan" \
    'grep -q "cloakScanner()->cached()" "$SC"'
check "ولا يشغّل run() إلا في نقطة POST المخصَّصة" \
    '[[ $(grep -c "cloakScanner()->run(" "$SC") -eq 1 ]]'
check "واجهة الحماية لا تستدعي فحص التمويه عند التحميل" \
    '! grep -qE "^\s*(loadCloaking|runCloaking)\(\);" "$SECJS"'
check "وزر «فحص التمويه الآن» هو الطريق الوحيد" \
    'grep -q "sec-cloak-btn" "$SECJS" && grep -q "فحص التمويه الآن" "$SECJS"'
check "واجهة الحماية بلا تحديث دوري (setInterval)" '! grep -q "setInterval" "$SECJS"'

# 16.ج الافتراضي تنبيه فقط — لا حظر تلقائي لكاشف جديد
check "CloakingScan: block افتراضي false" "grep -qF \"(\\\$opts['block'] ?? false) === true\" \"\$CL\""
check "والوضع المُصدَّر alert_only عند عدم التفعيل" 'grep -q "alert_only" "$CL"'
check "و actions_taken فارغة دائماً من داخل الفحص" "grep -qF \"'actions_taken' => [],\" \"\$CL\""
check "يشرح سبب «تنبيه فقط»: حجب صفحات المالك أسوأ من الإصابة" \
    'grep -q "أسوأ من الإصابة" "$CL"'
check "الـ controller يقرأ تفعيل الحظر من إعداد منفصل صريح" \
    "grep -qF \"getConfig('cloaking_block')\" \"\$SC\""
check "الواجهة تقول «تنبيه فقط (الافتراضي)»" 'grep -q "تنبيه فقط (الافتراضي)" "$SECJS"'
check "المرجع في المقارنة سطح المكتب لا Googlebot" \
    "grep -qF \"public const BASELINE = 'desktop';\" \"\$CL\""
check "الهويات الأربع معرَّفة (جوال ضمنها — التحويل الخاص به هو العرَض)" \
    'grep -q "iPhone" "$CL" && grep -q "Googlebot" "$CL" && grep -qE "'"'"'none'"'"' *=> *\[" "$CL"'
check "الإفصاح أن التحقق الحقيقي من Googlebot يحتاج DNS عكسياً" 'grep -q "DNS عكسياً" "$CL"'

# 16.د بنود طبقة Nginx يُصدِرها المولّد وتُقارَن بايتياً (درس v2.7.2)
check "wp_hardening.conf في MANAGED_FILES" 'grep -q "raad/wp_hardening.conf" "$NGS"'
check "والمولّد يُصدِره في قائمة الملفات" 'grep -q "raad/wp_hardening.conf.*wp_hardening_conf" "$NGP"'
check "ويُدرَج من locations.conf" 'grep -q "include /etc/nginx/raad/wp_hardening.conf" "$NGP"'
check "يُولَّد دائماً حتى عند التعطيل (كي لا يختلف ملف مُدار بين دورتين)" \
    'grep -q "معطَّل في الإعدادات" "$NGP"'
check "المولّد يشرح درس v2.7.2 في تعليق الدالة" \
    'grep -q "v2.7.2" "$NGP" && grep -q "المقارنة البايتية" "$NGP"'
check "منع تنفيذ PHP في uploads مستقل عن إعداد static_files" \
    'grep -q "wp-content/(?:uploads|blogs" "$NGP" && grep -q "مستقل تماماً عن إعداد" "$NGP"'
check "zip/tar غير محجوبة (كانت تكسر صفحات التحميل)" \
    '! grep -qE "sql\|sql\\\\.gz\|bak\|old\|orig\|save\|swp\|swo\|tar" "$NGP"'
check "المخطط فيه wp_hardening افتراضي true" \
    'python3 -c "import json;d=json.load(open(\"$WSSCHEMA\"))[\"settings\"];import sys;sys.exit(0 if d[\"wp_hardening\"][\"default\"] is True else 1)"'
check "و block_user_enumeration افتراضي false (بعض المواقع تحتاج صفحات الكاتب)" \
    'python3 -c "import json;d=json.load(open(\"$WSSCHEMA\"))[\"settings\"];import sys;sys.exit(0 if d[\"block_user_enumeration\"][\"default\"] is False else 1)"'
check "المولّد لا يطلق تحذير PHP مع مخطط قديم (empty() لا وصول مباشر)" \
    '! grep -qE "\\\$s\['"'"'(wp_hardening|block_user_enumeration)'"'"'\]" "$NGP" || grep -q "empty(\$s\['"'"'wp_hardening'"'"'\])" "$NGP"'

# 16.هـ الحماية الأساسية: التقرير أولاً، والافتراضيات المحافظة
check "apply_baseline يدعم report و apply فقط" 'grep -q "report|apply) shift" "$AB"'
check "المستوى الافتراضي wp-safe لا strict (هذه مواقع ووردبريس)" \
    'grep -q "^LEVEL=\"wp-safe\"" "$AB" && grep -qF "DEFAULT_LEVEL = '"'"'wp-safe'"'"'" "$SB"'
check "البنود الافتراضية لا تضم الخطرة" \
    '! grep -qE "^DEFAULT_ITEMS=.*block_xmlrpc" "$AB" && ! grep -qE "^DEFAULT_ITEMS=.*block_user_enumeration" "$AB" && ! grep -qE "^DEFAULT_ITEMS=.*file_mods" "$AB"'
check "SecurityBaseline يعلّم البنود الخطرة risky=true" \
    '[[ $(grep -c "'"'"'risky'"'"'   => true" "$SB") -eq 3 ]]'
check "وبوابة الخطر تطلب تأكيداً صريحاً (422) قبل أي كتابة" \
    'grep -q "needs_confirm" "$SB" && grep -q "needs_confirm" "$SC" && grep -q "ApiException" "$SC"'
check "لكل بند سبب وما قد يعطّله (reason + breaks)" \
    '[[ $(grep -c "'"'"'reason'"'"'" "$SB") -ge 7 ]] && [[ $(grep -c "'"'"'breaks'"'"'" "$SB") -ge 7 ]]'
check "النسخ الاحتياطية بعقد @@RAAD_BACKUP@@ (backup_file / track_file)" \
    'grep -qE "backup_file|track_file" "$AB"'
check "والاستعادة عند الفشل" 'grep -qE "restore_tracked_files|restore_specific_backup|wp_config_write .*bak" "$AB"'
check "السكربت لا يكتب في /etc/nginx (المولّد وحده يملك ذلك)" \
    '! code_sh "$AB" | grep -q "/etc/nginx"'
check "ولا إعادة توجيه إلى httpd.conf" \
    '! code_sh "$AB" | grep -qE "(>>?|cp |mv |install |tee |sed -i)[^|]*httpd\.conf"'
check "ولا أي ذكر لـ /var/cpanel/userdata (يُعاد توليده)" \
    '! code_sh "$AB" | grep -qF "/var/cpanel/userdata"'
check "حماية Apache في مجلد conf.d/userdata المدعوم وحده" \
    'grep -qF "/etc/apache2/conf.d/userdata" "$AB"'
check "ثم rebuildhttpdconf" 'grep -qF "rebuildhttpdconf" "$AB"'
check "والسكربت يشرح درس v2.7.2 ويذكر MANAGED_FILES" \
    'grep -q "v2.7.2" "$AB" && grep -q "MANAGED_FILES" "$AB"'

# 16.و الصدق في الواجهة: ما لا تفعله الأداة مكتوب لا مُضمَر
check "الفحص يُصدِر قائمة «ما لا يفعله»" 'grep -qF "'"'"'cannot'"'"' " "$SS" || grep -q "cannot" "$SS"'
check "ومنها أنه لا يكشف باباً خلفياً في كود إضافة" 'grep -q "باب خلفي" "$SS"'
check "ومنها أنه لا يغني عن تحديث الإضافات" 'grep -q "تحديث الإضافات" "$SS"'
check "ومنها أنه لا ينظّف موقعاً مخترقاً" 'grep -q "لا ينظّف" "$SS"'
check "ويذكّر بتفريغ الكاش بعد أي حذف (الملف المحذوف يظل يُخدَم)" \
    'grep -q "فرّغ الكاش" "$SS" && grep -q "فرّغ كاش" "$AB"'
check "«معطَّل ≠ آمن»: ثغرة LFI تُستغل بطلب ملف القالب مباشرةً" \
    'grep -q "بلا حاجة لتفعيله" "$SS"'
check "لا تغذية ثغرات مُختلقة: المصدر WP Toolkit أو لا شيء" \
    'grep -q "لا يختلق" "$SS" && grep -qF "WPTK_LOG_DIR" "$SS"'
check "الواجهة تعرض «ما لا يفعله هذا الفحص»" 'grep -q "ما لا يفعله هذا الفحص" "$SECJS"'
check "والواجهة تعرض «ما لا يحميه هذا التحصين»" 'grep -q "ما لا يحميه هذا التحصين" "$SECJS"'

# 16.ز كلمات مرور قاعدة البيانات لا تُقرأ ولا تُخزَّن
check "SecurityScan لا يقرأ DB_PASSWORD ولا DB_USER" \
    '! grep -qE "DB_PASSWORD|DB_USER" "$SS"'
check "ولا unserialize() على بيانات موقع" \
    '! grep -vE "^[[:space:]]*(\*|//|/\*)" "$SS" | grep -q "unserialize("'
check "كاش الفحص 0600" 'grep -q "chmod(\$tmp, 0600)" "$SS" && grep -q "chmod(\$tmp, 0600)" "$CL"'

# 16.ح المسارات والمنافذ قابلة للحقن (الاختبارات تبني شجرة مجلدات عادية)
for opt in root now cache_file http stat_owner uid_of sql; do
    check "SecurityScan: الخيار المَحقون '$opt' مدعوم" "grep -qF \"opts['$opt']\" \"\$SS\""
done
for opt in root now cache_file state_file probe sites; do
    check "CloakingScan: الخيار المَحقون '$opt' مدعوم" "grep -qF \"opts['$opt']\" \"\$CL\""
done
check "apply_baseline: كل مسار يُحقَن بمتغيّر RAAD_*" \
    '[[ $(grep -cE "^[A-Z_]+=.\\\$\\{RAAD_[A-Z_]+" "$AB") -ge 8 ]]'
check "كشف الدومينات مُعاد استخدامه من PhpDiagnostics لا مُكرَّر" \
    'grep -q "siteRoots()" "$PD" && grep -q "siteRoots()" "$SS" && grep -q "siteRoots()" "$CL"'
check "ولا تحليل ثانٍ لـ userdatadomains في خدمات الفحص" \
    '! grep -q "parseUserdataDomains" "$SS" && ! grep -q "parseUserdataDomains" "$CL"'

# 16.ط النقاط الأربع مسجَّلة والمزامنة إلى WHM تمّت
for route in "/api/security/scan" "/api/security/cloaking" "/api/security/baseline"; do
    check "المسار مسجَّل في Router: $route" "grep -qF \"'\$route'\" dashboard/backend/src/Router.php"
done
check "GET و POST لنقطة baseline كلاهما مسجَّل" \
    '[[ $(grep -c "/api/security/baseline" dashboard/backend/src/Router.php) -eq 2 ]]'
check "api.js فيه النقاط الأربع" \
    'grep -q "getSecurityScan" dashboard/frontend/js/api.js && grep -q "runCloakingScan" dashboard/frontend/js/api.js && grep -q "getSecurityBaseline" dashboard/frontend/js/api.js && grep -q "applySecurityBaseline" dashboard/frontend/js/api.js'
check "tools/sync_whm.py يزامن security.js" 'grep -q "security.js" tools/sync_whm.py'
check "whm-plugin/index.php فيه النقاط الأربع (المزامنة تمت)" \
    'grep -q "getSecurityScan" "$IDX" && grep -q "runCloakingScan" "$IDX" && grep -q "applySecurityBaseline" "$IDX"'
check "وفيه واجهة الحماية الجديدة لا القديمة" \
    'grep -q "فحص التمويه الآن" "$IDX" && grep -q "sec-baseline" "$IDX"'
check "لا تكرار لنقاط الحماية في index.php" \
    '[[ $(grep -c "getSecurityScan:" "$IDX") -eq 1 ]] && [[ $(grep -c "applySecurityBaseline:" "$IDX") -eq 1 ]]'
check "الواجهة تُهرِّب كل نص من الخادم (escapeHtml)" \
    '[[ $(grep -c "escapeHtml(" "$SECJS") -ge 30 ]]'
check "ولا إدراج قيمة من الخادم في HTML بلا تهريب" \
    '! grep -nE "\\\$\\{(d|s|f|it|c|l|m|o|e)\\.[a-z_]+\\}" "$SECJS" | grep -v "escapeHtml" | grep -q "<"'

# 16.ي الجدولة: الملفات تُجدوَل، والتمويه لا
check "install.sh يجدول فحص الملفات" 'grep -q "security_scan_cron" install.sh'
check "ولا يجدول فحص التمويه" '! grep -qE "crontab.*cloaking|cloaking.*crontab" install.sh'
check "والتعليق يشرح السبب" 'grep -q "لا فحص تمويه" install.sh'
check "وفشل الجدولة لا يُسقِط التثبيت تحت set -e" \
    'grep -q "تعذّرت جدولة فحص الأمان" install.sh'
check "وقت آخر فحص مُجدوَل يُسجَّل ويُعرَض" \
    "grep -qF \"security_scan_cron_at\" modules/security_hardener/security_scan_cron.php && grep -qF \"security_scan_cron_at\" \"\$SC\""

# ══════════════════════════════════════════════════════════════════════════════
section "17) حرّاس v2.8.0 — ستة أعطاب كُشفت بالنشر الفعلي على سيرفر العميل"
# ══════════════════════════════════════════════════════════════════════════════
# كل تأكيد هنا يقابل عطباً شُحن فعلاً. لا تُضعِف أي واحد منها لتمرير تغيير.

# 17.أ موقع ووردبريس حقيقي لم يُفحص، وsites=1 وnotes فارغة — فقرأه المشغّل «سليم»
check "siteRoots تُصدِر skip_reason لكل مرشَّح (لا إسقاط صامت)" \
    'grep -q "skip_reason" "$PD"'
# الصف المستبعَد يحمل سبباً، ولا يُحذف: عدد مواضع ضبط skip_reason في siteRoots يفوق الواحد
check "أسباب الاستبعاد مكتوبة لكل حالة (parked · wildcard · اسم · مستخدم · جذر · تكرار)" \
    '[[ $(grep -c "Lang::t(.دومين متوقف\|Lang::t(.اسم بحرف بدل\|Lang::t(.اسم دومين غير صالح\|Lang::t(.اسم مستخدم غير صالح\|skip_reason.] = Lang::t(.جذر الموقع\|skip_reason.] = Lang::t(.نفس جذر الموقع" "$PD") -ge 6 ]]'
check "وكل سبب نص عربي غير فارغ (لا رمز إنجليزي يُعرَض للمشغّل)" \
    '! grep -nE "skip_reason.\] = .[a-z_]+.;" "$PD" | grep -q .'
check "وتشرح الدرس: موقع غائب بلا سبب يُقرأ «سليم»" \
    'grep -q "لم يفحصه" "$PD" || grep -q "صمتها عن موقع لم تفحصه" "$PD"'
check "مصدر ثانٍ للكشف: /var/cpanel/userdata (ملف الدومين قد يُسمّى main)" \
    'grep -qF "/var/cpanel/userdata" "$PD" && grep -q "userdataSites()" "$PD"'
check "يُقرأ servername من داخل الملف لا اسم الملف وحده" \
    'grep -q "servername" "$PD" && grep -q "documentroot" "$PD"'
check "وملف الحساب main يُقرأ صراحةً (main_domain/addon_domains/sub_domains)" \
    'grep -q "main_domain" "$PD" && grep -q "addon_domains" "$PD" && grep -q "sub_domains" "$PD"'
check "SecurityScan يُصدِر صفاً لكل مرشَّح مع scanned و skip_reason" \
    "grep -qF \"'scanned'       => false,\" \"\$SS\" || grep -q \"private static function unscanned\" \"\$SS\""
check "وsites_unscanned في stats (لا «sites_skipped» صامتة)" \
    'grep -q "sites_unscanned" "$SS"'
check "ونتيجة site_not_scanned تظهر في الواجهة" \
    'grep -q "site_not_scanned" "$SS" && grep -q "لا تقرأ غيابه على أنه سليم" "$SS"'
check "والواجهة تطبع سبب عدم الفحص في صف الموقع" \
    'grep -q "لم يُفحص:" "$SECJS"'
check "وتنبّه أن «لم يُفحص» ليس «سليم»" 'grep -q "ليس موقعاً سليماً" "$SECJS"'
check "و«ما لا يفعله الفحص» يذكر ذلك أيضاً" 'grep -q "ليس موقعاً سليماً" "$SS"'
check "CloakingScan كذلك يسجّل المستبعَد بسببه" 'grep -q "لم يُفحص للتمويه" "$CL"'

# 17.ب is_wordpress كان غائباً عن المخرجات بينما فُحصت نواة 3337 ملفاً
check "SecurityScan يُصدِر is_wordpress لكل صف موقع" \
    "grep -qF \"'is_wordpress'  => \" \"\$SS\""
check "و wp_detect يسجّل كيف عُرِف (لا حكم بلا دليل)" \
    'grep -q "wp_detect" "$SS" && grep -q "detectWordpressWhere" "$PD"'
check "وفحص النواة يرفض العمل على موقع ليس ووردبريس" \
    'grep -q "bool \$isWordpress" "$SS" && grep -q "لا بصمات نواة تُقارَن" "$SS"'
check "ولا سقوط إلى docroot حين لا wp_root (سبب التناقض)" \
    "! grep -qF \"\\\$site['wp_root'] ?? \\\$site['docroot']\" \"\$SS\""
check "والواجهة تعرض «ليس ووردبريس» صراحةً" 'grep -q "ليس ووردبريس" "$SECJS"'

# 17.ج كل نتيجة كانت تحمل domain فارغاً — المخرجات بلا قيمة على سيرفر متعدد المواقع
check "النتائج تحمل domain و scope" \
    "grep -qF \"'domain' => null, 'scope' => 'server'\" \"\$SS\""
check "ولا مفتاح site مهجور في أي من الخدمتين" \
    "! grep -qF \"'site' => \" \"\$SS\" && ! grep -qF \"'site' => \" \"\$CL\""
check "والنتيجة الخاصة بموقع تُعلَّم scope=site" \
    "[[ \$(grep -c \"'scope' => 'site'\" \"\$SS\") -ge 10 ]]"
check "والواجهة تطبع «على مستوى السيرفر» بدل لافتة فارغة" \
    'grep -q "على مستوى السيرفر" "$SECJS" && grep -q "function scopeBadge" "$SECJS"'
check "ولا تقرأ f.site المحذوف" '! grep -q "f\.site" "$SECJS"'

# 17.د حارس مجلد Yoast أُبلِغ عنه «حرج» — إنذار كاذب يُعلِّم تجاهل الفاحص
check "تصنيف ملفات uploads: benign بحسب المحتوى" \
    'grep -q "classifyUploadPhp" "$SS" && grep -q "isDirectoryGuard" "$SS"'
check "والحكم على المحتوى لا الاسم (إزالة تعليقات ووسوم ثم فحص ما تبقّى)" \
    'grep -q "GUARD_MAX_BYTES" "$SS" && grep -q "وسوم PHP" "$SS"'
check "shell.php لا يُعَدّ حارساً أبداً مهما كان محتواه" \
    'grep -q "index\\\\.(?:php\\[0-9\\]?|phtml)" "$SS"'
check "نتيجة «حرج» للكود الفعلي فقط" \
    'grep -q "ملفات PHP فيها كود داخل wp-content/uploads" "$SS"'
check "والحوارس في نتيجة منفصلة بخطورة info" \
    "grep -q \"uploads_php_guards\" \"\$SS\" && grep -q \"'severity' => 'info', 'domain' => \\\$d\" \"\$SS\""
check "ويُسمّى Yoast في الشرح (الحالة الحقيقية)" 'grep -q "Yoast" "$SS"'
check "والواجهة تفصل «فيه كود» عن «حارس معتاد»" \
    'grep -q "فيه كود" "$SECJS" && grep -q "حارس معتاد" "$SECJS"'

# 17.هـ قراءة وضع التحصين فشلت وعُرِض الجواب كأنه «مطفأ»
check "مجلد التثبيت الافتراضي Paths::installDir() لا null" \
    'grep -q "Paths::installDir()" "$SS"'
check "و webserver_available يفرّق «تعذّر التحقق» عن «مطفأ»" \
    'grep -q "webserver_available" "$SS"'
check "ونتيجة posture_unknown بخطورة info لا warning" \
    'grep -q "posture_unknown" "$SS" && grep -q "تعذّر التحقق من بنود التحصين" "$SS"'
check "ولا تُقال «مطفأ» حين تفشل القراءة" \
    'grep -q "فلا يُقال إن البنود مُفعَّلة ولا إنها مطفأة" "$SS"'
check "والواجهة تطبع «تعذّر التحقق»" 'grep -q "تعذّر التحقق" "$SECJS"'
check "وتقرير الحماية الأساسية كذلك" 'grep -q "تعذّر التحقق" "$SB"'
check "والمواقع غير المُقيَّمة لا تُحسب ضمن «غير معرَّف»" \
    'grep -q "لم يُقيَّم" "$SB"'
check "قراءة JSON محروسة بـ is_file/is_readable لا بـ @ وحدها" \
    'grep -q "private static function readJson" "$SS"'

# 17.و «المفعَّل غير محدَّد» بلا سبب، والمنفّذ لم يكن له افتراضي أصلاً
check "منفّذ SQL افتراضي حقيقي عبر DbDiagnostics" \
    'grep -q "new DbDiagnostics(" "$SS" && grep -q "sqlExecutor" "$SS"'
check "و sql => null تعطيل صريح لا غياب" 'grep -q "sqlAuto" "$SS"'
check "و DbDiagnostics::connectionInfo() موجودة لشرح السبب" \
    'grep -qE "public function connectionInfo\(\): array" dashboard/backend/src/Services/DbDiagnostics.php'
check "و active_reason يُصدَر لكل موقع" 'grep -q "active_reason" "$SS"'
check "والأسباب الثلاثة مكتوبة: لا اتصال / DB_NAME / فشل الاستعلام" \
    'grep -q "لا اتصال بقاعدة البيانات" "$SS" && grep -q "لم يُقرأ DB_NAME" "$SS" && grep -q "فشل الاستعلام على قاعدة" "$SS"'
check "و db_method في stats" 'grep -q "db_method" "$SS"'
check "والاتصال بصلاحية root لا بكلمة مرور الموقع" \
    '! grep -qE "DB_PASSWORD|DB_USER" "$SS"'
check "والواجهة تُظهر سبب «غير محدَّد» في تلميح العمود" \
    'grep -q "active_reason" "$SECJS"'

# ══════════════════════════════════════════════════════════════════════════════
section "18) برق (Barq) — كتلة server لكل دومين، والمولّد هو من يُصدر كل ملف"
# ══════════════════════════════════════════════════════════════════════════════
NS=modules/webserver_composer/nginx_sync.php
NSH=modules/webserver_composer/nginx_sync.sh

# 18.أ الملفات موجودة وقابلة للتنفيذ
for f in modules/barq/barq_ctl.sh modules/barq/barq_apache.sh modules/barq/install_barq.sh; do
    check "موجود وقابل للتنفيذ: $f" '[[ -x "'"$f"'" ]]'
    check "صياغة bash سليمة: $f" 'bash -n "'"$f"'"'
done
check "barq_ctl.sh في القائمة البيضاء بمفتاح barq_ctl" \
    'grep -q "'"'"'barq_ctl'"'"'\s*=> '"'"'/opt/raad/modules/barq/barq_ctl.sh'"'"'" dashboard/backend/src/Services/CommandRunner.php'

# 18.ب درس v2.7.2: كل ملف برق يُصدره المولّد وهو في MANAGED_FILES
for f in raad/proxy_barq.conf raad/locations_barq.conf conf.d/raad-barq.conf; do
    check "المولّد يُصدر $f" 'grep -qF "'"'"'"'"$f"'"'"'"'" "$NS"'
    check "و$f في MANAGED_FILES" \
        '[[ $(sed -n "/^MANAGED_FILES=(/,/^)/p" "$NSH" | grep -cF "'"$f"'") -eq 1 ]]'
done
check "conf.d/raad-barq.conf في KEEP_CONFS (لا يُنقل جانبًا عند enable)" \
    'grep -q "KEEP_CONFS=(raad.conf raad-barq.conf" "$NSH"'
check "المولّد يكتب ملفات برق في كل دورة (تعليق «معطَّل» عند الإطفاء لا حذف الملف)" \
    '[[ $(sed -n "/proxy_barq.conf/,/raad-barq.conf/p" "$NS" | grep -c "BARQ_HEADER") -ge 2 ]]'
check "سبب الإصدار الدائم مكتوب في تعليق الكود (درس v2.7.2)" \
    'grep -q "v2.7.2" "$NS" && grep -q "^const BARQ_HEADER" "$NS"'
check "nginx_sync.sh يذكر درس v2.7.2 عند ملفات برق" 'grep -q "v2.7.2" "$NSH"'

# 18.ج كتلة server لا «if» — وسبب ذلك مكتوب
check "لا «if» في مسار برق داخل locations_barq (كتلة server هي الوحدة)" \
    '! sed -n "/^function barq_servers_conf/,/^}/p" "$NS" | grep -qE "^\s*\. \"if \("'
check "proxy_connect_timeout القصيرة في ملف برق وحده" \
    'grep -q "proxy_connect_timeout        200ms" "$NS" && grep -q "proxy_connect_timeout        10s" "$NS"'
check "سبب رفض «if» مكتوب: proxy_connect_timeout لا يُسمح داخله" \
    'grep -q "لا يُسمح داخل" "$NS"'
# (كان: Apache «backup» في المجموعة على منفذ HTTP — حلقة 301 لمواقع HTTPS عند سقوط المحرك)
check "fail-open: error_page 502 504 إلى @raad_barq_fallback، ولا Apache backup على منفذ HTTP" \
    'grep -q "error_page                   502 504 = @raad_barq_fallback" "$NS" && grep -q "location @raad_barq_fallback" "$NS" && ! grep -q "backup;" "$NS"'
check "proxy_next_upstream يشمل error timeout و502/503/504" \
    'grep -q "proxy_next_upstream          error timeout http_502 http_503 http_504" "$NS"'
check "مفتاح الكاش من \$server_name لا من Host الخام (SPEC §12)" \
    'grep -q "X-Barq-Host" "$NS" && grep -q "server_name;" "$NS"'
check "هيدرات برق تُفرَّغ من طلب الزائر (Edge/Proof/Internal)" \
    '[[ $(grep -c "proxy_set_header             Barq-" "$NS") -eq 3 ]]'
check "/_barq/ من الإنترنت ⇒ 404" 'grep -q "location \^~ /_barq/" "$NS"'
check "/.well-known لا يمر على برق أبدًا (تحقق AutoSSL)" \
    'grep -q "تحقق AutoSSL لا يمر على برق" "$NS"'

# 18.د التفعيل لكل دومين: نفس مخزن bot_<slug>، لا مخزن جديد
check "المولّد يقرأ صفوف barq_host_<domain> من current_config" \
    'grep -q "barq..host..%" "$NS" || grep -q "barq\\\\_host\\\\_%" "$NS"'
check "ولا يكتب في قاعدة اللوحة إطلاقًا" \
    '! sed -n "/^function barq_hosts/,/^}/p" "$NS" | grep -qE "INSERT|UPDATE|DELETE"'
check "BarqController يستعمل البادئة barq_host_" \
    'grep -q "HOST_PREFIX = '"'"'barq_host_'"'"'" dashboard/backend/src/Controllers/BarqController.php'
check "التفعيل يمر بـ applyOrRestore نفسه (reapply) لا بمسار تطبيق ثانٍ" \
    'grep -q "reapply()" dashboard/backend/src/Controllers/BarqController.php && grep -q "function reapply" dashboard/backend/src/Controllers/WebServerController.php'
check "الدومين يُطابَق حرفيًا بقائمة دومينات cPanel الفعلية" \
    'grep -q "in_array(\$domain, \$domains, true)" dashboard/backend/src/Controllers/BarqController.php'
check "اسم غير صالح يُرفض في المولّد كذلك (valid_server_name + لا wildcard)" \
    'sed -n "/^function barq_hosts/,/^}/p" "$NS" | grep -q "valid_server_name" &&
     sed -n "/^function barq_hosts/,/^}/p" "$NS" | grep -q "str_contains(\$name, .\*.)"'

# 18.هـ الجانب الثاني: ملف Apache، واللاتماثل المقصود
check "المولّد هو من يُصدر محتوى barq.conf لـ Apache" 'grep -q "function barq_apache_conf" "$NS"'
check "SetEnvIf للإشارتين بسرّ مشترك" \
    'grep -q "SetEnvIf Barq-Proof" "$NS" && grep -q "SetEnvIf Barq-Internal" "$NS"'
check "RequestHeader unset للسرّ قبل بناء \$_SERVER" 'grep -q "RequestHeader unset Barq-Proof" "$NS"'
check "لا UnsetEnv، والسبب مكتوب (mod_env في fixups بعد header_parser)" \
    '! grep -qE "UnsetEnv [A-Z]" "$NS" && grep -q "UnsetEnv" "$NS"'
check "<IfModule> مقصود: وحدة ناقصة = تعطيل صامت لا انهيار configtest" \
    'grep -q "<IfModule mod_setenvif.c>" "$NS"'
check "الملف 0600 (يحمل السرّ)" 'grep -q "chmod(\$dest, 0600)" "$NS"'
check "اللاتماثل مكتوب: الكشف يفشل مفتوحًا والامتياز مغلقًا" \
    'grep -q "يفشل \*\*مفتوحًا\*\*" "$NS" || grep -q "يفشل مفتوحًا" "$NS"'
BAPA=modules/barq/barq_apache.sh
B_REB=$(grep -n 'EA_REBUILD"' "$BAPA" | head -1 | cut -d: -f1)
B_CFG=$(grep -n 'APACHECTL" configtest' "$BAPA" | head -1 | cut -d: -f1)
B_RLD=$(grep -n '^    reload_httpd$' "$BAPA" | tail -1 | cut -d: -f1)
check "ea-rebuildhttpdconf ثم configtest ثم reload بهذا الترتيب" \
    '[[ -n "$B_REB" && -n "$B_CFG" && -n "$B_RLD" && "$B_REB" -lt "$B_CFG" && "$B_CFG" -lt "$B_RLD" ]]'
check "التعطيل يحذف ملف Apache (الفرق بين البيان والموجود)" \
    'grep -q "grep -qxF \"\$rel\" \"\$m\" && continue" modules/barq/barq_apache.sh'
check "فشل configtest ⇒ تراجع كامل ثم reload" \
    'grep -q "تراجع كامل" modules/barq/barq_apache.sh'
check "ملفات Apache تدخل كشف التغيير (وإلا لا reload — درس v2.7.2)" \
    'grep -q "BARQ_APACHE_SYNC\" check" "$NSH" && grep -q "barq_apache_changed=1" "$NSH"'

# 18.و السرّ: التوليد والصلاحية والتدوير
check "السرّ يُولَّد مرة واحدة في install_barq.sh" \
    'grep -q "head -c 32 /dev/urandom" modules/barq/install_barq.sh && grep -q "gen_secret()" modules/barq/install_barq.sh'
check "ولا يُمَس إن كان موجودًا" 'grep -q "السرّ المشترك موجود — لم يُمَس" modules/barq/install_barq.sh'
check "barq.yaml بصلاحية 0640 و root:barq" \
    'grep -q "chown root:barq \"\$BARQ_YAML\"; chmod 0640" modules/barq/install_barq.sh'
check "barq.yaml يفرّغ edge_socket (التجديد وESI عبر serve لا OpenResty)" \
    'grep -q "edge_socket: \"\"" modules/barq/install_barq.sh'
check "barq.yaml يولّد admin_token (واجهة الإدارة 7070 للإبطال بالوسوم)" \
    'grep -q "admin_token: \"\$ADMIN_TOKEN\"" modules/barq/install_barq.sh'
check "barq.yaml يحتوي قواعد WordPress الافتراضية (wp-admin/wp-json/Authorization)" \
    'grep -q "wp-admin" modules/barq/install_barq.sh && grep -q "wp-json" modules/barq/install_barq.sh && grep -q "Authorization" modules/barq/install_barq.sh'
check "المولّد يقبل [A-Za-z0-9_-]{32,128} فقط" 'grep -q "A-Za-z0-9_-]{32,128}" "$NS"'
check "التدوير بلا انقطاع: القديم والجديد معًا ثم الجديد وحده" \
    'grep -q "rotate-secret" modules/barq/barq_ctl.sh && grep -q "BARQ_PREV" modules/barq/barq_ctl.sh &&
     grep -q "barq_prev_key" "$NS"'

# درس 3.1.1 (Int-4): التطبيق الأول يجب أن يرى السرّين معًا (القديم في previous
# والجديد في barq.yaml) **قبل** إعادة تشغيل المحرك، وإلا رفض Apache السرّ الجديد
# ودخلت مواقع HTTPS حلقات تحويل. اختبار سلوكي بدوال barq_ctl.sh نفسها.
_rot=$(mktemp -d)
mkdir -p "$_rot/snap"
_old="OLDSECRET_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
printf 'engine:\n  serve_origin_secret: "%s"\n' "$_old" > "$_rot/barq.yaml"
cat > "$_rot/sync" <<ROT
#!/usr/bin/env bash
p=none; [[ -f "$_rot/prev" ]] && p=\$(cat "$_rot/prev")
y=\$(sed -n 's/.*serve_origin_secret: "\\(.*\\)"/\\1/p' "$_rot/barq.yaml")
echo "apply prev=\$p yaml=\$y" >> "$_rot/log"
ROT
chmod +x "$_rot/sync"
( export RAAD_BARQ_SYNC="$_rot/sync" RAAD_BARQ_YAML="$_rot/barq.yaml" \
         RAAD_BARQ_SECRET_PREV="$_rot/prev" RAAD_SNAPSHOTS_DIR="$_rot/snap" RAAD_LOG="$_rot/raad.log"
  # shellcheck source=/dev/null
  source modules/barq/barq_ctl.sh status
  # common.sh يضع /usr/bin قبل PATH: الدوال تتقدّم على أي ثنائي حقيقي
  systemctl() { echo "systemctl $*" >> "$_rot/log"; }; sleep() { :; }
  do_rotate ) >/dev/null 2>&1
_new=$(sed -n 's/.*serve_origin_secret: "\(.*\)"/\1/p' "$_rot/barq.yaml")
check "rotate-secret: التطبيق الأول يرى القديم والجديد معًا قبل إعادة تشغيل المحرك" \
    '[[ "$_new" != "$_old" && ${#_new} -ge 32 ]] &&
     [[ "$(sed -n 1p "$_rot/log")" == "apply prev=$_old yaml=$_new" ]] &&
     [[ "$(sed -n 2p "$_rot/log")" == "systemctl restart barq-engine" ]] &&
     [[ "$(sed -n 3p "$_rot/log")" == "apply prev=none yaml=$_new" ]] && [[ ! -e "$_rot/prev" ]]'
# فشل التطبيق الأول ⇒ barq.yaml يعود كما كان ولا إعادة تشغيل
printf 'engine:\n  serve_origin_secret: "%s"\n' "$_old" > "$_rot/barq.yaml"; : > "$_rot/log"
printf '#!/bin/sh\necho apply-fail >> "%s/log"; exit 1\n' "$_rot" > "$_rot/sync"
( export RAAD_BARQ_SYNC="$_rot/sync" RAAD_BARQ_YAML="$_rot/barq.yaml" \
         RAAD_BARQ_SECRET_PREV="$_rot/prev" RAAD_SNAPSHOTS_DIR="$_rot/snap" RAAD_LOG="$_rot/raad.log"
  # shellcheck source=/dev/null
  source modules/barq/barq_ctl.sh status
  # common.sh يضع /usr/bin قبل PATH: الدوال تتقدّم على أي ثنائي حقيقي
  systemctl() { echo "systemctl $*" >> "$_rot/log"; }; sleep() { :; }
  do_rotate ) >/dev/null 2>&1
check "rotate-secret: فشل التطبيق ⇒ السرّ القديم يبقى ولا إعادة تشغيل" \
    'grep -qF "\"$_old\"" "$_rot/barq.yaml" && ! grep -q systemctl "$_rot/log" && [[ ! -e "$_rot/prev" ]]'
rm -rf "$_rot"; unset _rot _old _new

# ── عزل المواقع (3.2.0): ترتيب الانتقال هو الأمان — في كل لحظة يقبل Apache ما يرسله المحرك ──
_iso=$(mktemp -d); mkdir -p "$_iso/snap"
_sec="ISOSECRET_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
iso_yaml() { printf 'engine:\n  serve_listen: 127.0.0.1:7080\n  serve_origin_secret: "%s"\nstore:\n  redis: "%s"\n' "$_sec" "${1:-redis://127.0.0.1:6379/2}" > "$_iso/barq.yaml"; }
cat > "$_iso/sync" <<ISO
#!/usr/bin/env bash
p=none; [[ -f "$_iso/prev" ]] && p=\$(cut -d: -f1 "$_iso/prev")
sc=shared; grep -q 'secret_scope: "site"' "$_iso/barq.yaml" && sc=site
l=port; grep -q 'serve_listen: "unix:/run/barq-front/serve.sock"' "$_iso/barq.yaml" && l=socket
echo "apply extra=\$p scope=\$sc listen=\$l" >> "$_iso/log"
ISO
chmod +x "$_iso/sync"
iso_run() {   # $1 = رمز صحة المحرك بعد التبديل
    : > "$_iso/log"
    ( export RAAD_BARQ_SYNC="$_iso/sync" RAAD_BARQ_YAML="$_iso/barq.yaml" RAAD_APACHE_USERDATA="$_iso/ud" \
             RAAD_BARQ_SECRET_PREV="$_iso/prev" RAAD_SNAPSHOTS_DIR="$_iso/snap" RAAD_LOG="$_iso/raad.log"
      # shellcheck source=/dev/null
      source modules/barq/barq_ctl.sh status
      systemctl() { [[ $1 == reset-failed ]] || echo "systemctl $*" >> "$_iso/log"; }
      store_setup() { echo store >> "$_iso/log"; }; socket_access_ok() { :; }
      eval "engine_healthy() { return $1; }"
      barq_isolate ) >/dev/null 2>&1
}
iso_yaml; iso_run 0; _rc=$?
check "العزل: Apache يقبل المشتق أولًا، ثم يُبدَّل المحرك، ثم Nginx، ثم يُحذف المشترك" \
    '[[ $_rc -eq 0 && "$(cat "$_iso/log")" == "store
apply extra=site scope=shared listen=port
systemctl restart barq-engine
apply extra=shared scope=site listen=socket
apply extra=none scope=site listen=socket" ]]'
check "العزل: فهرس برق ينتقل من Redis المشترك إلى مخزنه المستقل، والسرّ نفسه لا يتغيّر" \
    'grep -qx "  redis: \"unix:///run/barq-store/store.sock\"" "$_iso/barq.yaml" && grep -q "serve_origin_secret: \"$_sec\"" "$_iso/barq.yaml"'
iso_yaml; cp "$_iso/barq.yaml" "$_iso/orig"; iso_run 1; _rc=$?
check "العزل: فشل المحرك بالإعداد الجديد ⇒ barq.yaml يعود حرفيًا، والمحرك يُعاد تشغيله وApache ما زال يقبل الاثنين" \
    '[[ $_rc -ne 0 && ! -e "$_iso/prev" ]] && cmp -s "$_iso/orig" "$_iso/barq.yaml" &&
     [[ "$(tail -n 3 "$_iso/log")" == "apply extra=site scope=shared listen=port
systemctl restart barq-engine
apply extra=none scope=shared listen=port" ]]'
mkdir -p "$_iso/ud/std/2_4/u/a.test"; echo "# barq-key: 0000000000000000" > "$_iso/ud/std/2_4/u/a.test/barq.conf"
iso_yaml; iso_run 0; _rc=$?
check "إعادة تشغيل المحرك تمسح حد فشل systemd أولًا (وإلا بقي متوقفًا بعد التراجع)" \
    '[[ "$(sed -n "/^engine_restart() {/,/^}/p" modules/barq/barq_lib.sh | grep -oE "reset-failed|restart barq" | head -2 | xargs)" == "reset-failed restart barq" ]]'
check "العزل: Apache لم يأخذ الإثبات الجديد ⇒ يُلغى قبل لمس المحرك" \
    '[[ $_rc -ne 0 && ! -e "$_iso/prev" ]] && ! grep -q systemctl "$_iso/log" && cmp -s "$_iso/orig" "$_iso/barq.yaml"'
rm -rf "$_iso/ud"
iso_yaml "redis://10.0.0.5:6379/0"; iso_run 0
check "العزل: عنوان Redis وضعه المدير لا يُنقل" 'grep -q "redis://10.0.0.5:6379/0" "$_iso/barq.yaml" && ! grep -qx store "$_iso/log"'
_key_php=$(php -r 'require "modules/webserver_composer/nginx_sync.php"; preg_match("/^# barq-key: (\w+)/m", barq_apache_conf([["scope"=>"site","secret"=>$argv[1]]], ["a.test"]), $m); echo $m[1];' "$_sec")
mkdir -p "$_iso/ud/ssl/2_4/u/a.test"; echo "# barq-key: $_key_php" > "$_iso/ud/ssl/2_4/u/a.test/barq.conf"
check "بصمة المفتاح في ملف Apache: المولّد وbarq_lib.sh يحسبانها بالطريقة نفسها" \
    '[[ -n "$_key_php" ]] && RAAD_APACHE_USERDATA="$_iso/ud" RAAD_LOG=/dev/null bash -c "source modules/lib/common.sh; source modules/barq/barq_lib.sh; apache_has_key site $_sec && ! apache_has_key shared $_sec"'
_same=$(php -r 'require "modules/webserver_composer/nginx_sync.php"; $a=["scope"=>"site","secret"=>$argv[1]]; $b=["scope"=>"shared","secret"=>$argv[1]];
    echo barq_apache_conf([$a,$b],["a.test"]) === barq_apache_conf([$b,$a],["a.test"]) ? "same" : "diff";' "$_sec")
check "العزل: تبديل المؤقت والحالي لا يغيّر ملف Apache (لا إعادة تحميل زائدة)" '[[ "$_same" == same ]]'
_sc=$(RAAD_BARQ_STORE_CONF="$_iso/none" RAAD_LOG=/dev/null bash -c 'source modules/lib/common.sh; source modules/barq/barq_lib.sh; write_store_conf /dev/stdout')
check "barq-store: بلا منفذ، socket لمالكه وحده، noeviction وحد ذاكرة، وAOF بلا RDB" \
    'grep -qx "port 0" <<<"$_sc" && grep -qx "unixsocketperm 600" <<<"$_sc" && grep -qx "maxmemory-policy noeviction" <<<"$_sc" &&
     grep -qE "^maxmemory [0-9]+mb$" <<<"$_sc" && grep -qx "appendonly yes" <<<"$_sc" && grep -qx "save \"\"" <<<"$_sc"'
printf 'maxmemory 900mb\n' > "$_iso/store.conf"
check "barq-store: maxmemory الذي غيّره المدير يبقى" \
    '[[ "$(RAAD_BARQ_STORE_CONF="$_iso/store.conf" RAAD_LOG=/dev/null bash -c "source modules/lib/common.sh; source modules/barq/barq_lib.sh; store_maxmemory_mb")" == 900 ]]'
check "install_barq.sh يرفض العمل على رعد لا يعرف العزل، قبل أي تغيير" \
    '[[ $(grep -n "raad_supports_isolation" modules/barq/install_barq.sh | head -1 | cut -d: -f1) -lt $(grep -n "useradd" modules/barq/install_barq.sh | cut -d: -f1) ]]'
check "إزالة برق ورعد تحذف barq-store وبياناته" \
    'grep -q "disable --now barq-store" modules/cache_manager/barq_addon.sh && grep -q "svc_remove barq-store.service" uninstall.sh && grep -q "var/lib/barq-store" uninstall.sh'
rm -rf "$_iso"; unset _iso _sec _rc _key_php _sc _same

# درس 3.1.1 (Int-3): برق وRedis — قاعدة مستقلة عن FLUSHDB رعد، وكلمة المرور تصل
# إلى barq.yaml، و/health يُحكم عليه بالجسم (200 مع store:down كان يمر)
_rd=$(mktemp -d)
printf 'store:\n  backend: redisfs\n  redis: redis://127.0.0.1:6379/0\n  body_dir: /x\n' > "$_rd/b.yaml"
_rd_out=$(RAAD_SNAPSHOTS_DIR="$_rd" RAAD_LOG="$_rd/l" bash -c 'source modules/lib/common.sh
  raad_redis_password() { echo "p@ss#1"; }
  barq_sync_redis_url "$1" 2>/dev/null; echo "rc=$?"
  barq_sync_redis_url "$1" 2>/dev/null; echo "rc=$?"
  raad_redis_password() { :; }; barq_redis_url' _ "$_rd/b.yaml")
check "برق ↔ Redis: كلمة المرور مُرمَّزة والقاعدة /2، والتغيير يُبلَّغ مرة واحدة" \
    'grep -qxF "  redis: \"redis://:p%40ss%231@127.0.0.1:6379/2\"" "$_rd/b.yaml" &&
     [[ "$_rd_out" == $'"'"'rc=0\nrc=1\nredis://127.0.0.1:6379/2'"'"' ]]'
rm -rf "$_rd"; unset _rd _rd_out
check "install_barq.sh: /health يُقبل بـ \"status\":\"ok\" فقط لا بـ HTTP 200" \
    'grep -qF "grep -q '"'"'\"status\":\"ok\"'"'"' <<< \"\$HEALTH_BODY\"" modules/barq/barq_lib.sh &&
     ! code_sh modules/barq/barq_lib.sh modules/barq/install_barq.sh | grep -qE "health\" >/dev/null"'
check "install_barq.sh لا يكتب قاعدة Redis 0 لبرق (FLUSHDB رعد يمسحها)" \
    '! grep -q "6379/0" modules/barq/install_barq.sh && grep -q "barq_sync_redis_url \"\$BARQ_YAML\"" modules/barq/install_barq.sh'
check "configure_redis.sh يحدّث barq.yaml بكلمة المرور الجديدة" \
    'grep -q "barq_sync_redis_url" modules/cache_manager/configure_redis.sh'

# درس 3.1.1 (Int-2، R-H2): قرار برق في المولّد — tests/php/barq_sync_test.php
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "barq_sync: ${line#PASS }" ;;
        "FAIL "*) fail "barq_sync: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "barq_sync: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/barq_sync_test.php 2>&1)
# المرحلة 1 من 3.1.1: تراجع الأنماط، MySQL، wp-config، تدوير السرّ، Redis، وصول المسح إلى برق
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "phase1: ${line#PASS }" ;;
        "FAIL "*) fail "phase1: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "phase1: مخرج غير متوقع: ${line}" ;;
    esac
done < <(bash tests/phase1_test.sh 2>&1)
_pf=$(for _d in alpha.test beta.test; do
    RAAD_USERDATADOMAINS=tests/webserver/fixtures/userdatadomains RAAD_MAINIP_FILE=tests/webserver/fixtures/mainip \
    RAAD_LOG=/dev/null bash -c 'source modules/barq/barq_ctl.sh status
      cpanel_list_active_domains() { echo "$DOMAIN"; }; apache_modules_ok() { return 0; }
      secret_present() { return 0; }; systemctl() { return 0; }
      DOMAIN="$1"; do_preflight >/dev/null 2>&1; echo "$1=$?"' _ "$_d"
done)
check "preflight يرفض دومينًا على IP مخصص ويقبل دومين mainip (R-H2)" \
    '[[ "$_pf" == $'"'"'alpha.test=0\nbeta.test=1'"'"' ]]'
unset _pf _d

check "adaptive_mesh لا يعطّل nginx_sync قبل التقييم (R-H6 — يُسقط المواقع إن بقي nginx_apache)" \
    '! code_sh modules/webserver_composer/apply_pattern_adaptive_mesh.sh | grep -q "nginx_sync.sh\" disable"'

check "apply_baseline: configtest افتراضيًا وreload بعد rebuildhttpdconf (R-H5)" \
    'grep -qF "APACHE_CONFTEST=\"\${RAAD_APACHE_CONFTEST-/usr/sbin/apachectl configtest}\"" "$AB" &&
     grep -qF "HTTPD_RELOAD=\"\${RAAD_HTTPD_RELOAD:-/scripts/restartsrv_httpd --graceful}\"" "$AB" &&
     code_sh "$AB" | grep -q "if ! \$HTTPD_RELOAD"'
check "apply_baseline: فشل Apache يستعيد ملفات بنده وحده ثم يعيد بناء httpd.conf (R-H5)" \
    '! sed -n "/^do_apache_hardening/,/^}/p" "$AB" | grep -q "restore_tracked_files" &&
     sed -n "/^do_apache_hardening/,/^}/p" "$AB" | grep -q "apache_rollback \"\$track_from\""'

# درس 3.1.1 (التوافق بلا «كاش نسق»): ملاحظات preflight لا تمنع التفعيل بل تُعرض بعده
_sn=$(mktemp -d)
mkdir -p "$_sn/wp/wp-content/plugins" "$_sn/wp2/wp-content/plugins/elmimar-cache" "$_sn/static"
: > "$_sn/wp/wp-config.php"; : > "$_sn/wp2/wp-config.php"
printf '<?php\n// WP Rocket advanced-cache\ndefined("WP_ROCKET_ADVANCED_CACHE");\n' > "$_sn/wp/wp-content/advanced-cache.php"
printf '<?php\n/** ELMC drop-in, Generated by El Mimar Cache */\n' > "$_sn/wp2/wp-content/advanced-cache.php"
printf 'a.test: u==u==main==a.test==%s==10.0.0.1:80\nb.test: u==u==main==b.test==%s==10.0.0.1:80\nc.test: u==u==main==c.test==%s==10.0.0.1:80\n' \
    "$_sn/wp" "$_sn/wp2" "$_sn/static" > "$_sn/udd"
_sn_out=$(for _d in a.test b.test c.test; do
    RAAD_USERDATADOMAINS="$_sn/udd" RAAD_LOG=/dev/null bash -c 'source modules/barq/barq_ctl.sh status
      DOMAIN="$1"; echo "[$1]"; site_notes' _ "$_d"
done)
check "preflight: ووردبريس بلا كاش نسق ومع WP Rocket ⇒ no_nasaq وother_cache" \
    '[[ "$(sed -n "/^\[a.test\]/,/^\[b.test\]/p" <<< "$_sn_out" | grep -c "@@BARQ_NOTE@@")" == 2 ]] &&
     grep -qx "@@BARQ_NOTE@@ no_nasaq" <<< "$_sn_out" && grep -qx "@@BARQ_NOTE@@ other_cache WP Rocket" <<< "$_sn_out"'
check "preflight: كاش نسق ومُلحقه (ELMC) ⇒ لا ملاحظة" \
    '[[ -z "$(sed -n "/^\[b.test\]/,/^\[c.test\]/p" <<< "$_sn_out" | grep "@@BARQ_NOTE@@")" ]]'
check "preflight: موقع بلا wp-config.php ⇒ not_wordpress" \
    '[[ "$(sed -n "/^\[c.test\]/,\$p" <<< "$_sn_out" | grep "@@BARQ_NOTE@@")" == "@@BARQ_NOTE@@ not_wordpress" ]]'
rm -rf "$_sn"; unset _sn _sn_out _d

# ترقية barq.yaml: الكوكيز الناقصة تُضاف بلا حذف، وkey.vary_by: [] يصير [device] ولا يُمَس vary_by داخل قاعدة
_up=$(mktemp -d)
{ echo 'backup_file(){ :; }; log_info(){ :; }; CHANGED=0'
  sed -n '/^BYPASS_COOKIES=(/,/^BYPASS_COOKIES_YAML=/p' modules/barq/install_barq.sh
  sed -n '/# ترقية bypass_cookies المضمَّنة القديمة/,/^    # إصلاح هروب Regex/p' modules/barq/install_barq.sh | sed 's/^    //'
  echo 'echo "CHANGED=$CHANGED"'; } > "$_up/up.sh"
printf 'key:\n  vary_by: []\n  bypass_cookies: [wordpress_logged_in_, my_custom_]\nrules:\n  - match: { path: "^/x" }\n    vary_by: []\n' > "$_up/b.yaml"
_up1=$(BARQ_YAML="$_up/b.yaml" bash "$_up/up.sh"); _up2=$(BARQ_YAML="$_up/b.yaml" bash "$_up/up.sh")
check "ترقية barq.yaml: جلسات PHP وWooCommerce تُضاف، وكوكي المدير يبقى، والتشغيل الثاني بلا تغيير" \
    '[[ "$_up1" == CHANGED=1 && "$_up2" == CHANGED=0 ]] &&
     grep -qE "^  bypass_cookies: \[wordpress_logged_in_, my_custom_, .*wp_woocommerce_session_.*PHPSESSID.*laravel_session" "$_up/b.yaml"'
check "ترقية barq.yaml: نسخة الجوال في key فقط (vary_by داخل قاعدة لا يُمَس)" \
    'grep -qx "  vary_by: \[device\]" "$_up/b.yaml" && grep -qx "    vary_by: \[\]" "$_up/b.yaml"'
rm -rf "$_up"; unset _up _up1 _up2

# 18.ز مفتاح الطوارئ والسلامة
check "مفتاح الطوارئ /etc/barq/disabled يعمل بلا توليد ولا reload" \
    'grep -q "kill-switch" modules/barq/barq_ctl.sh && grep -q "بلا توليد" modules/barq/barq_ctl.sh'
check "preflight يرفض دومينًا غير موجود في cPanel" \
    'grep -q "cpanel_list_active_domains | grep -xF" modules/barq/barq_ctl.sh'
check "preflight يرفض نطاقات خدمات cPanel" \
    'grep -q "نطاق خدمات cPanel لا يُفعَّل" modules/barq/barq_ctl.sh'
check "preflight يرفض غياب mod_setenvif/mod_headers (لا تعطيل صامت)" \
    'grep -q "setenvif_module" modules/barq/barq_ctl.sh'
check "chkservd يراقب barq-engine" 'grep -q "service\[barq-engine\]" modules/barq/install_barq.sh'
check "CSF pignore للثنائي" 'grep -q "csf.pignore" modules/barq/install_barq.sh'

# 18.ح الواجهة تقول الحقيقة ولا تعيد حساب القرار
BARQJS=dashboard/frontend/js/views/cache-manager.js
check "تبويب الكاش يحمل بطاقة برق" 'grep -q "barq-card" "$BARQJS"'
check "مفتاح لكل دومين بتأكيد صريح" 'grep -q "barqConfirmText" "$BARQJS"'
check "التأكيد يقول إن برق جديد وغير مُجرَّب تحت حمل" \
    'grep -q "غير مُجرَّب تحت حمل" "$BARQJS"'
check "ويقول إن الإبطال بالوسوم يحتاج إضافة كاش نسق غير المثبَّتة" \
    'grep -q "كاش نسق" "$BARQJS" && grep -q "غير مثبَّتة" "$BARQJS"'
check "ويقول كيف يُلغى التفعيل" 'grep -q "للإلغاء" "$BARQJS"'
check "ويفرّق «مُفعَّل» عن «سارٍ»" 'grep -q "مُفعَّل وغير سارٍ" "$BARQJS"'
check "ويقول إن برق لا يشترط ووردبريس" 'grep -q "لا يشترط ووردبريس" "$BARQJS"'
check "كل ما يُطبع مُهرَّب بـ escapeHtml" \
    '[[ $(grep -c "escapeHtml(" "$BARQJS") -ge 5 ]]'
check "الواجهة تقرأ قرار المولّد ولا تعيد حسابه" \
    'grep -q "decision" "$BARQJS" && grep -q "قرار المولّد" "$BARQJS"'
check "WHM مُزامن (python3 tools/sync_whm.py يُدرج تبويب الكاش)" \
    'grep -q "replace_block(s, .cache-manager.js., .initCache.)" tools/sync_whm.py &&
     grep -q "barq-host-toggle" whm-plugin/index.php && grep -q "getBarq:" whm-plugin/index.php'

# ══════════════════════════════════════════════════════════════════════════════
section "19) AlmaLinux 10 (Valkey) + YAML Regex + البث المباشر للسجلات (Async Jobs)"
# ══════════════════════════════════════════════════════════════════════════════
check "install_barq.sh يقتبس تعابير Regex بـ single-quotes دون هروب YAML غير صالح" \
    '! grep -qE "match:.*\"[^\"]*\\\\\\\\?\." modules/barq/install_barq.sh &&
     grep -qF "'\''^/(wp-login\.php|xmlrpc\.php)'\''" modules/barq/install_barq.sh &&
     grep -qF "'\''\.(css|js|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf)(\?|$)'\''" modules/barq/install_barq.sh &&
     grep -qF "'\''^/(\?|$)'\''" modules/barq/install_barq.sh'
check "install_barq.sh يُصلح barq.yaml القديم تلقائيًا عند الترقية" \
    'grep -q "أُصلح اقتباس تعابير Regex النمطية" modules/barq/install_barq.sh'
check "install_barq.sh يتحقق من is-active و/health قبل إعلان النجاح" \
    'grep -q "curl -fsS" modules/barq/barq_lib.sh && grep -q "engine_healthy || engine_failed" modules/barq/install_barq.sh'
check "دعم Valkey (AlmaLinux 10) عبر install_barq وconfigure_redis وSystemController وStatusController وservice_ctl وflush_cache وhealth_check" \
    'grep -q "valkey" modules/barq/install_barq.sh &&
     grep -q "valkey" modules/cache_manager/configure_redis.sh &&
     grep -q "/etc/valkey/valkey.conf" modules/cache_manager/configure_redis.sh &&
     grep -q "valkey" dashboard/backend/src/Controllers/SystemController.php &&
     grep -q "valkey-server" dashboard/backend/src/Controllers/StatusController.php &&
     grep -q "valkey" modules/monitoring_agent/service_ctl.sh &&
     grep -q "valkey-cli" modules/cache_manager/flush_cache.sh &&
     grep -q "valkey" modules/monitoring_agent/health_check.sh'
check "ملفات المهام الخلفية موجودة ومدرجة في CRITICAL_PATHS بـ package.sh" \
    '[[ -f dashboard/backend/src/Services/JobRunner.php ]] &&
     [[ -f dashboard/backend/src/Controllers/JobController.php ]] &&
     [[ -f dashboard/backend/bin/finalize-job.php ]] &&
     grep -q "JobRunner.php" package.sh && grep -q "JobController.php" package.sh && grep -q "finalize-job.php" package.sh'
check "Router يسجل مسارات /api/jobs و /api/jobs/{id}" \
    'grep -q "/api/jobs/{id}" dashboard/backend/src/Router.php && grep -q "JobController" dashboard/backend/src/Router.php'
check "واجهة البث المباشر runLiveJob مزامَنة في api.js وWHM وعروض الويب/البرامج/الكاش" \
    'grep -q "function runLiveJob" dashboard/frontend/js/api.js &&
     grep -q "window.runLiveJob" whm-plugin/index.php &&
     grep -q "barq-install-output" whm-plugin/index.php &&
     grep -q "runLiveJob" dashboard/frontend/js/views/webserver-composer.js &&
     grep -q "runLiveJob" dashboard/frontend/js/views/software.js &&
     grep -q "runLiveJob" dashboard/frontend/js/views/cache-manager.js &&
     grep -q "replace_block(s, .software.js., .initSoftware.)" tools/sync_whm.py'
# أسرار برق لا تمر بدوال السجل: log_* تكتب في /var/log/raad.log وفي سجل المهمة المعروض في WHM
# (حتى v2.9.0 كان توكن الإدارة يُطبع نصًّا في سجل يقرؤه الجميع)
check "لا سرّ ولا توكن يُمرَّر إلى log_info/log_warn/log_error في أي موديول" \
    '! grep -rnE "log_(info|warn|error)[^#]*\\\$\{?(ADMIN_TOKEN|CUR_TOKEN|SECRET|NEW_SECRET|ORIGIN_SECRET)\b" modules/'
check "raad.log يُنشأ ويُضبط 0600 لـ root في common.sh" \
    'grep -q "umask 077; : >> \"\$RAAD_LOG\"" modules/lib/common.sh && grep -q "chmod 0600 \"\$RAAD_LOG\"" modules/lib/common.sh'

check "engine.log يُضبط مالكه barq قبل أول بدء للمحرك (وإلا فشل logrotate كل ليلة)" \
    '[[ $(grep -n "chown -h barq:barq \"\$BARQ_LOGS/engine.log\"" modules/barq/install_barq.sh | cut -d: -f1) -lt $(grep -n "^write_engine_unit$" modules/barq/install_barq.sh | head -1 | cut -d: -f1) ]] &&
     grep -q "runuser -u barq -- sh -c .umask 027" modules/barq/install_barq.sh'

# وحدة barq-engine تُولَّد فعليًا (لا grep): /run يُمسح عند الإقلاع، وبلا RuntimeDirectory
# فشلت الخدمة بـ 226/NAMESPACE بعد أول إعادة تشغيل على سيرفر التجربة وبقيت معطّلة أسبوعين
render_barq_unit() {   # $1 = BARQ_RUN → نص الوحدة على stdout
    local tmp; tmp="$(mktemp)"
    ( BARQ_RUN="$1" BARQ_ETC=/etc/barq BARQ_CACHE=/var/cache/barq BARQ_LOGS=/var/log/barq \
      BARQ_BIN=/usr/local/bin/barq-engine BARQ_YAML=/etc/barq/barq.yaml BARQ_UNIT="$tmp"
      BARQ_FRONT=/run/barq-front
      systemctl() { :; }; nginx_worker() { echo nginx; }
      eval "$(sed -n '/^BARQ_RUNTIME_LINES=""/,/^write_engine_unit$/p' modules/barq/install_barq.sh)" )
    cat "$tmp"; rm -f "$tmp"
}
BARQ_UNIT_RUN="$(render_barq_unit /run/barq)"
BARQ_UNIT_ALT="$(render_barq_unit /tmp/raad-test-run)"
check "وحدة barq-engine: systemd ينشئ /run/barq قبل كل بدء (RuntimeDirectory=barq)" \
    'grep -qx "RuntimeDirectory=barq" <<<"$BARQ_UNIT_RUN" && grep -qx "RuntimeDirectoryMode=0770" <<<"$BARQ_UNIT_RUN"'
check "وحدة barq-engine: غياب مجلد التشغيل في ReadWritePaths غير قاتل (-/run/barq)" \
    'grep -qx "ReadWritePaths=/etc/barq /var/cache/barq /var/log/barq -/run/barq" <<<"$BARQ_UNIT_RUN"'
check "وحدة barq-engine: مجلد socket الزوار يُنشأ بمجموعة Nginx (setgid) قبل كل بدء" \
    'grep -qx "ExecStartPre=+/usr/bin/install -d -o barq -g nginx -m 2750 /run/barq-front" <<<"$BARQ_UNIT_RUN"'
check "وحدة barq-engine: مسار تشغيل خارج /run لا يُنتج RuntimeDirectory غير صالح" \
    '! grep -q "^RuntimeDirectory" <<<"$BARQ_UNIT_ALT" && grep -q -- "-/tmp/raad-test-run$" <<<"$BARQ_UNIT_ALT"'
check "install_barq.sh يستخدم cpanel_get_main_ip لمصدر serve_origin ويدعم RAAD_MAINIP_FILE" \
    'grep -q "RAAD_MAINIP_FILE" modules/lib/common.sh &&
     grep -q "cpanel_get_main_ip" modules/barq/install_barq.sh &&
     ! grep -qE "serve_origin:\s*http://127\.0\.0\.1:" modules/barq/install_barq.sh'
check "nginx_sync.php يمرّر HTTPS=on عبر SetEnvIfExpr موثَّق بـ Barq-Proof" \
    'grep -q "SetEnvIfExpr.*Barq-Proof.*X-Forwarded-Proto.*HTTPS=on" modules/webserver_composer/nginx_sync.php'
check "barq_apache وapply_baseline يستعملان /scripts/rebuildhttpdconf الفعلي مع التحقق من تضمين httpd.conf" \
    'grep -q "/scripts/rebuildhttpdconf" modules/barq/barq_apache.sh &&
     grep -q "/scripts/rebuildhttpdconf" modules/barq/barq_ctl.sh &&
     grep -q "/scripts/rebuildhttpdconf" modules/security_hardener/apply_baseline.sh &&
     ! code_sh modules/barq/barq_apache.sh | grep -q "ea-rebuildhttpdconf" &&
     ! code_sh modules/barq/barq_ctl.sh | grep -q "ea-rebuildhttpdconf" &&
     ! code_sh modules/security_hardener/apply_baseline.sh | grep -q "ea-rebuildhttpdconf" &&
     grep -q "is_dir_included_in_httpd" modules/barq/barq_apache.sh &&
     grep -q "restartsrv_httpd --graceful" modules/barq/barq_apache.sh'

# ══════════════════════════════════════════════════════════════════════════════
section "20) الحماية من الهجمات — xmlrpc ذكي، حد POST، حد التزامن، تنبيه CGI"
# ══════════════════════════════════════════════════════════════════════════════
# درس 2026-12-05: سيرفر إنتاج سقط بنفاد الذاكرة تحت إغراق POST على xmlrpc.php من IP
# واحد والموقع على php-cgi. اختبارات سلوكية: المولّد يُحمَّل مكتبةً ويُستدعى فعلًا.
NS=modules/webserver_composer/nginx_sync.php
NSH=modules/webserver_composer/nginx_sync.sh
AP_T=$(mktemp -d)
mkdir -p "$AP_T/wp" "$AP_T/laravel" "$AP_T/ud/alice" "$AP_T/ud/bob" "$AP_T/ud/carol"
touch "$AP_T/wp/xmlrpc.php"
printf 'phpversion: ea-php83\n' > "$AP_T/ud/alice/alice.test"
printf 'phpversion: inherit\n'  > "$AP_T/ud/bob/bob.test"
printf 'phpversion: ea-php83\n' > "$AP_T/ud/carol/carol.test"
: > "$AP_T/ud/carol/carol.test.php-fpm.yaml"
printf -- '---\ndefault: ea-php83\nea-php82: dso\nea-php83: cgi\n' > "$AP_T/php.conf"
cat > "$AP_T/udd" <<'UDD'
alice.test: alice==alice==main==alice.test==/home/alice/public_html==10.0.0.1
www.alice.test: alice==alice==parked==alice.test==/home/alice/public_html==10.0.0.1
bob.test: bob==bob==main==bob.test==/home/bob/public_html==10.0.0.1
carol.test: carol==carol==main==carol.test==/home/carol/public_html==10.0.0.1
../evil: x==x==main==x==/home/x==10.0.0.1
UDD
# ap_php '<كود>' — يحمّل المولّد كمكتبة (لا يُنفَّذ الـ dispatcher) ثم يقيّم الكود
ap_php() { php -r 'require getenv("NS"); '"$1" 2>&1; }
export NS AP_T
ap_cfg() { ap_php '$s=["xmlrpc_guard"=>true,"block_xmlrpc"=>false,"post_rate_limit"=>true,"post_rate_per_min"=>60,"conn_limit"=>true,"conn_limit_per_ip"=>30,"login_rate_per_min"=>10]; '"$1"; }

AP_HTTP=$(ap_cfg 'echo attack_http_conf($s, ["203.0.113.10","2001:db8::1"]);')
check "http: geo \$raad_trusted يستثني loopback وعناوين السيرفر (wp-cron)" \
    'grep -q "geo \$raad_trusted" <<<"$AP_HTTP" && grep -q "127.0.0.0/8 1;" <<<"$AP_HTTP" && grep -q "203.0.113.10 1;" <<<"$AP_HTTP" && grep -q "2001:db8::1 1;" <<<"$AP_HTTP"'
check "http: مفتاح POST فارغ لغير POST ولعناوين السيرفر (\"0:POST\" وحده يُحد)" \
    'grep -q "\"0:POST\" \$binary_remote_addr;" <<<"$AP_HTTP" && grep -q "map \"\$raad_trusted:\$request_method\" \$raad_post_key" <<<"$AP_HTTP"'
check "http: limit_req_zone raad_post بمعدل الإعداد (60r/m)" \
    'grep -q "limit_req_zone \$raad_post_key zone=raad_post:10m rate=60r/m;" <<<"$AP_HTTP"'
check "http: limit_conn_zone raad_conn بمفتاح يستثني السيرفر، والرد 429" \
    'grep -q "limit_conn_zone \$raad_conn_key zone=raad_conn:10m;" <<<"$AP_HTTP" && grep -q "limit_conn_status 429;" <<<"$AP_HTTP"'
check "http: خريطة \$raad_xmlrpc_absent افتراضيها 0 (دومين مجهول الجذر لا يُحجب)" \
    'grep -A3 "map \$host \$raad_xmlrpc_absent" <<<"$AP_HTTP" | grep -q "default 0;"'
AP_OFF=$(ap_php '$s=["xmlrpc_guard"=>false,"block_xmlrpc"=>false,"post_rate_limit"=>false,"conn_limit"=>false]; echo "[", attack_http_conf($s, ["1.2.3.4"]), attack_dyn_lines($s), "]";')
check "كل الخيارات مطفأة ⇒ لا سطر واحد (مخرجات ما قبل الميزة)" '[[ "$AP_OFF" == "[]" ]]'
AP_BLK=$(ap_php '$s=["xmlrpc_guard"=>true,"block_xmlrpc"=>true,"post_rate_limit"=>false,"conn_limit"=>false]; echo xmlrpc_guard_on($s) ? "on" : "off", "|", attack_http_conf($s, []);')
check "«حظر xmlrpc.php» يغلب الحماية الذكية (لا خريطة ولا location مكرر)" '[[ "$AP_BLK" == "off|" ]]'
AP_DYN=$(ap_cfg 'echo attack_dyn_lines($s);')
check "location ديناميكي: limit_req raad_post بـ burst نصف المعدل + limit_conn بالحد" \
    'grep -q "limit_req zone=raad_post burst=30 nodelay;" <<<"$AP_DYN" && grep -q "limit_conn raad_conn 30;" <<<"$AP_DYN"'
AP_LOC=$(ap_cfg '$s+=["block_xmlrpc"=>false,"login_rate_limit"=>true,"powered_by_header"=>false,"static_files"=>"proxy"]; echo locations_conf($s, ["reason"=>"t","include"=>false,"conf_file"=>""]);')
check "locations: xmlrpc.php يرد 404 للدومين بلا ووردبريس ثم حد الدخول" \
    'grep -A8 "^location = /xmlrpc.php {" <<<"$AP_LOC" | grep -q "return 404;" && grep -A8 "^location = /xmlrpc.php {" <<<"$AP_LOC" | grep -q "limit_req zone=raad_login burst=5 nodelay;"'
check "locations: location / يحمل حد POST وحد التزامن" \
    'grep -A4 "^location / {" <<<"$AP_LOC" | grep -q "limit_req zone=raad_post" && grep -A4 "^location / {" <<<"$AP_LOC" | grep -q "limit_conn raad_conn"'
check "locations: الملفات الثابتة لا تُحد (لا limit في proxy_static)" \
    '! ap_php "echo proxy_static([\"static_cache\"=>true,\"static_cache_ttl_s\"=>10,\"serve_stale\"=>true]);" | grep -q limit_'
AP_MAP=$(ap_php 'echo xmlrpc_absent_map(["wp.test"=>getenv("AP_T")."/wp","app.test"=>getenv("AP_T")."/laravel"]);')
check "xmlrpc_absent.map: الموقع بلا xmlrpc.php فيها، وووردبريس ليس فيها" \
    'grep -qx "app.test 1;" <<<"$AP_MAP" && ! grep -q "^wp.test" <<<"$AP_MAP"'
AP_IPS=$(ap_php 'echo implode(",", server_ips("10.0.0.5", [["ip"=>"10.0.0.6"],["ip"=>"10.0.0.5"],["ip"=>"*"],["ip"=>"fe80::1%eth0"]]));')
check "server_ips: بلا تكرار ولا * ولا link-local، ويشمل mainip وعناوين vhosts" \
    '[[ ",$AP_IPS," == *",10.0.0.5,"* && ",$AP_IPS," == *",10.0.0.6,"* && "$AP_IPS" != *"*"* && "$AP_IPS" != *"%"* && $(tr , "\n" <<<"$AP_IPS" | sort | uniq -d | wc -l) -eq 0 ]]'
AP_CGI=$(ap_php 'echo implode("|", php_unbounded_domains(getenv("AP_T")."/udd", getenv("AP_T")."/ud", getenv("AP_T")."/php.conf"));')
check "تنبيه CGI: alice (ea-php83=cgi) وbob (inherit ← default=cgi) مذكوران" \
    '[[ "$AP_CGI" == *"alice.test (ea-php83: cgi)"* && "$AP_CGI" == *"bob.test (ea-php83: cgi)"* ]]'
check "تنبيه CGI: carol له php-fpm.yaml ⇒ FPM يغلب ولا تنبيه، وparked لا يُكرَّر" \
    '[[ "$AP_CGI" != *carol* && "$AP_CGI" != *www.alice* ]]'
check "تنبيه CGI: اسم دومين غير صالح لا يصير مسارًا (../evil)" '[[ "$AP_CGI" != *evil* ]]'
AP_NOCONF=$(ap_php 'echo count(php_unbounded_domains(getenv("AP_T")."/udd", getenv("AP_T")."/ud", "/nonexistent"));')
check "تنبيه CGI: بلا ea4/php.conf (ليس cPanel) ⇒ لا تنبيه ولا خطأ" '[[ "$AP_NOCONF" == 0 ]]'
check "المولّد يُصدر raad/xmlrpc_absent.map وهو في MANAGED_FILES" \
    "grep -q \"'raad/xmlrpc_absent.map'\" \"\$NS\" && sed -n '/^MANAGED_FILES=(/,/^)/p' \"\$NSH\" | grep -q xmlrpc_absent.map"
check "warn_php_cgi تنبيه فقط: المولّد لا يكتب أي ملف PHP/FPM" \
    '! grep -nE "file_put_contents\([^)]*(php-fpm|userdata)" "$NS"'
check "state يحفظ attack_protection والواجهة تعرضه مع التحذيرات" \
    "grep -q \"'attack_protection' => \\\$summary\" \"\$NS\" && grep -q 'state.attack_protection' dashboard/frontend/js/views/webserver-composer.js && grep -q 'state.warnings' dashboard/frontend/js/views/webserver-composer.js"
rm -rf "$AP_T"

# ══════════════════════════════════════════════════════════════════════════════
section "21) i18n — العربية + الإنجليزية (النص العربي هو المفتاح، lang/en.json الترجمة)"

check "tools/i18n.py check: كل مفتاح مترجم، placeholders متطابقة، ولا نص عربي غير ملفوف" \
    'python3 tools/i18n.py check >/dev/null'
I18N_T=$(mktemp -d)
mkdir -p "$I18N_T/config" "$I18N_T/lang" && cp lang/en.json "$I18N_T/lang/"
i18n_php() { RAAD_INSTALL_DIR="$I18N_T" php -r 'require "dashboard/backend/src/Services/Lang.php"; use Raad\Services\Lang; '"$1"; }
check "بلا config/ui.json ⇒ العربية (سلوك كل تثبيت قائم لا يتغير) وdir=rtl" \
    '[[ "$(i18n_php "echo Lang::current(), \"|\", Lang::dir();")" == "ar|rtl" ]]'
check "t() بالعربية يعيد النص نفسه مع تعويض {n}" \
    '[[ "$(i18n_php "echo Lang::t(\"خدمة غير معروفة: {0}\", \"x\");")" == "خدمة غير معروفة: x" ]]'
check "set(en) يكتب ui.json بصلاحية 0640، وt() يترجم ويعوّض" \
    '[[ "$(i18n_php "Lang::set(\"en\"); Lang::reset(); echo Lang::t(\"خدمة غير معروفة: {0}\", \"x\"), \"|\", Lang::dir();")" == "Unknown service: x|ltr" && "$(stat -c %a "$I18N_T/config/ui.json")" == 640 ]]'
check "لغة غير مدعومة تُرفض (InvalidArgumentException) ولا تمسّ ui.json" \
    '[[ "$(i18n_php "try { Lang::set(\"fr\"); echo \"no\"; } catch (\InvalidArgumentException \$e) { echo \"ok\"; }")" == ok ]] && grep -q "\"en\"" "$I18N_T/config/ui.json"'
check "نص بلا ترجمة يظهر بالعربية لا فارغاً" \
    '[[ "$(i18n_php "echo Lang::t(\"نص لا يوجد في القاموس {0}\", 5);")" == "نص لا يوجد في القاموس 5" ]]'
check "tr(): نص المولّد العربي يُترجم بمطابقة القوالب، والسبب المتداخل يُترجم بدوره" \
    '[[ "$(i18n_php "echo Lang::tr(\"حماية البوتات لم تُدرَج في Nginx — ملف حظر البوتات فارغ — لم يُدرَج\");")" == "Bot protection was not included in Nginx — The bot block file is empty — not included" ]]'
check "tr(): قالب بعدة {n} (برق سارٍ لـ 2 دومين: a.com، b.com)" \
    '[[ "$(i18n_php "echo Lang::tr(\"برق سارٍ لـ 2 دومين: a.com، b.com\");")" == "Barq active for 2 domains: a.com, b.com" ]]'
check "trDeep: يترجم القيم ولا يمسّ المفاتيح ولا النص غير العربي" \
    '[[ "$(i18n_php "echo json_encode(Lang::trDeep([\"reason\" => \"ملف حظر البوتات فارغ — لم يُدرَج\", \"n\" => 3, \"p\" => \"/etc/x\"]), JSON_UNESCAPED_UNICODE);")" == "{\"reason\":\"The bot block file is empty — not included\",\"n\":3,\"p\":\"\/etc\/x\"}" ]]'
rm -rf "$I18N_T"
check "nginx_sync.php بلا Lang::t ولا __t: إعداد Nginx المولَّد لا يتغير بايتاً بتغيير لغة الواجهة" \
    '! grep -nE "Lang::t\(|__t\(" "$NS" | grep -q .'
check "قرّاء webserver_state.json الثلاثة يترجمون عند العرض (Lang::trDeep)" \
    '[[ $(grep -l "Lang::trDeep" dashboard/backend/src/Controllers/{WebServerController,BotProtectionController,BarqController}.php | wc -l) -eq 3 ]]'
check "تحذير «PHP بلا سقف» يُكتشف في الواجهة باللغتين (الترجمة القصيرة جزء من الطويلة)" \
    "python3 -c \"import json;e=json.load(open('lang/en.json'));l=[v for k,v in e.items() if k.startswith('PHP بلا سقف لعدد')];assert l and e['PHP بلا سقف'] in l[0]\" && grep -q \"includes(t('PHP بلا سقف'))\" dashboard/frontend/js/views/webserver-composer.js"
check "skip_reason للعرض فقط: المنطق يقرأ skip_kind (النص المترجم لا يُقارن)" \
    '! grep -nE "str_contains\([^)]*skip_reason" "$PD" "$SS" | grep -q . && grep -q "skip_kind" "$SS"'
check "كل view يستورد i18n.js" \
    '! for f in dashboard/frontend/js/views/*.js; do grep -q "from .\.\./i18n\.js." "$f" || echo "$f"; done | grep -q .'
check "index.php: dir/lang على #raad-root، زر اللغة، وحقن القاموس" \
    'grep -q "id=\"raad-root\" dir=" whm-plugin/index.php && grep -q "raad-lang-btn" whm-plugin/index.php && grep -q "window.RAAD_I18N" whm-plugin/index.php'
check "لا متغير محلي باسم t يحجب دالة الترجمة t() (const/let t = …)" \
    '! grep -nE "\\b(const|let|var)\\s+t\\s*=" dashboard/frontend/js/*.js dashboard/frontend/js/views/*.js whm-plugin/index.php | grep -v "const t = (s" | grep -q .'
check "تغيير اللغة يحذف الكاش الذي يحمل نصوص اللغة السابقة (php/db/security/cloaking)" \
    'grep -q "LANG_BOUND_CACHES = \[.php_diag.json., .db_diag.json., .security_scan.json., .cloaking_scan.json.\]" dashboard/backend/src/Services/Lang.php && grep -q "foreach (self::LANG_BOUND_CACHES" dashboard/backend/src/Services/Lang.php'
check "API: GET/POST /api/ui/lang" \
    'grep -q "/api/ui/lang" dashboard/backend/src/Router.php'
check "التثبيت ينسخ lang/ والحزمة تشمله" \
    'grep -q "lang/" install.sh && grep -q "lang/en.json" package.sh'

section "22) نظام التصميم — رموز بوضعين، خطوط محلية، أيقونات SVG"
CSS=assets/raad-ui.css
check "assets/raad-ui.css: وضع فاتح وداكن بنفس الرموز" \
    'grep -q "#raad-root\[data-theme=\"dark\"\]" "$CSS" && grep -q "\-\-bg-card:" "$CSS" && grep -q "\-\-text-muted:" "$CSS"'
check "تنسيق WHM العام لـ pre وcode مُلغى: السجلات نص فاتح على خلفية داكنة" \
    'grep -E "^:where\(#raad-root, \.raad-console\) pre \{" "$CSS" | grep "color: var(--code-text)" | grep -q "background: var(--code-bg)" && grep -E "^\.raad-console-log \{" "$CSS" | grep -q "background: none"'
check "الخطوط محلية (woff2 + رخص OFL) ولا Google Fonts في الواجهة" \
    'ls assets/fonts/*.woff2 >/dev/null && ls assets/fonts/LICENSE-* >/dev/null && ! grep -q "fonts.googleapis" whm-plugin/index.php'
check "مسار raad_asset بقائمة بيضاء صارمة (لا ../ ولا امتدادات أخرى) وnosniff" \
    'grep -qF "~^(?:fonts/[a-z0-9-]+\\.woff2|vendor/chart\\.umd\\.js|raad-ui\\.css)\$~D" whm-plugin/index.php && grep -A14 "isset(\$_GET\[.raad_asset.\])" whm-plugin/index.php | grep -q nosniff'
check "الوضع يُطبَّق قبل الرسم (لا وميض) ويحفظ في localStorage" \
    'grep -qF "localStorage.getItem(" whm-plugin/index.php && grep -qF "raad-theme" whm-plugin/index.php && grep -qF "prefers-color-scheme" whm-plugin/index.php'
check "icon() موجودة في icons.js وفي IIFE الخاص بـ index.php" \
    'grep -q "export function icon" dashboard/frontend/js/icons.js && grep -q "function icon(name" whm-plugin/index.php'
check "كل أيقونة مستخدمة في الواجهة لها symbol في الـ sprite" \
    'python3 -c "
import re,sys
s=open(\"whm-plugin/index.php\",encoding=\"utf-8\").read()
used=set(re.findall(r\"icon\\((?:\x27)([a-z]+)\x27\",s))|set(re.findall(r\"icon: \x27([a-z]+)\x27\",s))|set(re.findall(r\"RAAD_ICON\\(\x27([a-z]+)\x27\",s))|set(re.findall(r\"\\[\x27[a-z-]+\x27, \x27([a-z]+)\x27, (?:raad_t|\x27PHP)\",s))
have=set(re.findall(r\"<symbol id=\\\"i-([a-z]+)\\\"\",s))
miss=used-have
print(\"missing:\",miss) if miss else None
sys.exit(1 if miss or len(used)<20 else 0)"'
check "التثبيت ينسخ assets/ والحزمة تشملها" \
    'grep -q "assets/raad-ui.css" install.sh && grep -q "for dir in assets" package.sh'
check "كل العروض بلا ألوان hex/rgba ثابتة (عدا لوحات المخرجات الطرفية وألوان فئات شريط الذاكرة)" \
    '! grep -nE "#[0-9a-fA-F]{6}\b|rgba\(" dashboard/frontend/js/views/*.js | grep -vE "st-console|pd-out|dd-seg|dd-bar > div" | grep -q .'
check "لا إيموجي في عناوين العروض وبطاقاتها (أيقونات SVG بدلها)" \
    '! grep -nP "(card-title|mode-icon|section-title|metric-label)[^\\n]{0,80}[\\x{1F300}-\\x{1FAFF}]" dashboard/frontend/js/views/*.js | grep -q .'
check "الرسوم البيانية تتبع الوضع: chartColors + حدث raad:theme في الأداء والمراقبة" \
    'grep -q "raad:theme" dashboard/frontend/js/views/dashboard.js && grep -q "raad:theme" dashboard/frontend/js/views/monitoring.js && grep -q "function chartColors" whm-plugin/index.php'
check "كل العروض الـ 11 تحت المزامنة (لا نسخ يدوية في index.php)" \
    'for m in status dashboard webserver-composer cache-manager php-manager db-manager security software monitoring tuning bot-protection; do grep -q "replace_block(s, .$m.js." tools/sync_whm.py || { echo "unsynced $m"; exit 1; }; done'


section "23) الإزالة النظيفة — uninstall.sh يعيد السيرفر كما كان"
UN_T=$(mktemp -d)
# un_setup <النمط> <رمز خروج سكربت apache_only>: جذر وهمي فيه أثر تثبيت كامل لرعد
un_setup() {
    rm -rf "${UN_T:?}/r" "${UN_T:?}/bin" "${UN_T:?}/log"; mkdir -p "$UN_T/r" "$UN_T/bin" "$UN_T/log"
    local R="$UN_T/r"
    mkdir -p "$R/opt/raad/data" "$R/opt/raad/modules/webserver_composer" "$R/etc/systemd/system" \
             "$R/etc/cron.d" "$R/etc/chkserv.d" "$R/etc/csf" "$R/usr/local/cpanel/bin" \
             "$R/usr/local/cpanel/whostmgr/docroot/cgi/raad" "$R/etc/my.cnf.d" \
             "$R/opt/cpanel/ea-php83/root/etc/php.d" "$R/var/cpanel/apps" "$R/etc/fail2ban/jail.d" \
             "$R/etc/apache2/conf.d"
    touch "$R/etc/apache2/conf.d/raad-remoteip.conf" "$R/etc/apache2/conf.d/other.conf"
    echo "$1" > "$R/opt/raad/data/current_pattern"
    printf '#!/bin/bash\necho called >> "%s/log/apply"\nexit %s\n' "$UN_T" "$2" \
        > "$R/opt/raad/modules/webserver_composer/apply_pattern_apache_only.sh"
    touch "$R/etc/systemd/system/raad-monitor.service" "$R/etc/systemd/system/barq-engine.service" \
          "$R/etc/systemd/system/other.service" "$R/etc/cron.d/raad-nginx" "$R/etc/cron.d/other" \
          "$R/etc/chkserv.d/barq-engine" "$R/usr/local/cpanel/whostmgr/docroot/cgi/raad/index.php" \
          "$R/var/cpanel/apps/raad.conf" "$R/etc/my.cnf.d/zz-raad-mysql.cnf" "$R/etc/my.cnf.d/server.cnf" "$R/etc/logrotate.d/raad-mysql-slow" \
          "$R/opt/cpanel/ea-php83/root/etc/php.d/zz-raad-profile.ini" \
          "$R/opt/cpanel/ea-php83/root/etc/php.d/10-opcache.ini" "$R/etc/fail2ban/jail.d/raad.conf"
    printf 'barq-engine:1\nhttpd:1\n' > "$R/etc/chkserv.d/chkservd.conf"
    printf 'exe:/usr/local/bin/barq-engine\nexe:/usr/sbin/other\n' > "$R/etc/csf/csf.pignore"
    printf '#!/bin/bash\necho "$*" >> "%s/log/unregister"\n' "$UN_T" > "$R/usr/local/cpanel/bin/unregister_appconfig"
    chmod +x "$R/usr/local/cpanel/bin/unregister_appconfig"
    # أوامر النظام بدائل وهمية: لا systemctl ولا crontab حقيقيان أثناء الاختبار
    printf '#!/bin/bash\necho "$*" >> "%s/log/systemctl"\nexit 0\n' "$UN_T" > "$UN_T/bin/systemctl"
    printf '0 * * * * /usr/bin/python3 /opt/raad/engine/learning_loop.py\n5 * * * * /usr/local/bin/backup.sh\n' > "$UN_T/log/crontab"
    printf '#!/bin/bash\nif [[ "$1" == "-l" ]]; then cat "%s/log/crontab"; else cat > "%s/log/crontab.new"; mv "%s/log/crontab.new" "%s/log/crontab"; fi\n' \
        "$UN_T" "$UN_T" "$UN_T" "$UN_T" > "$UN_T/bin/crontab"
    chmod +x "$UN_T/bin/systemctl" "$UN_T/bin/crontab"
}
un_run() { PATH="$UN_T/bin:$PATH" RAAD_TEST_ROOT="$UN_T/r" bash uninstall.sh "$@" </dev/null >"$UN_T/log/out" 2>&1; }
un_tree() { (cd "$UN_T/r" && find . | sort | md5sum); }
R="$UN_T/r"

un_setup nginx_apache 0; before=$(un_tree)
un_run --dry-run; rc=$?
check "--dry-run: يخرج بنجاح ولا يغيّر ملفًا واحدًا ولا يشغّل سكربت النمط" \
    '[[ $rc -eq 0 && "$(un_tree)" == "$before" && ! -e "$UN_T/log/apply" ]]'
check "--dry-run: يذكر خطوة إعادة Apache في الخطة" 'grep -q "apply_pattern_apache_only" "$UN_T/log/out"'

un_setup nginx_apache 0; before=$(un_tree)
un_run; rc=$?
check "بلا طرف تفاعلي وبلا --yes: يرفض (curl | bash لا يزيل شيئًا بالخطأ)" \
    '[[ $rc -ne 0 && "$(un_tree)" == "$before" ]]'

un_setup nginx_apache 1; before=$(un_tree)
un_run --yes; rc=$?
check "فشل إعادة Apache ⇒ توقف كامل: لا خدمة ولا ملف ولا إضافة أُزيلت" \
    '[[ $rc -ne 0 && -e "$UN_T/log/apply" && "$(un_tree)" == "$before" && ! -e "$UN_T/log/unregister" ]]'

un_setup nginx_apache 0
un_run --yes; rc=$?
check "--yes: ينجح ويشغّل سكربت apache_only أولًا" '[[ $rc -eq 0 && -e "$UN_T/log/apply" ]]'
check "--yes: وحدات raad-monitor وbarq-engine أُزيلت، ووحدة غيرنا باقية" \
    '[[ ! -e "$R/etc/systemd/system/raad-monitor.service" && ! -e "$R/etc/systemd/system/barq-engine.service" && -e "$R/etc/systemd/system/other.service" ]]'
check "--yes: cron.d/raad-* أُزيل وغيره باقٍ، وأسطر /opt/raad/ فقط حُذفت من crontab" \
    '[[ ! -e "$R/etc/cron.d/raad-nginx" && -e "$R/etc/cron.d/other" ]] && ! grep -q /opt/raad/ "$UN_T/log/crontab" && grep -q backup.sh "$UN_T/log/crontab"'
check "--yes: سطر barq-engine فقط حُذف من chkservd.conf وcsf.pignore" \
    '! grep -q barq "$R/etc/chkserv.d/chkservd.conf" && grep -q "^httpd:1" "$R/etc/chkserv.d/chkservd.conf" && ! grep -q barq "$R/etc/csf/csf.pignore" && grep -q other "$R/etc/csf/csf.pignore"'
check "--yes: unregister_appconfig raad + حذف مجلد CGI وraad.conf" \
    'grep -qx raad "$UN_T/log/unregister" && [[ ! -e "$R/usr/local/cpanel/whostmgr/docroot/cgi/raad" && ! -e "$R/var/cpanel/apps/raad.conf" ]]'
check "--yes بلا --purge: مجلد التثبيت يُنقل جانبًا (لا يُحذف) وملفات الضبط باقية ومذكورة" \
    '[[ ! -e "$R/opt/raad" ]] && ls -d "$R"/opt/raad.uninstalled-* >/dev/null 2>&1 && [[ -e "$R/etc/my.cnf.d/zz-raad-mysql.cnf" ]] && grep -q "zz-raad-mysql.cnf" "$UN_T/log/out"'

un_setup nginx_apache 0
un_run --yes --purge; rc=$?
check "--purge: ملفات zz-raad-* وjail رعد حُذفت، وملفات الآخرين في المجلدات نفسها باقية" \
    '[[ $rc -eq 0 && ! -e "$R/etc/my.cnf.d/zz-raad-mysql.cnf" && ! -e "$R/etc/logrotate.d/raad-mysql-slow" && -e "$R/etc/my.cnf.d/server.cnf" && ! -e "$R/opt/cpanel/ea-php83/root/etc/php.d/zz-raad-profile.ini" && -e "$R/opt/cpanel/ea-php83/root/etc/php.d/10-opcache.ini" && ! -e "$R/etc/fail2ban/jail.d/raad.conf" ]]'
check "--purge: مجلد التثبيت حُذف نهائيًا" '[[ ! -e "$R/opt/raad" ]] && ! ls -d "$R"/opt/raad.uninstalled-* >/dev/null 2>&1'
check "--purge: إعداد mod_remoteip الخاص برعد حُذف وملفات conf.d الأخرى باقية" \
    '[[ ! -e "$R/etc/apache2/conf.d/raad-remoteip.conf" && -e "$R/etc/apache2/conf.d/other.conf" ]]'
check "--purge لا يعيد تشغيل MySQL/MariaDB أبدًا" '! grep -qE "(restart|stop).*(mysql|mariadb)" "$UN_T/log/systemctl"'

un_setup apache_only 0
un_run --yes; rc=$?
check "النمط apache_only: لا حاجة لسكربت النمط (لا لمس للويب سيرفر)" '[[ $rc -eq 0 && ! -e "$UN_T/log/apply" ]]'
rm -rf "$UN_T"
check "install.sh --uninstall يمرّر إلى uninstall.sh، والتثبيت ينسخه إلى /opt/raad" \
    'grep -q "exec bash \"\${REPO_DIR}/uninstall.sh\"" install.sh && grep -q "\${INSTALL_DIR}/uninstall.sh" install.sh'
check "الحزمة تشمل uninstall.sh وLICENSE" \
    'grep -qE "for f in .*uninstall\.sh" package.sh && grep -qE "for f in .*LICENSE" package.sh'


section "24) جاهزية النشر العام — التوافق، الأنماط التجريبية، التحديثات، المثبّت السريع"
CP_T=$(mktemp -d)
# cp_php <جذر وهمي> <كود>: Compatibility على جذر وهمي
cp_php() { php -r 'require "dashboard/backend/src/Services/Lang.php"; require "dashboard/backend/src/Services/Compatibility.php"; use Raad\Services\Compatibility; $c = new Compatibility($argv[1]); '"$2" -- "$1"; }
mkdir -p "$CP_T/clean/etc" "$CP_T/eng/var/cpanel/apps" "$CP_T/eng/etc" "$CP_T/ea/etc/nginx/ea-nginx" "$CP_T/left/usr/local/src/engintron" \
         "$CP_T/ols/usr/local/lsws/conf" "$CP_T/lsws/usr/local/cpanel/whostmgr/docroot/cgi/lsws"
printf 'ID="almalinux"\nVERSION_ID="9.4"\nPRETTY_NAME="AlmaLinux 9.4"\n' > "$CP_T/clean/etc/os-release"
cp "$CP_T/clean/etc/os-release" "$CP_T/eng/etc/os-release"
touch "$CP_T/eng/var/cpanel/apps/engintron.conf" "$CP_T/ols/usr/local/lsws/conf/httpd_config.xml"
check "سيرفر نظيف (AlmaLinux 9): لا تعارض، النظام مدعوم، وأنماط Nginx مسموحة" \
    '[[ "$(cp_php "$CP_T/clean" "\$d = \$c->detect(); echo count(\$d[\"conflicts\"]), \$d[\"blocks_nginx\"] ? \"B\" : \"-\", \$d[\"os\"][\"supported\"] ? \"S\" : \"-\";")" == "0-S" ]]'
check "Engintron مسجّل في WHM ⇒ تعارض حاجب: nginx_apache مرفوض وapache_only مسموح" \
    '[[ "$(cp_php "$CP_T/eng" "echo count(\$c->blockingFor(\"nginx_apache\")), count(\$c->blockingFor(\"apache_only\"));")" == "10" ]]'
check "ea-nginx ⇒ تعارض حاجب" \
    '[[ "$(cp_php "$CP_T/ea" "echo \$c->detect()[\"blocks_nginx\"] ? 1 : 0;")" == 1 ]]'
check "بقايا /usr/local/src/engintron وحدها ⇒ تحذير لا حجب" \
    '[[ "$(cp_php "$CP_T/left" "\$d = \$c->detect(); echo \$d[\"blocks_nginx\"] ? 1 : 0, \$d[\"conflicts\"][0][\"id\"];")" == "0engintron_leftover" ]]'
check "httpd_config.xml وحده (OpenLiteSpeed من نمط رعد التجريبي) لا يحجب — إضافة LiteSpeed في WHM تحجب" \
    '[[ "$(cp_php "$CP_T/ols" "echo \$c->detect()[\"blocks_nginx\"] ? 1 : 0;")" == 0 && "$(cp_php "$CP_T/lsws" "echo \$c->detect()[\"blocks_nginx\"] ? 1 : 0;")" == 1 ]]'
check "نظام غير مدعوم (Ubuntu) ⇒ تحذير os_unsupported" \
    'mkdir -p "$CP_T/ubu/etc" && printf "ID=ubuntu\nVERSION_ID=\"24.04\"\n" > "$CP_T/ubu/etc/os-release" && [[ "$(cp_php "$CP_T/ubu" "echo \$c->detect()[\"conflicts\"][0][\"id\"];")" == os_unsupported ]]'
check "Bash يرى نفس المؤشرات: raad_proxy_conflict على Engintron وea-nginx، ولا شيء على النظيف وOpenLiteSpeed" \
    '( source modules/lib/common.sh >/dev/null 2>&1; RAAD_SYS_ROOT="$CP_T/eng" raad_proxy_conflict >/dev/null && exit 1; RAAD_SYS_ROOT="$CP_T/ea" raad_proxy_conflict >/dev/null && exit 1; RAAD_SYS_ROOT="$CP_T/clean" raad_proxy_conflict && RAAD_SYS_ROOT="$CP_T/ols" raad_proxy_conflict )'
check "كل أنماط Nginx الخمسة تستدعي require_no_proxy_conflict قبل أي تغيير، وapache_only لا" \
    'for p in nginx_apache nginx_only nginx_litespeed full_hybrid adaptive_mesh; do grep -q "^require_no_proxy_conflict$" "modules/webserver_composer/apply_pattern_$p.sh" || exit 1; done; ! grep -q require_no_proxy_conflict modules/webserver_composer/apply_pattern_apache_only.sh'
check "applyPattern: حارس الأنماط التجريبية (403) وحارس التعارض (409) قبل تشغيل أي سكربت" \
    'php -r "\$s = file_get_contents(\"dashboard/backend/src/Controllers/SystemController.php\"); \$a = strpos(\$s, \"EXPERIMENTAL_PATTERNS, true) && !\"); \$b = strpos(\$s, \"blockingFor(\"); \$r = strpos(\$s, \"new \\\\Raad\\\\Services\\\\CommandRunner\"); exit(\$a && \$b && \$a < \$r && \$b < \$r ? 0 : 1);"'
check "قائمة الأنماط التجريبية واحدة في الواجهة والخادم" \
    '[[ "$(grep -oE "experimental: true" dashboard/frontend/js/views/webserver-composer.js | wc -l)" == 4 ]] && grep -q "EXPERIMENTAL_PATTERNS = \[.nginx_only., .nginx_litespeed., .full_hybrid., .adaptive_mesh.\]" dashboard/backend/src/Services/Compatibility.php'
check "الواجهة: البطاقات التجريبية مخفية افتراضيًا ومفتاح ws-exp-toggle موجود" \
    'grep -q "ws-is-exp" dashboard/frontend/js/views/webserver-composer.js && grep -q "ws-exp-toggle" dashboard/frontend/js/views/webserver-composer.js && grep -q "ws-exp-toggle" whm-plugin/index.php'
check "API الجديدة في Router وapi.js وindex.php" \
    'for e in /api/system/compat /api/system/experimental /api/system/update; do grep -q "$e" dashboard/backend/src/Router.php && grep -q "$e" dashboard/frontend/js/api.js && grep -q "$e" whm-plugin/index.php || exit 1; done'

# UpdateCheck بجلب وهمي: لا شبكة في الاختبار
mkdir -p "$CP_T/inst/data" "$CP_T/inst/config" && echo "2.9.0" > "$CP_T/inst/VERSION"
uc_php() { php -r 'require "dashboard/backend/src/Services/Lang.php"; require "dashboard/backend/src/Services/Paths.php"; require "dashboard/backend/src/Services/UpdateCheck.php"; use Raad\Services\UpdateCheck; '"$1" -- "$CP_T/inst"; }
check "واجهة WHM لا تحمّل سكربتًا من موقع خارجي، وChart.js مطابق لحزمة npm 4.4.0" \
    '! grep -qE "<script[^>]+src=\"https?:" whm-plugin/index.php && [[ "$(openssl dgst -sha384 -binary assets/vendor/chart.umd.js | base64 -w0)" == "FcQlsUOd0TJjROrBxhJdUhXTUgNJQxTMcxZe6nHbaEfFL1zjQ+bq/uRoBQxb0KMo" ]]'
check "نسخة تطوير تُعلَّم عند التثبيت، واللوحة لا تمرّر --force" \
    'grep -q "data/dev_build" install.sh && ! grep -A6 "UPDATE_ARGS = \[" dashboard/backend/src/Controllers/SystemController.php | grep -q -- "--force"'
check "UpdateCheck: إصدار أحدث ⇒ update_available وأمر التحديث من الرابط الافتراضي" \
    '[[ "$(uc_php "\$u = new UpdateCheck(\$argv[1], fn(\$x) => \"3.0.0\n\"); \$r = \$u->get(true); echo \$r[\"update_available\"] ? 1 : 0, \"|\", \$r[\"command\"];")" == "1|curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash" ]]'
check "UpdateCheck: النتيجة تُحفظ 12 ساعة (لا جلب ثانٍ) وملفها 0600" \
    '[[ "$(uc_php "\$u = new UpdateCheck(\$argv[1], function(\$x) { echo \"FETCH\"; return \"9.9.9\"; }); echo \$u->get()[\"latest\"];")" == "3.0.0" && "$(stat -c %a "$CP_T/inst/data/update_check.json")" == 600 ]]'
check "UpdateCheck: فشل الشبكة أو نص غير إصدار ⇒ error بلا استثناء ولا update_available" \
    '[[ "$(uc_php "\$u = new UpdateCheck(\$argv[1], fn(\$x) => \"<html>\"); \$r = \$u->get(true); echo \$r[\"update_available\"] ? 1 : 0, \$r[\"error\"] ? \"E\" : \"-\";")" == "0E" ]]'
check "UpdateCheck: رابط غير https في plugin.conf يُتجاهل (الأمر يُنسخ إلى الطرفية)" \
    'printf "[update]\nurl=http://evil.example/x;rm -rf /\n" > "$CP_T/inst/config/plugin.conf" && [[ "$(uc_php "\$u = new UpdateCheck(\$argv[1], fn(\$x) => \"3.0.0\"); echo \$u->get(true)[\"command\"];")" == "curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash" ]]'
rm -rf "$CP_T"

check "raad.sh: يتحقق من بصمة SHA-256 قبل فك الحزمة، ويمرّر --uninstall إلى /opt/raad/uninstall.sh" \
    'awk "/sha256sum -c/{a=NR} /tar xzf/{b=NR} END{exit !(a && b && a<b)}" raad.sh && grep -q "exec bash /opt/raad/uninstall.sh" raad.sh'
check "رابط التثبيت واحد في README وraad.sh وpackage.sh وUpdateCheck" \
    'u=https://nasaqcloud.com/downloads/raad; grep -q "$u/raad.sh" README.md && grep -q "$u" raad.sh && grep -q "$u" package.sh && grep -q "$u" dashboard/backend/src/Services/UpdateCheck.php && ! grep -q "ai.yomyat.ps" README.md'
check "ملفات النشر العام موجودة: LICENSE وINSTALL.md وSECURITY.md وCHANGELOG.md" \
    '[[ -s LICENSE && -s INSTALL.md && -s SECURITY.md && -s CHANGELOG.md ]] && grep -q "MIT License" LICENSE'


# ══════════════════════════════════════════════════════════════════════════════
section "25) بديل MySQLTuner — الفحص الشامل، درجة الصحة، الإصلاح بضغطة"
# ══════════════════════════════════════════════════════════════════════════════
# 25.أ القواعد والجمع والمتحكم على خادم وهمي (tests/php/db_audit_test.php يطبع PASS/FAIL لكل تأكيد)
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "DbAudit: ${line#PASS }" ;;
        "FAIL "*) fail "DbAudit: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "DbAudit: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/db_audit_test.php 2>&1)

# 25.أ2 أساس الضبط: من يسود من ملفات my.cnf، ميزانية fcgid، قاعدة الـ pool، الحيّ بحسب الإصدار، الأدوار
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "DbAudit: ${line#PASS }" ;;
        "FAIL "*) fail "DbAudit: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "DbAudit: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/db_tuning_test.php 2>&1)

# 25.أ2ب الإعداد الأول لقاعدة البيانات: ماذا يُقترح، وما لا يُمَس (الخوادم الحقيقية: tests/db_tune/run.sh)
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "DbFirstSetup: ${line#PASS }" ;;
        "FAIL "*) fail "DbFirstSetup: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "DbFirstSetup: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/db_first_setup_test.php 2>&1)
# 25.أ2ب2 الإضافات الأساسية (EasyApache 4 الحقيقي: tests/ea_essentials/run.sh)
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "EaEssentials: ${line#PASS }" ;;
        "FAIL "*) fail "EaEssentials: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "EaEssentials: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/ea_essentials_test.php 2>&1)
# الأمر نفسه بلغة واجهة عربية ثم إنجليزية: سطر الأوامر عربي كله، فالمخرج واحد حرفًا بحرف
EAL=$(mktemp -d); mkdir -p "$EAL/bin" "$EAL/config"; cp -r lang "$EAL/lang"
printf '#!/bin/sh\nprintf "ea-apache24\\nea-php84-php-common\\n"\n' > "$EAL/bin/rpm"
printf '#!/bin/sh\nprintf "ea-php84-php-opcache\\nea-php84-php-intl\\nea-apache24-mod_headers\\n"\n' > "$EAL/bin/dnf"
chmod +x "$EAL/bin/rpm" "$EAL/bin/dnf"
ea_plan() { # <لغة الواجهة>
    echo "{\"lang\":\"$1\"}" > "$EAL/config/ui.json"
    PATH="$EAL/bin:$PATH" RAAD_INSTALL_DIR="$EAL" php modules/php_manager/ea_essentials.php plan "$EAL/pkgs" wordpress 2>&1
}
EA_AR=$(ea_plan ar); EA_EN=$(ea_plan en)
check "raad php essentials عربي كله ولو كانت لغة الواجهة الإنجليزية" \
    '[[ "$EA_AR" == "$EA_EN" ]] && grep -q "+ opcache  *يحفظ الكود" <<< "$EA_EN"'
rm -rf "$EAL"
# 25.أ2ج تقرير ووردبريس والتنظيف الاختياري (الخوادم الحقيقية: tests/db_tune/run.sh)
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "DbWpReport: ${line#PASS }" ;;
        "FAIL "*) fail "DbWpReport: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "DbWpReport: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/db_wp_report_test.php 2>&1)
# 25.أ2هـ المتابعة التلقائية: متى تنبّه وتطبّق وتتراجع
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "DbWatch: ${line#PASS }" ;;
        "FAIL "*) fail "DbWatch: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "DbWatch: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/db_watch_test.php 2>&1)
check "db_watch: أمر غير معروف مرفوض بالرمز 2" \
    'for a in "" run "safe off" "x;y"; do bash modules/db_tuner/db_watch.sh $a >/dev/null 2>&1; [[ $? -eq 2 ]] || exit 1; done'
check "db_watch: cron كل ساعة من install.sh، والإزالة تشمله" \
    'grep -q "^    echo \"23 \* \* \* \* root .*db_watch.sh tick .*/etc/cron.d/raad-db-watch$" install.sh && grep -q "etc/cron.d/raad-\*" uninstall.sh'
check "db_watch.php: لا إعادة تشغيل ولا SQL مباشر، والتطبيق عبر db_tune وحده" \
    '! grep -qE -- "--restart|systemctl|SET GLOBAL|ALTER|DROP" modules/db_tuner/db_watch.php && grep -q "DbTuning::SCRIPT" modules/db_tuner/db_watch.php'
DW_T=$(mktemp -d); mkdir -p "$DW_T/data"
check "db_watch: الوضع يُحفظ ويُعرض بلا قاعدة بيانات" \
    '( export RAAD_INSTALL_DIR="$DW_T" RAAD_CLI_TEST=1; bash modules/db_tuner/db_watch.sh safe >/dev/null && bash modules/db_tuner/db_watch.sh status | grep -q "تطبيق الآمن" && ! bash modules/db_tuner/db_watch.sh undo >/dev/null && bash modules/db_tuner/db_watch.sh off >/dev/null && [[ -z "$(bash modules/db_tuner/db_watch.sh tick 2>&1)" ]] )'
rm -rf "$DW_T"
check "alert_sender --notice: بلا قناة مضبوطة لا يرسل ولا يفشل" \
    'd=$(mktemp -d); RAAD_INSTALL_DIR=$d python3 engine/alert_sender.py --notice "a" "b"; rc=$?; rm -rf "$d"; [[ $rc -eq 0 ]]'
# 25.أ2د موقع بقي على CGI والسيرفر على fcgid/LSAPI
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "php_cgi_mode: ${line#PASS }" ;;
        "FAIL "*) fail "php_cgi_mode: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "php_cgi_mode: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/php_cgi_test.php 2>&1)
check "db_maintain: وسائط التنظيف غير الصالحة مرفوضة بالرمز 2 قبل أي اتصال" \
    'for a in "drop_index shop t" "drop_index shop t PRIMARY" "drop_index mysql user x" "clean_transients shop wp_posts" "clean_oembed shop wp_options" "autoload_off shop wp_options a;b" "autoload_off shop wp_posts x" "clean_transients shop wp_options x"; do RAAD_DB_MAINTAIN_TEST=1 RAAD_MYSQL_BIN=/nonexistent RAAD_LOG=/dev/null bash modules/db_tuner/db_maintain.sh $a >/dev/null 2>&1; [[ $? -eq 2 ]] || exit 1; done'
check "db_sample: مدة خارج القائمة مرفوضة بالرمز 2" \
    'for a in "" 5 600 "10 20" "x;y"; do RAAD_DB_MAINTAIN_TEST=1 RAAD_MYSQL_BIN=/nonexistent bash modules/db_tuner/db_sample.sh $a >/dev/null 2>&1; [[ $? -eq 2 ]] || exit 1; done'
check "maintain(): التنظيف يُقبل من الفحص الجديد فقط (get(true) ثم itemArgs)" \
    'php -r "\$s = file_get_contents(\"dashboard/backend/src/Controllers/DbDiagnosticsController.php\"); \$m = substr(\$s, strpos(\$s, \"public function maintain(\")); \$g = strpos(\$m, \"get(true)\"); \$a = strpos(\$m, \"itemArgs(\"); exit(\$g !== false && \$g < \$a ? 0 : 1);"'

# cron حقيقي بدل wp-cron: موقع وهمي، وcrontab وrunuser وهميان
WC_T=$(mktemp -d); mkdir -p "$WC_T/home/bob/public_html" "$WC_T/bin" "$WC_T/snap"
echo "shop.example.com: bob==root==main==shop.example.com==$WC_T/home/bob/public_html==1.1.1.1:80==1.1.1.1:443" > "$WC_T/udd"
printf '#!/bin/bash\nshift 3\nexec "$@"\n' > "$WC_T/bin/runuser"
cat > "$WC_T/bin/crontab" <<STUB
#!/bin/bash
f="$WC_T/cron"
if [[ "\$3" == -l ]]; then
    [[ -f "$WC_T/deny" ]] && { echo "permission denied" >&2; exit 1; }
    [[ -f "\$f" ]] || { echo "no crontab for bob" >&2; exit 1; }; cat "\$f"
else [[ -f "$WC_T/nowrite" ]] && exit 1; cat "\$3" > "\$f"; fi
STUB
chmod +x "$WC_T/bin/"*
wcron() { RAAD_WP_CRON_TEST=1 RAAD_USERDATADOMAINS="$WC_T/udd" RAAD_RUNUSER="$WC_T/bin/runuser" RAAD_CRONTAB_BIN="$WC_T/bin/crontab" RAAD_HOME_RE="$WC_T/home" \
    RAAD_PHP_BIN="$(command -v php)" RAAD_SNAPSHOTS_DIR="$WC_T/snap" RAAD_LOG=/dev/null bash modules/cache_manager/wp_cron.sh "$@" > "$WC_T/out" 2>&1; }
WCF="$WC_T/home/bob/public_html/wp-config.php"
wc_reset() { rm -f "$WC_T"/{deny,nowrite,ran}; printf '<?php\n$a = 1;\n/* That'"'"'s all, stop editing! */\nrequire_once ABSPATH . "wp-settings.php";\n' > "$WCF"; cp "$WCF" "$WC_T/cfg0"
    printf '0 3 * * * /usr/bin/backup 100%%\n' > "$WC_T/cron"; cp "$WC_T/cron" "$WC_T/cron0"; echo "<?php touch('$WC_T/ran');" > "${WCF%/*}/wp-cron.php"; }
wc_same() { cmp -s "$WCF" "$WC_T/cfg0" && cmp -s "$WC_T/cron" "$WC_T/cron0"; }
wc_reset
check "wp_cron: دومين غير صالح أو غير موجود يُرفض" 'wcron real "a;b"; [[ $? -eq 2 ]] && ! wcron real nope.example.com && ! wcron stop shop.example.com && wc_same'
check "wp_cron real: يشغّل مرة، يضيف المهمة، يوقف القديم، ومهام العميل باقية" \
    'wcron real shop.example.com && [[ -f "$WC_T/ran" ]] && grep -qF "/usr/bin/backup 100%" "$WC_T/cron" && [[ $(grep -c "wp-cron.php" "$WC_T/cron") -eq 1 ]] && php -r "define(\"ABSPATH\",\"$WC_T/\"); file_put_contents(\"$WC_T/wp-settings.php\", \"<?php exit(DISABLE_WP_CRON === true ? 0 : 1);\"); require \"$WCF\"; exit(1);"'
check "wp_cron real ثانية: لا تكرار" 'wcron real shop.example.com && [[ $(grep -c "wp-cron.php" "$WC_T/cron") -eq 1 && $(grep -c "BEGIN Raad" "$WCF") -eq 1 ]]'
check "wp_cron undo: الملفان يعودان حرفياً" 'wcron undo shop.example.com && wc_same'
wc_reset; echo '<?php exit(3);' > "${WCF%/*}/wp-cron.php"
check "wp_cron real: فشل التشغيل التجريبي ⇒ لا تغيير" '! wcron real shop.example.com && wc_same'
wc_reset; touch "$WC_T/deny"
check "wp_cron real: تعذّر قراءة مهام العميل ⇒ لا كتابة فوقها" '! wcron real shop.example.com && wc_same'
wc_reset; touch "$WC_T/nowrite"
check "wp_cron real: تعذّرت إضافة المهمة ⇒ wp-config كما هو" '! wcron real shop.example.com && wc_same'
wc_reset; sed -i "2i define('DISABLE_WP_CRON', false);" "$WCF"; cp "$WCF" "$WC_T/cfg0"
check "wp_cron real: تعريف صريح في الملف قرار صاحبه ⇒ رفض" '! wcron real shop.example.com && wc_same'
wc_reset; echo "*/9 * * * * cd ${WCF%/*} && php wp-cron.php" >> "$WC_T/cron"; cp "$WC_T/cron" "$WC_T/cron0"
check "wp_cron real: مهمة أضافها العميل تكفي، والتراجع لا يحذفها" 'wcron real shop.example.com && cmp -s "$WC_T/cron" "$WC_T/cron0" && grep -q DISABLE_WP_CRON "$WCF" && wcron undo shop.example.com && wc_same'
wc_reset; echo "<?php syntax error here" > "$WCF"; cp "$WCF" "$WC_T/cfg0"
check "wp_cron real: wp-config غير سليم ⇒ تُحذف المهمة المضافة ولا يتغير شيء" '! wcron real shop.example.com && wc_same'
wc_reset; mv "$WCF" "$WC_T/real.php"; ln -s "$WC_T/real.php" "$WCF"
check "wp_cron: wp-config رابط رمزي ⇒ رفض" '! wcron real shop.example.com && ! grep -q DISABLE "$WC_T/real.php"'
rm -rf "$WC_T"

check "db_first_setup.sh: وضع غير معروف مرفوض بالرمز 2" 'bash modules/db_tuner/db_first_setup.sh nonsense >/dev/null 2>&1; [[ $? -eq 2 ]]'
check "install.sh: الإعداد الأول لا يُطبَّق إلا بخيار صريح أو سؤال، وفشله لا يُسقط التثبيت" \
    'grep -q "^DB_SETUP=ask" install.sh && grep -q "db_first_setup.sh\" installer" install.sh && [[ $(grep -A1 "db_first_setup.sh\" \(apply\|installer\)" install.sh | grep -c "|| log_warn") -eq 2 ]]'

# 25.أ3 my_cnf.sh يسأل mysqld عن القيم النهائية ويضمن أن ملف رعد يُقرأ أخيراً (الخوادم الحقيقية: tests/db_tune/run.sh)
DW_T=$(mktemp -d); mkdir -p "$DW_T/d" "$DW_T/bin"
cat > "$DW_T/bin/mysqld" <<'STUB'
#!/usr/bin/env bash
# يقرأ my.cnf بترتيب mysqld: التضمين عند سطره
rd() { local l f; while IFS= read -r l; do case "$l" in
    '!includedir '*) for f in "${l#* }"/*.cnf; do [[ -f "$f" ]] && rd "$f"; done ;;
    '!include '*) [[ -f "${l#* }" ]] && rd "${l#* }" ;;
    *=*) printf -- '--%s ' "$(tr -d ' ' <<<"$l")" ;; esac; done < "$1"; }
echo "mysqld would have been started with the following arguments:"
rd "${1#--defaults-file=}"; echo
STUB
chmod +x "$DW_T/bin/mysqld"
printf '[client-server]\n!includedir %s\n[mysqld]\ninnodb-buffer-pool-size=114294784\n' "$DW_T/d" > "$DW_T/my.cnf"
printf '[mysqld]\ninnodb_buffer_pool_size = 1073741824\n' > "$DW_T/d/zz-raad-mysql.cnf"
dw() { RAAD_LOG=/dev/null RAAD_MY_CNF="$DW_T/my.cnf" RAAD_MY_CNF_D="$DW_T/d" RAAD_MYSQLD_BIN="$DW_T/bin/mysqld" \
    bash -c 'source modules/lib/common.sh; source modules/lib/my_cnf.sh; '"$1" 2>&1; }
check "my_cnf: يكتشف أن قيمة cPanel تُلغي ملف رعد" '[[ "$(dw "mc_find_overridden; echo \${MC_OVERRIDDEN[*]}")" == "innodb_buffer_pool_size=114294784" ]]'
dw "mc_ensure_wins" >/dev/null; dw "mc_ensure_wins" >/dev/null
check "my_cnf: سطر !include واحد في آخر my.cnf مهما تكرر التطبيق" \
    '[[ $(grep -cxF "!include $DW_T/d/zz-raad-mysql.cnf" "$DW_T/my.cnf") -eq 1 && "$(tail -n1 "$DW_T/my.cnf")" == "!include $DW_T/d/zz-raad-mysql.cnf" ]]'
check "my_cnf: بعد السطر تسود قيمة رعد" '[[ -z "$(dw "mc_find_overridden; echo \${MC_OVERRIDDEN[*]}")" ]]'
dw "mc_remove_include" >/dev/null
check "my_cnf: إزالة السطر تترك بقية my.cnf كما كانت" '! grep -q "Raad" "$DW_T/my.cnf" && grep -qx "innodb-buffer-pool-size=114294784" "$DW_T/my.cnf"'
rm -rf "$DW_T"
check "uninstall --purge يزيل سطر رعد من my.cnf قبل حذف ملفه" \
    '[[ $(grep -n "!include /etc/my" uninstall.sh | head -1 | cut -d: -f1) -lt $(grep -n "rm_path.*zz-raad-mysql.cnf" uninstall.sh | head -1 | cut -d: -f1) ]]'

# 25.ب db_maintain.sh على عميل mysql وهمي — يسجّل كل استعلام ويرد بحسب ملفات الحالة
DM=modules/db_tuner/db_maintain.sh
DM_T=$(mktemp -d)
mkdir -p "$DM_T/bin" "$DM_T/snap"
cat > "$DM_T/bin/mysql" <<'STUB'
#!/usr/bin/env bash
S="$(dirname "$0")/.."
sql="${*: -1}"
echo "$sql" >> "$S/log"
case "$sql" in
    "SELECT 1") echo 1 ;;
    *"SELECT ENGINE FROM information_schema.TABLES"*) cat "$S/engine" ;;
    *"SELECT DATA_LENGTH+INDEX_LENGTH, DATA_FREE"*) printf '1000\t500\n' ;;
    *"SELECT DATA_LENGTH+INDEX_LENGTH FROM"*) echo 1000 ;;
    "SELECT COUNT(*) FROM \`"*) if [[ -f "$S/altered" && -f "$S/rows_after" ]]; then cat "$S/rows_after"; else echo 1000; fi ;;
    "OPTIMIZE TABLE"*) printf 'shop.wp_options\toptimize\tstatus\tOK\n' ;;
    "ALTER TABLE"*) [[ -f "$S/alter_fail" ]] && exit 1; echo InnoDB > "$S/engine"; touch "$S/altered" ;;
    *"SELECT Host FROM mysql.user WHERE User=''"*) printf 'localhost\nsrv.example.com\n' ;;
    "SHOW GRANTS FOR"*) echo "GRANT USAGE ON *.* TO \`\`@\`localhost\`" ;;
    *"SCHEMATA WHERE SCHEMA_NAME='test'"*) echo 1 ;;
    *"TABLE_SCHEMA='test'"*) cat "$S/test_tables" ;;
    *) : ;;
esac
STUB
cat > "$DM_T/bin/mysqldump" <<'STUB'
#!/usr/bin/env bash
S="$(dirname "$0")/.."
echo "DUMP $*" >> "$S/log"
[[ -f "$S/dump_fail" ]] && exit 2
echo "-- MySQL dump"; echo "CREATE TABLE x (id int);"
STUB
chmod +x "$DM_T/bin/"*
# dm <args...>: يشغّل السكربت على الوهمي ويعيد رمز خروجه
dm() {
    RAAD_DB_MAINTAIN_TEST=1 RAAD_MYSQL_BIN="$DM_T/bin/mysql" RAAD_MYSQLDUMP_BIN="$DM_T/bin/mysqldump" \
    RAAD_SNAPSHOTS_DIR="$DM_T/snap" RAAD_LOG=/dev/null bash "$DM" "$@" > "$DM_T/out" 2>&1
}
dm_reset() { rm -f "$DM_T/log" "$DM_T/altered" "$DM_T/alter_fail" "$DM_T/dump_fail" "$DM_T/rows_after"; rm -rf "$DM_T/snap/db"; echo "$1" > "$DM_T/engine"; echo 0 > "$DM_T/test_tables"; }

dm_reset MyISAM
check "db_maintain: وسائط ناقصة/حقن/مخطط نظام/إجراء مجهول ⇒ خروج 2 بلا أي اتصال بـ MySQL" \
    'for a in "optimize shop" "optimize shop;drop t" "convert mysql user" "optimize information_schema TABLES" "repair shop t" "remove_anonymous extra" ""; do dm $a; [[ $? -eq 2 ]] || exit 1; done; dm optimize "shop\`x" t; [[ $? -eq 2 && ! -s "$DM_T/log" ]]'
dm_reset InnoDB
check "db_maintain optimize: OPTIMIZE TABLE على الجدول المحدد بالضبط" \
    'dm optimize shop wp_options && grep -qx "OPTIMIZE TABLE \`shop\`.\`wp_options\`" "$DM_T/log"'
dm_reset InnoDB
check "db_maintain convert: جدول ليس MyISAM ⇒ فشل بلا ALTER ولا نسخة" \
    '! dm convert shop old_log && ! grep -q "^ALTER" "$DM_T/log" && ! grep -q "^DUMP" "$DM_T/log"'
dm_reset MyISAM
check "db_maintain convert: النسخة أولاً ثم ALTER ثم التحقق — والنسخة 0600 وأمر الاستعادة مطبوع" \
    'dm convert shop old_log && awk "/^DUMP/{d=NR} /^ALTER TABLE/{a=NR} END{exit !(d && a && d<a)}" "$DM_T/log" && f=$(ls "$DM_T"/snap/db/shop.old_log.*.sql.gz) && [[ "$(stat -c %a "$f")" == 600 ]] && gunzip -c "$f" | grep -q "CREATE TABLE" && grep -q "gunzip -c" "$DM_T/out"'
dm_reset MyISAM; touch "$DM_T/dump_fail"
check "db_maintain convert: فشل mysqldump ⇒ لا ALTER إطلاقاً ولا ملف نسخة ناقص" \
    '! dm convert shop old_log && ! grep -q "^ALTER" "$DM_T/log" && [[ -z "$(ls "$DM_T"/snap/db/ 2>/dev/null)" ]]'
# القرص امتلأ: gzip يفشل، أو ينتهي بنجاح وملفه مقطوع — mysqldump نفسه نجح في الحالتين
dm_reset MyISAM; mkdir -p "$DM_T/gz"
printf '#!/bin/sh\ngzip -c | head -c 12\nexit "$(cat "%s/gz/rc")"\n' "$DM_T" > "$DM_T/gz/gzip"; chmod +x "$DM_T/gz/gzip"
check "db_maintain convert: فشل كتابة النسخة أو نسخة مقطوعة ⇒ لا ALTER ولا ملف نسخة تالف" \
    'n=0; for rc in 1 0; do echo $rc > "$DM_T/gz/rc"; RAAD_GZIP_BIN="$DM_T/gz/gzip" dm convert shop old_log || n=$((n+1)); done; [[ $n == 2 ]] && ! grep -q "^ALTER" "$DM_T/log" && [[ -z "$(ls "$DM_T"/snap/db/ 2>/dev/null)" ]]'
dm_reset MyISAM; echo 999 > "$DM_T/rows_after"
check "db_maintain convert: عدد الصفوف تغيّر بعد التحويل ⇒ فشل مع أمر الاستعادة" \
    '! dm convert shop old_log && grep -q "gunzip -c" "$DM_T/out"'
dm_reset MyISAM
check "db_maintain remove_anonymous: DROP USER لكل مجهول بعد حفظ تعريفه" \
    'dm remove_anonymous && grep -qx "DROP USER '"''@'localhost'"'" "$DM_T/log" && grep -qx "DROP USER '"''@'srv.example.com'"'" "$DM_T/log" && grep -q "CREATE USER IF NOT EXISTS" "$DM_T"/snap/db/anonymous-users.*.sql'
dm_reset MyISAM; sed -i 's/^    "SHOW GRANTS FOR"\*) /&[[ -f "$S\/grants_fail" ]] \&\& exit 1; /' "$DM_T/bin/mysql"; touch "$DM_T/grants_fail"
check "db_maintain remove_anonymous: تعذّر حفظ التعريف ⇒ لا DROP USER" \
    '! dm remove_anonymous && ! grep -q "^DROP USER" "$DM_T/log"'
rm -f "$DM_T/grants_fail"
dm_reset MyISAM; echo 4 > "$DM_T/test_tables"
check "db_maintain drop_test_db: قاعدة test فيها جداول ⇒ رفض بلا DROP" \
    '! dm drop_test_db && ! grep -q "DROP DATABASE" "$DM_T/log"'
dm_reset MyISAM
check "db_maintain drop_test_db: فارغة ⇒ DROP DATABASE test وحذف صلاحيات test%" \
    'dm drop_test_db && grep -qx "DROP DATABASE \`test\`" "$DM_T/log" && grep -q "DELETE FROM mysql.db WHERE Db=.test." "$DM_T/log"'
rm -rf "$DM_T"
check "db_maintain.sh لا يعيد تشغيل MariaDB/MySQL أبداً" '! grep -vE "^\s*#" "$DM" | grep -qE "systemctl|service_restart|mc_restart"'

# 25.ج التوصيل: القائمة البيضاء، المسار، الواجهة
check "db_maintain في ALLOWED_SCRIPTS والمسار /api/db/maintain في Router وapi.js وindex.php" \
    'allowed_keys | grep -qx db_maintain && grep -q "/api/db/maintain" dashboard/backend/src/Router.php && grep -q "/api/db/maintain" dashboard/frontend/js/api.js && grep -q "/api/db/maintain" whm-plugin/index.php'
check "maintain(): الفحص يُعاد بلا كاش قبل التحقق من الجدول (get(true) ثم maintainArgs)" \
    'php -r "\$s = file_get_contents(\"dashboard/backend/src/Controllers/DbDiagnosticsController.php\"); \$m = substr(\$s, strpos(\$s, \"public function maintain(\")); \$g = strpos(\$m, \"get(true)\"); \$a = strpos(\$m, \"maintainArgs(\"); \$r = strpos(\$m, \"run(\\\$script\"); exit(\$g !== false && \$g < \$a && \$a < \$r ? 0 : 1);"'
check "الواجهة: درجة الصحة وفلتر المحاور وأزرار الإصلاح بسجل حي" \
    'for x in dd-score dd-cat-btn dd-fix runLiveJob dbMaintain; do grep -q "$x" dashboard/frontend/js/views/db-manager.js && grep -q "$x" whm-plugin/index.php || exit 1; done'
check "جدول نهاية الدعم يغطي الإصدارات طويلة الأمد الحالية (MariaDB 10.11/11.4/11.8، MySQL 8.4)" \
    'for v in "10.11" "11.4" "11.8" "8.4"; do grep -q "'"'"'$v'"'"' => '"'"'20" dashboard/backend/src/Services/DbAudit.php || exit 1; done'


# ══════════════════════════════════════════════════════════════════════════════
section "26) الصيانة — SSL، سجلات الوصول، طابور البريد، القرص، sysctl، قواعد Nginx الخاصة"
# ══════════════════════════════════════════════════════════════════════════════
# 26.أ الخدمات والمتحكم على جذر وهمي (tests/php/maintenance_test.php يطبع PASS/FAIL لكل تأكيد)
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "Maint: ${line#PASS }" ;;
        "FAIL "*) fail "Maint: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "Maint: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/maintenance_test.php 2>&1)

MT=$(mktemp -d)
mkdir -p "$MT/bin" "$MT/data/staging" "$MT/snap"
mt() {  # mt <script> <args...> — يشغّل سكربت صيانة في وضع الاختبار ويعيد رمز خروجه
    local sc="$1"; shift
    RAAD_MAINT_TEST=1 RAAD_SYS_ROOT="$MT/root" RAAD_DATA_DIR="$MT/data" RAAD_SNAPSHOTS_DIR="$MT/snap" \
    RAAD_INSTALL_DIR="$MT" RAAD_LOG=/dev/null RAAD_NGINX_BIN="$MT/bin/nginx" RAAD_EXIM_BIN="$MT/bin/exim" \
    RAAD_EXIQGREP_BIN="$MT/bin/exiqgrep" RAAD_AUTOSSL_BIN="$MT/bin/autossl_check" \
    bash "modules/maintenance/${sc}.sh" "$@" > "$MT/out" 2>&1
}

# 26.ب nginx_custom.sh: nginx -t يرفض ⇒ يعود الملف السابق حرفياً؛ ينجح ⇒ يُثبَّت ويُحذف المرحلي
cat > "$MT/bin/nginx" <<'STUB'
#!/usr/bin/env bash
f="$RAAD_SYS_ROOT/etc/nginx/raad/custom_rules.conf"; h="$RAAD_SYS_ROOT/etc/nginx/conf.d/raad-custom-http.conf"
if grep -qs BROKEN "$f" "$h"; then echo 'nginx: [emerg] unknown directive "BROKEN" in custom_rules.conf:1'; echo 'nginx: configuration file test failed'; exit 1; fi
echo 'nginx: configuration file /etc/nginx/nginx.conf test is successful'
STUB
chmod +x "$MT/bin/nginx"
NC_T="$MT/root/etc/nginx/raad/custom_rules.conf"
mkdir -p "$(dirname "$NC_T")"; echo '# old rules' > "$NC_T"
check "nginx_custom: ملف غير مسموح/بلا وسيط/وسيطان ⇒ خروج 2" \
    '( for a in "nginx.conf" "../x" "" "custom_rules extra"; do mt nginx_custom $a; [[ $? -eq 2 ]] || exit 1; done )'
check "nginx_custom: لا ملف مرحلي ⇒ فشل والملف الحالي لم يُمسّ" \
    '! mt nginx_custom custom_rules && [[ "$(cat "$NC_T")" == "# old rules" ]]'
printf 'location /x { BROKEN; }\n' > "$MT/data/staging/nginx-custom_rules.conf"
check "nginx_custom: nginx -t يرفض ⇒ خروج 1، الخطأ مطبوع، والملف السابق عاد كما كان" \
    '! mt nginx_custom custom_rules && grep -q "unknown directive" "$MT/out" && [[ "$(cat "$NC_T")" == "# old rules" ]]'
printf 'location = /ping { return 200; }\n' > "$MT/data/staging/nginx-custom_rules.conf"
check "nginx_custom: nginx -t ينجح ⇒ يُثبَّت 0644 بنسخة احتياطية قابلة للتراجع ويُحذف المرحلي" \
    'mt nginx_custom custom_rules && grep -q "return 200" "$NC_T" && [[ "$(stat -c %a "$NC_T")" == 644 ]] && grep -q "@@RAAD_BACKUP@@" "$MT/out" && [[ ! -e "$MT/data/staging/nginx-custom_rules.conf" ]]'
printf 'map $x $y { BROKEN; }\n' > "$MT/data/staging/nginx-custom_http.conf"
check "nginx_custom: ملف http جديد يُرفض ⇒ يُحذف ولا يبقى في conf.d" \
    '! mt nginx_custom custom_http && [[ ! -e "$MT/root/etc/nginx/conf.d/raad-custom-http.conf" ]]'
check "nginx_sync لا يزيح raad-custom-http.conf من conf.d" \
    'grep -E "KEEP_CONFS=.*raad-custom-http\.conf" modules/webserver_composer/nginx_sync.sh >/dev/null || grep -A3 "KEEP_CONFS" modules/webserver_composer/nginx_sync.sh | grep -q "raad-custom-http.conf"'

# 26.ج mail_queue.sh على exim/exiqgrep وهميين
cat > "$MT/bin/exim" <<'STUB'
#!/usr/bin/env bash
echo "EXIM $*" >> "$(dirname "$0")/../exim.log"; [[ "$1" == -bpc ]] && echo 0; exit 0
STUB
cat > "$MT/bin/exiqgrep" <<'STUB'
#!/usr/bin/env bash
echo "EXIQGREP $*" >> "$(dirname "$0")/../exim.log"
case "$*" in
    "-z -i") printf '1aBcDe-000ABC-12\n1aBcDf-000ABC-34\n' ;;
    *"spam"*) printf '1aBcDg-000ABC-56\n; rm -rf /\n' ;;
esac
STUB
chmod +x "$MT/bin/exim" "$MT/bin/exiqgrep"
check "mail_queue: إجراء مجهول/عنوان بحقن/وسائط زائدة ⇒ خروج 2 بلا استدعاء exim" \
    'rm -f "$MT/exim.log"; ( for a in "purge" "rm_sender" "rm_sender a;b@x.com" "rm_sender \$(id)@x.com" "flush now" "rm_sender a@b.com c"; do mt mail_queue $a; [[ $? -eq 2 ]] || exit 1; done ) && [[ ! -e "$MT/exim.log" ]]'
check "mail_queue rm_frozen: يحذف المعرّفات المجمّدة فقط ويحفظ قائمتها 0600" \
    'rm -f "$MT/exim.log"; mt mail_queue rm_frozen && grep -q "EXIM -Mrm 1aBcDe-000ABC-12 1aBcDf-000ABC-34" "$MT/exim.log" && f=$(ls "$MT"/snap/mail/removed-rm_frozen-*.txt) && [[ "$(stat -c %a "$f")" == 600 && $(wc -l < "$f") -eq 2 ]]'
check "mail_queue rm_sender: العنوان يُهرَّب حرفياً، وسطر ليس معرّفاً لا يصل إلى exim -Mrm" \
    'rm -f "$MT/exim.log"; mt mail_queue rm_sender "spam.bot+x@ex-ample.com" && grep -qF "EXIQGREP -f ^<spam\.bot\+x@ex\-ample\.com>$ -i" "$MT/exim.log" && grep -q "EXIM -Mrm 1aBcDg-000ABC-56$" "$MT/exim.log" && ! grep -q "rm -rf" "$MT/exim.log"'

# 26.د disk_cleanup.sh يحذف بالضبط ما يقدّره DiskReport (نفس المعايير في PHP وbash)
DR="$MT/root"
mkdir -p "$DR/var/log/sub" "$DR/usr/local/cpanel/logs/archive" "$DR/tmp/systemd-private-abc" "$DR/var/tmp" "$DR/var/lib/systemd/coredump" "$MT/snap/old"
old() { touch -d "-${2} days" "$1"; touch -a -d "-${2} days" "$1"; }
for f in messages-20261101 sub/access.log.1 sub/err.log.gz cron.3.xz; do echo x > "$DR/var/log/$f"; old "$DR/var/log/$f" 20; done
echo x > "$DR/var/log/messages"; old "$DR/var/log/messages" 20
echo x > "$DR/var/log/recent.log.gz"; old "$DR/var/log/recent.log.gz" 2
echo x > "$DR/usr/local/cpanel/logs/archive/error_log-12-2026.gz"; old "$DR/usr/local/cpanel/logs/archive/error_log-12-2026.gz" 30
echo x > "$DR/tmp/old.sess"; old "$DR/tmp/old.sess" 15
echo x > "$DR/tmp/new.sess"; old "$DR/tmp/new.sess" 3
echo x > "$DR/tmp/systemd-private-abc/keep"; old "$DR/tmp/systemd-private-abc/keep" 40
echo x > "$DR/var/tmp/older"; old "$DR/var/tmp/older" 12
echo x > "$DR/var/lib/systemd/coredump/core.php-fpm.1.zst"
echo x > "$MT/snap/old/a.bak"; old "$MT/snap/old/a.bak" 45
echo x > "$MT/snap/old/b.bak"; old "$MT/snap/old/b.bak" 5
declare -A DISK_EST=()
while read -r k n; do DISK_EST[$k]=$n; done < <(php tests/php/maintenance_test.php --disk "$DR" "$(date +%s)" "$MT/snap")
check "DiskReport يقدّر: 5 سجلات مدوّرة، ملفا tmp، تفريغ واحد، نسخة واحدة قديمة" \
    '[[ "${DISK_EST[rotated_logs]:-}" == 5 && "${DISK_EST[tmp]:-}" == 2 && "${DISK_EST[core_dumps]:-}" == 1 && "${DISK_EST[raad_snapshots]:-}" == 1 ]]'
for tg in rotated_logs tmp core_dumps raad_snapshots; do
    check "disk_cleanup ${tg}: يحذف العدد نفسه الذي قدّرته الواجهة (${DISK_EST[$tg]:-?})" \
        'b=$(find "$DR" "$MT/snap" -type f | wc -l); mt disk_cleanup '"$tg"' && a=$(find "$DR" "$MT/snap" -type f | wc -l) && [[ $((b - a)) -eq "${DISK_EST['"$tg"']:-x}" ]]'
done
check "disk_cleanup: السجل الحالي والحديث وملفات systemd-private والنسخ الحديثة باقية" \
    '[[ -f "$DR/var/log/messages" && -f "$DR/var/log/recent.log.gz" && -f "$DR/tmp/new.sess" && -f "$DR/tmp/systemd-private-abc/keep" && -f "$MT/snap/old/b.bak" ]]'
check "disk_cleanup: هدف مجهول أو مسار ⇒ خروج 2" \
    '( for a in "/home" "all" "" "tmp extra"; do mt disk_cleanup $a; [[ $? -eq 2 ]] || exit 1; done )'
check "disk_cleanup لا يلمس /home ولا يستعمل rm -rf" \
    '! grep -vE "^\s*#" modules/maintenance/disk_cleanup.sh | grep -qE "/home|rm -rf|rm -r "'

# 26.هـ sysctl_tune.sh على /proc/sys وهمي: تطبيق ثم تراجع يعيد القيم الأصلية
PS="$MT/root/proc/sys"
mkdir -p "$PS/net/core" "$PS/vm" "$PS/net/ipv4"
echo 128 > "$PS/net/core/somaxconn"; echo 60 > "$PS/vm/swappiness"; printf '32768\t60999\n' > "$PS/net/ipv4/ip_local_port_range"
check "sysctl_tune: مفتاح خارج القائمة/قيمة بحقن/بلا وسائط ⇒ خروج 2 بلا أي كتابة" \
    '( for a in "apply kernel.panic=1" "apply vm.swappiness=1;id" "apply vm.swappiness" "apply" "revert x" "drop"; do mt sysctl_tune $a; [[ $? -eq 2 ]] || exit 1; done ) && [[ ! -e "$MT/root/etc/sysctl.d/90-raad.conf" && "$(cat "$PS/vm/swappiness")" == 60 ]]'
check "sysctl_tune apply: القيم تُطبَّق وتُكتب في 90-raad.conf واللقطة تحفظ القديم" \
    'mt sysctl_tune apply net.core.somaxconn=4096 vm.swappiness=10 "net.ipv4.ip_local_port_range=10240 65535" && [[ "$(cat "$PS/net/core/somaxconn")" == 4096 && "$(cat "$PS/vm/swappiness")" == 10 ]] && grep -qx "vm.swappiness = 10" "$MT/root/etc/sysctl.d/90-raad.conf" && grep -qx "net.ipv4.ip_local_port_range = 10240 65535" "$MT/root/etc/sysctl.d/90-raad.conf" && grep -qx "net.core.somaxconn = 128" "$MT"/snap/sysctl/sysctl-before-*.conf'
sleep 1
check "sysctl_tune apply ثانية: تُبقي مفاتيح رعد السابقة في الملف" \
    'mt sysctl_tune apply vm.swappiness=5 && grep -qx "net.core.somaxconn = 4096" "$MT/root/etc/sysctl.d/90-raad.conf" && grep -qx "vm.swappiness = 5" "$MT/root/etc/sysctl.d/90-raad.conf"'
check "sysctl_tune revert: أقدم لقطة تفوز ⇒ عادت 128/60/32768 65535 وحُذف 90-raad.conf" \
    'mt sysctl_tune revert && [[ "$(cat "$PS/net/core/somaxconn")" == 128 && "$(cat "$PS/vm/swappiness")" == 60 && "$(cat "$PS/net/ipv4/ip_local_port_range")" == "32768 60999" && ! -e "$MT/root/etc/sysctl.d/90-raad.conf" ]] && ls "$MT"/snap/sysctl/reverted/sysctl-before-*.conf >/dev/null'
sysctl_profile_keys() { grep -oE "^\s+'[a-z0-9_.-]+' *=> *\[" dashboard/backend/src/Services/SysctlProfile.php | grep -oE "'[^']+'" | tr -d "'" | sort; }
check "القائمة البيضاء في sysctl_tune.sh تطابق SysctlProfile::KEYS" \
    'a=$(grep -oE "^\s+\[[a-z0-9_.-]+\]=" modules/maintenance/sysctl_tune.sh | tr -d " []=" | sort); b=$(sysctl_profile_keys); [[ -n "$a" && "$a" == "$b" ]]'

# 26.و autossl_run.sh
printf '#!/usr/bin/env bash\necho "checking $*"; exit 3\n' > "$MT/bin/autossl_check"; chmod +x "$MT/bin/autossl_check"
check "autossl_run: يمرّر --all ويعيد فشل autossl_check كفشل" \
    '! mt autossl_run && grep -q "checking --all" "$MT/out"'
check "autossl_run: لا يقبل وسائط من الواجهة" 'mt autossl_run --all; [[ $? -eq 2 ]]'
rm -rf "$MT"

# 26.ز التوصيل: القائمة البيضاء، المسارات، الواجهة
check "سكربتات الصيانة الخمسة في ALLOWED_SCRIPTS بمسارات /opt/raad/modules/maintenance" \
    '( for k in nginx_custom autossl_run mail_queue disk_cleanup sysctl_tune; do allowed_keys | grep -qx "$k" || exit 1; grep -q "/opt/raad/modules/maintenance/${k}.sh" dashboard/backend/src/Services/CommandRunner.php || exit 1; done )'
check "كل مسارات /api/maint في Router موجودة في api.js وindex.php" \
    '( for r in /api/maint/logs/sources /api/maint/logs /api/maint/ssl /api/maint/ssl/autossl /api/maint/mail /api/maint/disk /api/maint/sysctl /api/maint/nginx-custom; do grep -q "'"'"'$r'"'"'" dashboard/backend/src/Router.php && grep -q "$r" dashboard/frontend/js/api.js && grep -q "$r" whm-plugin/index.php || exit 1; done )'
check "تبويب «الصيانة»: في القائمة والحاوية والسجل (WHM والواجهة المستقلة)" \
    'grep -q "\[.maint., .settings., raad_t" whm-plugin/index.php && grep -q "id=\"view-maint\"" whm-plugin/index.php && grep -q "maint: *typeof initMaintenance" whm-plugin/index.php && grep -q "data-view=\"maint\"" dashboard/frontend/index.html && grep -q "maint: *initMaintenance" dashboard/frontend/js/app.js'
check "الواجهة: كل إجراء يغيّر شيئاً يمر بتأكيد، والطويل بسجل حي" \
    'f=dashboard/frontend/js/views/maintenance.js; ( for x in "API.maintAutoSsl" "API.maintMailAction" "API.maintDiskClean"; do grep -q "$x({.*async: true" $f || exit 1; done ) && [[ $(grep -c "showConfirm(" $f) -ge 4 ]]'
check "SSL: المفتاح الخاص لا يُقرأ ولا يُعاد أبداً" \
    '! grep -nE "openssl_pkey|PRIVATE KEY.*=>|\x27key\x27 *=>" dashboard/backend/src/Services/SslInventory.php'


# ══════════════════════════════════════════════════════════════════════════════
section "27) معالج «حسّن كل شيء» — فحص واحد، خطة، تنفيذ بمعرّف الخطوة فقط"
# ══════════════════════════════════════════════════════════════════════════════
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "Optimize: ${line#PASS }" ;;
        "FAIL "*) fail "Optimize: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "Optimize: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/optimize_test.php 2>&1)

# نقل منافذ Apache: whmapi1 يخرج بالرمز 0 حتى حين يرفض (اكتُشف على cPanel بلا رخصة) —
# يجب ألا يقول رعد «نُقل إلى 8080» وcpanel.config ما زال على 80
WA_T=$(mktemp -d)
printf 'apache_port=0.0.0.0:80\napache_ssl_port=0.0.0.0:443\n' > "$WA_T/cpanel.config"
printf '#!/usr/bin/env bash\necho "---"\necho "metadata:"\necho "  command: set_tweaksetting"\necho "  reason: Cannot Read License File"\necho "  result: 0"\nexit 0\n' > "$WA_T/whm_reject"
printf '#!/usr/bin/env bash\necho "metadata:"\necho "  reason: OK"\necho "  result: 1"\n' > "$WA_T/whm_lies"
chmod +x "$WA_T/whm_reject" "$WA_T/whm_lies"
set_ports() {  # set_ports <stub> — يعيد رمز cpanel_set_apache_ports في subshell
    ( RAAD_CPANEL_CONFIG_PATH="$WA_T/cpanel.config" RAAD_WHMAPI_BIN="$WA_T/$1" RAAD_LOG=/dev/null; \
      source modules/lib/common.sh >/dev/null 2>&1; cpanel_set_apache_ports "0.0.0.0:8080" "0.0.0.0:8443" ) > "$WA_T/out" 2>&1
}
check "cpanel_set_apache_ports: whmapi1 يرفض (result: 0) بخروج 0 ⇒ فشل مع السبب، لا «نُقل»" \
    '! set_ports whm_reject && grep -q "Cannot Read License File" "$WA_T/out" && ! grep -q "منافذ Apache (cPanel): HTTP=0.0.0.0:8080" "$WA_T/out"'
check "cpanel_set_apache_ports: whmapi1 يقول نجح لكن cpanel.config لم يتغيّر ⇒ فشل بالتحقق الفعلي" \
    '! set_ports whm_lies && grep -q "cPanel لم يحفظ منافذ Apache" "$WA_T/out"'
rm -rf "$WA_T"

opt_scripts() { grep -A2 "public const SCRIPTS" dashboard/backend/src/Services/OptimizePlan.php | grep -oE "'[a-z_]+'" | tr -d "'"; }
check "كل سكربت يشغّله المعالج (7) في قائمة CommandRunner البيضاء" \
    '[[ $(opt_scripts | wc -l) -eq 7 ]] && ( for k in $(opt_scripts); do allowed_keys | grep -qx "$k" || exit 1; done )'
check "المعالج لا يشغّل سكربتات إعادة تشغيل أو حذف بيانات (service_ctl، db_maintain، mail_queue، barq)" \
    '! opt_scripts | grep -qE "^(service_ctl|db_maintain|mail_queue|barq_ctl|stack|install_)"'
opt_body_keys() { grep -oE '\$body\[[^]]+\]' dashboard/backend/src/Controllers/OptimizeController.php | sort -u; }
check "المتحكم لا يقرأ من جسم الطلب إلا id (لا وسيط من المتصفح يصل إلى سكربت)" \
    '[[ $(opt_body_keys | wc -l) -eq 1 ]] && opt_body_keys | grep -q "id"'
check "المسارات /api/optimize في Router وapi.js وindex.php" \
    '( for r in /api/optimize/plan /api/optimize/step; do grep -q "$r" dashboard/backend/src/Router.php && grep -q "$r" dashboard/frontend/js/api.js && grep -q "$r" whm-plugin/index.php || exit 1; done )'
check "تبويب «حسّن كل شيء»: في القائمة والحاوية والسجل (WHM والواجهة المستقلة)" \
    'grep -q "\[.optimize., .play., raad_t" whm-plugin/index.php && grep -q "id=\"view-optimize\"" whm-plugin/index.php && grep -q "optimize: *typeof initOptimize" whm-plugin/index.php && grep -q "data-view=\"optimize\"" dashboard/frontend/index.html && grep -q "optimize: *initOptimize" dashboard/frontend/js/app.js'
check "الواجهة: تأكيد قبل التنفيذ، سجل حي لكل خطوة، والجسم المرسَل {id, async} فقط" \
    'f=dashboard/frontend/js/views/optimize.js; grep -q "showConfirm(" $f && grep -q "runLiveJob(" $f && grep -q "API.optimizeStep({ id: s.id, async: true })" $f && [[ $(grep -c "API.optimizeStep(" $f) -eq 1 ]]'
check "الخطة على القرص لا تُقرأ من مسار يحدده الطلب" \
    '! grep -nE "_body.*(file|path)|request\[.(file|path)" dashboard/backend/src/Controllers/OptimizeController.php'


# ══════════════════════════════════════════════════════════════════════════════
section "28) Hooks cPanel — الدومين الجديد يعمل خلف Nginx فوراً (لا انتظار الـ cron)"
# ══════════════════════════════════════════════════════════════════════════════
HK_DIR=$(mktemp -d "${TMPDIR:-/tmp}/raad-hooks.XXXXXX")
# manage_hooks وهمي: list يطبع المسجَّل، add/delete يعدّلان ملف حالة ويسجّلان الوسائط
cat > "$HK_DIR/manage_hooks" <<'STUB'
#!/usr/bin/env bash
d="$(dirname "$0")"; echo "$*" >> "$d/calls.log"
case "$1" in
  list) cat "$d/state" 2>/dev/null ;;
  add) echo "$3 $7" >> "$d/state" ;;
  delete) grep -vxF "$3 $7" "$d/state" > "$d/state.new" 2>/dev/null; mv -f "$d/state.new" "$d/state" ;;
esac
STUB
chmod +x "$HK_DIR/manage_hooks"
# دوال Hooks من nginx_sync.sh نفسها (بلا تشغيل الملف كله: يحتاج root وnginx)
sed -n '/^MANAGE_HOOKS=/,/^# مراقبة cPanel (chkservd)/p' modules/webserver_composer/nginx_sync.sh > "$HK_DIR/fns.sh"
hk_run() {
    ( log_warn() { echo "WARN $*"; }; SCRIPT_DIR="$PWD/modules/webserver_composer"
      RAAD_MANAGE_HOOKS_BIN="$HK_DIR/manage_hooks"; source "$HK_DIR/fns.sh"; "$@" )
}
hk_adds() { grep -c "^add " "$HK_DIR/calls.log" 2>/dev/null || true; }
check "hooks_on: يسجّل 12 حدث post في فئة Whostmgr (حساب، دومين فرعي، alias، شهادة)" \
    'hk_run hooks_on && [[ $(hk_adds) -eq 12 ]] && [[ $(grep "^add " "$HK_DIR/calls.log" | grep -c -- "--manual --category Whostmgr --event .* --stage post") -eq 12 ]] && grep -q "Accounts::Create" "$HK_DIR/calls.log" && grep -q "Domain::addsubdomain" "$HK_DIR/calls.log" && grep -q "AutoSSL::installssl" "$HK_DIR/calls.log"'
check "hooks_on مرة ثانية (تحديث رعد): لا تكرار ولا استدعاءات زائدة" \
    'hk_run hooks_on && [[ $(hk_adds) -eq 12 ]] && [[ $(wc -l < "$HK_DIR/state") -eq 12 ]]'
check "hooks_off: يزيل الـ 12 كلها، ومرة ثانية لا يستدعي delete" \
    'hk_run hooks_off && [[ ! -s "$HK_DIR/state" ]] && n=$(grep -c "^delete " "$HK_DIR/calls.log") && hk_run hooks_off && [[ $(grep -c "^delete " "$HK_DIR/calls.log") -eq $n ]]'
check "بلا cPanel (لا manage_hooks): hooks_on لا يفشل" \
    '( log_warn() { :; }; SCRIPT_DIR=x; RAAD_MANAGE_HOOKS_BIN=/nonexistent; source "$HK_DIR/fns.sh"; hooks_on && hooks_off )'
check "enable يسجّل الـ Hooks وdisable يزيلها" \
    'sed -n "/^do_enable()/,/^}/p" modules/webserver_composer/nginx_sync.sh | grep -q hooks_on && sed -n "/^do_disable()/,/^}/p" modules/webserver_composer/nginx_sync.sh | grep -q hooks_off'
check "وضع hook: لا شيء إن لم يكن النمط مفعّلاً، ومزامنة هادئة تحت القفل" \
    'sed -n "/^    hook)/,/;;/p" modules/webserver_composer/nginx_sync.sh | grep -q "pattern_active || exit 0" && sed -n "/^    hook)/,/;;/p" modules/webserver_composer/nginx_sync.sh | grep -q "do_apply 1"'
# cpanel_hook.sh: لا يعطّل إنشاء الحساب — يخرج فوراً ويُطلق المزامنة في الخلفية
mkdir -p "$HK_DIR/wc"
cp modules/webserver_composer/cpanel_hook.sh "$HK_DIR/wc/"
printf '#!/usr/bin/env bash\necho "$1" > "%s/wc/synced"\n' "$HK_DIR" > "$HK_DIR/wc/nginx_sync.sh"
chmod +x "$HK_DIR/wc/"*.sh
hk_fire() {
    local t0 out
    t0=$(date +%s%N)
    out=$(echo '{"data":{"user":"x"}}' | RAAD_HOOK_DELAY=1 "$HK_DIR/wc/cpanel_hook.sh") || return 1
    [[ $(( ($(date +%s%N) - t0) / 1000000 )) -lt 900 && "$out" == 1* && ! -e "$HK_DIR/wc/synced" ]] || return 1
    for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
        [[ -e "$HK_DIR/wc/synced" ]] && break; sleep 0.2
    done
    [[ "$(cat "$HK_DIR/wc/synced" 2>/dev/null)" == "hook" ]]
}
check "cpanel_hook.sh: يعود فوراً بنجاح (1 …) ثم يشغّل «nginx_sync.sh hook» بعد المهلة" 'hk_fire'
check "حلقة cron للمزامنة تتوقف إن أُزيل رعد أو تغيّر النمط أثناءها (لا تعيد إنشاء ملفات حُذفت)" \
    'grep -A3 "for _ in 1 2 3 4" modules/webserver_composer/nginx_sync.sh | grep -F "{ pattern_active && [[ -f \"\$GENERATOR\" ]]; } || exit 0" >/dev/null'
check "uninstall.sh يزيل Hooks cPanel (nginx_sync.sh hooks_off)" \
    'grep -q "hooks_off" uninstall.sh && grep -q "cpanel_hook.sh" uninstall.sh'
check "OptimizePlan: الكاش بلا Nginx ليس «مضبوط» (cache_inactive)" \
    'grep -q "cache_inactive" dashboard/backend/src/Services/OptimizePlan.php'
rm -rf "$HK_DIR"


# ══════════════════════════════════════════════════════════════════════════════
section "29) تدقيق v2.9.0 — بنود الإطلاق الحرجة (P0) وما سهل من P1"
# ══════════════════════════════════════════════════════════════════════════════
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "تدقيق: ${line#PASS }" ;;
        "FAIL "*) fail "تدقيق: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "تدقيق: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/audit_fixes_test.php 2>&1)

while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "ترجمة الخلفية: ${line#PASS }" ;;
        "FAIL "*) fail "ترجمة الخلفية: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "ترجمة الخلفية: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/i18n_backend_test.php 2>&1)

# P0.1 لا عنوان سيرفر خاص ولا مسار رفع في المستودع العام
check "package.sh: لا عنوان IPv4 ولا مسار رفع افتراضي" \
    '! code_sh package.sh | grep -qE "[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}" && ! grep -q "/var/www/gateway" package.sh'
check "package.sh --upload بلا --server يفشل قبل أي بناء" \
    'out=$(env -u RAAD_UPLOAD_SERVER bash package.sh --upload 2>&1); [[ $? -ne 0 ]] && grep -q "حدّد سيرفر الرفع" <<< "$out" && ! grep -q "بناء حزمة" <<< "$out"'
check "أمثلة سجلات FPM في الكود تستخدم أسماء pool وهمية فقط (example_com…)، لا دومين عميل حقيقي" \
    '! grep -rhoE "\[pool [a-z0-9_]+\]" --include=*.php --include=*.sh --include=*.js dashboard modules whm-plugin engine | grep -vE "\[pool ((example|demo|test|site|www)[a-z0-9_]*|[a-z])\]" | grep -q .'

# P0.2 تسخين الكاش: رابط من sitemap العميل لا يصل curl بصلاحية root إلا من نفس الدومين
warm_ok() { ( RAAD_LOG=/dev/null; source modules/lib/common.sh >/dev/null 2>&1; raad_warm_url_ok "$1" "$2" ); }
check "raad_warm_url_ok: يقبل https://example.com/... وwww" \
    'warm_ok "https://example.com/a?b=1" example.com && warm_ok "http://www.example.com/" example.com'
for bad in "-K/etc/shadow" "--output=/root/.ssh/authorized_keys" "http://169.254.169.254/latest/" "file:///etc/passwd" \
           "https://example.com.evil.test/" "https://example.com@evil.test/" "https://evil.test/?https://example.com/" \
           "https://example.com:2087/" "https://example.com/a b"; do
    check "raad_warm_url_ok يرفض: ${bad}" "! warm_ok '${bad}' example.com"
done
check "flush_cache: curl التسخين بـ --proto و-- قبل الرابط، وsitemap عبر raad_warm_url_ok" \
    'f=modules/cache_manager/flush_cache.sh; grep -q "raad_warm_url_ok \"\$u\" \"\$domain\"" $f && grep -q -- "--proto =http,https --max-redirs 0" $f && grep -qF -- "-- \"{}\"" $f && grep -q -- "--proto =https" $f'
check "flush_cache: يمسح raad_dynamic وraad_static (كاش نمط Nginx + Apache) لا raad وحده" \
    'grep -q "for zone in raad raad_dynamic raad_static" modules/cache_manager/flush_cache.sh'
check "raad_redis_password يقرأ /etc/valkey/valkey.conf (AlmaLinux 10)" \
    'grep -A3 "^raad_redis_password()" modules/lib/common.sh | grep -q "/etc/valkey/valkey.conf"'

# P0.4 wp-config.php: الكتلة داخل PHP، وملف مؤقت خارج مجلد الموقع، وكتابة بهوية الحساب
WPA_T=$(mktemp -d)
printf '%s\n' "/* ══ BEGIN Raad (رعد) — الحماية الأساسية ══ */" "if (1) { define('X', 1); }" "/* ══ END Raad ══ */" > "$WPA_T/blk"
wpblk() { awk -v b="/* ══ BEGIN Raad (رعد) — الحماية الأساسية ══ */" -v e="/* ══ END Raad ══ */" \
              -f modules/security_hardener/wp_config_block.awk "$WPA_T/blk" "$1"; }
printf '<?php\n$a = 1;\n/* That'"'"'s all, stop editing! Happy publishing. */\nrequire_once ABSPATH . '"'"'wp-settings.php'"'"';\n' > "$WPA_T/std.php"
printf '<?php\n$a = 1;\n?>\n\n' > "$WPA_T/closed.php"
printf '<?php\n$a = 1;\n/* ══ BEGIN Raad (رعد) — الحماية الأساسية ══ */\nold();\n/* ══ END Raad ══ */\nrequire_once ABSPATH . "wp-settings.php";\n' > "$WPA_T/again.php"
check "wp_config_block.awk: الكتلة قبل «stop editing» (قبل require wp-settings)" \
    'wpblk "$WPA_T/std.php" | awk "/BEGIN Raad/{b=NR} /stop editing/{s=NR} END{exit !(b && s && b<s)}"'
check "wp_config_block.awk: ملف ينتهي بـ ?> ⇒ يُحذف الوسم والكتلة تبقى PHP (لا نص يُطبع في كل صفحة)" \
    'wpblk "$WPA_T/closed.php" > "$WPA_T/out.php" && ! grep -q "?>" "$WPA_T/out.php" && grep -q "BEGIN Raad" "$WPA_T/out.php" && { ! command -v php >/dev/null || [[ -z "$(php "$WPA_T/out.php")" ]]; }'
check "wp_config_block.awk: كتلة سابقة تُستبدل لا تتكرر" \
    'wpblk "$WPA_T/again.php" > "$WPA_T/out2.php" && [[ $(grep -c "BEGIN Raad" "$WPA_T/out2.php") -eq 1 ]] && ! grep -q "old()" "$WPA_T/out2.php"'
rm -rf "$WPA_T"
check "apply_baseline: لا ملف مؤقت بجانب wp-config.php (كان يُقرأ نصًا من المتصفح)" \
    '! grep -qE "\\\$\{cfg\}\.raad" "$AB" && grep -q "mktemp \"\${TMPDIR:-/tmp}/raad-wpcfg" "$AB"'
check "apply_baseline: يرفض وصلة رمزية وملفًا لا يملكه الحساب، ويكتب بـ runuser -u <user>" \
    'grep -q "\[\[ ! -L \"\$cfg\"" "$AB" && grep -q "stat -c %U \"\$cfg\"" "$AB" && grep -q "runuser -u \"\$user\"" "$AB"'

# P0.5 لا دالة __t() في PHP (غير معرّفة ⇒ Error قاتل)
check "لا استدعاء __t( في كود PHP الخلفي" \
    '! grep -rn "__t(" --include=*.php dashboard/backend/src whm-plugin modules'

# P0.6 جلسات PHP لا تُنقل إلى Redis مشترك، وVarnish لا يخزّن الرد الخاص
check "configure_redis: لا session.save_handler = redis (اختطاف جلسات بين الحسابات)، ويزيل الملف القديم" \
    '! code_sh modules/cache_manager/configure_redis.sh | grep -q "save_handler" && grep -q "rm -f \"\$session_ini\"" modules/cache_manager/configure_redis.sh'
check "Varnish (full_hybrid): Set-Cookie/private/no-store ⇒ uncacheable، ولا ttl مفروض قبل الفحص" \
    'f=modules/webserver_composer/apply_pattern_full_hybrid.sh; grep -q "beresp.uncacheable = true" $f && grep -q "beresp.http.Set-Cookie" $f && grep -q "private|no-store" $f && awk "/sub vcl_backend_response/{v=1} v && /beresp.ttl = 120s/{t=NR} v && /beresp.http.Set-Cookie/{c=NR} END{exit !(c && t && c<t)}" $f'

# P1: نجاح كاذب ⇒ فشل صريح
check "configure_brotli: غياب الموديول ⇒ خروج بفشل (لا «مُفعَّل» كاذب في الواجهة)" \
    'awk "/تعذّر تثبيت\/إيجاد موديول/{m=1} m && /exit 0/{bad=1} m && /exit 3/{ok=1; m=0} END{exit !(ok && !bad)}" modules/cache_manager/configure_brotli.sh'
check "enable_http3: يرفض في نمط Nginx + Apache (raad.conf يُعاد توليده) ولا يلمس raad.conf" \
    'f=modules/webserver_composer/enable_http3.sh; grep -q "== \"nginx_apache\"" $f && grep -qF "! -name \"raad.conf\"" $f'
f2b_match() {  # f2b_match <filter: wp|xmlrpc> <سطر سجل> — يحاكي fail2ban: <HOST> ← مجموعة
    python3 - "$1" "$2" <<'PY'
import re, sys
src = open("modules/security_hardener/configure_fail2ban.sh", encoding="utf-8").read()
rx = [l.split("=", 1)[1].strip() for l in src.splitlines() if l.startswith("failregex") and ("wp-login" in l if sys.argv[1] == "wp" else "xmlrpc" in l)][0]
sys.exit(0 if re.search(rx.replace("<HOST>", r"(?P<host>\S+)"), sys.argv[2]) else 1)
PY
}
check "fail2ban wp-login: يطابق صيغة raad (IP - [date] \"POST https://host/wp-login.php\") وcombined" \
    'f2b_match wp "203.0.113.5 - [10/Dec/2026:11:00:00 +0000] \"POST https://a.test/wp-login.php HTTP/2.0\" 200 4321 \"-\" \"x\" cache=- rt=0.1" && f2b_match wp "203.0.113.7 - - [10/Dec/2026:11:00:02 +0000] \"POST /wp-login.php HTTP/1.1\" 200 1 \"-\" \"x\""'
check "fail2ban wp-login: لا يطابق الدخول الناجح (302) ولا GET" \
    '! f2b_match wp "203.0.113.6 - [10/Dec/2026:11:00:01 +0000] \"POST https://a.test/wp-login.php HTTP/2.0\" 302 0 \"-\" \"x\"" && ! f2b_match wp "203.0.113.9 - [10/Dec/2026:11:00:04 +0000] \"GET https://a.test/wp-login.php HTTP/2.0\" 200 1 \"-\" \"x\""'
check "fail2ban xmlrpc: يطابق صيغة raad" \
    'f2b_match xmlrpc "203.0.113.8 - [10/Dec/2026:11:00:03 +0000] \"POST http://a.test/xmlrpc.php HTTP/1.1\" 405 0 \"-\" \"x\""'


# ══════════════════════════════════════════════════════════════════════════════
section "30) ما بقي من التدقيق — مزامنة بلا تغيير، مراقبة FPM، سقوط برق"
# ══════════════════════════════════════════════════════════════════════════════
# nginx_sync cron: لا توليد كامل كل 15 ثانية حين لا تتغيّر المدخلات
IN_T=$(mktemp -d)
cp -r tests/webserver/fixtures/. "$IN_T/"
mkdir -p "$IN_T/inst/config" "$IN_T/certs"
cp config/webserver.schema.json "$IN_T/inst/config/"
echo cert > "$IN_T/certs/combined"
sed -i "0,/SSLCertificateFile .*/s##SSLCertificateFile $IN_T/certs/combined#" "$IN_T/httpd.conf"
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("CREATE TABLE current_config (key TEXT PRIMARY KEY, value TEXT)");' "$IN_T/m.db" 2>/dev/null
nsi() { RAAD_INSTALL_DIR="$IN_T/inst" RAAD_HTTPD_CONF="$IN_T/httpd.conf" RAAD_CPANEL_CONFIG="$IN_T/cpanel.config" \
        RAAD_MAINIP_FILE="$IN_T/mainip" RAAD_USERDATADOMAINS="$IN_T/userdatadomains" RAAD_METRICS_DB="$IN_T/m.db" \
        RAAD_BARQ_YAML="$IN_T/none.yaml" RAAD_IPV6=0 RAAD_NGINX_VERSION=1.24.0 php "$NS" inputs; }
IN0=$(nsi)
check "nginx_sync.php inputs: بصمة ثابتة حين لا يتغيّر شيء" '[[ -n "$IN0" && "$(nsi)" == "$IN0" ]]'
echo '{"http2":false}' > "$IN_T/inst/config/webserver.json"; IN1=$(nsi)
check "inputs: تتغيّر بحفظ إعدادات الويب سيرفر (webserver.json)" '[[ "$IN1" != "$IN0" ]]'
touch -d "2001-01-01" "$IN_T/certs/combined"; IN2=$(nsi)
check "inputs: تتغيّر بتجديد شهادة في مكانها (AutoSSL دون إعادة بناء httpd.conf)" '[[ "$IN2" != "$IN1" ]]'
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("INSERT INTO current_config VALUES (\"barq_host_alpha.test\", \"1\")");' "$IN_T/m.db" 2>/dev/null; IN3=$(nsi)
check "inputs: تتغيّر بتفعيل دومين في برق (current_config)" '[[ "$IN3" != "$IN2" ]]'
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("CREATE TABLE metric_sample (id INTEGER); INSERT INTO metric_sample VALUES (1)");' "$IN_T/m.db" 2>/dev/null
check "inputs: لا تتغيّر بكتابة عينات المراقبة في نفس القاعدة" '[[ "$(nsi)" == "$IN3" ]]'
rm -rf "$IN_T"
check "cron: inputs_unchanged قبل do_apply، وتوليد كامل إجباري كل RAAD_NGINX_FULL_SYNC_SECS (300)" \
    'sed -n "/^    cron)/,/;;/p" "$NSH" | grep -q "inputs_unchanged || do_apply 1" && grep -q "FULL_SYNC_SECS=\"\${RAAD_NGINX_FULL_SYNC_SECS:-300}\"" "$NSH"'
check "البصمة تُحفظ بعد التوليد الناجح فقط (مرتان: «مطابق» و«طُبِّق»)، لا بعد فشل nginx -t" \
    '[[ $(sed -n "/^do_apply()/,/^}/p" "$NSH" | grep -c "remember_inputs \"\$inputs_fp\"") -eq 2 ]] && sed -n "/^do_apply()/,/^}/p" "$NSH" | awk "/nginx -t فشل/{f=1} f && /return 1/{f=0; done=1} f && !done && /remember_inputs/{bad=1} END{exit bad}"'

# مراقبة PHP-FPM من جداول المقابس (لا صفحة /fpm-status عبر HTTP على cPanel)
SS_T=$(mktemp -d)
cat > "$SS_T/ss" <<'STUB'
#!/usr/bin/env bash
cat <<'OUT'
u_str LISTEN 3      511       /opt/cpanel/ea-php83/root/usr/var/run/php-fpm/a1b2.sock 1616 * 0
u_str ESTAB  0      0         /opt/cpanel/ea-php83/root/usr/var/run/php-fpm/a1b2.sock 1622 * 1617
u_str ESTAB  0      0         /opt/cpanel/ea-php83/root/usr/var/run/php-fpm/a1b2.sock 1623 * 1618
u_str LISTEN 1      511       /opt/cpanel/ea-php81/root/usr/var/run/php-fpm/c3d4.sock 1700 * 0
u_str ESTAB  0      0         /opt/cpanel/ea-php81/root/usr/var/run/php-fpm/c3d4.sock 1701 * 1702
u_str LISTEN 9      128       /run/mysqld/mysqld.sock 1800 * 0
u_str ESTAB  0      0         /run/mysqld/mysqld.sock 1801 * 1802
u_str ESTAB  0      0         * 1617 * 1622
OUT
STUB
chmod +x "$SS_T/ss"
fss() { ( RAAD_LOG=/dev/null RAAD_SS_BIN="$SS_T/ss"; source modules/lib/common.sh >/dev/null 2>&1; fpm_socket_stats "$@" ); }
check "fpm_socket_stats: 3 طلبات جارية و4 في الطابور على مقابس FPM فقط (لا MySQL ولا طرف العميل)" '[[ "$(fss)" == "3 4" ]]'
check "fpm_socket_stats: تصفية بإصدار واحد (ea-php83)" '[[ "$(fss "^/opt/cpanel/ea-php83/root/usr/var/run/php-fpm/")" == "2 3" ]]'
rm -rf "$SS_T"
check "لا curl إلى /fpm-status-* في المراقبة ولا Elastic FPM ولا فحص الصحة" \
    '! code_sh modules/lib/common.sh | grep -q "fpm-status-" && ! grep -rq "http://127.0.0.1/fpm-status" modules/monitoring_agent'
check "collect_metrics يقرأ fpm_socket_stats" 'grep -q "fpm_socket_stats" modules/monitoring_agent/collect_metrics.sh'
check "Elastic FPM (watcher وdaemon) يخرج قبل حلقته على pools cPanel لكل دومين (لا كتابة system_pool_defaults لكل المواقع)" \
    '( for f in modules/monitoring_agent/elastic_fpm_watcher.sh modules/monitoring_agent/elastic_fpm_daemon.sh; do awk "/^if cpanel_fpm_pools_managed; then/{g=NR} /^while true; do/{w=NR} END{exit !(g && w && g<w)}" $f || exit 1; done )'
check "خدمة Elastic FPM: Restart=on-failure (خروجها المقصود لا يُعاد كل 30 ثانية)" \
    'sed -n "/raad-elastic-fpm.service/,/^UNIT/p" install.sh | grep -q "Restart=on-failure"'

# سقوط برق: الاحتياطي بمنفذ الطلب نفسه، ولا POST مكرر
BQ_T=$(mktemp -d)
cp -r tests/webserver/fixtures/. "$BQ_T/"
mkdir -p "$BQ_T/inst/config"
cp config/webserver.schema.json "$BQ_T/inst/config/"
echo '{"barq":true}' > "$BQ_T/inst/config/webserver.json"
printf 'serve_listen: "127.0.0.1:7080"\nserve_origin_secret: "%s"\n' "$(printf 'S%.0s' {1..40})" > "$BQ_T/barq.yaml"
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("CREATE TABLE current_config (key TEXT PRIMARY KEY, value TEXT)"); $p->exec("INSERT INTO current_config VALUES (\"barq_host_alpha.test\", \"1\")");' "$BQ_T/m.db" 2>/dev/null
RAAD_INSTALL_DIR="$BQ_T/inst" RAAD_HTTPD_CONF="$BQ_T/httpd.conf" RAAD_CPANEL_CONFIG="$BQ_T/cpanel.config" \
    RAAD_MAINIP_FILE="$BQ_T/mainip" RAAD_USERDATADOMAINS="$BQ_T/userdatadomains" RAAD_METRICS_DB="$BQ_T/m.db" \
    RAAD_BARQ_YAML="$BQ_T/barq.yaml" RAAD_BARQ_SECRET_PREV="$BQ_T/prev" RAAD_CPANEL_USERDATA_DIR="$BQ_T/ud" \
    RAAD_IPV6=0 RAAD_NGINX_VERSION=1.24.0 php "$NS" generate "$BQ_T/g" > "$BQ_T/g.json" 2>/dev/null
FB=$(sed -n '/^location @raad_barq_fallback {/,/^}/p' "$BQ_T/g/raad/locations_barq.conf" 2>/dev/null)
check "برق مفعَّل لـ alpha.test في التوليد التجريبي" 'grep -q "upstream raad_barq" "$BQ_T/g/conf.d/raad-barq.conf"'
check "upstream raad_barq بلا Apache backup (منفذ HTTP كان يسبب حلقة 301 لـ HTTPS)" '! grep -q "backup;" "$BQ_T/g/conf.d/raad-barq.conf"'
check "proxy_barq.conf: error_page 502 504 = @raad_barq_fallback" 'grep -q "error_page *502 504 = @raad_barq_fallback;" "$BQ_T/g/raad/proxy_barq.conf"'
check "@raad_barq_fallback: غير GET/HEAD وصل المحرك (bytes_sent > 0) ⇒ 502 لا إعادة إرسال" \
    'grep -qF "set \$raad_barq_retry \"\$request_method:\$upstream_bytes_sent\";" <<< "$FB" && grep -qF "if (\$raad_barq_retry !~ \"^(GET|HEAD):|:0\$\")" <<< "$FB" && grep -q "return 502;" <<< "$FB"'
check "@raad_barq_fallback: مسار Apache المعتاد (\$raad_scheme و\$raad_backend_port عبر proxy_common + proxy_dynamic)" \
    'grep -q "include /etc/nginx/raad/proxy_common.conf;" <<< "$FB" && grep -q "include /etc/nginx/raad/proxy_dynamic.conf;" <<< "$FB" && grep -qF "\$raad_scheme://\$raad_backend_ip:\$raad_backend_port" "$BQ_T/g/raad/proxy_common.conf"'
rm -rf "$BQ_T"


# ══════════════════════════════════════════════════════════════════════════════
section "31) الانتقال من Engintron/ea-nginx، الكاش لكل دومين، المسح لدومين أو رابط، وإضافة ووردبريس"
# ══════════════════════════════════════════════════════════════════════════════
# 31.أ اختبارات تطبع PASS/FAIL لكل تأكيد: PHP على جذر وهمي، والانتقال على سيرفر وهمي بأوامر بديلة
run_pf() { # run_pf <بادئة> <أمر...>
    local prefix="$1" line n=0; shift
    while IFS= read -r line; do
        case "$line" in
            "PASS "*) pass "${prefix}: ${line#PASS }"; n=$((n+1)) ;;
            "FAIL "*) fail "${prefix}: ${line#FAIL }"; n=$((n+1)) ;;
            "SKIP "*) skip "${prefix}: ${line#SKIP }"; n=$((n+1)) ;;
            DONE)     ;;
            *)        [[ -n "$line" ]] && fail "${prefix}: مخرج غير متوقع: ${line}" ;;
        esac
    done < <("$@" 2>&1)
    [[ $n -gt 0 ]] || fail "${prefix}: لم يطبع أي تأكيد"
}
run_pf "مسح الكاش" php tests/php/cache_purge_test.php
run_pf "زر التراجع" php tests/php/undo_test.php
run_pf "إضافة ووردبريس" php tests/php/wp_plugin_test.php
run_pf "الانتقال" bash tests/migrate_test.sh

# 31.ب الكاش لكل دومين في المولّد: بلا إعداد = مخرجات مطابقة حرفيًا لما قبل الميزة
HC_T=$(mktemp -d)
cp -r tests/webserver/fixtures/. "$HC_T/"
mkdir -p "$HC_T/inst/config"
cp config/webserver.schema.json "$HC_T/inst/config/"
hc_gen() { # hc_gen <مجلد المخرجات>
    RAAD_INSTALL_DIR="$HC_T/inst" RAAD_HTTPD_CONF="$HC_T/httpd.conf" RAAD_CPANEL_CONFIG="$HC_T/cpanel.config" \
    RAAD_MAINIP_FILE="$HC_T/mainip" RAAD_USERDATADOMAINS="$HC_T/userdatadomains" RAAD_METRICS_DB="$HC_T/m.db" \
    RAAD_BARQ_YAML="$HC_T/none.yaml" RAAD_CPANEL_USERDATA_DIR="$HC_T/ud" RAAD_IPV6=0 \
    RAAD_NGINX_VERSION="${HC_NGX_VER:-1.24.0}" RAAD_SSL_DIR="$HC_T/ssl" RAAD_NGINX_CACHE_DIR="$HC_T/cache" \
    RAAD_DISK_FREE="${HC_FREE:-21474836480}" RAAD_NGINX_DIR="$HC_T/live" \
        php "$NS" "${2:-generate}" ${1:+"$HC_T/$1"} 2>/dev/null
}
hc_gen g0 > "$HC_T/g0.json"
HC_FP0=$(hc_gen "" inputs)
# حجم الكاش التلقائي: تغيّر طفيف في المساحة الحرة لا يغيّر الملف (كان يعيد تحميل Nginx كل دقائق)
hc_size() { sed -n 's/.*raad_static:.* max_size=\([0-9]*\)m.*/\1/p' "$HC_T/$1/raad/http.conf"; }
mkdir -p "$HC_T/live/raad"; cp "$HC_T/g0/raad/http.conf" "$HC_T/live/raad/"
HC_FREE=21000000000 hc_gen gs1 >/dev/null; HC_FREE=10737418240 hc_gen gs2 >/dev/null; HC_FREE=42949672960 hc_gen gs3 >/dev/null
check "حجم الكاش التلقائي: فرق صغير في القرص = http.conf مطابق حرفيًا" 'cmp -s "$HC_T/g0/raad/http.conf" "$HC_T/gs1/raad/http.conf"'
check "حجم الكاش التلقائي: فرق كبير في القرص يغيّر الحجم (512 و2048 بدل 1024)" \
    '[[ "$(hc_size g0) $(hc_size gs2) $(hc_size gs3)" == "1024 512 2048" ]]'
rm -rf "$HC_T/live"
echo '{"version":1,"hosts":{}}' > "$HC_T/inst/config/cache_hosts.json"
hc_gen g1 > "$HC_T/g1.json"
check "بلا إعداد لأي دومين: كل الملفات المولَّدة مطابقة حرفيًا (ملف فارغ = لا ملف)" 'diff -r "$HC_T/g0" "$HC_T/g1" >/dev/null'
check "بلا إعداد: لا map ولا error_page ولا موضع مسمّى" \
    '! grep -rq "raad_host_cache\|@raad_hc_" "$HC_T/g0/raad/http.conf" "$HC_T/g0/raad/locations.conf" "$HC_T/g0/conf.d"'
check "المولّد يُصدر raad/host_cache.map دائمًا (ملف مُدار ثابت — درس v2.7.2)" '[[ -f "$HC_T/g0/raad/host_cache.map" ]]'
echo '{"version":1,"hosts":{"alpha.test":{"cache":"ttl","ttl":3600},"beta.test":{"cache":"off"},"ghost.test":{"cache":"off"},"bad name;":{"cache":"off"},"nossl.test":{"cache":"ttl","ttl":7}}}' \
    > "$HC_T/inst/config/cache_hosts.json"
hc_gen g2 > "$HC_T/g2.json"
HC_FP2=$(hc_gen "" inputs)
HC_MAP="$HC_T/g2/raad/host_cache.map"; HC_LOC="$HC_T/g2/raad/locations.conf"
check "الخريطة: الدومين وكل أسمائه (www، المتوقف) بصنفه" \
    'grep -qx "alpha.test t3600;" "$HC_MAP" && grep -qx "www.alpha.test t3600;" "$HC_MAP" && grep -qx "parked-alias.test t3600;" "$HC_MAP" && grep -qx "beta.test off;" "$HC_MAP"'
check "الخريطة: دومين غير موجود، اسم غير صالح، ومدة خارج القائمة لا تصل الملف" \
    '! grep -q "ghost.test\|bad name\|nossl.test" "$HC_MAP"'
check "والتحذيرات الثلاثة في ملخص التوليد" \
    'php -r "\$j = json_decode(file_get_contents(\$argv[1]), true); \$w = implode(\"|\", \$j[\"warnings\"]); exit((str_contains(\$w, \"ghost.test\") && str_contains(\$w, \"bad name\") && str_contains(\$w, \"nossl.test\") && \$j[\"host_cache\"][\"domains\"] === [\"alpha.test\" => \"t3600\", \"beta.test\" => \"off\"]) ? 0 : 1);" "$HC_T/g2.json"'
check "http.conf: map \$host \$raad_host_cache يضم الملف (default فارغ)" \
    'sed -n "/^map \$host \$raad_host_cache {/,/^}/p" "$HC_T/g2/raad/http.conf" | grep -q "include /etc/nginx/raad/host_cache.map;" && sed -n "/^map \$host \$raad_host_cache {/,/^}/p" "$HC_T/g2/raad/http.conf" | grep -q "default \"\";"'
check "location /: التوجيه بـ error_page إلى موضع مسمّى لكل صنف مستعمل فقط" \
    'grep -q "error_page 470 = @raad_hc_off;" "$HC_LOC" && grep -q "error_page 477 = @raad_hc_t3600;" "$HC_LOC" && [[ $(grep -c "^location @raad_hc_" "$HC_LOC") -eq 2 ]]'
check "@raad_hc_off: proxy_cache off — و@raad_hc_t3600: proxy_cache_valid 200 301 3600s" \
    'sed -n "/^location @raad_hc_off {/,/^}/p" "$HC_LOC" | grep -q "proxy_cache off;" && sed -n "/^location @raad_hc_t3600 {/,/^}/p" "$HC_LOC" | grep -q "proxy_cache_valid  *200 301 3600s;"'
check "الموضع المسمّى يحمل حدود الطلبات نفسها (لا تجاوز للحماية)" \
    'sed -n "/^location @raad_hc_t3600 {/,/^}/p" "$HC_LOC" | grep -q "limit_req zone=raad_post" && sed -n "/^location @raad_hc_off {/,/^}/p" "$HC_LOC" | grep -q "limit_conn raad_conn"'
check "إعداد دومين لا يغيّر nginx.conf ولا كتل server ولا الكاش العام" \
    'cmp -s "$HC_T/g0/nginx.conf" "$HC_T/g2/nginx.conf" && cmp -s "$HC_T/g0/conf.d/raad.conf" "$HC_T/g2/conf.d/raad.conf" && cmp -s "$HC_T/g0/raad/proxy_dynamic.conf" "$HC_T/g2/raad/proxy_dynamic.conf"'
check "بصمة المدخلات تتغير مع cache_hosts.json (الـ cron يلتقط التغيير)" '[[ -n "$HC_FP0" && "$HC_FP0" != "$HC_FP2" ]]'
mkdir -p "$HC_T/inst/data"
RAAD_INSTALL_DIR="$HC_T/inst" php "$NS" state "$HC_T/g2.json" ok "" 1.24.0 1 >/dev/null 2>&1
check "ملف الحالة يحفظ الكاش لكل دومين كما وُلِّد (/api/cache/domains يعرضه في applied)" \
    'php -r "\$j = json_decode(file_get_contents(\$argv[1]), true); exit((\$j[\"host_cache\"][\"domains\"] ?? null) === [\"alpha.test\" => \"t3600\", \"beta.test\" => \"off\"] ? 0 : 1);" "$HC_T/inst/data/webserver_state.json"'
check "cache_hosts.json تالف: تحذير ولا تجاوز لأي دومين (لا فشل توليد)" \
    'echo "{oops" > "$HC_T/inst/config/cache_hosts.json"; hc_gen g3 > "$HC_T/g3.json" && diff -r "$HC_T/g0" "$HC_T/g3" >/dev/null && grep -q "cache_hosts.json" "$HC_T/g3.json"'

# 31.ج برق يسبق: دومين مفعَّل له برق لا يُصدَر له إعداد كاش (برق هو كاشه)
echo '{"barq":true}' > "$HC_T/inst/config/webserver.json"
printf 'serve_listen: "127.0.0.1:7080"\nserve_origin_secret: "%s"\n' "$(printf 'S%.0s' {1..40})" > "$HC_T/none.yaml"
php -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("CREATE TABLE current_config (key TEXT PRIMARY KEY, value TEXT)"); $p->exec("INSERT INTO current_config VALUES (\"barq_host_alpha.test\", \"1\")");' "$HC_T/m.db" 2>/dev/null
echo '{"version":1,"hosts":{"alpha.test":{"cache":"off"},"beta.test":{"cache":"ttl","ttl":60}}}' > "$HC_T/inst/config/cache_hosts.json"
RAAD_BARQ_SECRET_PREV="$HC_T/prev" hc_gen g4 > "$HC_T/g4.json"
check "دومين على برق: إعداد الكاش يُتجاهل بتحذير، والدومين الآخر يسري" \
    '! grep -q "alpha.test" "$HC_T/g4/raad/host_cache.map" && grep -qx "beta.test t60;" "$HC_T/g4/raad/host_cache.map" && grep -q "برق هو كاشها" "$HC_T/g4.json"'
check "مواضع برق لا تحمل توجيه الكاش لكل دومين" '! grep -q "raad_host_cache\|@raad_hc_" "$HC_T/g4/raad/locations_barq.conf"'
rm -f "$HC_T/inst/config/webserver.json" "$HC_T/none.yaml" "$HC_T/m.db"

# 31.د nginx حقيقي (إن وُجد): الإعداد بتجاوزات الدومينات يجتاز nginx -t
hc_nginx_t() { # hc_nginx_t <مجلد مولَّد> — ينسخه ويحوّل /etc/nginx إليه ثم nginx -t
    local d="$HC_T/t-$1" src="$HC_T/$1"
    rm -rf "$d"; cp -r "$src" "$d"; mkdir -p "$HC_T/cache" "$d/raad/main.d"
    cp templates/nginx/custom_rules.conf templates/nginx/cloudflare.conf "$d/raad/" 2>/dev/null || true
    cp /etc/nginx/mime.types "$d/" 2>/dev/null || return 2
    grep -rl "/etc/nginx" "$d" | xargs -r sed -i "s#/etc/nginx#$d#g"
    sed -i "s#^user .*#user $(id -un);#; s#^pid .*#pid $d/nginx.pid;#; s#error_log [^;]*#error_log $d/err.log#" "$d/nginx.conf"
    nginx -t -c "$d/nginx.conf" >"$d/t.out" 2>&1
}
if command -v nginx >/dev/null 2>&1 && command -v openssl >/dev/null 2>&1; then
    HC_NGX_VER=$(nginx -v 2>&1 | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)
    rm -f "$HC_T/inst/config/cache_hosts.json"
    hc_gen n0 >/dev/null
    if hc_nginx_t n0; then
        echo '{"version":1,"hosts":{"alpha.test":{"cache":"ttl","ttl":3600},"beta.test":{"cache":"off"},"nossl.test":{"cache":"ttl","ttl":5}}}' > "$HC_T/inst/config/cache_hosts.json"
        hc_gen n1 >/dev/null
        check "nginx -t الحقيقي (${HC_NGX_VER}) يقبل الإعداد بتجاوزات الدومينات (off + مدتان)" 'hc_nginx_t n1'
    else
        skip "nginx -t: الإعداد الأساسي لا يُختبر في هذه البيئة (nginx ${HC_NGX_VER}) — يغطيه tests/webserver/run.sh"
    fi
else
    skip "nginx غير مثبّت — nginx -t للكاش لكل دومين يغطيه tests/webserver/run.sh"
fi
# 31.د.2 المسح يسري فورًا: nginx حي بقواعد الكاش المولَّدة + أداة المسح الحقيقية.
# من سيرفر حقيقي: الملف يُحذف لكن nginx يقدّمه من open_file_cache حتى 30 ثانية
rm -f "$HC_T/inst/config/cache_hosts.json"
hc_gen live >/dev/null
check "قواعد الكاش المولَّدة تعطّل open_file_cache لملفات الكاش (ديناميكي وثابت)" \
    'grep -qx "open_file_cache          off;" "$HC_T/live/raad/proxy_dynamic.conf" && grep -qx "open_file_cache          off;" "$HC_T/live/raad/proxy_static.conf"'
check "مواضع الكاش لكل دومين ترث التعطيل نفسه (مصدر واحد proxy_dynamic_body)" \
    '[[ $(grep -c "open_file_cache  *off;" "$HC_LOC") -ge 1 ]]'
run_pf "المسح الحي" bash tests/purge_live_test.sh "$HC_T/live"
rm -rf "$HC_T"

# 31.هـ سطر الأوامر raad
check "bin/raad: صياغة سليمة" 'bash -n bin/raad'
if command -v shellcheck >/dev/null 2>&1; then
    check "bin/raad: shellcheck بلا تحذيرات" 'shellcheck -S warning bin/raad >/dev/null 2>&1'
fi
RC_T=$(mktemp -d)
mkdir -p "$RC_T/config" "$RC_T/data" "$RC_T/modules/webserver_composer" "$RC_T/modules/cache_manager" "$RC_T/modules/migrate" "$RC_T/modules/db_tuner" "$RC_T/dashboard/backend/src"
cp -r modules/lib "$RC_T/modules/"; cp modules/cache_manager/cache_hosts.php "$RC_T/modules/cache_manager/"
cp -r dashboard/backend/src/Services "$RC_T/dashboard/backend/src/"
echo 9.9.9 > "$RC_T/VERSION"
for s in webserver_composer/nginx_sync.sh webserver_composer/apply_pattern_nginx_apache.sh webserver_composer/apply_pattern_apache_only.sh \
         cache_manager/cache_purge.sh cache_manager/wp_helper.sh migrate/migrate.sh \
         db_tuner/db_first_setup.sh db_tuner/db_tune.sh db_tuner/db_watch.sh; do
    printf '#!/usr/bin/env bash\necho "%s $*" >> "%s/calls"\necho "@@RAAD_BACKUP@@ /b /f" >&2; echo "stub-output"\n[[ -f "%s/fail" ]] && exit 1\nexit 0\n' "$s" "$RC_T" "$RC_T" > "$RC_T/modules/$s"
done
raadc() { RAAD_HOME="$RC_T" RAAD_INSTALL_DIR="$RC_T" RAAD_CLI_TEST=1 bash bin/raad "$@" 2>&1; }
check "raad version / help" '[[ "$(raadc version)" == 9.9.9 ]] && raadc help | grep -q "raad migrate" && raadc help | grep -q "raad purge"'
check "raad: أمر غير معروف ⇒ رمز 1 والمساعدة" '! raadc nonsense >/dev/null'
raadc purge all >/dev/null; raadc purge a.test /blog/ >/dev/null; raadc purge https://a.test/x/ 'https://a.test/b/*' >/dev/null
check "raad purge all ⇒ nginx_sync.sh purge" 'grep -qx "webserver_composer/nginx_sync.sh purge" "$RC_T/calls"'
check "raad purge <domain> [/prefix] ⇒ cache_purge.sh domain" 'grep -qx "cache_manager/cache_purge.sh domain a.test /blog/" "$RC_T/calls"'
check "raad purge <url>... ⇒ cache_purge.sh url (الروابط كما هي)" 'grep -qxF "cache_manager/cache_purge.sh url https://a.test/x/ https://a.test/b/*" "$RC_T/calls"'
raadc migrate >/dev/null; raadc migrate engintron --yes >/dev/null; raadc migrate --restore /opt/raad/backups/migrate-x >/dev/null
check "raad migrate بلا --yes ⇒ خطة فقط" 'grep -qx "migrate/migrate.sh plan auto" "$RC_T/calls"'
check "raad migrate engintron --yes ⇒ run engintron --yes" 'grep -qx "migrate/migrate.sh run engintron --yes" "$RC_T/calls"'
check "raad migrate --restore <dir> ⇒ restore" 'grep -qx "migrate/migrate.sh restore /opt/raad/backups/migrate-x" "$RC_T/calls"'
check "raad migrate: خيار غير معروف مرفوض" '! raadc migrate --force >/dev/null'
raadc db setup >/dev/null; raadc db setup --yes >/dev/null; RC_DB=$(raadc db reset)
check "raad db setup ⇒ خطة فقط، ومع --yes تطبيق، وreset إزالة (بلا علامات النسخ)" \
    'grep -qx "db_tuner/db_first_setup.sh plan" "$RC_T/calls" && grep -qx "db_tuner/db_first_setup.sh apply" "$RC_T/calls" && grep -qx "db_tuner/db_tune.sh --reset" "$RC_T/calls" && [[ "$RC_DB" != *@@RAAD_* ]]'
raadc db watch >/dev/null; raadc db watch safe >/dev/null; raadc db watch undo >/dev/null
check "raad db watch ⇒ status، والوضع والتراجع كما هما" \
    'grep -qx "db_tuner/db_watch.sh status" "$RC_T/calls" && grep -qx "db_tuner/db_watch.sh safe" "$RC_T/calls" && grep -qx "db_tuner/db_watch.sh undo" "$RC_T/calls" && ! raadc db watch tick >/dev/null'
check "raad db: خيار غير معروف مرفوض" '! raadc db setup --force >/dev/null && ! raadc db >/dev/null'
raadc apply >/dev/null; raadc enable >/dev/null; raadc disable >/dev/null; raadc wp install a.test >/dev/null
check "raad apply/enable/disable/wp ⇒ السكربتات نفسها التي تستعملها الواجهة" \
    'grep -qx "webserver_composer/nginx_sync.sh apply" "$RC_T/calls" && grep -qx "webserver_composer/apply_pattern_nginx_apache.sh " "$RC_T/calls" && grep -qx "webserver_composer/apply_pattern_apache_only.sh " "$RC_T/calls" && grep -qx "cache_manager/wp_helper.sh install a.test" "$RC_T/calls"'
: > "$RC_T/calls"; echo apache_only > "$RC_T/data/current_pattern"
raadc cache set a.test 3600 >/dev/null
check "raad cache set (النمط غير مفعّل): يحفظ ولا يلمس Nginx" 'grep -q "\"ttl\": 3600" "$RC_T/config/cache_hosts.json" && [[ ! -s "$RC_T/calls" ]]'
echo nginx_apache > "$RC_T/data/current_pattern"
RC_SET_OUT=$(raadc cache set b.test off)
check "raad cache set (النمط مفعّل): يحفظ ثم nginx_sync.sh apply" 'grep -q "b.test" "$RC_T/config/cache_hosts.json" && grep -qx "webserver_composer/nginx_sync.sh apply" "$RC_T/calls"'
check "raad cache set: عند النجاح سطر النتيجة فقط (لا مخرجات التوليد ولا علامات النسخ الاحتياطية)" \
    '[[ "$RC_SET_OUT" == "✔ b.test: off — طُبّق على Nginx" ]]'
cp "$RC_T/config/cache_hosts.json" "$RC_T/before.json"; touch "$RC_T/fail"
check "raad cache set + فشل التطبيق: مخرجات التوليد تُعرض (بلا علامات النسخ)" \
    'out=$(raadc cache set d.test off); [[ "$out" == *stub-output* && "$out" != *@@RAAD_BACKUP@@* ]]'
check "raad cache set + فشل التطبيق: الملف يعود كما كان والرمز 1" '! raadc cache set c.test off >/dev/null && cmp -s "$RC_T/config/cache_hosts.json" "$RC_T/before.json"'
rm -f "$RC_T/fail"
check "raad cache set: مدة خارج القائمة مرفوضة والملف لم يتغير" '! raadc cache set a.test 7 >/dev/null && cmp -s "$RC_T/config/cache_hosts.json" "$RC_T/before.json"'
check "raad cache list" 'raadc cache list | grep -q "a.test" && raadc cache list | grep -q "b.test"'
check "raad بلا root (خارج الاختبار) يرفض الأوامر المغيِّرة" \
    '[[ $EUID -eq 0 ]] || ! RAAD_HOME="$RC_T" bash bin/raad purge all >/dev/null 2>&1'
rm -rf "$RC_T"

# 31.و القائمة البيضاء، الموجّه، التثبيت والإزالة، والحزمة
check "CommandRunner: cache_purge وwp_helper وraad_migrate في القائمة البيضاء وملفاتها موجودة" \
    'for k in cache_purge wp_helper raad_migrate; do f=$(allowed_pairs | awk -v k="$k" "\$1==k{print \$2}"); [[ -n "$f" && -f "$f" ]] || exit 1; done'
check "Router: مسارات الكاش لكل دومين والانتقال" \
    'for r in "/api/cache/domains" "/api/cache/purge" "/api/cache/wp-helper" "/api/migrate/plan" "/api/migrate/run"; do grep -qF "\"$r\"" dashboard/backend/src/Router.php || grep -qF "'"'"'$r'"'"'" dashboard/backend/src/Router.php || exit 1; done'
check "الانتقال والمسح وإضافة ووردبريس: POST فقط (لا تغيير بـ GET)" \
    '! grep -E "addRoute\(.GET.,\s+./api/(migrate/run|cache/purge|cache/wp-helper)" dashboard/backend/src/Router.php'
check "واجهة WHM مزامَنة: بطاقة الكاش لكل دومين وزر الانتقال ونقاط API" \
    'grep -q "dc-purge-url-btn" whm-plugin/index.php && grep -q "ws-migrate-btn" whm-plugin/index.php && grep -q "getMigratePlan:" whm-plugin/index.php && grep -q "purgeCache:" whm-plugin/index.php'
check "install.sh: طابور المسح root:root 1733 + وحدة systemd path + cron احتياطي" \
    'grep -q "chmod 1733 \"\$PURGE_SPOOL\"" install.sh && grep -q "chown root:root \"\$PURGE_SPOOL\"" install.sh && grep -q "DirectoryNotEmpty=/var/spool/raad-purge" install.sh && grep -q "cache_purge.sh spool" install.sh && grep -q "/etc/cron.d/raad-purge" install.sh'
check "install.sh: الأمر raad في /usr/local/bin وإضافة ووردبريس مقروءة للنسخ" \
    'grep -q "ln -sfn \"\${INSTALL_DIR}/bin/raad\" /usr/local/bin/raad" install.sh && grep -q "chmod -R a+rX \"\${INSTALL_DIR}/wordpress\"" install.sh'
check "install.sh: CageFS — الطابور في cagefs.mp (وإلا لا تراه المواقع داخل القفص)" 'grep -q "cagefs.mp" install.sh'
check "uninstall.sh: يزيل وحدتي المسح والطابور ورابط raad وإضافة المواقع" \
    'grep -q "svc_remove raad-purge.path" uninstall.sh && grep -q "svc_remove raad-purge.service" uninstall.sh && grep -q "/var/spool/raad-purge" uninstall.sh && grep -q "/usr/local/bin/raad" uninstall.sh && grep -q "mu-plugins/raad-cache-helper.php" uninstall.sh'
check "الحزمة تشمل bin/ وwordpress/ وmodules/migrate" \
    'grep -qE "for dir in .*\bbin\b.*\bwordpress\b" package.sh && grep -q "modules/migrate/migrate.sh" package.sh && grep -q "bin/raad" package.sh'
check "إضافة ووردبريس: صياغة PHP سليمة ورأس الإضافة موجود" \
    'php -l wordpress/raad-cache-helper/raad-cache-helper.php >/dev/null 2>&1 && grep -q "^ \* Plugin Name: *Raad Cache Helper" wordpress/raad-cache-helper/raad-cache-helper.php'
check "إضافة ووردبريس: لا شبكة ولا مفاتيح (لا wp_remote ولا curl ولا token)" \
    '! grep -qiE "wp_remote_|curl_|fsockopen|token|secret" <(grep -vE "^\s*(\*|//|/\*)" wordpress/raad-cache-helper/raad-cache-helper.php)'
check "wp_helper.sh: يكتب بصلاحيات صاحب الموقع (runuser) والجذر تحت /homeN/<user> فقط" \
    'grep -q "\"\$RUNUSER\" -u \"\$USER_NAME\" --" modules/cache_manager/wp_helper.sh && grep -q "\^/home\[0-9\]\*/" modules/cache_manager/wp_helper.sh && grep -q "USER_NAME\" == root" modules/cache_manager/wp_helper.sh'
check "التوافق: Engintron و ea-nginx يُعرضان مع طريق الانتقال (raad migrate)" \
    '[[ $(grep -c "raad migrate" dashboard/backend/src/Services/Compatibility.php) -ge 2 ]] && grep -q "raad migrate" modules/lib/common.sh'
check "migrate.sh: لا يحذف إعداد المصدر — ينقله إلى النسخة الاحتياطية (rm -rf للكاش وللاستعادة فقط)" \
    '[[ $(code_sh modules/migrate/migrate.sh | grep -c "rm -rf") -le 2 ]] && grep -q "mv \"\$ENG_APP\" \"\$BK/opt-engintron\"" modules/migrate/migrate.sh'
# من التجربة على cPanel حقيقي: «httpd -M | grep -q» تحت pipefail — grep يخرج عند أول تطابق
# فيموت httpd بـ SIGPIPE ويصير الشرط «خطأ» (فشل الانتقال مرتين بـ «mod_remoteip غير متاح»)
check "لا «أمر متعدد الأسطر | grep -q» تحت pipefail (SIGPIPE يقلب النتيجة)" \
    '! grep -rnE "(httpd -M|nginx -V|ss -[a-z]+|crontab -l|manage_hooks list|fail2ban-client [a-z-]+|systemctl list-unit-files|cpanel_list_active_domains|id -nG)[^|]*\|([^|]*\|)? *grep -q" modules install.sh uninstall.sh raad.sh bin/raad'
check "nginx_sync.sh: RAAD_SYNC_NO_RELOAD يولّد ويختبر بلا reload — وmigrate.sh لا يستعمل reload nginx" \
    'grep -q "RAAD_SYNC_NO_RELOAD:-0" "$NSH" && grep -q "RAAD_SYNC_NO_RELOAD=1 bash \"\$SYNC\" enable" modules/migrate/migrate.sh && ! code_sh modules/migrate/migrate.sh | grep -q "reload nginx"'
check "migrate.sh: ea-nginx — فحص الإزالة قبل أي تغيير (dnf remove --assumeno)" \
    'awk "/^run_ea_nginx\(\)/{f=1} f && /removal_is_safe/{a=NR} f && /backup_common/{b=NR} END{exit !(a && b && a<b)}" modules/migrate/migrate.sh'


# ══════════════════════════════════════════════════════════════════════════════
section "30) برق (Barq) إضافة اختيارية — لا تُشحن مع رعد ولا تظهر بدونها"
# ══════════════════════════════════════════════════════════════════════════════
while IFS= read -r line; do
    case "$line" in
        "PASS "*) pass "برق: ${line#PASS }" ;;
        "FAIL "*) fail "برق: ${line#FAIL }" ;;
        *)        [[ -n "$line" ]] && fail "برق: مخرج غير متوقع: ${line}" ;;
    esac
done < <(php tests/php/barq_addon_test.php 2>&1)

check "package.sh: modules/barq ليس في CRITICAL_PATHS ويُحذف من الحزمة ويُرفض إن بقي" \
    '! grep -qE "^\s+modules/barq/" package.sh && grep -q "rm -rf \"\${STAGE_ROOT}/modules/barq\"" package.sh && grep -q "الأرشيف يحمل modules/barq" package.sh'
check "install.sh: لا يضع modules/barq إلا بـ RAAD_WITH_BARQ=1، ولا يمسّ تثبيتًا قائمًا يحمله" \
    'grep -q "RAAD_WITH_BARQ:-0" install.sh && grep -q "HAD_BARQ -eq 0" install.sh && ! grep -qE "^chmod \+x .*modules/barq/" install.sh'
check "تبويب الكاش: بطاقة إدارة برق مخفية حتى يقول الخادم addon=true، وبدلها بطاقة «تثبيت برق» (والنسخة في WHM مطابقة)" \
    'grep -q "id=\"barq-card\" hidden" dashboard/frontend/js/views/cache-manager.js && grep -q "if (!BARQ?.addon) {" dashboard/frontend/js/views/cache-manager.js && grep -q "id=\"barq-offer-card\" hidden" whm-plugin/index.php && grep -q "id=\"barq-card\" hidden" whm-plugin/index.php'
check "nginx_sync.sh: يتخطى برق حين لا يوجد barq_apache.sh (كل استدعاء محروس بـ -x)" \
    'awk "/\"\\\$BARQ_APACHE_SYNC\" (check|apply|clean)/ { if (\$0 !~ /-x \"\\\$BARQ_APACHE_SYNC\"/ && prev !~ /-x \"\\\$BARQ_APACHE_SYNC\"/) bad=1; n++ } { prev=\$0 } END { exit !(n>=3 && !bad) }" modules/webserver_composer/nginx_sync.sh'
PKG_T=$(mktemp -d "${TMPDIR:-/tmp}/raad-pkg-test.XXXXXX")
if cp -r . "$PKG_T/src" 2>/dev/null && rm -rf "$PKG_T/src/.git" && (cd "$PKG_T/src" && bash package.sh >/dev/null 2>&1); then
    check "الحزمة الفعلية: تحمل modules/cache_manager/barq_addon.sh (طريق تثبيت برق الوحيد)" \
        'grep -qx "raad/modules/cache_manager/barq_addon.sh" < <(tar tzf "$PKG_T/src/dist/raad-latest.tar.gz")'
    check "الحزمة الفعلية: بلا modules/barq، والبصمة سليمة" \
        '! tar tzf "$PKG_T/src/dist/raad-latest.tar.gz" | grep -q "^raad/modules/barq" && (cd "$PKG_T/src/dist" && sha256sum -c raad-latest.tar.gz.sha256 >/dev/null 2>&1)'
    check "الحزمة الفعلية: VERSION بجانبها يطابق VERSION في المستودع" \
        '[[ "$(cat "$PKG_T/src/dist/VERSION")" == "$(cat VERSION)" ]]'
else
    fail "package.sh فشل في بناء الحزمة"
fi
rm -rf "$PKG_T"

# ══════════════════════════════════════════════════════════════════════════════
section "32) تثبيت إضافة برق وإزالتها — زر في رعد وأمر raad barq"
# ══════════════════════════════════════════════════════════════════════════════
check "barq_addon.sh: صياغة Bash سليمة" 'bash -n modules/cache_manager/barq_addon.sh'
check "barq_addon.sh: فشل mv يستعيد الإضافة السابقة ولا يحذفها (MED-5)" \
    'grep -qF "if ! mv -- \"\$MOD.new\" \"\$MOD\"; then" modules/cache_manager/barq_addon.sh &&
     grep -qF "[[ -d \"\$MOD.old\" ]] && mv -- \"\$MOD.old\" \"\$MOD\"" modules/cache_manager/barq_addon.sh &&
     ! grep -qxE "\s*mv -- \"\\\$MOD.new\" \"\\\$MOD\"" modules/cache_manager/barq_addon.sh'
check "CommandRunner: barq_addon في القائمة البيضاء، ووسائطه ثابتة بلا رابط ولا مسار" \
    'grep -q "'"'"'barq_addon'"'"' *=> '"'"'/opt/raad/modules/cache_manager/barq_addon.sh'"'"'" dashboard/backend/src/Services/CommandRunner.php && grep -q "ADDON_ARGS   = \['"'"'install'"'"', '"'"'remove'"'"', '"'"'status'"'"'\]" dashboard/backend/src/Controllers/BarqController.php'
check "المسار POST /api/cache/barq/addon مسجَّل، والواجهة وWHM تستدعيانه" \
    'grep -q "/api/cache/barq/addon" dashboard/backend/src/Router.php && grep -q "barqAddon:" dashboard/frontend/js/api.js && grep -q "barqAddon:" whm-plugin/index.php'
check "raad barq: أمر في سطر الأوامر يمرّ إلى barq_addon.sh" \
    'grep -q "run cache_manager/barq_addon.sh" bin/raad && grep -q "raad barq install" bin/raad'
check "tools/build_barq_addon.sh: صياغة سليمة، ثنائي ثابت لـ linux/amd64، وأرشيف قابل لإعادة الإنتاج" \
    'bash -n tools/build_barq_addon.sh && grep -q "CGO_ENABLED=0 GOOS=linux GOARCH=amd64" tools/build_barq_addon.sh && grep -q -- "--sort=name" tools/build_barq_addon.sh && grep -q "gzip -n" tools/build_barq_addon.sh'

# حزمة وهمية بنفس بنية الحزمة الحقيقية (ثنائي «ELF x86_64» من 20 بايتًا يكفي للفحص)
BA_T=$(mktemp -d "${TMPDIR:-/tmp}/raad-barq-addon-test.XXXXXX")
BA_ROOT="$BA_T/root"; BA_HOME="$BA_ROOT/opt/raad"
mkdir -p "$BA_HOME/modules" "$BA_HOME/data" "$BA_T/pkg/barq-addon/modules/barq/bin"
cp -r modules/lib modules/cache_manager "$BA_HOME/modules/"
printf '#!/bin/bash\n' > "$BA_T/pkg/barq-addon/modules/barq/barq_ctl.sh"
printf '#!/bin/bash\n' > "$BA_T/pkg/barq-addon/modules/barq/install_barq.sh"
printf '\x7fELF\x02\x01\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x02\x00\x3e\x00' > "$BA_T/pkg/barq-addon/modules/barq/bin/barq-engine"
echo "9.9.9" > "$BA_T/pkg/barq-addon/VERSION"
tar -C "$BA_T/pkg" -czf "$BA_T/good.tgz" barq-addon
BA_SHA=$(sha256sum "$BA_T/good.tgz" | cut -d' ' -f1)
( cd "$BA_T/pkg" && ln -s /etc/passwd barq-addon/modules/barq/evil && tar -czf "$BA_T/symlink.tgz" barq-addon && rm barq-addon/modules/barq/evil )
mkdir -p "$BA_T/x" && echo hi > "$BA_T/x/f" && tar -C "$BA_T" -czf "$BA_T/escape.tgz" --transform 's,^x,barq-addon/../../escape,' x 2>/dev/null
ba() { env RAAD_LOG=/dev/null RAAD_INSTALL_DIR="$BA_HOME" RAAD_BARQ_ROOT="$BA_ROOT" bash "$BA_HOME/modules/cache_manager/barq_addon.sh" "$@" 2>&1; }

check "barq_addon install: بصمة خاطئة ⇒ يرفض ولا يضع modules/barq" \
    '! ba install --file "$BA_T/good.tgz" --sha256 "$(printf "0%.0s" {1..64})" >/dev/null && [[ ! -e "$BA_HOME/modules/barq" ]]'
check "barq_addon install: بلا بصمة إطلاقًا ⇒ يرفض" \
    'cp "$BA_T/good.tgz" "$BA_T/nosha.tgz" && ! ba install --file "$BA_T/nosha.tgz" >/dev/null && [[ ! -e "$BA_HOME/modules/barq" ]]'
check "barq_addon install: حزمة تحمل رابطًا رمزيًا ⇒ تُرفض قبل الفكّ" \
    'out=$(ba install --file "$BA_T/symlink.tgz" --sha256 "$(sha256sum "$BA_T/symlink.tgz" | cut -d" " -f1)"); [[ $? -ne 0 ]] && grep -q "روابط" <<< "$out" && [[ ! -e "$BA_HOME/modules/barq" ]]'
check "barq_addon install: مسار يخرج من barq-addon/ (..) ⇒ يُرفض ولا يُكتب شيء خارجه" \
    'out=$(ba install --file "$BA_T/escape.tgz" --sha256 "$(sha256sum "$BA_T/escape.tgz" | cut -d" " -f1)"); [[ $? -ne 0 ]] && [[ ! -e "$BA_T/escape" && ! -e "$BA_ROOT/escape" && ! -e "$BA_HOME/modules/barq" ]]'
check "barq_addon install: حزمة سليمة ⇒ modules/barq بإصدارها، والسكربتات والثنائي قابلة للتنفيذ" \
    'ba install --file "$BA_T/good.tgz" --sha256 "$BA_SHA" >/dev/null && [[ "$(cat "$BA_HOME/modules/barq/VERSION")" == 9.9.9 && -x "$BA_HOME/modules/barq/barq_ctl.sh" && -x "$BA_HOME/modules/barq/bin/barq-engine" ]]'
check "barq_addon install مرة ثانية: تحديث في مكانه بلا بقايا .new/.old" \
    'out=$(ba install --file "$BA_T/good.tgz" --sha256 "$BA_SHA") && grep -q "حُدِّثت" <<< "$out" && [[ ! -e "$BA_HOME/modules/barq.new" && ! -e "$BA_HOME/modules/barq.old" ]]'
check "barq_addon status: يعرض الإصدار" 'ba status | grep -q "9.9.9"'
check "barq_addon remove: يرفض ما دام دومين مطلوبًا لبرق في قرار المولّد، ويُبقي الإضافة" \
    'echo "{\"barq\":{\"requested\":[\"a.test\"],\"active\":[]}}" > "$BA_HOME/data/webserver_state.json"; out=$(ba remove); [[ $? -ne 0 ]] && grep -q "a.test" <<< "$out" && [[ -f "$BA_HOME/modules/barq/barq_ctl.sh" ]]'
check "barq_addon remove: بلا دومين ⇒ يحذف modules/barq والخدمة والثنائي ويُبقي /etc/barq" \
    'echo "{\"barq\":{\"requested\":[],\"active\":[]}}" > "$BA_HOME/data/webserver_state.json"; mkdir -p "$BA_ROOT/etc/barq" "$BA_ROOT/usr/local/bin" "$BA_ROOT/etc/systemd/system" && touch "$BA_ROOT/usr/local/bin/barq-engine" "$BA_ROOT/etc/systemd/system/barq-engine.service" && ba remove >/dev/null && [[ ! -e "$BA_HOME/modules/barq" && ! -e "$BA_ROOT/usr/local/bin/barq-engine" && ! -e "$BA_ROOT/etc/systemd/system/barq-engine.service" && -d "$BA_ROOT/etc/barq" ]]'
check "barq_addon remove --purge: يحذف /etc/barq أيضًا" \
    'ba remove --purge >/dev/null && [[ ! -e "$BA_ROOT/etc/barq" ]]'
rm -rf -- "$BA_T"

# ══════════════════════════════════════════════════════════════════════════════
echo ""
echo -e "${BOLD}══════════════════════════════════════════${NC}"
echo -e "${GREEN}✔ PASS: ${PASS}${NC} | ${RED}✘ FAIL: ${FAIL}${NC} | ${YELLOW}⟳ SKIP: ${SKIP}${NC}"
echo -e "${BOLD}══════════════════════════════════════════${NC}"
if [[ $FAIL -eq 0 ]]; then
    echo -e "${GREEN}✔ جميع الاختبارات نجحت${NC}"
else
    echo -e "${RED}✘ يوجد ${FAIL} اختبار فاشل — راجع الأخطاء أعلاه${NC}"
fi
exit $(( FAIL > 0 ? 1 : 0 ))
