#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/cpanel_hook.sh — Hook قياسي من cPanel (مرحلة post)
#
#  يُسجَّل بـ manage_hooks عند تفعيل نمط Nginx + Apache (nginx_sync.sh enable) على أحداث
#  إنشاء/حذف الحسابات والدومينات والشهادات، كي يعمل الدومين الجديد خلف Nginx فوراً بدل
#  انتظار دورة الـ cron (حتى 15 ثانية، ظهرت صفحة cPanel الافتراضية و404 في التجربة الحقيقية).
#
#  لا يُعطّل الحدث أبداً: يقرأ بيانات cPanel من stdin ويرميها، ثم يُطلق المزامنة في الخلفية
#  (بعد ثوانٍ، ريثما يُعيد cPanel بناء httpd.conf) ويخرج فوراً بنجاح. الـ cron يبقى شبكة أمان.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cat >/dev/null 2>&1 || true
if command -v setsid >/dev/null 2>&1; then
    setsid nohup bash -c "sleep ${RAAD_HOOK_DELAY:-3}; '${SCRIPT_DIR}/nginx_sync.sh' hook" </dev/null >/dev/null 2>&1 &
else
    nohup bash -c "sleep ${RAAD_HOOK_DELAY:-3}; '${SCRIPT_DIR}/nginx_sync.sh' hook" </dev/null >/dev/null 2>&1 &
fi
echo "1 raad: nginx sync queued"
exit 0
