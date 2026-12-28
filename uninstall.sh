#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  Raad — uninstall.sh — إزالة رعد وإعادة السيرفر إلى إعداد cPanel الأصلي
#
#  الاستخدام (root):
#    bash /opt/raad/uninstall.sh              # يعرض الخطة ويطلب التأكيد
#    bash /opt/raad/uninstall.sh --dry-run    # يعرض ما سيحدث فقط، لا يغيّر شيئًا
#    bash /opt/raad/uninstall.sh --yes        # بلا سؤال (للأتمتة)
#    bash /opt/raad/uninstall.sh --purge      # + ملفات الضبط التي كتبها رعد + حذف /opt/raad
#
#  الترتيب مقصود: أولًا يعود Apache إلى 80/443 عبر سكربت نمط «Apache فقط» نفسه
#  (يتحقق من كل الدومينات ويتراجع عند الفشل). إن فشلت هذه الخطوة يتوقف كل شيء
#  ولا يُحذف أي ملف — سيرفر نصف مُزال أسوأ من سيرفر لم يُلمس.
#
#  ما لا يُلمس أبدًا: حزم Nginx وRedis نفسها (قد يستعملها غيرنا)، إعداد PHP-FPM
#  لأي دومين، ولا تُعاد تشغيل MySQL/MariaDB.
#
#  RAAD_TEST_ROOT: جذر وهمي للاختبارات فقط (tests/test_modules.sh) — الإنتاج: فارغ.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

ROOT="${RAAD_TEST_ROOT:-}"
INSTALL_DIR="${RAAD_INSTALL_DIR:-${ROOT}/opt/raad}"
TS="$(date +%Y%m%d-%H%M%S)"

YES=0; PURGE=0; DRY=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        -y|--yes)  YES=1 ;;
        --purge)   PURGE=1 ;;
        --dry-run) DRY=1 ;;
        -h|--help) sed -n '2,20p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "خيار غير معروف: $1 (استخدم --help)" >&2; exit 2 ;;
    esac
    shift
done

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; CYAN='\033[0;36m'; BOLD='\033[1m'; NC='\033[0m'
say()     { echo -e "${GREEN}[✔]${NC} $*"; }
warn()    { echo -e "${YELLOW}[⚠]${NC} $*"; }
err()     { echo -e "${RED}[✘]${NC} $*" >&2; }
section() { echo -e "\n${BOLD}${CYAN}══ $* ══${NC}"; }

# run <وصف> <أمر...>: ينفّذ أو يطبع فقط في --dry-run
run() {
    local what="$1"; shift
    if [[ $DRY -eq 1 ]]; then
        echo "    • ${what}"
        return 0
    fi
    "$@"
}

# rm_path <مسار>: حذف مسار إن وُجد (مع الطباعة في --dry-run)
rm_path() {
    local p
    for p in "$@"; do
        [[ -e "$p" || -L "$p" ]] || continue
        run "حذف ${p}" rm -rf -- "$p"
    done
}

if [[ -z "$ROOT" && $EUID -ne 0 ]]; then
    err "يجب تشغيل الإزالة بصلاحيات root"
    exit 1
fi

SYSTEMD_DIR="${ROOT}/etc/systemd/system"
CPANEL_BIN="${RAAD_CPANEL_BIN:-${ROOT}/usr/local/cpanel/bin}"
SCRIPTS_DIR="${RAAD_SCRIPTS_DIR:-${ROOT}/scripts}"
WHM_CGI_DIR="${ROOT}/usr/local/cpanel/whostmgr/docroot/cgi/raad"
WHM_ICON="${ROOT}/usr/local/cpanel/whostmgr/docroot/addon_plugins/raad.png"
APPCONFIG="${ROOT}/var/cpanel/apps/raad.conf"
NGINX_DIR="${RAAD_NGINX_DIR:-${ROOT}/etc/nginx}"
BARQ_BIN="${ROOT}/usr/local/bin/barq-engine"

PATTERN="$(cat "${INSTALL_DIR}/data/current_pattern" 2>/dev/null || true)"
PATTERN="${PATTERN//[[:space:]]/}"

