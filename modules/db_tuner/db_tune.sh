#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/db_tuner/db_tune.sh — ضبط MariaDB/MySQL بحسب القياس (من «تشخيص قواعد البيانات»)
#
#  الاستخدام: db_tune.sh <key=value> [key=value ...] [--restart]
#             db_tune.sh --reset [--restart]
#
#  يحلّ محل tune_mysql.sh الذي كان يختار القيم من حجم الذاكرة وحدها (light/medium/high):
#  ذلك المسار كان يرفع innodb_buffer_pool_size إلى 40% من RAM على سيرفر نسبة إصابته
#  99.99997%، ويضبط max_connections = 200 حيث الذروة الحقيقية 9، ويخصّص 64 MB لكاش
#  استعلامات مهجور وضار — بينما يترك 128 MB من key_buffer_size بلا أي عمل. لا بروفايلات هنا.
#
#  المفاتيح المسموحة ومداها (يجب أن تطابق DbTuning::KEYS):
#    innodb_buffer_pool_size        32M–64G     (بحسب الإصدار: حيّ أو ثابت)
#    key_buffer_size                0–16G       (حيّ)
#    max_connections                10–10000    (حيّ)
#    tmp_table_size                 1M–4G       (حيّ)
#    max_heap_table_size            16K–4G      (حيّ)
#    slow_query_log                 ON|OFF      (حيّ)
#    long_query_time                0–3600      (حيّ)
#    slow_query_log_file            /مسار.log   (حيّ)
#    innodb_log_file_size           4M–16G      (بحسب الإصدار: حيّ أو ثابت)
#    innodb_flush_log_at_trx_commit 0|1|2       (حيّ)
#    query_cache_size               0–1G        (حيّ)
#    query_cache_type               ON|OFF|DEMAND (ثابت)
#    table_open_cache               400–1000000 (حيّ)
#    thread_cache_size              0–16384     (حيّ)
#
#  التدفق: تحقق صارم → نسخ احتياطية للملفين (@@RAAD_BACKUP@@) → ضمان !includedir →
#  كتابة /etc/my.cnf.d/zz-raad-mysql.cnf (مع حفظ المفاتيح غير المُدارة) → فحص نحوي →
#  ضمان أن ملف Raad يسود على ما يُقرأ بعده في my.cnf (cPanel) →
#  تطبيق حيّ بـ SET GLOBAL لما يقبله → تدوير سجل البطء إن شُغِّل → الثابت يُذكر كـ «يتطلب إعادة تشغيل» ولا يُعاد التشغيل
#  تلقائياً أبداً. مع --restart فقط: إعادة تشغيل + انتظار عودة الخدمة، وإن لم تعد → استعادة
#  الملفين + إعادة تشغيل ثانية.
#
#  رموز الخروج: 0 نجاح · 1 فشل (مع استعادة) · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"
# shellcheck disable=SC2034  # تقرؤه my_cnf.sh
MC_TAG=db_tune
source "$(dirname "$0")/../lib/my_cnf.sh"

usage() {
    local msg="${1:-}"
    [[ -n "$msg" ]] && echo "✘ ${msg}" >&2
    echo "الاستخدام: db_tune.sh <key=value>... [--restart]  |  db_tune.sh --reset [--restart]" >&2
    echo "المفاتيح: $(mc_keys | tr '\n' ' ')" >&2
    exit 2
}

# ── التحقق الصارم من الوسائط (قبل أي شيء آخر) ─────────────────────────────
[[ $# -ge 1 && $# -le 16 ]] || usage "عدد الوسائط غير صحيح"

RESET=0
RESTART=0
declare -A SET=()
for arg in "$@"; do
    case "$arg" in
        --restart)
            [[ $RESTART -eq 0 ]] || usage "--restart مكرر"
            RESTART=1; continue ;;
        --reset)
            [[ $RESET -eq 0 ]] || usage "--reset مكرر"
            RESET=1; continue ;;
    esac
    [[ "$arg" =~ ^([a-z_]{1,40})=(.{1,220})$ ]] || usage "صيغة غير صالحة: ${arg} (المطلوب key=value)"
    k="${BASH_REMATCH[1]}"; v="${BASH_REMATCH[2]}"
    [[ -n "${MC_TYPE[$k]+x}" ]] || usage "مفتاح غير مسموح: ${k}"
    [[ -z "${SET[$k]+x}" ]] || usage "مفتاح مكرر: ${k}"
    # عند النجاح تطبع الدالة القيمة المطبَّعة فقط، وعند الفشل رسالة على stderr — ندمجهما
    norm=$(mc_validate_value "$k" "$v" 2>&1) || usage "$norm"
    SET[$k]="$norm"
done

