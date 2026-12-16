#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/monitoring_agent/service_ctl.sh — التحكم بخدمات السيرفر من صفحة «الحالة»
#
#  الاستخدام: service_ctl.sh <service> <action>
#
#    nginx      reload | restart | force-restart
#    httpd | php-fpm | mysql | redis | memcached | exim | dovecot | named
#    cpanel | lfd | fail2ban | crond                         restart
#    web        restart  — Apache + PHP-FPM ثم Nginx إن كان يعمل (Engintron: res)
#    all        restart  — Cron, LFD, MySQL, PHP-FPM, Apache, Nginx (Engintron: resall)
#
#  القواعد:
#  - الوسائط تُفحص بقائمة ثابتة (case) — أي قيمة أخرى → خروج 2 مع رسالة
#  - نفضّل /scripts/restartsrv_* الخاصة بـ cPanel إن وُجدت، وإلا systemctl
#  - لا نلمس خدمة غير مثبتة أبدًا (تُطبع «غير مثبت»)
#  - Nginx: nginx -t قبل أي reload/restart — إعداد معطوب = إلغاء العملية والخدمة الحالية تبقى
#  - رموز الخروج: 0 نجاح · 1 فشل (أو غير مثبت) · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

# نفس قفل nginx_sync.sh — لا نعيد تشغيل Nginx أثناء توليد إعداده
NGINX_LOCK_FILE="${RAAD_NGINX_LOCK:-/run/raad-nginx.lock}"
# أقصى مدة لأي أمر إعادة تشغيل (MySQL الكبيرة قد تأخذ وقتًا)
RESTART_TIMEOUT=180

usage() {
    local msg="${1:-}"
    [[ -n "$msg" ]] && echo "✘ ${msg}" >&2
    cat >&2 <<'EOF'
الاستخدام: service_ctl.sh <service> <action>
  nginx      reload | restart | force-restart
  httpd | php-fpm | mysql | redis | memcached | exim | dovecot | named
  cpanel | lfd | fail2ban | crond | web | all     restart
EOF
    exit 2
}

# ── التحقق الصارم من الوسائط (قبل أي شيء آخر) ─────────────────────────────
[[ $# -eq 2 ]] || usage "عدد الوسائط غير صحيح (المطلوب: خدمة وعملية)"
SERVICE="$1"
ACTION="$2"

case "$SERVICE" in
    nginx)
        case "$ACTION" in
            reload|restart|force-restart) ;;
            *) usage "عملية غير مدعومة لـ nginx: ${ACTION}" ;;
        esac
        ;;
    httpd|php-fpm|mysql|redis|memcached|exim|dovecot|named|cpanel|lfd|fail2ban|crond|web|all)
        case "$ACTION" in
            restart) ;;
            *) usage "عملية غير مدعومة لـ ${SERVICE}: ${ACTION}" ;;
        esac
        ;;
    *)
        usage "خدمة غير معروفة: ${SERVICE}"
        ;;
esac

require_root

# ── مخرجات مقروءة للواجهة + سجل raad.log ──────────────────────────────────
say() {
    echo "$*"
    echo "[INFO]  $(date -Is) service_ctl: $*" >> "$RAAD_LOG" 2>/dev/null || true
}
ok() { say "✔ $*"; }
bad() {
    echo "✘ $*"
    echo "[ERROR] $(date -Is) service_ctl: $*" >> "$RAAD_LOG" 2>/dev/null || true
}
title() {
    echo ""
    echo "══ $* ══"
}

# ── أدوات systemd ─────────────────────────────────────────────────────────
# الوحدة معروفة لـ systemd (ملف وحدة موجود)
unit_exists() {
    local state
    state=$(timeout 5 systemctl show -p LoadState --value "$1" 2>/dev/null || true)
    [[ "$state" == "loaded" ]]
}

unit_active() {
    systemctl is-active --quiet "$1" 2>/dev/null
}

# انتظار حتى تصبح الوحدة active (حتى ~10 ثوانٍ) — بعض الخدمات تمرّ بـ activating
wait_active() {
    local unit="$1" i
    for i in $(seq 1 20); do
        unit_active "$unit" && return 0
        [[ $i -lt 20 ]] && sleep 0.5
    done
    return 1
}

