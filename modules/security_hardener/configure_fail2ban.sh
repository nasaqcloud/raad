#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/configure_fail2ban.sh
#  تثبيت وضبط Fail2Ban مع قواعد حماية WordPress و SSH وcPanel
#  الاستخدام: configure_fail2ban.sh [--strict]
#             --strict: حظر أسرع وأطول (بيئات إنتاج عالية الخطورة)
#
#  C3 FIX: الملف لم يكن موجوداً
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

STRICT=0
[[ "${1:-}" == "--strict" ]] && STRICT=1

log_section "إعداد Fail2Ban — الوضع: $( [[ $STRICT -eq 1 ]] && echo 'strict' || echo 'standard' )"

# ── تحديد معاملات الحظر ────────────────────────────────────────────────────
if [[ $STRICT -eq 1 ]]; then
    BAN_TIME="86400"    # 24 ساعة
    FIND_TIME="600"     # 10 دقائق
    MAX_RETRY="3"
    WP_MAX_RETRY="3"
else
    BAN_TIME="3600"     # ساعة واحدة
    FIND_TIME="900"     # 15 دقيقة
    MAX_RETRY="5"
    WP_MAX_RETRY="5"
fi

# ── تثبيت Fail2Ban ─────────────────────────────────────────────────────────
if ! command -v fail2ban-client &>/dev/null; then
    log_info "تثبيت Fail2Ban..."
    if command -v dnf &>/dev/null; then
        dnf install -y epel-release 2>/dev/null || true
        dnf install -y fail2ban 2>/dev/null || {
            log_error "فشل تثبيت Fail2Ban عبر dnf"
            exit 1
        }
    elif command -v yum &>/dev/null; then
        yum install -y epel-release 2>/dev/null || true
        yum install -y fail2ban 2>/dev/null || {
            log_error "فشل تثبيت Fail2Ban عبر yum"
            exit 1
        }
    else
        log_error "مدير حزم غير مدعوم"
        exit 1
    fi
    log_info "Fail2Ban مثبَّت ✔"
else
    log_info "Fail2Ban مثبَّت مسبقاً"
fi

# ── إنشاء مجلد الإعداد ─────────────────────────────────────────────────────
mkdir -p /etc/fail2ban/filter.d /etc/fail2ban/jail.d

JAIL_FILE="/etc/fail2ban/jail.d/raad.conf"
FILTER_WP="/etc/fail2ban/filter.d/raad-wp-login.conf"
FILTER_XMLRPC="/etc/fail2ban/filter.d/raad-xmlrpc.conf"
FILTER_CPANEL="/etc/fail2ban/filter.d/raad-cpanel.conf"
for f in "$JAIL_FILE" "$FILTER_WP" "$FILTER_XMLRPC" "$FILTER_CPANEL"; do
    track_file "$f" || { log_error "فشل النسخ الاحتياطي لـ $f"; exit 1; }
done

