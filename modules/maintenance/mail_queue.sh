#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/maintenance/mail_queue.sh — إدارة طابور Exim
#
#  الاستخدام:
#    mail_queue.sh flush                محاولة تسليم كل الطابور الآن (exim -qff)
#    mail_queue.sh rm_frozen            حذف الرسائل المجمّدة (لن تُسلَّم أبداً)
#    mail_queue.sh rm_bounces           حذف الارتدادات (المرسل <>) العالقة
#    mail_queue.sh rm_sender <address>  حذف كل رسائل مرسل واحد (حساب مخترق يرسل سبام)
#
#  الواجهة لا تمرّر إلا مرسلاً ظهر في أعلى قائمة المرسلين في الطابور الحالي.
#  قائمة المعرّفات المحذوفة تُحفظ في ${RAAD_SNAPSHOTS_DIR}/mail (الرسائل نفسها لا تُستعاد).
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

EXIM_BIN="${RAAD_EXIM_BIN:-/usr/sbin/exim}"
EXIQGREP_BIN="${RAAD_EXIQGREP_BIN:-/usr/sbin/exiqgrep}"
SENDER_RE='^[A-Za-z0-9._%+=-]{1,64}@[A-Za-z0-9.-]{1,253}$'

usage() { echo "✘ ${1:-}" >&2; echo "الاستخدام: mail_queue.sh flush|rm_frozen|rm_bounces|rm_sender <address>" >&2; exit 2; }

ACTION="${1:-}"
case "$ACTION" in
    flush|rm_frozen|rm_bounces) [[ $# -eq 1 ]] || usage "${ACTION} لا يقبل وسائط" ;;
    rm_sender)
        [[ $# -eq 2 ]] || usage "rm_sender يحتاج عنواناً"
        [[ "$2" =~ $SENDER_RE ]] || usage "عنوان غير مقبول: $2"
        SENDER="$2" ;;
    *) usage "إجراء غير معروف: ${ACTION}" ;;
esac

[[ -n "${RAAD_MAINT_TEST:-}" ]] || require_root
[[ -x "$EXIM_BIN" ]] || { log_error "Exim غير مثبّت"; exit 1; }

# remove_ids <وصف> — يقرأ المعرّفات من stdin، يحفظها، ويحذفها دفعات
remove_ids() {
    local what="$1" list n
    mkdir -p "${RAAD_SNAPSHOTS_DIR}/mail" && chmod 700 "${RAAD_SNAPSHOTS_DIR}/mail"
    list="${RAAD_SNAPSHOTS_DIR}/mail/removed-${ACTION}-$(date +%Y%m%d-%H%M%S).txt"
    ( umask 077; grep -E '^[A-Za-z0-9-]{16,23}$' > "$list" )
    n=$(wc -l < "$list")
    if [[ "$n" -eq 0 ]]; then
        log_info "لا رسائل (${what}) — لا شيء لحذفه"
        return 0
    fi
    log_info "حذف ${n} رسالة (${what}) — المعرّفات محفوظة في ${list}"
    xargs -r -n 200 "$EXIM_BIN" -Mrm < "$list" >/dev/null 2>&1 || true
    log_info "✔ اكتمل. العدد الآن في الطابور: $("$EXIM_BIN" -bpc 2>/dev/null || echo '?')"
}

case "$ACTION" in
    flush)
        log_info "محاولة تسليم كل الرسائل الآن (exim -qff) — الرسائل التي ترفضها الوجهة تبقى"
        "$EXIM_BIN" -qff >/dev/null 2>&1 &
        log_info "✔ بدأت معالجة الطابور في الخلفية. حدّث الصفحة بعد دقيقة."
        ;;
    rm_frozen)
        [[ -x "$EXIQGREP_BIN" ]] || { log_error "exiqgrep غير متاح"; exit 1; }
        "$EXIQGREP_BIN" -z -i 2>/dev/null | remove_ids "مجمّدة" ;;
    rm_bounces)
        [[ -x "$EXIQGREP_BIN" ]] || { log_error "exiqgrep غير متاح"; exit 1; }
        "$EXIQGREP_BIN" -f '^<>$' -i 2>/dev/null | remove_ids "ارتدادات" ;;
    rm_sender)
        [[ -x "$EXIQGREP_BIN" ]] || { log_error "exiqgrep غير متاح"; exit 1; }
        # المرسل كـ regex حرفي: كل حرف خاص يُهرَّب (. + % = -)
        esc=$(printf '%s' "$SENDER" | sed 's/[][\.*^$+?(){}|/%=-]/\\&/g')
        "$EXIQGREP_BIN" -f "^<${esc}>$" -i 2>/dev/null | remove_ids "${SENDER}" ;;
esac
exit 0