# يطبع حالة الوحدة النهائية ويعيد 0 إن كانت تعمل
report_unit() {
    local label="$1" unit="$2"
    if wait_active "$unit"; then
        ok "${label}: يعمل الآن (${unit})"
        return 0
    fi
    local state
    state=$(systemctl is-active "$unit" 2>/dev/null || true)
    bad "${label}: لم يعمل بعد إعادة التشغيل (الحالة: ${state:-unknown})"
    timeout 5 systemctl status "$unit" --no-pager -n 8 2>&1 | tail -n 12 || true
    return 1
}

# إعادة تشغيل عبر سكربت cPanel إن وُجد وإلا systemctl
# $1 اسم سكربت restartsrv (بدون المسار، أو فارغ)  $2 وحدة systemd
restart_via() {
    local srv="$1" unit="$2" out rc=0
    if [[ -n "$srv" && -x "/scripts/${srv}" ]]; then
        say "→ /scripts/${srv}"
        # 9>&- : لا نورّث قفل Nginx لعمليات الخدمة طويلة العمر
        out=$(timeout "$RESTART_TIMEOUT" "/scripts/${srv}" 2>&1 9>&-) || rc=$?
    else
        say "→ systemctl restart ${unit}"
        out=$(timeout "$RESTART_TIMEOUT" systemctl restart "$unit" 2>&1 9>&-) || rc=$?
    fi
    [[ -n "$out" ]] && echo "$out" | tail -n 15
    if [[ $rc -eq 124 ]]; then
        bad "انتهت المهلة (${RESTART_TIMEOUT} ثانية)"
    fi
    return $rc
}

# ── خدمة عامة: وحدة واحدة ─────────────────────────────────────────────────
# $1 التسمية  $2 سكربت restartsrv (أو "")  $3.. وحدات مرشّحة (أول موجودة تُستخدم)
restart_simple() {
    local label="$1" srv="$2"; shift 2
    local unit="" u
    for u in "$@"; do
        if unit_exists "$u"; then unit="$u"; break; fi
    done
    title "إعادة تشغيل ${label}"
    if [[ -z "$unit" ]]; then
        say "– ${label}: غير مثبت — لم يُلمس"
        return 3
    fi
    local rc=0
    restart_via "$srv" "$unit" || rc=$?
    # حتى إن أعاد السكربت رمزًا غير صفري نتحقق من الحالة الفعلية
    report_unit "$label" "$unit" || return 1
    [[ $rc -eq 0 ]] || say "(تنبيه: أمر إعادة التشغيل أعاد الرمز ${rc} لكن الخدمة تعمل)"
    return 0
}

# ── PHP-FPM (كل إصدارات ea-php) ────────────────────────────────────────────
php_fpm_units() {
    local dir name
    for dir in /opt/cpanel/ea-php*/; do
        [[ -d "$dir" ]] || continue
        name=$(basename "$dir")
        [[ "$name" =~ ^ea-php[0-9]{2,3}$ ]] || continue
        unit_exists "${name}-php-fpm" && echo "${name}-php-fpm"
    done
    return 0
}

