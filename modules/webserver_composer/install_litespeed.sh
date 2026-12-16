#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/install_litespeed.sh
#  تثبيت OpenLiteSpeed (مجاني) أو LiteSpeed Enterprise على سيرفر cPanel/WHM
#  الاستخدام: bash install_litespeed.sh [--enterprise]
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

# ── التحقق من صلاحيات root ────────────────────────────────────────────────
require_root

log_section "تثبيت LiteSpeed Web Server"

# ── معالجة المعاملات ──────────────────────────────────────────────────────
USE_ENTERPRISE=false
for arg in "$@"; do
    case "$arg" in
        --enterprise)
            USE_ENTERPRISE=true
            ;;
        *)
            log_warn "معامل غير معروف: $arg — سيتم تجاهله"
            ;;
    esac
done

if [[ "$USE_ENTERPRISE" == "true" ]]; then
    log_info "الوضع المحدد: LiteSpeed Enterprise"
else
    log_info "الوضع المحدد: OpenLiteSpeed (مجاني)"
fi

# ── التحقق من وجود الأوامر الضرورية ─────────────────────────────────────
require_command curl
require_command rpm
require_command sqlite3

# ── التحقق مما إذا كان LiteSpeed مثبتاً مسبقاً ──────────────────────────
LSWS_BIN="/usr/local/lsws/bin/lshttpd"

if [[ -f "$LSWS_BIN" ]]; then
    log_warn "LiteSpeed مثبت مسبقاً في $LSWS_BIN — تخطي التثبيت"
    log_info "للإعادة يدوياً: أزل /usr/local/lsws أولاً ثم أعد تشغيل السكربت"

    # تحديث قاعدة البيانات على حال كانت القيمة ناقصة
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('litespeed_installed', '1')" \
        || log_warn "تعذّر تحديث metrics.db — قد تكون قاعدة البيانات غير موجودة بعد"

    exit 0
fi

# ── اكتشاف نوع نظام التشغيل ──────────────────────────────────────────────
OS=$(detect_os)
log_info "نظام التشغيل المكتشف: $OS"

# ── إنشاء نسخة احتياطية لملفات الإعداد قبل التثبيت ─────────────────────
# نسخ احتياطي للملف الرئيسي فقط (موجود فقط إن سبق تثبيته)
LSWS_CONF="/usr/local/lsws/conf/httpd_config.xml"
LSWS_BAK=""
if [[ -f "$LSWS_CONF" ]]; then
    LSWS_BAK=$(backup_file "$LSWS_CONF") || { log_error "فشل backup لـ httpd_config.xml"; exit 1; }
    log_info "نسخة احتياطية: $LSWS_BAK"
fi

# ── دالة التراجع (Rollback) ───────────────────────────────────────────────
rollback() {
    log_warn "جارٍ التراجع عن التثبيت..."

    # إيقاف lsws إن كانت تعمل
    systemctl stop lsws 2>/dev/null && log_info "تم إيقاف lsws" \
        || log_warn "lsws لم تكن تعمل أو فشل الإيقاف"

    # استعادة الإعداد الأصلي إن وُجدت نسخة احتياطية
    if [[ -n "$LSWS_BAK" && -f "$LSWS_BAK" ]]; then
        restore_specific_backup "$LSWS_BAK" "$LSWS_CONF" \
            || log_error "فشل استعادة $LSWS_CONF"
    fi

    log_error "فشل التثبيت — تم التراجع"
}

# ── تثبيت OpenLiteSpeed (المجاني) ────────────────────────────────────────
install_openlitespeed() {
    # الطريقة المفضّلة: مستودع LiteSpeed الرسمي (حزم موقَّعة بـ GPG ويتحقق منها dnf)
    local pkg_mgr="yum"
    command -v dnf &>/dev/null && pkg_mgr="dnf"
    if "$pkg_mgr" -q list available openlitespeed &>/dev/null || "$pkg_mgr" -q list installed openlitespeed &>/dev/null; then
        log_info "تثبيت OpenLiteSpeed من المستودع المُهيَّأ (${pkg_mgr})..."
        if "$pkg_mgr" install -y openlitespeed 2>&1 | tee -a "$RAAD_LOG"; then
            return 0
        fi
        log_warn "فشل التثبيت من المستودع — محاولة تنزيل الحزمة مباشرة"
    fi

    log_info "تنزيل حزمة OpenLiteSpeed..."

    local OLS_RPM_URL="https://openlitespeed.org/packages/1.8/openlitespeed-1.8.rpm"
    # مجلد مؤقت فريد (mktemp) بدل مسار ثابت في /tmp يمكن لأي مستخدم محلي
    # زرعه مسبقاً (symlink/ملف مُعدّ) ليُثبَّت كـ root
    local OLS_TMP_DIR OLS_RPM_TMP
    OLS_TMP_DIR=$(mktemp -d)
    OLS_RPM_TMP="${OLS_TMP_DIR}/openlitespeed.rpm"

    # تنزيل الحزمة مع التحقق من نجاح العملية
    if ! curl -fsSL --proto '=https' --retry 3 --retry-delay 5 \
            -o "$OLS_RPM_TMP" "$OLS_RPM_URL"; then
        log_error "فشل تنزيل OpenLiteSpeed من: $OLS_RPM_URL"
        rm -rf "$OLS_TMP_DIR"
        rollback
        exit 1
    fi
    log_info "تم تنزيل الحزمة: $OLS_RPM_TMP"

    # التحقق من أن الملف المُنزَّل ليس فارغاً وأنه حزمة RPM صالحة
    if [[ ! -s "$OLS_RPM_TMP" ]] || ! rpm -qp "$OLS_RPM_TMP" &>/dev/null; then
        log_error "ملف RPM فارغ أو تالف"
        rm -rf "$OLS_TMP_DIR"
        rollback
        exit 1
    fi
    # لا checksum منشور لهذا الرابط — نتحقق من توقيع الحزمة إن كان مفتاح LiteSpeed مستورَداً
    if ! rpm -K "$OLS_RPM_TMP" &>/dev/null; then
        log_warn "تعذّر التحقق من توقيع الحزمة (مفتاح LiteSpeed GPG غير مستورَد؟) — يُفضَّل استخدام مستودع LiteSpeed الرسمي"
    fi

    # تثبيت الحزمة بـ rpm
    log_info "تثبيت OpenLiteSpeed بـ rpm..."
    if ! rpm -ivh "$OLS_RPM_TMP"; then
        log_error "فشل تثبيت RPM"
        rm -rf "$OLS_TMP_DIR"
        rollback
        exit 1
    fi

    # تنظيف المجلد المؤقت
    rm -rf "$OLS_TMP_DIR"
    log_info "تم حذف الملفات المؤقتة"
}

