#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/db_tuner/db_watch.sh — المتابعة التلقائية لقاعدة البيانات
#
#  الاستخدام: db_watch.sh tick                من cron كل ساعة: حراسة آخر تغيير، والفحص اليومي في أهدأ ساعة
#             db_watch.sh status              الوضع والتنبيهات وآخر تغيير
#             db_watch.sh off|alert|safe      إيقاف · تنبيه فقط (الافتراضي) · تطبيق الآمن
#             db_watch.sh undo                يعيد آخر تغيير طبّقته المتابعة (الملف والقيمة الحيّة)
#
#  القرار في DbWatch.php والتطبيق عبر db_tune.sh. لا يعيد تشغيل قاعدة البيانات، ولا يمس جداول أو فهارس.
#  رموز الخروج: 0 نجاح أو لا شيء · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
source "$HERE/../lib/common.sh"
export RAAD_INSTALL_DIR
DATA="${RAAD_INSTALL_DIR}/data"

usage() { echo "الاستخدام: db_watch.sh tick | status | off | alert | safe | undo" >&2; exit 2; }
[[ $# -eq 1 ]] || usage
case "$1" in tick|status|off|alert|safe|undo) ;; *) usage ;; esac
[[ -n "${RAAD_CLI_TEST:-}" ]] || require_root

PHP=""
for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
    [[ -n "$p" && -x "$p" ]] && { PHP="$p"; break; }
done
[[ -n "$PHP" ]] || { echo "لم يُعثر على PHP" >&2; exit 1; }
[[ -d "$DATA" ]] || { echo "مجلد البيانات غير موجود: ${DATA}" >&2; exit 1; }

[[ "$1" == status ]] && exec "$PHP" "$HERE/db_watch.php" status
exec 9>"${DATA}/.db_watch.lock" || exit 1
if [[ "$1" == tick ]]; then
    flock -n 9 || exit 0
    # القفل لا يُورَّث: db_tune.sh قد يشغّل خدمة تبقى بعدنا
    timeout 300 "$PHP" "$HERE/db_watch.php" tick 9>&-
else
    flock -w 60 9 || { echo "المتابعة تعمل الآن، أعد المحاولة بعد دقيقة" >&2; exit 1; }
    timeout 300 "$PHP" "$HERE/db_watch.php" "$1" 9>&-
fi
