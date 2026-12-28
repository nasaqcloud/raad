#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/db_tuner/db_sample.sh — كم استعلاماً يحتاج كل طلب؟ عيّنة قصيرة من كل الاستعلامات
#
#  الاستخدام: db_sample.sh <10|20|60>     (ثوانٍ)
#
#  يشغّل general_log في ملف مؤقت بجانب بيانات الخادم، ثم يوقفه ويلخّصه ويحذفه. الملف المؤقت فيه نص
#  الاستعلامات كما هو (لا يقرؤه إلا mysql وroot)، والملخص المحفوظ data/db_sample.json بلا أي قيم.
#
#  الحماية من نسيانه يعمل (قرص يمتلئ): trap عند أي خروج، ومراقب مستقل يوقفه حتى لو قُتل السكربت،
#  وسقف لحجم الملف، ولا يبدأ إن كان general_log يعمل أصلاً أو كانت المساحة قليلة.
#
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"
HERE="$(cd "$(dirname "$0")" && pwd)"
MYSQL_BIN="${RAAD_MYSQL_BIN:-mysql}"
OUT="${RAAD_DB_SAMPLE_FILE:-${RAAD_INSTALL_DIR}/data/db_sample.json}"
MAX_MB="${RAAD_DB_SAMPLE_MAX_MB:-200}"
SECS="${1:-}"
case "$#:$SECS" in 1:10|1:20|1:60) ;; *) echo "الاستخدام: db_sample.sh 10|20|60" >&2; exit 2 ;; esac
[[ -n "${RAAD_DB_MAINTAIN_TEST:-}" ]] || require_root

q() { "$MYSQL_BIN" --batch --skip-column-names -e "$1"; }
PHP=""
for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
    [[ -n "$p" && -x "$p" ]] && { PHP="$p"; break; }
done
[[ -n "$PHP" ]] || { log_error "لم يُعثر على PHP"; exit 1; }

IFS=$'\t' read -r WAS_ON OLD_FILE OLD_OUT DATADIR < <(q "SELECT @@global.general_log, @@global.general_log_file, @@global.log_output, @@global.datadir" 2>/dev/null)
[[ -n "${DATADIR:-}" ]] || { log_error "تعذّر الاتصال بـ MariaDB/MySQL (/root/.my.cnf)"; exit 1; }
[[ "$WAS_ON" == 0 ]] || { log_error "general_log يعمل من قبل (شغّله أحد غير رعد) — لم نلمسه"; exit 1; }
[[ "$OLD_OUT" == FILE ]] || { log_error "log_output = ${OLD_OUT}: العيّنة تحتاج FILE — لم يتغير شيء"; exit 1; }
[[ "$OLD_FILE" != *\'* && "$OLD_FILE" != *\\* && -d "$DATADIR" ]] || { log_error "مسار سجل غير متوقع — لم يتغير شيء"; exit 1; }
AVAIL=$(df -PBM "$DATADIR" 2>/dev/null | awk 'NR==2{print $4+0}')
(( ${AVAIL:-0} >= MAX_MB * 4 )) || { log_error "مساحة القرص الحرة قليلة (${AVAIL:-؟} MB) — لم تبدأ العيّنة"; exit 1; }

LOG="${DATADIR%/}/raad-sample.$$.${RANDOM}${RANDOM}.log"
STOP_SQL="SET GLOBAL general_log=OFF; SET GLOBAL general_log_file='${OLD_FILE}'"
stopped=0; WATCH=""
stop_log() {
    (( stopped )) && return 0
    for _ in 1 2 3; do q "$STOP_SQL" >/dev/null 2>&1 && { stopped=1; return 0; }; sleep 1; done
    log_error "تعذّر إيقاف general_log — أوقفه يدوياً: mysql -e \"SET GLOBAL general_log=OFF\""
    return 1
}
cleanup() {
    # الملف لا يُحذف قبل إيقاف السجل: الخادم يظل يكتب في ملف محذوف. وإن فشل الإيقاف يبقى المراقب ليعيد المحاولة
    if stop_log; then
        rm -f -- "$LOG"
        [[ -n "$WATCH" ]] && kill "$WATCH" 2>/dev/null
    fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM HUP

# المراقب: جلسة مستقلة. يوقف السجل إن بقي على ملفنا بعد المهلة (السكربت قُتل بـ SIGKILL مثلاً)
setsid bash -c '
    sleep "$1"
    for i in 1 2 3 4 5 6; do
        f=$("$2" --batch --skip-column-names -e "SELECT @@global.general_log_file" 2>/dev/null) || { sleep 10; continue; }
        [[ "$f" == "$3" ]] && { "$2" -e "$4" >/dev/null 2>&1 || { sleep 10; continue; }; }
        rm -f -- "$3"; exit 0
    done' _ $(( SECS + 30 )) "$MYSQL_BIN" "$LOG" "$STOP_SQL" </dev/null >/dev/null 2>&1 &
WATCH=$!

log_info "عيّنة ${SECS} ثانية من كل الاستعلامات…"
q "SET GLOBAL general_log_file='${LOG}'; SET GLOBAL general_log=ON" || { log_error "رفض الخادم تشغيل general_log"; exit 1; }
START=$(date +%s)
end=$(( START + SECS )); early=0
while (( $(date +%s) < end )); do
    sleep 1
    size=$(stat -c %s "$LOG" 2>/dev/null || echo 0)
    if (( size > MAX_MB * 1048576 )); then early=1; log_warn "بلغ الملف ${MAX_MB} MB — انتهت العيّنة مبكراً"; break; fi
done
TOOK=$(( $(date +%s) - START ))
stop_log || exit 1
[[ -s "$LOG" ]] || { log_error "لم يكتب الخادم أي استعلام في ${LOG}"; exit 1; }
timeout 300 "$PHP" -d memory_limit=512M "$HERE/db_wp_report.php" --sample "$LOG" "$TOOK" "$early" "$OUT" || { log_error "تعذّر تلخيص العيّنة"; exit 1; }
log_info "✔ حُذف ملف العيّنة، وgeneral_log متوقف كما كان"
