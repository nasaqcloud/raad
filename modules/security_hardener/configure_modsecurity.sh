#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/configure_modsecurity.sh
#  تثبيت وتفعيل ModSecurity في وضع DetectionOnly (Learning Mode)
#  الاستخدام: configure_modsecurity.sh [<off|detection|prevention>]
#             الافتراضي: detection (آمن — يسجّل فقط ولا يحجب)
#             off: SecRuleEngine Off (تعطيل كامل دون إزالة الموديول)
#
#  C3 FIX: هذا الملف لم يكن موجوداً رغم إدراجه في قائمة الأدوات الأمنية
#  EA4: يستخدم حزمة ea-apache24-mod_security2 وملف المستخدم الذي يديره cPanel
#       (/etc/apache2/conf.d/modsec/modsec2.user.conf) — حزم mod_security الخاصة
#       بالتوزيعة تتعارض مع EasyApache 4 ولا تُستخدم إطلاقاً
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

MODE="${1:-detection}"
case "$MODE" in
    off|detection|prevention) ;;
    *) log_error "وضع غير صحيح: '$MODE'. الخيارات: off | detection | prevention"; exit 1 ;;
esac

log_section "إعداد ModSecurity — الوضع: $MODE"

require_command httpd

# ── اكتشاف مدير الحزم ─────────────────────────────────────────────────────
detect_pkg_manager() {
    if command -v dnf &>/dev/null; then echo "dnf"
    elif command -v yum &>/dev/null; then echo "yum"
    else log_error "لم يُعثر على مدير حزم مدعوم"; exit 1; fi
}

modsec_loaded() {
    /usr/sbin/httpd -M 2>/dev/null | grep 'security2_module' >/dev/null
}

# ── تثبيت ModSecurity (حزمة EA4) ──────────────────────────────────────────
if [[ "$MODE" != "off" ]] && ! rpm -q ea-apache24-mod_security2 &>/dev/null; then
    PKG=$(detect_pkg_manager)
    log_info "تثبيت ea-apache24-mod_security2 (EasyApache 4)..."
    "$PKG" install -y ea-apache24-mod_security2 2>&1 | tee -a "$RAAD_LOG" >/dev/null || {
        log_error "فشل تثبيت ea-apache24-mod_security2 — ثبّته من WHM → EasyApache 4"
        exit 1
    }
    # قواعد OWASP CRS الرسمية من cPanel (اختيارية — تُدار من WHM → ModSecurity Vendors)
    "$PKG" install -y ea-modsec2-rules-owasp-crs 2>&1 | tee -a "$RAAD_LOG" >/dev/null || \
        log_warn "تعذّر تثبيت ea-modsec2-rules-owasp-crs — فعّل OWASP CRS يدوياً من WHM → ModSecurity Vendors"
fi

if [[ "$MODE" != "off" ]] && ! modsec_loaded; then
    log_error "security2_module غير مُحمَّل في Apache بعد التثبيت — راجع EasyApache 4"
    exit 1
fi

# ── مسار إعداد المستخدم الذي يُدرجه cPanel (modsec2.conf → modsec2.user.conf) ──
MODSEC_DIR="/etc/apache2/conf.d/modsec"
MODSEC_CONF="${MODSEC_DIR}/modsec2.user.conf"

if [[ "$MODE" == "off" && ! -f "$MODSEC_CONF" ]] && ! modsec_loaded; then
    log_info "ModSecurity غير مثبت — لا شيء لتعطيله"
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('modsecurity_mode', 'off')" 2>/dev/null || true
    exit 0
fi

mkdir -p "$MODSEC_DIR"
MODSEC_NEW=0
if [[ -f "$MODSEC_CONF" ]]; then
    MODSEC_BAK=$(backup_file "$MODSEC_CONF") || { log_error "فشل النسخ الاحتياطي"; exit 1; }
else
    MODSEC_BAK=""
    MODSEC_NEW=1
    backup_file "$MODSEC_CONF"   # غير موجود: يعلن إنشاءه للتراجع من الواجهة
    touch "$MODSEC_CONF"
fi

