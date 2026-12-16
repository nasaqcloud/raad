#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/apply_disable_functions.sh — TICKET-006
#  يعطّل الدوال الخطيرة في PHP لإصداري 8.3 و 8.4
#  الاستخدام: apply_disable_functions.sh <strict|balanced|wp-safe>
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

LEVEL="${1:?Usage: $0 <strict|balanced|wp-safe>}"

# ── قوائم الدوال لكل مستوى ───────────────────────────────────────────────
declare -A LISTS

# Strict — يحجب كل شيء يمكن استخدامه لرفع shells أو تنفيذ أوامر
LISTS[strict]="exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,\
pcntl_fork,pcntl_signal,pcntl_waitpid,pcntl_wexitstatus,pcntl_wifexited,\
pcntl_wifstopped,pcntl_wifsignaled,pcntl_wstopsig,pcntl_wtermsig,\
pcntl_alarm,pcntl_get_last_error,pcntl_strerror,\
show_source,phpinfo,eval,assert,create_function,\
dl,link,symlink,readlink"

# Balanced — يحجب الخطيرة ويبقي ما تحتاجه إضافات PHP الشرعية
LISTS[balanced]="exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec,\
pcntl_fork,show_source,dl"

# WordPress-Safe — الحد الأدنى الآمن لمواقع ووردبريس (تختبَر مع WooCommerce/Elementor)
LISTS[wp-safe]="exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec"

# ── التحقق من المدخل ─────────────────────────────────────────────────────
FUNCS="${LISTS[$LEVEL]:-}"
if [[ -z "$FUNCS" ]]; then
    log_error "مستوى غير صحيح: '$LEVEL'. الخيارات: strict | balanced | wp-safe"
    exit 1
fi

log_section "تطبيق disable_functions — المستوى: $LEVEL"
log_info "الدوال المعطَّلة: $FUNCS"

# ── إصدارات PHP المثبتة فعلاً (H2: ديناميكي بدل 8.3/8.4 ثابتة) ──────────
PHP_VERSIONS=()
for phpdir in /opt/cpanel/ea-php*/; do
    [[ -d "$phpdir" ]] || continue
    v=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9])([0-9]+)$/\1.\2/p')
    [[ -n "$v" ]] && PHP_VERSIONS+=("$v")
done

