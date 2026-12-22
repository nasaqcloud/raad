#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/maintenance/nginx_custom.sh — حفظ قواعد Nginx الخاصة بعد اختبارها
#
#  الاستخدام: nginx_custom.sh custom_rules|custom_http
#
#  النص الجديد يكتبه PHP (NginxCustom::stage) في ${RAAD_DATA_DIR}/staging/nginx-<key>.conf.
#  التدفق: نسخة احتياطية (@@RAAD_BACKUP@@ للتراجع من الواجهة) → وضع الجديد → nginx -t →
#  الفشل: إعادة الأصل كما كان + طباعة خطأ nginx · النجاح: reload إن كان Nginx يعمل.
#  رموز الخروج: 0 نجاح · 1 فشل (الأصل مُعاد) · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

SYS_ROOT="${RAAD_SYS_ROOT:-}"
NGINX_BIN="${RAAD_NGINX_BIN:-nginx}"
STAGING="${RAAD_DATA_DIR}/staging"

[[ $# -eq 1 ]] || { echo "الاستخدام: nginx_custom.sh custom_rules|custom_http" >&2; exit 2; }
case "$1" in
    custom_rules) TARGET="${SYS_ROOT}/etc/nginx/raad/custom_rules.conf" ;;
    custom_http)  TARGET="${SYS_ROOT}/etc/nginx/conf.d/raad-custom-http.conf" ;;
    *) echo "✘ ملف غير مسموح: $1" >&2; exit 2 ;;
esac
SRC="${STAGING}/nginx-$1.conf"

[[ -n "${RAAD_MAINT_TEST:-}" ]] || require_root
[[ -f "$SRC" && ! -L "$SRC" ]] || { log_error "لا ملف مرحلي: ${SRC}"; exit 1; }
(( $(stat -c %s "$SRC") <= 262144 )) || { log_error "الملف المرحلي أكبر من 256 KB"; exit 1; }
command -v "$NGINX_BIN" >/dev/null 2>&1 || { log_error "Nginx غير مثبّت — لا يمكن اختبار القواعد"; exit 1; }

mkdir -p "$(dirname "$TARGET")"
BAK=""
HAD=0
if [[ -f "$TARGET" ]]; then
    HAD=1
    BAK=$(backup_file "$TARGET") || { log_error "تعذّر أخذ نسخة احتياطية — لم يُغيَّر شيء"; exit 1; }
else
    backup_file "$TARGET"   # غير موجود: يعلن إنشاءه للتراجع من الواجهة
fi

install -m 0644 "$SRC" "$TARGET" || { log_error "تعذّرت كتابة ${TARGET}"; exit 1; }

if ! out=$("$NGINX_BIN" -t 2>&1); then
    if [[ $HAD -eq 1 ]]; then
        restore_specific_backup "$BAK" "$TARGET" >/dev/null
    else
        rm -f "$TARGET"
    fi
    log_error "nginx -t رفض القواعد — أُعيد الملف السابق كما كان. لم يتغيّر شيء على السيرفر."
    echo "$out" | head -n 30
    exit 1
fi
rm -f "$SRC"
log_info "✔ nginx -t ناجح: ${TARGET#"$SYS_ROOT"}"

if [[ -n "${RAAD_MAINT_TEST:-}" ]]; then
    log_info "(اختبار) لا reload"
elif systemctl is-active --quiet nginx 2>/dev/null; then
    systemctl reload nginx && log_info "✔ أُعيد تحميل Nginx — القواعد سارية الآن"
else
    log_warn "Nginx لا يعمل حالياً — حُفظت القواعد وستسري عند تشغيله"
fi
exit 0