rollback_modsec() {
    if [[ $MODSEC_NEW -eq 1 ]]; then
        rm -f "$MODSEC_CONF"
    elif [[ -n "$MODSEC_BAK" ]]; then
        restore_specific_backup "$MODSEC_BAK" "$MODSEC_CONF" || true
    fi
}

case "$MODE" in
    off)        SECRULEENGINE="Off" ;;
    detection)  SECRULEENGINE="DetectionOnly" ;;
    prevention) SECRULEENGINE="On" ;;
esac

# ── كتابة كتلة Raad داخل modsec2.user.conf (بين علامتين — تُستبدل كل مرة) ──
# ما يكتبه المدير يدوياً خارج الكتلة يبقى كما هو
RAAD_BEGIN="# BEGIN Raad — لا تعدّل يدوياً (يُعاد توليده عبر configure_modsecurity.sh)"
RAAD_END="# END Raad"
TMP_CONF=$(mktemp)
trap 'rm -f "$TMP_CONF"' EXIT

awk -v b="# BEGIN Raad" -v e="$RAAD_END" '
    index($0, b) == 1 { skip = 1; next }
    skip && $0 == e   { skip = 0; next }
    !skip             { print }
' "$MODSEC_CONF" > "$TMP_CONF"

cat >> "$TMP_CONF" <<MODSEC_BODY
${RAAD_BEGIN}
<IfModule mod_security2.c>
    # ── وضع التشغيل ─────────────────────────────────────────────────────────
    # Off:           تعطيل كامل
    # DetectionOnly: يسجّل التهديدات فقط (آمن للبداية)
    # On:            يحجب التهديدات الفعلية (تأكد من مراجعة السجلات أولاً)
    SecRuleEngine ${SECRULEENGINE}

    # ملاحظة: مسارات السجلات (SecAuditLog...) يديرها cPanel في modsec2.cpanel.conf —
    # تغييرها يُعطّل "ModSecurity Tools / Hits List" في WHM

    # ── قواعد استثناء (تمنع False Positives الشائعة) ──────────────────────
    # WordPress Admin — استثناء من قواعد CRS للمسارات الإدارية
    SecRule REQUEST_URI "@beginsWith /wp-admin" \\
        "id:9001000, phase:1, t:none, pass, nolog, \\
         ctl:ruleRemoveById=920170, \\
         ctl:ruleRemoveById=949110"

    # لا استثناء كامل لـ /xmlrpc.php: كان يُطفئ المحرك كلياً لأكثر مسار مُستهدَف
    # بهجمات brute-force/amplification في ووردبريس
</IfModule>
${RAAD_END}
MODSEC_BODY

cat "$TMP_CONF" > "$MODSEC_CONF"
chmod 600 "$MODSEC_CONF"
log_info "كُتب: $MODSEC_CONF (SecRuleEngine=${SECRULEENGINE})"

# ── اختبار Apache ثم reload — تراجع عند الفشل ────────────────────────────
if ! apache_configtest; then
    log_error "Apache configtest فشل — جارٍ التراجع"
    rollback_modsec
    exit 1
fi
log_info "Apache configtest: ✔"

if service_running httpd; then
    if systemctl reload httpd; then
        log_info "Apache reload ✔"
    else
        log_error "فشل reload Apache — جارٍ التراجع"
        rollback_modsec
        systemctl reload httpd 2>/dev/null || true
        exit 1
    fi
else
    log_warn "Apache غير نشط — ModSecurity ستُطبَّق عند تشغيله"
fi

# ── حفظ النتيجة ───────────────────────────────────────────────────────────
sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value)
     VALUES ('modsecurity_mode', '${MODE}')" 2>/dev/null || true

log_info "✔ ModSecurity مُعدَّة — الوضع: $MODE (SecRuleEngine=${SECRULEENGINE})"
[[ "$MODE" == "detection" ]] && \
    log_warn "تذكير: الوضع الحالي 'detection' يسجّل فقط ولا يحجب — راجع /etc/apache2/logs/modsec_audit.log (أو WHM → ModSecurity Tools) قبل التحويل لـ prevention"
exit 0