# القيمة الحالية لـ disable_functions لإصدار معيّن *بدون* ملفنا نحن:
# ملف php.d يُحمَّل لاحقاً يستبدل القيمة كلها (لا يدمجها) — فكتابة قائمة wp-safe
# كانت تُلغي قائمة أشد وضعها المدير في php.ini/MultiPHP INI Editor.
# نقرأ القيمة عبر PHP CLI مع PHP_INI_SCAN_DIR مؤقت يحوي كل ملفات php.d عدا ملفنا
# (وإلا دخل المستوى السابق نفسه في الاتحاد ولن يُخفَّف أبداً)
baseline_disabled_functions() {
    local short="$1" own_ini="$2"
    local php_bin="/opt/cpanel/ea-php${short}/root/usr/bin/php"
    local ini_dir="/opt/cpanel/ea-php${short}/root/etc/php.d"
    local scan_dir f
    [[ -x "$php_bin" ]] || return 0
    scan_dir=$(mktemp -d) || return 0
    for f in "$ini_dir"/*.ini; do
        [[ -e "$f" && "$f" != "$own_ini" ]] && ln -s "$f" "$scan_dir/"
    done
    PHP_INI_SCAN_DIR="$scan_dir" "$php_bin" -r 'echo ini_get("disable_functions");' 2>/dev/null || true
    rm -rf "$scan_dir"
}

# اتحاد قائمتين مفصولتين بفواصل — بلا تكرار وبلا فراغات
merge_function_lists() {
    printf '%s,%s' "$1" "$2" | tr ',' '\n' | tr -d ' \t' | awk 'NF && !seen[$0]++' | paste -sd, -
}

# AUDIT FIX (Critical 1.1): الكتلة كاملة أصبحت داخل دالة الآن لأن كلمة
# `local` صالحة فقط داخل دالة Bash؛ استخدامها في المستوى الأعلى للسكربت
# مع `set -euo pipefail` كان يوقف السكربت فوراً بخطأ
# "local: can only be used in a function" قبل تنفيذ أي منطق فعلي.
# تغليفها بدالة يحل المشكلة ويمنع أيضاً تسرّب متغيرات الحلقة (ver, INI...)
# إلى بيئة الشِل الأم إن استُدعي السكربت بـ `source`.
apply_level() {
    local ver fpm_svc ini_dir INI INI_BAK FIRST_DOMAIN CODE
    local rollback_needed=0

    for ver in "${PHP_VERSIONS[@]}"; do
        # مسار PHP-FPM service (EA4 style لـ cPanel)
        fpm_svc="ea-php${ver//./}-php-fpm"
        ini_dir="/opt/cpanel/ea-php${ver//./}/root/etc/php.d"

        # تجاهل هذا الإصدار لو غير مثبت
        if [[ ! -d "$ini_dir" ]]; then
            log_warn "PHP $ver غير مثبت — تخطي"
            continue
        fi

        INI="${ini_dir}/zz-raad-security.ini"
        log_info "تطبيق على PHP $ver → $INI"

        # نسخة احتياطية — B3 FIX: التقاط المسار في متغير محلي
        INI_BAK=$(backup_file "$INI") || true

        # دمج مع القيمة الحالية (اتحاد) كي لا نُخفّف قائمة أشد موجودة مسبقاً
        local baseline merged
        baseline=$(baseline_disabled_functions "${ver//./}" "$INI")
        merged=$(merge_function_lists "$baseline" "$FUNCS")
        [[ -n "$baseline" ]] && log_info "PHP $ver: دمج مع disable_functions الحالية (${baseline})"

        # كتابة ملف الأمان
        cat > "$INI" <<EOF
; Raad — Security Level: ${LEVEL}
; تم التطبيق: $(date -Is)
; لا تعدّل هذا الملف يدوياً — استخدم لوحة التحكم
; القيمة = اتحاد مستوى ${LEVEL} مع ما هو مُعطَّل مسبقاً في php.ini/php.d
disable_functions = ${merged}
EOF

        chmod 644 "$INI"

        # إعادة تحميل PHP-FPM
        if systemctl is-active --quiet "$fpm_svc" 2>/dev/null; then
            if ! systemctl reload "$fpm_svc"; then
                log_error "فشل reload PHP $ver — جارٍ التراجع..."
                # B3 FIX: restore_specific_backup بدل restore_last_backup المحذوفة
                [[ -n "${INI_BAK:-}" ]] && restore_specific_backup "$INI_BAK" "$INI" || true
                systemctl reload "$fpm_svc" || true
                rollback_needed=1
            else
                log_info "PHP $ver: تم reload بنجاح"
            fi
        else
            log_warn "PHP $ver FPM غير نشط — الإعداد سيطبّق عند التشغيل التالي"
        fi
    done

    if [[ "$rollback_needed" -eq 1 ]]; then
        log_error "فشل التطبيق على أحد الإصدارات — تم التراجع"
        return 1
    fi

    # ── اختبار تلقائي: التحقق من صحة المواقع بعد التطبيق ─────────────────
    log_section "التحقق من صحة المواقع بعد تطبيق الحماية"

    # فحص بسيط عبر curl لأول موقع متاح
    FIRST_DOMAIN=$(cpanel_list_active_domains | head -1 || true)
    if [[ -n "$FIRST_DOMAIN" ]]; then
        CODE=$(curl -o /dev/null -s -w "%{http_code}" --max-time 10 "http://${FIRST_DOMAIN}/" || echo "000")
        if [[ "$CODE" =~ ^(200|301|302)$ ]]; then
            log_info "فحص ${FIRST_DOMAIN}: ${CODE} ✔"
        else
            log_warn "فحص ${FIRST_DOMAIN}: ${CODE} — تحقق يدوياً من سجلات debug.log"
        fi
    else
        log_warn "لم تُعثر على دومينات للفحص"
    fi

    log_info "✔ تطبيق disable_functions المستوى '$LEVEL' اكتمل"
    return 0
}

apply_level
exit $?