# ── الخطة ─────────────────────────────────────────────────────────────────────
section "إزالة رعد (Raad)"
echo "  مجلد التثبيت:  ${INSTALL_DIR}"
echo "  النمط الحالي:  ${PATTERN:-غير معروف}"
if [[ -n "$PATTERN" && "$PATTERN" != "apache_only" ]]; then
    echo "  1) إعادة Apache إلى المنفذين 80/443 وإيقاف Nginx (مع فحص كل الدومينات)"
else
    echo "  1) الويب سيرفر لا يحتاج تغييرًا (Apache يخدم المواقع مباشرة)"
fi
echo "  2) إيقاف خدمات رعد ومحرك برق وإزالة مهام cron"
echo "  3) إلغاء تسجيل الإضافة من WHM"
if [[ $PURGE -eq 1 ]]; then
    echo "  4) حذف ملفات الضبط التي كتبها رعد (zz-raad-*) وحذف ${INSTALL_DIR} نهائيًا"
else
    echo "  4) نقل ${INSTALL_DIR} جانبًا (البيانات واللقطات تبقى للرجوع إليها)"
fi
echo

if [[ $DRY -eq 1 ]]; then
    warn "تشغيل تجريبي (--dry-run): لن يتغير شيء. الخطوات التفصيلية:"
elif [[ $YES -ne 1 ]]; then
    if [[ ! -t 0 ]]; then
        err "لا يوجد طرف تفاعلي للتأكيد — أعد التشغيل مع --yes إن كنت متأكدًا"
        exit 1
    fi
    read -r -p "اكتب yes للمتابعة: " answer
    [[ "$answer" == "yes" ]] || { warn "أُلغيت الإزالة — لم يتغير شيء"; exit 0; }
fi

# ── 1) الويب سيرفر: Apache يعود إلى 80/443 — بوابة كل ما بعدها ─────────────────
section "1) الويب سيرفر"
if [[ -n "$PATTERN" && "$PATTERN" != "apache_only" ]]; then
    APPLY="${INSTALL_DIR}/modules/webserver_composer/apply_pattern_apache_only.sh"
    if [[ ! -x "$APPLY" && ! -f "$APPLY" ]]; then
        err "لم يُعثر على ${APPLY} — لا يمكن إعادة Apache بأمان. توقفت الإزالة ولم يُحذف شيء."
        exit 1
    fi
    if [[ $DRY -eq 1 ]]; then
        echo "    • تشغيل ${APPLY}"
    elif ! bash "$APPLY"; then
        err "فشل إرجاع Apache إلى 80/443 — النمط السابق أُعيد كما كان."
        err "توقفت الإزالة ولم يُحذف أي ملف. راجع /var/log/raad.log ثم أعد المحاولة."
        exit 1
    fi
    say "Apache يخدم المواقع مباشرة على 80/443"
else
    say "لا تغيير مطلوب"
fi

# ── 2) الخدمات: برق، المراقبة، Elastic FPM، cron ───────────────────────────────
section "2) الخدمات والمهام المجدولة"
svc_remove() {
    local unit="$1"
    [[ -f "${SYSTEMD_DIR}/${unit}" ]] || return 0
    run "إيقاف وتعطيل ${unit}" systemctl disable --now "$unit" >/dev/null 2>&1 || true
    rm_path "${SYSTEMD_DIR}/${unit}"
    say "${unit} أُزيلت"
}
svc_remove raad-monitor.service
svc_remove raad-elastic-fpm.service
svc_remove barq-engine.service
svc_remove barq-store.service
svc_remove raad-purge.path
svc_remove raad-purge.service
rm_path "${ROOT}/var/spool/raad-purge"
if [[ -f "${ROOT}/etc/cagefs/cagefs.mp" ]] && grep -qx "/var/spool/raad-purge" "${ROOT}/etc/cagefs/cagefs.mp"; then
    run "إزالة طابور المسح من cagefs.mp" sed -i '\#^/var/spool/raad-purge$#d' "${ROOT}/etc/cagefs/cagefs.mp"
