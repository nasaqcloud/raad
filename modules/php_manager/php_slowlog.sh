#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/php_manager/php_slowlog.sh — تفعيل/إيقاف سجل البطء (slowlog) لـ pool دومين واحد
#
#  الاستخدام: php_slowlog.sh <domain> on <3|5|10>
#             php_slowlog.sh <domain> off
#
#  ما يفعله (cPanel EA4):
#   1. يتحقق أن الدومين في /etc/userdatadomains (main|addon|sub — لا parked) وله ملف pool
#      /opt/cpanel/ea-phpNN/root/etc/php-fpm.d/<domain>.conf
#   2. نسخة احتياطية لملف التخصيص /var/cpanel/userdata/<user>/<domain>.php-fpm.yaml (backup_file
#      → سطر @@RAAD_BACKUP@@ يلتقطه CommandRunner للتراجع من الواجهة)
#   3. يكتب المفتاحين request_slowlog_timeout (عدد صحيح) و slowlog
#      (slowlog → /opt/cpanel/ea-phpNN/root/usr/var/log/php-fpm/slow-<domain>.log)
#   4. /usr/local/cpanel/scripts/php_fpm_config --rebuild --domain=<domain>
#      ثم يتحقق أن ملف الـ pool المُولَّد يحتوي القيم فعلاً
#   5. /scripts/restartsrv_apache_php_fpm
#   أي فشل → استعادة YAML الأصلي (أو حذفه إن أنشأناه) + إعادة التوليد (+ إعادة التشغيل إن لزم)
#
#  صيغة المفاتيح — مؤكَّدة من جدول cPanel في /usr/local/cpanel/Cpanel/PHPFPM.pm (cPanel 11.138):
#    'request_slowlog_timeout' => { 'name' => 'request_slowlog_timeout', 'default' => 0, 'present_ifdefault' => 0 }
#    'slowlog' => { 'name' => 'slowlog', 'default' => '[% homedir %]/logs/[% scrubbed_domain %].php-fpm.slow.log',
#                   'present_ifdefault' => 0 }
#  أي أن مفاتيح YAML مسطّحة بأسماء التوجيهات نفسها (php_value[x.y] وحدها تصبح php_value_x_y مع خريطة name)،
#  فنكتب:  request_slowlog_timeout: N   (عدد صحيح بلا لاحقة s — مثل القيمة الافتراضية 0 في الجدول)
#          slowlog: /opt/cpanel/ea-phpNN/root/usr/var/log/php-fpm/slow-<domain>.log
#  لماذا مسار صريح غير الافتراضي؟ present_ifdefault = 0 يحذف السطر من ملف الـ pool حين تساوي القيمة
#  الافتراضية، والافتراضي داخل home المستخدم (يملكه ويستطيع استبداله برابط رمزي) — مسار تحت
#  /opt/cpanel يملكه root يبقى ظاهراً في ملف الـ pool ويقرؤه «تشخيص PHP» مباشرة.
#  (تشخيص PHP يقرأ أيضاً المسار الافتراضي حين المهلة > 0 ولا سطر slowlog في الملف.)
#  احتياط: إن لم يظهر التوجيه بعد التوليد نجرّب صيغة {name, value} ثم نستعيد إن فشلت الاثنتان.
#  التحقق يقبل N أو Ns في ملف الـ pool المُولَّد.
#
#  رموز الخروج: 0 نجاح · 1 فشل (مع استعادة) · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"
# shellcheck disable=SC2034  # تقرؤه fpm_pool.sh
FP_TAG=php_slowlog
source "$(dirname "$0")/../lib/fpm_pool.sh"

usage() {
    local msg="${1:-}"
    [[ -n "$msg" ]] && echo "✘ ${msg}" >&2
    echo "الاستخدام: php_slowlog.sh <domain> on <3|5|10>  |  php_slowlog.sh <domain> off" >&2
    exit 2
}

# ── التحقق الصارم من الوسائط (قبل أي شيء آخر) ─────────────────────────────
[[ $# -eq 2 || $# -eq 3 ]] || usage "عدد الوسائط غير صحيح"
DOMAIN="$1"
ACTION="$2"
SLOW_SECS="${3:-}"

fp_valid_domain "$DOMAIN" || usage "اسم دومين غير صالح: ${DOMAIN}"
case "$ACTION" in
    on)
        case "$SLOW_SECS" in
            3|5|10) ;;
            *) usage "المهلة يجب أن تكون 3 أو 5 أو 10 ثوانٍ" ;;
        esac
        ;;
    off)
        [[ -z "$SLOW_SECS" ]] || usage "off لا يقبل مهلة"
        ;;
    *)
        usage "عملية غير معروفة: ${ACTION}"
        ;;
