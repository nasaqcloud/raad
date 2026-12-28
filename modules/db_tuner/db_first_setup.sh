#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/db_tuner/db_first_setup.sh — الإعداد الأول لقاعدة البيانات
#
#  الاستخدام: db_first_setup.sh plan        يعرض القيم وأسبابها (لا تغيير)
#             db_first_setup.sh apply       يعرضها ثم يطبّقها عبر db_tune.sh
#             db_first_setup.sh installer   من install.sh: يعرض ويسأل. بلا طرفية لا يغيّر شيئاً
#
#  القيم من القياس (حجم البيانات والذاكرة المتبقية) لا من حجم الذاكرة وحده، ولا يُمَس مفتاح ضبطه
#  صاحب السيرفر، ولا يُعاد تشغيل قاعدة البيانات. المنطق في DbFirstSetup.php.
#
#  رموز الخروج: 0 نجاح أو لا شيء · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
INSTALL_DIR="${RAAD_INSTALL_DIR:-/opt/raad}"
STATE="${INSTALL_DIR}/data/db_first_setup.declined"
TTY_DEV="${RAAD_TTY:-/dev/tty}"

usage() { echo "الاستخدام: db_first_setup.sh plan | apply | installer" >&2; exit 2; }
[[ $# -eq 1 ]] || usage
MODE="$1"
case "$MODE" in plan|apply|installer) ;; *) usage ;; esac
[[ $EUID -eq 0 || -n "${RAAD_CLI_TEST:-}" ]] || { echo "يجب التشغيل بصلاحيات root" >&2; exit 1; }

# رفضه المستخدم من قبل: التحديثات لا تعيد السؤال (raad db setup يبقى متاحاً)
[[ "$MODE" == installer && -f "$STATE" ]] && exit 0

PHP=""
for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
    [[ -n "$p" && -x "$p" ]] && { PHP="$p"; break; }
done
[[ -n "$PHP" ]] || { echo "لم يُعثر على PHP" >&2; exit 1; }

ARGS_FILE=$(mktemp) || exit 1
trap 'rm -f "$ARGS_FILE"' EXIT
rc=0
PLAN=$(timeout 120 "$PHP" "$HERE/db_first_setup.php" --args-file "$ARGS_FILE") || rc=$?
case "$rc" in
    0) ;;
    3) [[ "$MODE" == installer ]] || { echo "الإعداد الأول لقاعدة البيانات:"; echo "$PLAN"; }
       exit 0 ;;
    4) echo "$PLAN" >&2; [[ "$MODE" == installer ]] && exit 0; exit 1 ;;
    *) echo "تعذّر حساب الإعداد الأول لقاعدة البيانات" >&2; exit 1 ;;
esac
echo "الإعداد الأول لقاعدة البيانات (القيمة الحالية ← الجديدة):"
echo "$PLAN"

apply() {
    local args
    mapfile -t args < "$ARGS_FILE"
    [[ ${#args[@]} -gt 0 ]] || { echo "لا قيم للتطبيق" >&2; return 1; }
    echo
    # أسطر @@RAAD_…@@ عقد مع الواجهة، ولا معنى لها هنا
    { bash "$HERE/db_tune.sh" "${args[@]}" 2>&1 1>&3 | grep -v '^@@RAAD_' >&2; return "${PIPESTATUS[0]}"; } 3>&1
}

case "$MODE" in
    plan)  echo; echo "لم يتغير شيء. للتطبيق: raad db setup --yes"; exit 0 ;;
    apply) apply || exit 1; rm -f "$STATE"; exit 0 ;;
esac

# installer: سؤال على الطرفية فقط (curl | bash يشغل stdin بالسكربت نفسه)
if [[ ! -t 1 && -z "${RAAD_TTY:-}" ]] || ! ( : < "$TTY_DEV" ) 2>/dev/null; then
    echo "لم يتغير شيء. لتطبيقها متى شئت: raad db setup --yes"
    exit 0
fi
printf 'تطبيق هذه القيم الآن؟ لا يُعاد تشغيل قاعدة البيانات، ويمكن التراجع. [y/N] '
ans=""
if ! read -r -t 120 ans < "$TTY_DEV"; then
    echo; echo "بلا إجابة: لم يتغير شيء. لتطبيقها متى شئت: raad db setup --yes"
    exit 0
fi
case "$ans" in
    y|Y|yes|YES|Yes|نعم) apply || exit 1 ;;
    *) mkdir -p "$(dirname "$STATE")" && : > "$STATE"
       echo "لم يتغير شيء. لتطبيقها متى شئت: raad db setup --yes" ;;
esac
exit 0
