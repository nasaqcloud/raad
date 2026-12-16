#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/php_manager/php_pool_tune.sh — ضبط pool PHP-FPM لدومين واحد (من «تشخيص PHP»)
#
#  الاستخدام: php_pool_tune.sh <domain> <key=value> [key=value ...]
#             php_pool_tune.sh <domain> --reset          (حذف كل المفاتيح أدناه → افتراضيات cPanel)
#
#  المفاتيح المسموحة (أسماء YAML المسطّحة في cPanel — مؤكَّدة من جدول PHPFPM.pm) ومداها:
#    pm                        ondemand | dynamic | static
#    pm_max_children           1–200
#    pm_max_requests           0–100000
#    pm_process_idle_timeout   1–3600
#    pm_start_servers          0–200
#    pm_min_spare_servers      1–200
#    pm_max_spare_servers      1–200
#    request_terminate_timeout 0–3600
#
#  dynamic: min_spare ≤ start ≤ max_spare ≤ max_children و start ≥ 1. إن لم تُعطَ قيم الاحتياط
#  تُشتق: start = min_spare = max(2, ⌈mc/4⌉) (لا يتجاوز mc) · max_spare = mc — أقل من ذلك يجعل FPM
#  يقتل الخاملين فوق max_spare ثم يعيد ولادتهم (غير مرئي في السجل في وضع dynamic).
#
#  التدفق: نسخة احتياطية (@@RAAD_BACKUP@@) → كتابة YAML الدومين → php_fpm_config --rebuild
#  → تحقق من ملف الـ pool المُولَّد (present_ifdefault 0: غياب السطر = افتراضي cPanel) → إعادة تشغيل
#  PHP-FPM → أي فشل = استعادة YAML الأصلي + إعادة التوليد (+ إعادة التشغيل إن لزم).
#
#  رموز الخروج: 0 نجاح · 1 فشل (مع استعادة) · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"
# shellcheck disable=SC2034  # تقرؤه fpm_pool.sh
FP_TAG=php_pool_tune
source "$(dirname "$0")/../lib/fpm_pool.sh"

KEYS=(pm pm_max_children pm_max_requests pm_process_idle_timeout pm_start_servers pm_min_spare_servers pm_max_spare_servers request_terminate_timeout)

usage() {
    local msg="${1:-}"
    [[ -n "$msg" ]] && echo "✘ ${msg}" >&2
    echo "الاستخدام: php_pool_tune.sh <domain> <key=value>...  |  php_pool_tune.sh <domain> --reset" >&2
    echo "المفاتيح: ${KEYS[*]}" >&2
    exit 2
}

# المفتاح → التوجيه في ملف الـ pool
directive() {
    case "$1" in
        pm) echo "pm" ;;
        request_terminate_timeout) echo "request_terminate_timeout" ;;
        pm_*) echo "pm.${1#pm_}" ;;
    esac
}

# min max للمفاتيح العددية
range_of() {
    case "$1" in
        pm_max_children)           echo "1 200" ;;
        pm_max_requests)           echo "0 100000" ;;
        pm_process_idle_timeout)   echo "1 3600" ;;
        pm_start_servers)          echo "0 200" ;;
        pm_min_spare_servers)      echo "1 200" ;;
        pm_max_spare_servers)      echo "1 200" ;;
        request_terminate_timeout) echo "0 3600" ;;
    esac
}