# ── Filter: WordPress Login Brute Force ───────────────────────────────────
# محاولة فاشلة = POST لـ wp-login.php يعيد 200 (النموذج مع خطأ)؛ الدخول الناجح 302.
# الصيغتان: combined في Apache/Nginx العادي (IP - user [date] "POST /path ...") وصيغة
# raad في nginx_sync.php (IP - [date] "POST https://host/path ...") — القديم كان يطابق 0% منها.
# ملاحظة: admin-ajax.php أُزيل — heartbeat ووردبريس يرسل POST كل 15-60 ثانية
# لكل مستخدم مسجّل، فكان المشرفون أنفسهم يُحظرون
cat > "$FILTER_WP" <<'FILTER'
# Raad — WordPress Login Brute Force Filter
[Definition]
failregex = ^<HOST> (?:\S+ ){1,2}\[[^\]]*\] "POST (?:https?://[^/" ]+)?/wp-login\.php[^"]*" 200
ignoreregex =
FILTER

# ── Filter: XML-RPC Abuse ─────────────────────────────────────────────────
cat > "$FILTER_XMLRPC" <<'FILTER'
# Raad — WordPress XML-RPC Abuse Filter
[Definition]
failregex = ^<HOST> (?:\S+ ){1,2}\[[^\]]*\] "POST (?:https?://[^/" ]+)?/xmlrpc\.php[^"]*" (200|403|405)
ignoreregex =
FILTER

# ── Filter: cPanel/WHM/Webmail Login ──────────────────────────────────────
# صيغة /usr/local/cpanel/logs/login_log الفعلية:
# [2024-01-01 12:00:00 +0000] info [cpaneld] 203.0.113.5 - user "POST /login/?login_only=1 HTTP/1.1" FAILED LOGIN cpaneld: ...
cat > "$FILTER_CPANEL" <<'FILTER'
# Raad — cPanel Login Filter
[Definition]
# (fail2ban يقتطع نص التاريخ من السطر قبل المطابقة — لذا لا نُثبّت على بداية السطر)
failregex = \[\w+\] <HOST> - \S+ "[^"]*" FAILED LOGIN
ignoreregex =
FILTER