esac

require_root

fp_say "Raad — سجل البطء: ${DOMAIN} ${ACTION}${SLOW_SECS:+ ${SLOW_SECS}s} — $(date '+%Y-%m-%d %H:%M:%S')"

fp_resolve_domain "$DOMAIN" || exit 1
fp_locate_pool || exit 1
fp_require_tools || exit 1
SLOWLOG_PATH="${FP_LOG_DIR}/slow-${DOMAIN}.log"

fp_backup_yaml || exit 1
trap fp_cleanup EXIT

KEYS=(request_slowlog_timeout slowlog)

# الأسطر الجديدة لكل صيغة: plain (مؤكَّدة) | named (احتياط) | strip | zero
yaml_lines() {
    case "$1" in
        plain) printf 'request_slowlog_timeout: %s\nslowlog: %s' "$SLOW_SECS" "$SLOWLOG_PATH" ;;
        named) printf "request_slowlog_timeout: { name: 'request_slowlog_timeout', value: '%s' }\nslowlog: { name: 'slowlog', value: '%s' }" "$SLOW_SECS" "$SLOWLOG_PATH" ;;
        zero)  printf 'request_slowlog_timeout: 0' ;;   # الإيقاف حين تأتي القيمة من system_pool_defaults.yaml
        *)     printf '' ;;
    esac
}

verify() {
    if [[ "$ACTION" == "on" ]]; then
        fp_verify_pairs "request_slowlog_timeout=${SLOW_SECS}" "slowlog=${SLOWLOG_PATH}" >/dev/null
    else
        fp_verify_pairs "request_slowlog_timeout=" >/dev/null
    fi
}

if [[ "$ACTION" == "on" ]]; then
    mkdir -p "$FP_LOG_DIR"
    STYLES=(plain named)
elif [[ $FP_CREATED -eq 1 ]]; then
    # لا تخصيص للدومين: إن لم يكن السجل مفعّلاً أصلاً فلا شيء نغيّره
    if verify; then
        fp_say "✔ سجل البطء غير مفعّل أصلاً لـ ${DOMAIN} — لا تغيير"
        exit 0
    fi
    STYLES=(zero)
else
    STYLES=(strip zero)
fi

APPLIED=0
for style in "${STYLES[@]}"; do
    fp_write_yaml "$(yaml_lines "$style")" "${KEYS[@]}"
    if ! fp_rebuild; then
        fp_bad "فشل php_fpm_config --rebuild"
        fp_restore_all 0
        exit 1
    fi
    if verify; then
        APPLIED=1
        [[ "$style" == "named" ]] && fp_say "(cPanel قبل صيغة {name, value} فقط)"
        break
    fi
    fp_say "ملف الـ pool لم يتضمن القيم المطلوبة بالصيغة ${style}"
done

if [[ $APPLIED -ne 1 ]]; then
    fp_say "الأسطر الحالية في ملف الـ pool:"
    grep -nE 'slowlog|HASH\(' "$FP_POOL_CONF" 2>/dev/null | head -n 10 || echo "  (لا يوجد request_slowlog_timeout / slowlog)"
    fp_bad "cPanel لم يطبّق الإعداد على ملف الـ pool — أُعيد كل شيء كما كان (أرسل مخرجات «عينات PHP الخام» للدعم)"
    fp_restore_all 0
    exit 1
fi

if ! fp_restart; then
    fp_bad "فشلت إعادة تشغيل PHP-FPM — جارٍ الاستعادة"
    fp_restore_all 1
    exit 1
fi

echo ""
if [[ "$ACTION" == "on" ]]; then
    fp_say "✔ سجل البطء مفعّل لـ ${DOMAIN}: كل طلب يتجاوز ${SLOW_SECS} ثوانٍ يُسجَّل مع مكدّس الاستدعاءات في:"
    fp_say "  ${SLOWLOG_PATH}"
    fp_say "  (يُنشأ الملف عند أول طلب بطيء — افتح «تشخيص PHP» بعد ساعات من الزيارات)"
else
    fp_say "✔ سجل البطء أُوقف لـ ${DOMAIN} (السجل القديم باقٍ: ${SLOWLOG_PATH})"
fi
exit 0