fi
# إضافة Raad Cache Helper التي نسخها «raad wp install» إلى المواقع (ملف واحد في mu-plugins)
if [[ -f "${ROOT}/etc/userdatadomains" ]]; then
    while IFS= read -r docroot; do
        mu="${ROOT}${docroot}/wp-content/mu-plugins/raad-cache-helper.php"
        if [[ -f "$mu" && ! -L "$mu" ]] && grep -q 'Raad Cache Helper' "$mu" 2>/dev/null; then rm_path "$mu"; fi
    done < <(awk -F'==' '{print $5}' "${ROOT}/etc/userdatadomains" | sort -u | grep '^/home[0-9]*/')
fi
# أداة سطر الأوامر: الرابط يشير إلى /opt/raad الذي يُنقل أو يُحذف أدناه
if [[ -L "${ROOT}/usr/local/bin/raad" ]]; then rm_path "${ROOT}/usr/local/bin/raad"; fi
[[ $DRY -eq 1 ]] || systemctl daemon-reload >/dev/null 2>&1 || true

[[ -f "${ROOT}/etc/logrotate.d/barq" ]] && rm_path "${ROOT}/etc/logrotate.d/barq"
# مراقبة chkservd واستثناء CSF اللذان أضافهما install_barq.sh
CHKSERV_CONF="${ROOT}/etc/chkserv.d/chkservd.conf"
if [[ -f "${ROOT}/etc/chkserv.d/barq-engine" ]]; then
    rm_path "${ROOT}/etc/chkserv.d/barq-engine"
    if [[ -f "$CHKSERV_CONF" ]]; then
        run "إزالة barq-engine من chkservd.conf" sed -i '/^barq-engine:/d' "$CHKSERV_CONF"
    fi
    if [[ -x "${SCRIPTS_DIR}/restartsrv_chkservd" ]]; then
        run "إعادة تحميل chkservd" "${SCRIPTS_DIR}/restartsrv_chkservd" >/dev/null 2>&1 || true
    fi
fi
CSF_PIGNORE="${ROOT}/etc/csf/csf.pignore"
if [[ -f "$CSF_PIGNORE" ]] && grep -qx "exe:/usr/local/bin/barq-engine" "$CSF_PIGNORE"; then
    run "إزالة استثناء برق من csf.pignore" sed -i -e '\#^exe:/usr/local/bin/barq-engine$#d' -e '\#^user:barq$#d' "$CSF_PIGNORE"
fi

# cron: ملفات /etc/cron.d الخاصة برعد + أسطر crontab الخاصة بـ root التي تشير إلى /opt/raad/
for f in "${ROOT}"/etc/cron.d/raad-*; do
    rm_path "$f"
done
if command -v crontab >/dev/null 2>&1 && crontab -l 2>/dev/null | grep '/opt/raad/' >/dev/null; then
    if [[ $DRY -eq 1 ]]; then
        echo "    • إزالة أسطر crontab التي تشير إلى /opt/raad/"
    else
        crontab -l 2>/dev/null | grep -v '/opt/raad/' | crontab - || warn "تعذّر تعديل crontab — احذف أسطر /opt/raad/ يدويًا"
    fi
fi
# Hooks cPanel التي سجّلها نمط Nginx + Apache (nginx_sync.sh enable)
HOOK_SYNC="${INSTALL_DIR}/modules/webserver_composer/nginx_sync.sh"
if [[ -z "$ROOT" && -x "$HOOK_SYNC" && -x /usr/local/cpanel/bin/manage_hooks ]] \
   && /usr/local/cpanel/bin/manage_hooks list 2>/dev/null | grep -F "webserver_composer/cpanel_hook.sh" >/dev/null; then
    run "إزالة Hooks cPanel الخاصة برعد" bash -c '"$0" hooks_off >/dev/null 2>&1' "$HOOK_SYNC" || warn "تعذّرت إزالة Hooks cPanel — راجع: manage_hooks list"
fi
say "الخدمات والمهام المجدولة أُزيلت"

# ── 3) إضافة WHM ──────────────────────────────────────────────────────────────
section "3) إضافة WHM"
if [[ -x "${CPANEL_BIN}/unregister_appconfig" ]]; then
    run "unregister_appconfig raad" "${CPANEL_BIN}/unregister_appconfig" raad >/dev/null 2>&1 || true
