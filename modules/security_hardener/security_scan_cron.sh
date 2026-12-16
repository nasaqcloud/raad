#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/security_scan_cron.sh — فحص الأمان المُجدوَل (ملفات فقط)
#  يُجدوَل من install.sh. لا يُجري فحص التمويه: ذاك إجراء صريح من الواجهة.
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
# shellcheck source=../lib/common.sh
source "$(dirname "$0")/../lib/common.sh"

php_bin() {
    local p
    for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
        [[ -n "$p" && -x "$p" ]] && { echo "$p"; return 0; }
    done
    return 1
}

PHP=$(php_bin) || { log_error "لم يُعثر على PHP لتشغيل فحص الأمان"; exit 1; }
exec "$PHP" "$(dirname "$0")/security_scan_cron.php"