restart_php_fpm() {
    title "إعادة تشغيل PHP-FPM"
    local units rc=0 u failed=0
    mapfile -t units < <(php_fpm_units)
    if [[ ${#units[@]} -eq 0 ]]; then
        say "– PHP-FPM: غير مثبت (لا توجد وحدات ea-php*-php-fpm) — لم يُلمس"
        return 3
    fi
    if [[ -x /scripts/restartsrv_apache_php_fpm ]]; then
        restart_via restartsrv_apache_php_fpm "" || rc=$?
    else
        for u in "${units[@]}"; do
            # إصدار غير مفعّل ولا يعمل (بلا مجمعات) يفشل عند التشغيل — لا نلمسه
            if ! systemctl is-enabled --quiet "$u" 2>/dev/null && ! unit_active "$u"; then
                continue
            fi
            restart_via "" "$u" || rc=$?
        done
    fi
    for u in "${units[@]}"; do
        # الوحدات غير المفعّلة (disabled) لإصدار لا يستخدمه أي موقع لا تُعدّ فشلًا
        if ! systemctl is-enabled --quiet "$u" 2>/dev/null && ! unit_active "$u"; then
            say "– ${u}: غير مفعّل (لا يستخدمه أي موقع)"
            continue
        fi
        report_unit "PHP-FPM" "$u" || failed=1
    done
    [[ $failed -eq 0 ]] || return 1
    [[ $rc -eq 0 ]] || say "(تنبيه: أمر إعادة التشغيل أعاد الرمز ${rc})"
    return 0
}

# ── Nginx ─────────────────────────────────────────────────────────────────
nginx_installed() {
    command -v nginx &>/dev/null && unit_exists nginx
}

nginx_configtest() {
    local out rc=0
    say "→ nginx -t"
    out=$(timeout 10 nginx -t 2>&1) || rc=$?
    echo "$out"
    if [[ $rc -ne 0 ]]; then
        bad "فحص إعداد Nginx فشل — أُلغيت العملية (Nginx الحالي لم يُلمس)"
        return 1
    fi
    return 0
}

# تنفيذ دالة Nginx تحت قفل nginx_sync (ننتظر حتى 30 ثانية)
with_nginx_lock() {
    (
        if ! flock -w 30 9; then
            bad "مزامنة Nginx أخرى جارية — حاول بعد قليل"
            exit 1
        fi
        "$@"
    ) 9>"$NGINX_LOCK_FILE"
}

nginx_reload() {
    title "إعادة تحميل Nginx"
    nginx_installed || { say "– Nginx: غير مثبت — لم يُلمس"; return 3; }
    nginx_configtest || return 1
    if ! unit_active nginx; then
        bad "Nginx متوقف — إعادة التحميل تتطلب خدمة تعمل؛ استخدم «إعادة التشغيل»"
        return 1
    fi
    say "→ systemctl reload nginx"
    if ! timeout 30 systemctl reload nginx 2>&1; then
        bad "فشلت إعادة تحميل Nginx"
        return 1
    fi
    report_unit "Nginx" nginx
}

nginx_restart() {
    title "إعادة تشغيل Nginx"
    nginx_installed || { say "– Nginx: غير مثبت — لم يُلمس"; return 3; }
    nginx_configtest || return 1
    restart_via "" nginx || true
    report_unit "Nginx" nginx
}

# مثل Engintron «res force»: قتل عمليات Nginx العالقة ثم التشغيل من جديد
nginx_force_restart() {
    title "إعادة تشغيل Nginx إجباريًا"
    nginx_installed || { say "– Nginx: غير مثبت — لم يُلمس"; return 3; }
    nginx_configtest || return 1
    say "→ systemctl stop nginx"
    timeout 30 systemctl stop nginx 2>&1 || true
    local i
    for i in 1 2 3; do
        pgrep -x nginx >/dev/null 2>&1 || break
        say "→ إنهاء عمليات Nginx المتبقية (محاولة ${i})"
        pkill -TERM -x nginx 2>/dev/null || true
        sleep 1
        pkill -KILL -x nginx 2>/dev/null || true
        sleep 1
    done
    if pgrep -x nginx >/dev/null 2>&1; then
        bad "ما زالت هناك عمليات Nginx لم تُنهَ: $(pgrep -x nginx | tr '\n' ' ')"
    fi
    systemctl reset-failed nginx 2>/dev/null || true
    say "→ systemctl start nginx"
    timeout 60 systemctl start nginx 2>&1 9>&- || true
    report_unit "Nginx" nginx
}

# ── named / PowerDNS ──────────────────────────────────────────────────────
restart_dns() {
    if unit_exists named; then
        restart_simple "BIND (named)" restartsrv_named named
    elif unit_exists pdns; then
        restart_simple "PowerDNS" restartsrv_pdns pdns
    else
        title "إعادة تشغيل DNS"
        say "– DNS (named/pdns): غير مثبت — لم يُلمس"
        return 3
    fi
}

# ── cPanel (cpsrvd) ──────────────────────────────────────────────────────
# هذا الطلب نفسه يُخدَم عبر cpsrvd — إعادة تشغيله متزامنًا تقطع الاستجابة،
# لذا نجدولها في الخلفية بعد ثانيتين ونعيد النتيجة فورًا
restart_cpanel() {
    title "إعادة تشغيل cPanel (cpsrvd)"
    if [[ ! -x /scripts/restartsrv_cpsrvd ]] && ! unit_exists cpanel; then
        say "– cPanel: غير مثبت — لم يُلمس"
        return 3
    fi
    local cmd="systemctl restart cpanel"
    [[ -x /scripts/restartsrv_cpsrvd ]] && cmd="/scripts/restartsrv_cpsrvd"
    say "→ ${cmd} (في الخلفية بعد ثانيتين)"
    setsid bash -c "sleep 2; timeout ${RESTART_TIMEOUT} ${cmd} >/dev/null 2>&1" </dev/null >/dev/null 2>&1 9>&- &
    ok "جُدولت إعادة تشغيل cPanel — قد تنقطع الصفحة لثوانٍ ثم تعود"
    return 0
}

# ── التجميعات (Engintron res / resall) ─────────────────────────────────────
FAILED=()
# يشغّل خطوة ضمن مجموعة: 3 = غير مثبت (يُتجاوز بلا فشل)
step() {
    local name="$1"; shift
    local rc=0
    "$@" || rc=$?
    if [[ $rc -ne 0 && $rc -ne 3 ]]; then
        FAILED+=("$name")
    fi
    return 0
}

restart_web() {
    say "=== إعادة تشغيل Apache و Nginx ==="
    step "PHP-FPM" restart_php_fpm
    step "Apache"  restart_simple "Apache (httpd)" restartsrv_httpd httpd
    if nginx_installed && unit_active nginx; then
        step "Nginx" with_nginx_lock nginx_restart
    else
        title "Nginx"
        say "– Nginx: لا يعمل أو غير مثبت — لم يُلمس"
    fi
}

restart_all() {
    say "=== إعادة تشغيل الخدمات الأساسية ==="
    step "Cron"    restart_simple "Cron (crond)" restartsrv_crond crond
    if unit_exists lfd; then
        step "LFD" restart_simple "LFD (CSF)" "" lfd
    else
        title "LFD"
        say "– LFD: غير مثبت — تُجووز"
    fi
    step "MySQL"   restart_simple "MySQL / MariaDB" restartsrv_mysql mysqld mariadb mysql
    step "PHP-FPM" restart_php_fpm
    step "Apache"  restart_simple "Apache (httpd)" restartsrv_httpd httpd
    if nginx_installed && unit_active nginx; then
        step "Nginx" with_nginx_lock nginx_restart
    else
        title "Nginx"
        say "– Nginx: لا يعمل أو غير مثبت — لم يُلمس"
    fi
}

# ── التنفيذ ────────────────────────────────────────────────────────────────
say "Raad — ${SERVICE} ${ACTION} — $(date '+%Y-%m-%d %H:%M:%S')"
RC=0
case "$SERVICE" in
    nginx)
        case "$ACTION" in
            reload)        with_nginx_lock nginx_reload || RC=$? ;;
            restart)       with_nginx_lock nginx_restart || RC=$? ;;
            force-restart) with_nginx_lock nginx_force_restart || RC=$? ;;
        esac
        ;;
    httpd)     restart_simple "Apache (httpd)" restartsrv_httpd httpd || RC=$? ;;
    php-fpm)   restart_php_fpm || RC=$? ;;
    mysql)     restart_simple "MySQL / MariaDB" restartsrv_mysql mysqld mariadb mysql || RC=$? ;;
    redis)     restart_simple "Redis / Valkey" restartsrv_redis redis redis-server valkey || RC=$? ;;
    memcached) restart_simple "Memcached" "" memcached || RC=$? ;;
    exim)      restart_simple "Exim" restartsrv_exim exim || RC=$? ;;
    dovecot)   restart_simple "Dovecot" restartsrv_dovecot dovecot || RC=$? ;;
    named)     restart_dns || RC=$? ;;
    cpanel)    restart_cpanel || RC=$? ;;
    lfd)       restart_simple "LFD (CSF)" "" lfd || RC=$? ;;
    fail2ban)  restart_simple "Fail2ban" "" fail2ban || RC=$? ;;
    crond)     restart_simple "Cron (crond)" restartsrv_crond crond || RC=$? ;;
    web)       restart_web ;;
    all)       restart_all ;;
esac

echo ""
if [[ "$SERVICE" == "web" || "$SERVICE" == "all" ]]; then
    if [[ ${#FAILED[@]} -gt 0 ]]; then
        bad "انتهت العملية مع أخطاء في: ${FAILED[*]}"
        exit 1
    fi
    ok "اكتملت العملية"
    exit 0
fi

case "$RC" in
    0) ok "اكتملت العملية" ;;
    3) bad "الخدمة غير مثبتة على هذا السيرفر"; exit 1 ;;
    *) bad "فشلت العملية"; exit 1 ;;
esac
