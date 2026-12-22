#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/cache_purge.sh — مسح كاش Nginx لرابط أو لدومين (بلا ngx_cache_purge)
#
#    cache_purge.sh url <url> [<url>...]     مسح روابط بعينها («.../blog/*» = كل ما تحت /blog/)
#    cache_purge.sh domain <domain> [/prefix]
#    cache_purge.sh barq                     كل كاش محرك برق
#    cache_purge.sh spool                    طلبات إضافة ووردبريس من /var/spool/raad-purge
#
#  المنطق كله في cache_purge.php (CachePurge + PurgeSpool) — هنا root وPHP فقط.
#  مسح الكاش كله: nginx_sync.sh purge (أو flush_cache.sh fastcgi).
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"
require_root

PHP=""
for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
    [[ -n "$p" && -x "$p" ]] && { PHP="$p"; break; }
done
[[ -n "$PHP" ]] || { log_error "لم يُعثر على PHP"; exit 1; }

exec "$PHP" "$(dirname "$0")/cache_purge.php" "$@"