# ── تثبيت LiteSpeed Enterprise ────────────────────────────────────────────
install_litespeed_enterprise() {
    log_warn "تثبيت LiteSpeed Enterprise يتطلب رخصة تجارية صالحة"
    log_info "يرجى اتباع الخطوات الرسمية من: https://www.litespeedtech.com/support/wiki/doku.php/litespeed_wiki:installation"

    # التحقق من وجود مثبّت WHM plugin من LiteSpeed
    if command -v /usr/local/cpanel/whostmgr/docroot/cgi/lsws/lsws_whm_plugin.sh &>/dev/null; then
        log_info "جارٍ استخدام WHM Plugin لتثبيت LiteSpeed Enterprise..."
        if ! /usr/local/cpanel/whostmgr/docroot/cgi/lsws/lsws_whm_plugin.sh install; then
            log_error "فشل تثبيت LiteSpeed Enterprise عبر WHM Plugin"
            rollback
            exit 1
        fi
    else
        log_error "لم يُعثر على WHM Plugin لـ LiteSpeed Enterprise"
        log_error "يرجى تنزيل الرخصة والمثبّت من: https://www.litespeedtech.com/"
        exit 1
    fi
}

# ── تنفيذ التثبيت المناسب ─────────────────────────────────────────────────
if [[ "$USE_ENTERPRISE" == "true" ]]; then
    install_litespeed_enterprise
else
    # التحقق من أن النظام RHEL-based (يدعم rpm)
    case "$OS" in
        almalinux|cloudlinux|centos|rhel|rocky)
            log_info "نظام RHEL-based مدعوم — جارٍ التثبيت بـ rpm"
            install_openlitespeed
            ;;
        *)
            log_error "نظام التشغيل '$OS' غير مدعوم لتثبيت RPM"
            log_error "OpenLiteSpeed عبر RPM يدعم فقط: AlmaLinux, CloudLinux, CentOS, RHEL, Rocky"
            exit 1
            ;;
    esac
fi

# ── التحقق من نجاح التثبيت ───────────────────────────────────────────────
if [[ ! -f "$LSWS_BIN" ]]; then
    log_error "التثبيت فشل: $LSWS_BIN غير موجود بعد التثبيت"
    rollback
    exit 1
fi
log_info "✔ التثبيت ناجح: $LSWS_BIN موجود"

# ── تفعيل الخدمة وتشغيلها ────────────────────────────────────────────────
log_info "تفعيل خدمة lsws عند الإقلاع..."
if ! systemctl enable lsws; then
    log_error "فشل تفعيل lsws في systemctl"
    rollback
    exit 1
fi

log_info "تشغيل خدمة lsws..."
if ! systemctl start lsws; then
    log_error "فشل تشغيل lsws"
    rollback
    exit 1
fi

# انتظار قصير للتأكد من بدء التشغيل
sleep 2

# التحقق من حالة الخدمة
if ! systemctl is-active --quiet lsws; then
    log_error "خدمة lsws لا تعمل بعد محاولة التشغيل"
    rollback
    exit 1
fi
log_info "✔ خدمة lsws تعمل بنجاح"

# ── حفظ الحالة في قاعدة البيانات SQLite ──────────────────────────────────
log_info "حفظ حالة التثبيت في metrics.db..."
if ! sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('litespeed_installed', '1')"; then
    log_warn "تعذّر حفظ الحالة في metrics.db — التثبيت ناجح لكن المقياس لم يُسجَّل"
fi

# ── ملاحظة ما بعد التثبيت ────────────────────────────────────────────────
log_info "ملاحظة: OpenLiteSpeed يستمع بشكل افتراضي على المنفذ 8088 (HTTP) و8443 (HTTPS)"
log_info "       وعلى المنفذ 7080 لـ WebAdmin Console"
log_info "       لتطبيق نمط Nginx→OLS استخدم: apply_pattern_nginx_litespeed.sh"

log_info "✔ اكتمل تثبيت LiteSpeed بنجاح"
exit 0