fi
rm_path "$WHM_CGI_DIR" "$WHM_ICON" "$APPCONFIG"
say "الإضافة أُزيلت من WHM"

# ── 4) ملفات الضبط والبيانات ──────────────────────────────────────────────────
section "4) الملفات"
if [[ $PURGE -eq 1 ]]; then
    # ملفات تحمل اسم رعد فقط — لا نلمس ملفًا مشتركًا بين أدوات أخرى
    # وسطرنا في my.cnf قبل حذف ملفه: MySQL 8 يشتكي من !include لملف مفقود
    if [[ $DRY -eq 0 ]] && grep -qxF '!include /etc/my.cnf.d/zz-raad-mysql.cnf' "${ROOT}/etc/my.cnf" 2>/dev/null; then
        sed -i -e '/^# Raad: يُقرأ أخيراً/d' -e '\#^!include /etc/my\.cnf\.d/zz-raad-mysql\.cnf$#d' "${ROOT}/etc/my.cnf"
    fi
    # سجل البطء الذي شغّله رعد يُطفأ مع حذف تدويره (إلا إن شغّله صاحب السيرفر في my.cnf)
    SLOW_ROTATE="${ROOT}/etc/logrotate.d/raad-mysql-slow"
    if [[ -f "$SLOW_ROTATE" ]]; then
        if [[ $DRY -eq 0 && -z "$ROOT" ]] && ! grep -rqiE '^[[:space:]]*slow[_-]query[_-]log[[:space:]]*(=|$)' /etc/my.cnf /etc/my.cnf.d --exclude=zz-raad-mysql.cnf 2>/dev/null; then
            mysql -e "SET GLOBAL slow_query_log = 0" >/dev/null 2>&1 || warn "سجل الاستعلامات البطيئة: أطفئه يدويًا (SET GLOBAL slow_query_log = 0)"
        fi
        rm_path "$SLOW_ROTATE"
    fi
    rm_path "${ROOT}/etc/my.cnf.d/zz-raad-mysql.cnf"
    for f in "${ROOT}"/opt/cpanel/ea-php*/root/etc/php.d/zz-raad-*.ini; do rm_path "$f"; done
    F2B_CHANGED=0
    for f in "${ROOT}/etc/fail2ban/jail.d/raad.conf" "${ROOT}"/etc/fail2ban/filter.d/raad-*.conf; do
        [[ -e "$f" ]] && F2B_CHANGED=1
        rm_path "$f"
    done
    if [[ $F2B_CHANGED -eq 1 && $DRY -eq 0 ]] && systemctl is-active --quiet fail2ban 2>/dev/null; then
        systemctl reload fail2ban >/dev/null 2>&1 || warn "fail2ban: أعد تحميله يدويًا"
    fi
    if [[ -f "${SYSTEMD_DIR}/varnish.service.d/raad-port.conf" ]]; then
        rm_path "${SYSTEMD_DIR}/varnish.service.d/raad-port.conf"
        [[ $DRY -eq 1 ]] || systemctl daemon-reload >/dev/null 2>&1 || true
    fi
    # Nginx متوقف بعد الخطوة 1 — ملفات رعد فيه لم يعد لها مستخدم. استثناء: Nginx يديره
    # غيرنا (Engintron مثلًا) ورعد كتب فيه خريطة البوتات فقط → نعيد تحميله بعد فحص الإعداد
    rm_path "${NGINX_DIR}/raad" "${NGINX_DIR}"/conf.d/raad-*.conf
    if [[ $DRY -eq 0 && -z "$ROOT" ]] && systemctl is-active --quiet nginx 2>/dev/null; then
        if nginx -t >/dev/null 2>&1; then
            systemctl reload nginx >/dev/null 2>&1 || warn "Nginx: أعد تحميله يدويًا"
        else
            warn "Nginx يعمل لكن «nginx -t» يفشل بعد حذف ملفات رعد — راجع /etc/nginx قبل أي إعادة تحميل"
        fi
    fi
    rm_path "${ROOT}/etc/ssl/raad" "${ROOT}"/var/cache/nginx/raad* "${ROOT}/var/lib/raad"
    # إعداد mod_remoteip الذي كتبه رعد: Apache يخدم مباشرة الآن ولا وسيط أمامه
    REMOTEIP_CONF="${ROOT}/etc/apache2/conf.d/raad-remoteip.conf"
    if [[ -f "$REMOTEIP_CONF" ]]; then
        rm_path "$REMOTEIP_CONF"
        if [[ $DRY -eq 0 && -z "$ROOT" && -x "${SCRIPTS_DIR}/restartsrv_httpd" ]] && /usr/sbin/httpd -t >/dev/null 2>&1; then
            "${SCRIPTS_DIR}/restartsrv_httpd" --graceful >/dev/null 2>&1 || warn "Apache: أعد تحميله يدويًا (restartsrv_httpd --graceful)"
        fi
    fi
    rm_path "$BARQ_BIN" "${ROOT}/etc/barq" "${ROOT}/var/cache/barq" "${ROOT}/var/log/barq" \
        "${ROOT}/var/lib/barq-store" "${ROOT}/run/barq-front"
    if [[ -z "$ROOT" ]] && id -u barq >/dev/null 2>&1; then
        run "حذف المستخدم barq" userdel barq >/dev/null 2>&1 || true
    fi
    # ضبط النواة (تبويب الصيانة): نعيد القيم الأصلية من اللقطات قبل حذف الملف
    if [[ -f "${ROOT}/etc/sysctl.d/90-raad.conf" ]]; then
        if [[ $DRY -eq 0 && -z "$ROOT" && -f "${INSTALL_DIR}/modules/maintenance/sysctl_tune.sh" ]]; then
            RAAD_LOG=/dev/null bash "${INSTALL_DIR}/modules/maintenance/sysctl_tune.sh" revert >/dev/null 2>&1 \
                || warn "sysctl: تعذّرت إعادة القيم الأصلية — تعود بعد إعادة الإقلاع"
        fi
        rm_path "${ROOT}/etc/sysctl.d/90-raad.conf"
    fi
    rm_path "${ROOT}"/var/log/raad*.log
    rm_path "$INSTALL_DIR"
    say "ملفات رعد حُذفت نهائيًا"
    warn "إعداد MySQL/MariaDB الأصلي يسري عند إعادة تشغيلها التالية (رعد لا يعيد تشغيلها)."
    warn "إعداد PHP الأصلي يسري عند إعادة تحميل PHP-FPM/Apache التالية."
