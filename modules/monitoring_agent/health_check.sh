#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/monitoring_agent/health_check.sh
#  فحص صحة موحّد لكل خدمات السيرفر — يُستخدَم من TuningController وCron
#  يُخرج JSON منظّماً للاستهلاك من PHP API
#
#  C3 FIX: هذا الملف كان مُدرَجاً في CommandRunner::ALLOWED_SCRIPTS
#          لكن لم يكن موجوداً — أُنشئ الآن
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

# ── تعريف الخدمات المراد فحصها ────────────────────────────────────────────
declare -A SERVICES=(
    ["nginx"]="nginx"
    ["apache"]="httpd"
    ["mysql"]="mysqld"
    ["redis"]="redis"
    ["varnish"]="varnish"
    ["raad-monitor"]="raad-monitor"
    ["raad-dashboard"]="raad-dashboard"
)

# ── فحص PHP-FPM لكل إصدار مثبَّت ─────────────────────────────────────────
check_php_fpm_versions() {
    local results=()
    # اكتشاف إصدارات PHP الفعلية المثبتة ديناميكياً (إصلاح H2)
    for phpdir in /opt/cpanel/ea-php*/; do
        [[ -d "$phpdir" ]] || continue
        local ver
        ver=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9])([0-9]+)$/\1.\2/p')  # ea-php83 → 8.3؛ sed لا يفشل عند عدم التطابق
        [[ -z "$ver" ]] && continue
        local svc="ea-php${ver//./}-php-fpm"
        if systemctl is-active --quiet "$svc" 2>/dev/null; then
            results+=("\"php-fpm-${ver}\": {\"status\": \"active\", \"service\": \"${svc}\"}")
        else
            results+=("\"php-fpm-${ver}\": {\"status\": \"inactive\", \"service\": \"${svc}\"}")
        fi
    done
    printf '%s\n' "${results[@]}"
}

# ── فحص Redis ─────────────────────────────────────────────────────────────
check_redis() {
    local svc="" cli=""
    for candidate in redis redis-server valkey; do
        if systemctl is-active --quiet "$candidate" 2>/dev/null; then
            svc="$candidate"; break
        fi
    done
    if [[ -z "$svc" ]]; then
        echo '"redis": {"status": "inactive", "ping": null}'
        return
    fi
    command -v redis-cli &>/dev/null && cli="redis-cli"
    [[ -z "$cli" ]] && command -v valkey-cli &>/dev/null && cli="valkey-cli"
    if [[ -n "$cli" ]]; then
        local pong
        pong=$("$cli" ping 2>/dev/null || echo "FAIL")
        if [[ "$pong" == "PONG" ]]; then
            local mem
            mem=$("$cli" info memory 2>/dev/null | grep 'used_memory_human:' | cut -d: -f2 | tr -d '[:space:]' || echo "unknown")
            echo "\"redis\": {\"status\": \"active\", \"service\": \"${svc}\", \"ping\": \"PONG\", \"used_memory\": \"${mem}\"}"
        else
            echo "\"redis\": {\"status\": \"active\", \"service\": \"${svc}\", \"ping\": \"FAILED\"}"
        fi
    else
        echo "\"redis\": {\"status\": \"active\", \"service\": \"${svc}\", \"ping\": \"cli not found\"}"
    fi
}

# ── فحص MySQL ─────────────────────────────────────────────────────────────
check_mysql() {
    if ! systemctl is-active --quiet mysqld 2>/dev/null; then
        echo '"mysql": {"status": "inactive", "connections": null}'
        return
    fi
    local conns
    conns=$(mysql -sNe "SHOW STATUS LIKE 'Threads_connected'" 2>/dev/null | awk '{print $2}' || echo "null")
    echo "\"mysql\": {\"status\": \"active\", \"threads_connected\": ${conns:-null}}"
}

# ── فحص Varnish ────────────────────────────────────────────────────────────
check_varnish() {
    if ! systemctl is-active --quiet varnish 2>/dev/null; then
        echo '"varnish": {"status": "inactive", "port": null}'
        return
    fi
    # تحقق من أنه يستمع على 8090 (المنفذ الصحيح بعد إصلاح C5)
    local port
    port=$(ss -tlnp 2>/dev/null | grep varnish | grep -oP ':\K\d+' | head -1 || echo "unknown")
    echo "\"varnish\": {\"status\": \"active\", \"listening_port\": \"${port}\"}"
}

# ── تجميع النتائج وإخراج JSON ─────────────────────────────────────────────
TIMESTAMP=$(date -Is)
ALL_HEALTHY=true

declare -A SVC_STATUS

for name in "${!SERVICES[@]}"; do
    svc="${SERVICES[$name]}"
    if systemctl is-active --quiet "$svc" 2>/dev/null; then
        SVC_STATUS["$name"]="active"
    else
        SVC_STATUS["$name"]="inactive"
        ALL_HEALTHY=false
    fi
done

# ── بناء JSON ─────────────────────────────────────────────────────────────
echo "{"
echo "  \"timestamp\": \"${TIMESTAMP}\","
echo "  \"all_healthy\": ${ALL_HEALTHY},"
echo "  \"services\": {"
echo "    \"nginx\":   {\"status\": \"${SVC_STATUS[nginx]:-unknown}\"},"
echo "    \"apache\":  {\"status\": \"${SVC_STATUS[apache]:-unknown}\"},"
echo "    $(check_mysql),"
echo "    $(check_redis),"
echo "    $(check_varnish),"
echo "    \"raad-monitor\":   {\"status\": \"${SVC_STATUS[raad-monitor]:-unknown}\"},"
echo "    \"raad-dashboard\": {\"status\": \"${SVC_STATUS[raad-dashboard]:-unknown}\"}"
echo "  },"
echo "  \"php_fpm\": {"

# PHP-FPM لكل إصدار
php_entries=()
while IFS= read -r entry; do
    [[ -n "$entry" ]] && php_entries+=("    $entry")
done < <(check_php_fpm_versions)

if [[ ${#php_entries[@]} -gt 0 ]]; then
    for i in "${!php_entries[@]}"; do
        if [[ $i -lt $(( ${#php_entries[@]} - 1 )) ]]; then
            echo "    ${php_entries[$i]},"
        else
            echo "    ${php_entries[$i]}"
        fi
    done
else
    echo "    \"note\": \"no ea-php installations found\""
fi

echo "  },"
echo "  \"load_avg\": \"$(uptime | grep -oP 'load average: \K[\d., ]+' || echo 'unknown')\","
echo "  \"disk_snapshots_mb\": $(du -sm /opt/raad/snapshots 2>/dev/null | cut -f1 || echo 0)"
echo "}"

exit 0
