#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/php_manager/apply_php_profile.sh — بروفايل PHP (INI فقط) لإصدار واحد
#  الاستخدام: apply_php_profile.sh <light|medium|high> <8.3|8.4|…>
#
#  يكتب ملفاً واحداً: /opt/cpanel/ea-phpNN/root/etc/php.d/zz-raad-profile.ini من القالب
#  templates/php/profile-<name>.ini.tpl (memory_limit، مهل التنفيذ، الرفع، OPcache، realpath، الجلسات).
#  zz- = آخر ملف في php.d أبجدياً → قيمه تفوز على 10-opcache.ini وغيره.
#
#  لا يلمس pools PHP-FPM إطلاقاً (لا max_children ولا system_pool_defaults.yaml):
#  النسخ السابقة كانت تحسب max_children من RAM فقط (بلا حدّ للمعالج) وتكتبه في
#  system_pool_defaults.yaml — ملف عام يغيّر كل دومين في كل إصدار. عدد العمليات لكل موقع
#  يُضبط الآن من «تشخيص PHP ← ضبط PHP-FPM» (php_pool_tune.sh) لكل دومين على حدة.
#
#  إعادة التحميل: systemctl reload ea-phpNN-php-fpm — لهذا الإصدار وحده (SIGUSR2: إعادة قراءة
#  php.ini وتبديل العمليات تدريجياً بلا قطع الطلبات الجارية). /scripts/restartsrv_apache_php_fpm
#  يعيد تشغيل كل إصدارات PHP-FPM (كل المواقع) — يُستخدم احتياطاً فقط إن فشل reload أو لم تكن الوحدة
#  تحت systemd. قبل أي reload: php-fpm -t للإصدار نفسه؛ أي فشل = استعادة الملف السابق.
#
#  رموز الخروج: 0 نجاح · 1 فشل (مع استعادة) · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

EA_ROOT="${RAAD_EA_ROOT:-/opt/cpanel}"
RESTART_FPM_BIN="${RAAD_RESTARTSRV_PHP_FPM:-/scripts/restartsrv_apache_php_fpm}"

usage() {
    local msg="${1:-}"
    [[ -n "$msg" ]] && echo "✘ ${msg}" >&2
    echo "الاستخدام: apply_php_profile.sh <light|medium|high> <php_version مثل 8.3>" >&2
    exit 2
}

# ── التحقق من المدخلات (قبل أي شيء آخر) ──────────────────────────────────
[[ $# -eq 2 ]] || usage "المطلوب وسيطان: البروفايل والإصدار"
PROFILE="$1"
PHP_VERSION="$2"
case "$PROFILE" in
    light|medium|high) ;;
    *) usage "بروفايل غير صحيح: '${PROFILE}'. الخيارات: light | medium | high" ;;
esac
[[ "$PHP_VERSION" =~ ^[5-9]\.[0-9]{1,2}$ ]] || usage "إصدار غير صالح: ${PHP_VERSION}"

require_root

PHP_SHORT="${PHP_VERSION//./}"
PHP_ROOT="${EA_ROOT}/ea-php${PHP_SHORT}/root"
PHP_D_DIR="${PHP_ROOT}/etc/php.d"
FPM_SVC="ea-php${PHP_SHORT}-php-fpm"
FPM_BIN="${PHP_ROOT}/usr/sbin/php-fpm"
INI_PATH="${PHP_D_DIR}/zz-raad-profile.ini"
TPL_PATH="${RAAD_INSTALL_DIR}/templates/php/profile-${PROFILE}.ini.tpl"

if [[ ! -d "$PHP_D_DIR" ]]; then
    log_error "PHP ${PHP_VERSION} غير مثبت (${PHP_D_DIR} غير موجود)"
    exit 1
fi
if [[ ! -f "$TPL_PATH" ]]; then
    log_error "قالب البروفايل غير موجود: ${TPL_PATH}"
    exit 1
fi

log_section "تطبيق بروفايل PHP: ${PROFILE} على PHP ${PHP_VERSION} (INI و OPcache فقط)"

# ── نسخة احتياطية + كتابة الملف ────────────────────────────────────────────
INI_BAK=""
CREATED=0
if [[ -f "$INI_PATH" ]]; then
    INI_BAK=$(backup_file "$INI_PATH") || { log_error "فشل النسخ الاحتياطي لـ ${INI_PATH}"; exit 1; }
else
    CREATED=1
    backup_file "$INI_PATH"   # غير موجود: يعلن إنشاءه للتراجع من الواجهة
fi

restore_ini() {
    if [[ $CREATED -eq 1 ]]; then
        rm -f "$INI_PATH"
    elif [[ -n "$INI_BAK" ]]; then
        restore_specific_backup "$INI_BAK" "$INI_PATH" || log_error "فشلت استعادة ${INI_PATH}"
    fi
}

render_template "$TPL_PATH" "$INI_PATH"
chmod 644 "$INI_PATH"
log_info "تم كتابة: ${INI_PATH}"

# ── فحص الإعداد قبل إعادة التحميل ─────────────────────────────────────────
if [[ -x "$FPM_BIN" ]]; then
    if ! TEST_OUT=$("$FPM_BIN" -t 2>&1); then
        log_error "php-fpm -t فشل لإصدار ${PHP_VERSION} — جارٍ التراجع"
        echo "$TEST_OUT" | tail -n 10
        restore_ini
        exit 1
    fi
    log_info "php-fpm -t: الإعداد سليم"
else
    log_warn "لم يُعثر على ${FPM_BIN} — تخطي فحص الإعداد"
fi

# ── إعادة تحميل هذا الإصدار فقط ────────────────────────────────────────────
reload_version() {
    if systemctl reload "$FPM_SVC" 2>&1; then
        log_info "→ systemctl reload ${FPM_SVC}"
        return 0
    fi
    if [[ -x "$RESTART_FPM_BIN" ]]; then
        log_warn "reload ${FPM_SVC} فشل — احتياط: $(basename "$RESTART_FPM_BIN") (يعيد تشغيل كل الإصدارات لثوانٍ)"
        "$RESTART_FPM_BIN" 2>&1 | tail -n 10
        return "${PIPESTATUS[0]}"
    fi
    return 1
}

if systemctl is-active --quiet "$FPM_SVC" 2>/dev/null; then
    if ! reload_version; then
        log_error "فشل إعادة تحميل PHP-FPM ${PHP_VERSION} — جارٍ التراجع"
        restore_ini
        reload_version || true
        exit 1
    fi
    sleep 1
    if ! systemctl is-active --quiet "$FPM_SVC" 2>/dev/null; then
        log_error "${FPM_SVC} لم يعد يعمل بعد إعادة التحميل — جارٍ التراجع"
        restore_ini
        systemctl restart "$FPM_SVC" 2>&1 || true
        exit 1
    fi
    log_info "PHP ${PHP_VERSION} FPM: reload ناجح ✔ (هذا الإصدار فقط)"
else
    log_warn "PHP-FPM ${PHP_VERSION} غير نشط — البروفايل سيُطبَّق عند التشغيل"
fi

log_info "✔ بروفايل '${PROFILE}' طُبِّق على PHP ${PHP_VERSION} — عدد العمليات لكل موقع: «تشخيص PHP ← ضبط PHP-FPM»"
exit 0