if [[ $RESET -eq 1 ]]; then
    [[ ${#SET[@]} -eq 0 ]] || usage "--reset لا يُرسل مع مفاتيح"
else
    [[ ${#SET[@]} -ge 1 ]] || usage "لا مفاتيح للتطبيق"
fi

# فحوص بين المفاتيح (تطابق DbTuning::crossCheck)
if [[ -n "${SET[tmp_table_size]+x}" && -n "${SET[max_heap_table_size]+x}" ]]; then
    [[ "${SET[tmp_table_size]}" == "${SET[max_heap_table_size]}" ]] \
        || usage "tmp_table_size و max_heap_table_size يجب أن يتساويا (يسود الأصغر فعلياً)"
fi
if [[ "${SET[query_cache_type]:-}" != "" && "${SET[query_cache_type]}" != "OFF" && "${SET[query_cache_size]:-}" == "0" ]]; then
    usage "query_cache_type مفعَّل مع query_cache_size = 0 — تناقض"
fi
if [[ "${SET[slow_query_log]:-}" == "OFF" && -n "${SET[long_query_time]+x}" ]]; then
    usage "long_query_time بلا معنى مع slow_query_log = OFF"
fi

require_root

mc_say "Raad — ضبط قاعدة البيانات: $([[ $RESET -eq 1 ]] && echo '--reset' || echo "$*") — $(date '+%Y-%m-%d %H:%M:%S')"

mc_locate || exit 1
mc_backup_all || exit 1
mc_ensure_includedir || { mc_bad "تعذّر ضمان !includedir"; mc_restore_all; exit 1; }

if [[ $RESET -eq 1 ]]; then
    mc_say "حذف ملف Raad وإعادة كل المفاتيح المُدارة إلى ما قبل Raad"
    mc_remove_include || { mc_bad "تعذّر تعديل ${MC_MY_CNF}"; mc_restore_all; exit 1; }
    rm -f "$MC_RAAD_CNF"
else
    for k in $(mc_keys); do
        [[ -n "${SET[$k]+x}" ]] || continue
        mc_say "  ${k}: $(mc_current_file_value "$k" || true) → ${SET[$k]}"
    done
    mc_write SET || { mc_bad "فشلت كتابة ${MC_RAAD_CNF}"; mc_restore_all; exit 1; }
    if ! mc_validate; then
        mc_bad "أُعيد كل شيء كما كان (بلا لمس الخادم الحي)"
        mc_restore_all
        exit 1
    fi
    if ! mc_ensure_wins; then
        mc_bad "الضبط سيضيع بعد إعادة التشغيل — أُعيد كل شيء كما كان (بلا لمس الخادم الحي)"
        mc_restore_all
        exit 1
    fi
fi

# ── الخادم الحي: ما يُطبَّق الآن وما ينتظر إعادة التشغيل ───────────────────
SVC=$(mc_service || true)
if [[ -z "$SVC" ]]; then
    mc_say "⚠ MariaDB/MySQL غير نشط — الإعداد مكتوب وسيسري عند التشغيل"
elif [[ $RESET -eq 1 ]]; then
    mc_say "⚠ القيم الحيّة الحالية تبقى كما هي حتى إعادة تشغيل ${SVC} (لا نعرف قيم ما قبل Raad لنعيدها بـ SET GLOBAL)"
else
    mc_apply_dynamic SET
    if [[ ${#MC_DYNAMIC_APPLIED[@]} -gt 0 ]]; then
        mc_say "✔ طُبّق فوراً بلا إعادة تشغيل: ${MC_DYNAMIC_APPLIED[*]}"
    fi
    if [[ ${#MC_DYNAMIC_FAILED[@]} -gt 0 ]]; then
        mc_say "⚠ تعذّر تطبيقه حيّاً (سيسري بعد إعادة التشغيل): ${MC_DYNAMIC_FAILED[*]}"
    fi
    if [[ ${#MC_STATIC_PENDING[@]} -gt 0 ]]; then
        mc_say "⏳ يتطلب إعادة تشغيل MariaDB ليسري: ${MC_STATIC_PENDING[*]}"
        mc_say "   (لن يُعاد التشغيل تلقائياً — هذه قاعدة بيانات حيّة. أعد التشغيل في وقت هادئ أو استخدم --restart)"
    fi
fi

# ── إعادة التشغيل: بطلب صريح فقط ──────────────────────────────────────────
if [[ $RESTART -eq 1 ]]; then
    if [[ -z "$SVC" ]]; then
        mc_bad "لا خدمة نشطة لإعادة تشغيلها"
    elif ! mc_restart_verified; then
        mc_bad "الخدمة لم تعد — استعادة الإعداد السابق وإعادة التشغيل مجدداً"
        mc_restore_all
        if mc_restart_verified; then
            mc_say "✔ عاد الخادم بالإعداد السابق"
        else
            mc_bad "الخادم لم يعد حتى بالإعداد السابق — تدخّل يدوي مطلوب فوراً (journalctl -u ${SVC})"
        fi
        exit 1
    elif [[ $RESET -eq 0 ]]; then
        mc_report_live SET || true
    fi
fi

# ── سجل الاستعلامات البطيئة لا يعمل بلا تدوير ─────────────────────────────
if [[ $RESET -eq 1 || "${SET[slow_query_log]:-}" == OFF ]]; then
    mc_slowlog_rotate_off || true
elif [[ -n "$SVC" && ( "${SET[slow_query_log]:-}" == ON || ( -n "${SET[slow_query_log_file]+x}" && -f "$MC_SLOW_ROTATE" ) ) ]]; then
    mc_slowlog_rotate_on || true
fi

echo ""
if [[ $RESET -eq 1 ]]; then
    mc_say "✔ أُزيل ضبط Raad لقاعدة البيانات"
else
    mc_say "✔ طُبّق: $(for k in $(mc_keys); do [[ -n "${SET[$k]+x}" ]] && printf '%s=%s ' "$k" "${SET[$k]}"; done)"
fi
mc_say "افتح «تشخيص قواعد البيانات» بعد ساعة لمقارنة نسبة الإصابة والجداول المؤقتة."
exit 0