# ── التحقق الصارم من الوسائط (قبل أي شيء آخر) ─────────────────────────────
[[ $# -ge 2 && $# -le 9 ]] || usage "عدد الوسائط غير صحيح"
DOMAIN="$1"; shift
fp_valid_domain "$DOMAIN" || usage "اسم دومين غير صالح: ${DOMAIN}"

RESET=0
declare -A SET=()
if [[ "$1" == "--reset" ]]; then
    [[ $# -eq 1 ]] || usage "--reset لا يقبل وسائط أخرى"
    RESET=1
else
    for arg in "$@"; do
        [[ "$arg" =~ ^([a-z_]+)=([a-z0-9]+)$ ]] || usage "صيغة غير صالحة: ${arg} (المطلوب key=value)"
        k="${BASH_REMATCH[1]}"; v="${BASH_REMATCH[2]}"
        [[ " ${KEYS[*]} " == *" ${k} "* ]] || usage "مفتاح غير مسموح: ${k}"
        [[ -z "${SET[$k]+x}" ]] || usage "مفتاح مكرر: ${k}"
        if [[ "$k" == "pm" ]]; then
            case "$v" in ondemand|dynamic|static) ;; *) usage "pm يجب أن يكون ondemand أو dynamic أو static" ;; esac
        else
            [[ "$v" =~ ^(0|[1-9][0-9]{0,5})$ ]] || usage "${k}: عدد صحيح مطلوب"
            read -r lo hi <<< "$(range_of "$k")"
            (( v >= lo && v <= hi )) || usage "${k}: خارج المدى ${lo}–${hi}"
        fi
        SET[$k]="$v"
    done
fi

require_root

fp_say "Raad — ضبط PHP-FPM: ${DOMAIN} $([[ $RESET -eq 1 ]] && echo '--reset' || echo "$*") — $(date '+%Y-%m-%d %H:%M:%S')"

fp_resolve_domain "$DOMAIN" || exit 1
fp_locate_pool || exit 1
fp_require_tools || exit 1

# القيمة الحالية لمفتاح من ملف الـ pool (أو افتراضي cPanel إن غاب السطر)
current() {
    local d v
    d=$(directive "$1")
    if v=$(fp_conf_value "$d"); then
        echo "${v%s}"
    else
        echo "${FP_DEFAULTS[$d]:-}"
    fi
}

# ── dynamic: اشتقاق/تحقق قيم الاحتياط ──────────────────────────────────────
if [[ $RESET -eq 0 ]]; then
    PM="${SET[pm]:-$(current pm)}"
    if [[ "$PM" == "dynamic" ]]; then
        MC="${SET[pm_max_children]:-$(current pm_max_children)}"
        [[ "$MC" =~ ^[0-9]+$ ]] || { fp_bad "تعذّرت قراءة pm.max_children الحالي"; exit 1; }
        # start = min_spare = max(2, ⌈mc/4⌉) (لا يتجاوز mc) · max_spare = mc
        # (max_spare أقل من max_children = FPM يقتل الخاملين فوقه ثم يولدهم مع الموجة التالية)
        D_START=$(( (MC + 3) / 4 )); (( D_START < 2 )) && D_START=2; (( D_START > MC )) && D_START=$MC
        D_MAX=$MC
        if [[ -z "${SET[pm_start_servers]+x}${SET[pm_min_spare_servers]+x}${SET[pm_max_spare_servers]+x}" ]]; then
            CUR_S=$(current pm_start_servers); CUR_MIN=$(current pm_min_spare_servers); CUR_MAX=$(current pm_max_spare_servers)
            # القيم الحالية تبقى إن كانت صالحة مع max_children الجديد، وإلا تُشتق
            if [[ "$(current pm)" == "dynamic" && "$CUR_S" =~ ^[0-9]+$ && "$CUR_MIN" =~ ^[0-9]+$ && "$CUR_MAX" =~ ^[0-9]+$ ]] \
               && (( CUR_S >= 1 && CUR_MIN <= CUR_S && CUR_S <= CUR_MAX && CUR_MAX <= MC )); then
                :
            else
                SET[pm_start_servers]=$D_START
                SET[pm_min_spare_servers]=$D_START
                SET[pm_max_spare_servers]=$D_MAX
                fp_say "(dynamic: اشتُقّت قيم الاحتياط: start=${D_START} min_spare=${D_START} max_spare=${D_MAX})"
            fi
        fi
        S="${SET[pm_start_servers]:-$(current pm_start_servers)}"
        MINS="${SET[pm_min_spare_servers]:-$(current pm_min_spare_servers)}"
        MAXS="${SET[pm_max_spare_servers]:-$(current pm_max_spare_servers)}"
        if ! (( S >= 1 && MINS <= S && S <= MAXS && MAXS <= MC )); then
            fp_bad "dynamic يتطلب: min_spare (${MINS}) ≤ start (${S}) ≤ max_spare (${MAXS}) ≤ max_children (${MC}) و start ≥ 1"
            exit 2
        fi
    fi
fi

# ── ملخص التغيير ──────────────────────────────────────────────────────────
PAIRS=()
LINES=""
STRIP=()   # تحديث جزئي: تُستبدل المفاتيح المُعطاة فقط، وتبقى تخصيصات الدومين الأخرى كما هي
if [[ $RESET -eq 1 ]]; then
    fp_say "إعادة كل المفاتيح إلى افتراضيات cPanel: ${KEYS[*]}"
    STRIP=("${KEYS[@]}")
else
    for k in "${KEYS[@]}"; do
        [[ -n "${SET[$k]+x}" ]] || continue
        d=$(directive "$k")
        fp_say "  ${d}: $(current "$k" || true) → ${SET[$k]}"
        PAIRS+=("${d}=${SET[$k]}")
        LINES+="${k}: ${SET[$k]}"$'\n'
        STRIP+=("$k")
    done
    LINES="${LINES%$'\n'}"
fi

fp_backup_yaml || exit 1
trap fp_cleanup EXIT
fp_write_yaml "$LINES" "${STRIP[@]}"

if ! fp_rebuild; then
    fp_bad "فشل php_fpm_config --rebuild"
    fp_restore_all 0
    exit 1
fi
if [[ $RESET -eq 1 ]]; then
    if grep -q 'HASH(' "$FP_POOL_CONF" 2>/dev/null; then
        fp_bad "ملف الـ pool المُولَّد غير صالح — أُعيد كل شيء كما كان"
        fp_restore_all 0
        exit 1
    fi
elif ! MISMATCH=$(fp_verify_pairs "${PAIRS[@]}"); then
    fp_bad "cPanel لم يطبّق الإعداد (${MISMATCH}) — أُعيد كل شيء كما كان"
    fp_restore_all 0
    exit 1
fi

if ! fp_restart; then
    fp_bad "فشلت إعادة تشغيل PHP-FPM — جارٍ الاستعادة"
    fp_restore_all 1
    exit 1
fi

echo ""
if [[ $RESET -eq 1 ]]; then
    fp_say "✔ أُعيد pool ${DOMAIN} إلى افتراضيات cPanel"
else
    fp_say "✔ طُبّق على ${DOMAIN}: ${PAIRS[*]}"
fi
fp_say "راقب الموقع ساعة ثم افتح «تشخيص PHP» مجدداً لمقارنة الطابور والتجدد."
exit 0