# ── اكتشاف مسارات السجلات الموجودة فعلاً ─────────────────────────────────
# fail2ban يرفض الإقلاع كلياً (ويُسقط معه jail الـ sshd) إن أشار jail مُفعَّل لسجل غير موجود
# fail2ban: القيم متعددة الأسطر تتطلب سطراً جديداً + مسافة بادئة (لا "\n" حرفية)
NGINX_LOGS=""
declare -A SEEN_LOGS=()
for vhost_log in /var/log/nginx/access.log /var/log/nginx/*access*.log; do
    [[ -f "$vhost_log" && -z "${SEEN_LOGS[$vhost_log]:-}" ]] || continue
    SEEN_LOGS[$vhost_log]=1
    if [[ -z "$NGINX_LOGS" ]]; then
        NGINX_LOGS="$vhost_log"
    else
        NGINX_LOGS="${NGINX_LOGS}"$'\n'"           ${vhost_log}"
    fi
done

WP_JAILS_ENABLED="true"
if [[ -z "$NGINX_LOGS" ]]; then
    WP_JAILS_ENABLED="false"
    NGINX_LOGS="/var/log/nginx/access.log"
    log_warn "لا توجد سجلات Nginx بعد — jails ووردبريس (raad-wp-login, raad-xmlrpc) مُعطَّلة حتى تفعيل نمط Nginx"
fi

# سجل أخطاء Apache في cPanel/EA4 (ليس مسار التوزيعة /var/log/httpd)
APACHE_ERROR_LOG=""
for f in /etc/apache2/logs/error_log /usr/local/apache/logs/error_log; do
    [[ -f "$f" ]] && APACHE_ERROR_LOG="$f" && break
done
APACHE_AUTH_ENABLED="true"
if [[ -z "$APACHE_ERROR_LOG" ]]; then
    APACHE_AUTH_ENABLED="false"
    APACHE_ERROR_LOG="/etc/apache2/logs/error_log"
    log_warn "سجل أخطاء Apache غير موجود — jail apache-auth مُعطَّل"
fi

CPANEL_LOGIN_LOG="/usr/local/cpanel/logs/login_log"
CPANEL_ENABLED="true"
if [[ ! -f "$CPANEL_LOGIN_LOG" ]]; then
    CPANEL_ENABLED="false"
    log_warn "${CPANEL_LOGIN_LOG} غير موجود — jail raad-cpanel مُعطَّل"
fi

cat > "$JAIL_FILE" <<JAIL
# Raad — Fail2Ban Jails
# لا تعدّل يدوياً — يُعاد توليده عند كل تشغيل configure_fail2ban.sh
# التاريخ: $(date -Is)

[DEFAULT]
bantime  = ${BAN_TIME}
findtime = ${FIND_TIME}
maxretry = ${MAX_RETRY}
# إرسال بريد إلكتروني عند الحظر (اختياري — تحتاج إعداد postfix)
# destemail = root@localhost
# sendername = Fail2Ban-Raad
# action = %(action_mwl)s

# ── SSH Brute Force ───────────────────────────────────────────────────────
[sshd]
enabled  = true
port     = ssh
logpath  = %(sshd_log)s
backend  = %(sshd_backend)s
maxretry = ${MAX_RETRY}
bantime  = ${BAN_TIME}

# ── WordPress Login ───────────────────────────────────────────────────────
[raad-wp-login]
enabled  = ${WP_JAILS_ENABLED}
filter   = raad-wp-login
backend  = auto
logpath  = ${NGINX_LOGS}
maxretry = ${WP_MAX_RETRY}
bantime  = ${BAN_TIME}
findtime = ${FIND_TIME}
port     = http,https

# ── XML-RPC Abuse ─────────────────────────────────────────────────────────
[raad-xmlrpc]
enabled  = ${WP_JAILS_ENABLED}
filter   = raad-xmlrpc
backend  = auto
logpath  = ${NGINX_LOGS}
maxretry = 2
bantime  = $(( BAN_TIME * 2 ))
findtime = ${FIND_TIME}
port     = http,https

# ── Apache Auth (مسار سجل EA4) ────────────────────────────────────────────
[apache-auth]
enabled  = ${APACHE_AUTH_ENABLED}
port     = http,https
backend  = auto
logpath  = ${APACHE_ERROR_LOG}
maxretry = ${MAX_RETRY}

# ── cPanel Login ──────────────────────────────────────────────────────────
[raad-cpanel]
enabled  = ${CPANEL_ENABLED}
filter   = raad-cpanel
backend  = auto
logpath  = ${CPANEL_LOGIN_LOG}
maxretry = ${MAX_RETRY}
bantime  = ${BAN_TIME}
port     = 2082,2083,2086,2087,2095,2096
JAIL

log_info "كُتب: ${JAIL_FILE}"
log_info "Filters: wp-login, xmlrpc, cpanel"

# ── اختبار الإعداد قبل إعادة التشغيل — تراجع عند الفشل ───────────────────
if fail2ban-client --help 2>&1 | grep -- '--test' >/dev/null; then
    if ! fail2ban-client -t >/dev/null 2>&1; then
        log_error "fail2ban-client -t فشل — جارٍ التراجع (لن يُعاد تشغيل Fail2Ban)"
        fail2ban-client -t 2>&1 | tail -5 >&2 || true
        restore_tracked_files
        exit 1
    fi
    log_info "fail2ban-client -t: ✔"
fi

# ── تفعيل وتشغيل Fail2Ban ─────────────────────────────────────────────────
systemctl enable fail2ban 2>/dev/null || true
if systemctl restart fail2ban; then
    log_info "Fail2Ban restart ✔"
    sleep 2
    # فحص حالة الـ jails
    if fail2ban-client status 2>/dev/null | grep "Jail list" >/dev/null; then
        log_info "Fail2Ban jails نشطة:"
        fail2ban-client status 2>/dev/null | grep "Jail list" | sed 's/^/  /'
    fi
else
    log_error "فشل تشغيل Fail2Ban — جارٍ التراجع للإعداد السابق (تحقق من: journalctl -u fail2ban -n 50)"
    restore_tracked_files
    systemctl restart fail2ban 2>/dev/null || true
    exit 1
fi

# ── حفظ الحالة ────────────────────────────────────────────────────────────
sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value)
     VALUES ('fail2ban_mode', '$( [[ $STRICT -eq 1 ]] && echo strict || echo standard )')" \
    2>/dev/null || true

log_info "✔ Fail2Ban مُعدَّل — bantime=${BAN_TIME}s | findtime=${FIND_TIME}s | maxretry=${MAX_RETRY}"
log_info "   Jails: sshd, raad-wp-login, raad-xmlrpc, apache-auth, raad-cpanel"
exit 0
