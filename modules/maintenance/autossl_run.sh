#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/maintenance/autossl_run.sh — تشغيل فحص AutoSSL من cPanel الآن لكل المستخدمين
#
#  الاستخدام: autossl_run.sh
#  يستدعي /usr/local/cpanel/bin/autossl_check --all (أداة cPanel نفسها) — يجدّد الشهادات
#  القريبة من الانتهاء ويصدر شهادات للدومينات التي بلا SSL إن أمكن التحقق منها.
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

AUTOSSL_BIN="${RAAD_AUTOSSL_BIN:-/usr/local/cpanel/bin/autossl_check}"
[[ $# -eq 0 ]] || { echo "الاستخدام: autossl_run.sh" >&2; exit 2; }
[[ -n "${RAAD_MAINT_TEST:-}" ]] || require_root
[[ -x "$AUTOSSL_BIN" ]] || { log_error "AutoSSL غير متاح (${AUTOSSL_BIN})"; exit 1; }

log_info "تشغيل AutoSSL لكل المستخدمين — قد يستغرق دقائق على سيرفر كبير"
"$AUTOSSL_BIN" --all 2>&1 | tail -n 200
rc=${PIPESTATUS[0]}
if [[ $rc -ne 0 ]]; then
    log_error "autossl_check انتهى برمز ${rc}"
    exit 1
fi
log_info "✔ اكتمل. الشهادات الجديدة تظهر في WHM » Manage AutoSSL وفي هذه الصفحة بعد التحديث."
exit 0