else
    if [[ -d "$INSTALL_DIR" ]]; then
        run "نقل ${INSTALL_DIR} إلى ${INSTALL_DIR}.uninstalled-${TS}" mv "$INSTALL_DIR" "${INSTALL_DIR}.uninstalled-${TS}"
        say "البيانات واللقطات محفوظة في ${INSTALL_DIR}.uninstalled-${TS}"
    fi
    LEFT=()
    [[ -e "${ROOT}/etc/logrotate.d/raad-mysql-slow" ]] && LEFT+=("${ROOT}/etc/logrotate.d/raad-mysql-slow")
    [[ -e "${ROOT}/etc/my.cnf.d/zz-raad-mysql.cnf" ]] && LEFT+=("${ROOT}/etc/my.cnf.d/zz-raad-mysql.cnf")
    for f in "${ROOT}"/opt/cpanel/ea-php*/root/etc/php.d/zz-raad-*.ini "${ROOT}/etc/fail2ban/jail.d/raad.conf" "${ROOT}/etc/sysctl.d/90-raad.conf"; do
        [[ -e "$f" ]] && LEFT+=("$f")
    done
    if [[ ${#LEFT[@]} -gt 0 ]]; then
        warn "ملفات الضبط التالية باقية وسارية (لحذفها: --purge):"
        printf '        · %s\n' "${LEFT[@]}"
    fi
fi

echo
warn "تغييرات رعد داخل ملفات مشتركة (قواعد ModSecurity، disable_functions، pools PHP-FPM لكل دومين،"
warn "wp-config.php) لا تُعكس تلقائيًا. للتراجع عنها استخدم «تراجع» من سجل التغييرات في رعد قبل الإزالة."
section "اكتملت الإزالة"
[[ $DRY -eq 1 ]] && warn "تشغيل تجريبي — لم يتغير أي شيء"
exit 0
