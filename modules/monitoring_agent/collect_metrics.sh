#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/monitoring_agent/collect_metrics.sh
#  يجمع مقاييس السيرفر كل 60 ثانية ويحفظها في SQLite
#  يُشغَّل كـ systemd service دائم أو بـ --once للاختبار
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

DAEMON_MODE=0
INTERVAL=${RAAD_COLLECT_INTERVAL:-60}

[[ "${1:-}" == "--daemon" ]] && DAEMON_MODE=1
[[ "${1:-}" == "--once"   ]] && INTERVAL=0

# ── دالة جمع المقاييس ─────────────────────────────────────────────────────
collect_once() {
    # CPU Load (1 minute)
    local cpu_load
    cpu_load=$(awk '{print $1}' /proc/loadavg 2>/dev/null || echo "0")

    # RAM
    local ram_used_mb
    ram_used_mb=$(free -m | awk '/Mem:/{print $3}' || echo "0")

    # Disk I/O (KB/s) — آخر 1 ثانية
    local disk_read_kb=0 disk_write_kb=0
    if [[ -f /proc/diskstats ]]; then
        # نقرأ مرتين بفاصل 1 ثانية لحساب المعدل
        read1=$(awk '{sum+=$6+$10} END{print sum}' /proc/diskstats 2>/dev/null || echo 0)
        sleep 1
        read2=$(awk '{sum+=$6+$10} END{print sum}' /proc/diskstats 2>/dev/null || echo 0)
        disk_read_kb=$(( (read2 - read1) / 2 ))
    fi

    # MySQL Connections
    local mysql_conn=0
    if command -v mysql &>/dev/null; then
        mysql_conn=$(mysql -e "SHOW STATUS LIKE 'Threads_connected'" 2>/dev/null \
            | awk '/Threads_connected/{print $2}' || echo "0")
    fi

    # PHP-FPM: الطلبات الجارية والطابور لكل pools السيرفر من جداول المقابس (انظر
    # fpm_socket_stats في common.sh). صفحة /fpm-status-X عبر HTTP لا وجود لها على cPanel.
    local fpm_active=0 fpm_queue=0
    read -r fpm_active fpm_queue < <(fpm_socket_stats || true)
    [[ "$fpm_active" =~ ^[0-9]+$ ]] || fpm_active=0
    [[ "$fpm_queue" =~ ^[0-9]+$ ]] || fpm_queue=0

    # Cache Hit Ratio — M3 FIX: قراءة من سجلات Nginx مع حد أدنى للعيّنات
    local cache_hit_ratio=0
    if command -v nginx &>/dev/null; then
        local hits misses total
        # قراءة آخر 10000 سطر فقط (أداء) بدل الملف كاملاً
        hits=$(tail -n 10000 /var/log/nginx/access.log 2>/dev/null | grep -cF 'HIT'    || true)
        misses=$(tail -n 10000 /var/log/nginx/access.log 2>/dev/null | grep -cE 'MISS|BYPASS|EXPIRED' || true)
        # grep -c يطبع 0 ويخرج بـ 1 عند عدم التطابق — "|| echo 0" كان يُنتج "0\n0"
        hits=${hits:-0}; misses=${misses:-0}
        total=$(( hits + misses ))
        # M3 FIX: نحتاج على الأقل 100 طلب لحساب النسبة (تجنّب قيمة مضللة)
        if [[ $total -ge 100 ]]; then
            cache_hit_ratio=$(awk "BEGIN{printf \"%.4f\", $hits / $total}")
        else
            # لا يكفي عيّنات — نقرأ القيمة الأخيرة من DB إن وُجدت
            local last_ratio
            last_ratio=$(sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
                "SELECT cache_hit_ratio FROM metric_sample ORDER BY ts DESC LIMIT 1" 2>/dev/null || echo "0")
            cache_hit_ratio="${last_ratio:-0}"
        fi
    fi

    # Varnish Hit Rate — M3 FIX: إضافة مقياس Varnish إن كان مثبَّتاً
    local varnish_hit_ratio=0
    if command -v varnishstat &>/dev/null && systemctl is-active --quiet varnish 2>/dev/null; then
        local v_hits v_miss
        v_hits=$(varnishstat -1 -f MAIN.cache_hit  2>/dev/null | awk '{print $NF}' || echo "0")
        v_miss=$(varnishstat -1 -f MAIN.cache_miss  2>/dev/null | awk '{print $NF}' || echo "0")
        local v_total=$(( v_hits + v_miss ))
        [[ $v_total -gt 0 ]] && varnish_hit_ratio=$(awk "BEGIN{printf \"%.4f\", $v_hits / $v_total}")
    fi

    # MySQL Slow Queries
    local mysql_slow=0
    if command -v mysql &>/dev/null; then
        mysql_slow=$(mysql -e "SHOW GLOBAL STATUS LIKE 'Slow_queries'" 2>/dev/null \
            | awk '/Slow_queries/{print $2}' || echo "0")
    fi

    # ── حفظ في SQLite ────────────────────────────────────────────────────
    local db_path="${RAAD_DATA_DIR}/metrics.db"
    if [[ -f "$db_path" ]]; then
        sqlite3 "$db_path" <<SQL
INSERT INTO metric_sample
    (cpu_load_1m, ram_used_mb, disk_io_read_kb, disk_io_write_kb,
     mysql_connections, php_fpm_active_workers, php_fpm_queue_len, cache_hit_ratio)
VALUES
    (${cpu_load}, ${ram_used_mb}, ${disk_read_kb}, ${disk_write_kb},
     ${mysql_conn}, ${fpm_active}, ${fpm_queue}, ${cache_hit_ratio});
SQL
        # تحديث إحصائيات Varnish و Slow Queries في current_config (لا توجد أعمدة لها في metric_sample)
        sqlite3 "$db_path" \
            "INSERT OR REPLACE INTO current_config (key, value) VALUES
             ('varnish_hit_ratio', '${varnish_hit_ratio}'),
             ('mysql_slow_queries', '${mysql_slow}')" 2>/dev/null || true
    fi

    # ── استدعاء alert_sender إن وُجد (M3 FIX: إرسال فعلي بدل كتابة DB فقط) ─
    local alert_script="${RAAD_INSTALL_DIR}/engine/alert_sender.py"
    if [[ -x "$alert_script" ]]; then
        python3 "$alert_script" \
            --cpu "$cpu_load" \
            --ram "$ram_used_mb" \
            --queue "$fpm_queue" \
            2>/dev/null || true  # فشل الإرسال لا يوقف جمع المقاييس
    fi

    # ── التنبيهات الذكية ──────────────────────────────────────────────────
    check_alerts "$cpu_load" "$ram_used_mb"
}

# ── التنبيهات ────────────────────────────────────────────────────────────
check_alerts() {
    local cpu="$1" ram_mb="$2"
    local total_ram
    total_ram=$(free -m | awk '/Mem:/{print $2}')
    local ram_pct=$(( ram_mb * 100 / total_ram ))

    # CPU > 80% (alert مخزَّن في DB فقط — الإرسال عبر PHP Controller)
    if (( $(echo "$cpu > 3.0" | awk '{print ($1 > $3)}') )); then
        sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
            "INSERT OR IGNORE INTO current_config (key, value) VALUES ('alert_cpu_high', '$(date -Is)')" 2>/dev/null || true
    fi

    # RAM > 90%
    if (( ram_pct > 90 )); then
        log_warn "⚠️ RAM عالية: ${ram_pct}%"
        sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
            "INSERT OR IGNORE INTO current_config (key, value) VALUES ('alert_ram_high', '$(date -Is)')" 2>/dev/null || true
    fi
}

# ── تشغيل ────────────────────────────────────────────────────────────────
if [[ "$DAEMON_MODE" -eq 1 ]]; then
    log_info "Monitoring Agent بدأ (daemon mode) — كل ${INTERVAL}s"
    while true; do
        collect_once
        sleep "$INTERVAL"
    done
else
    collect_once
    log_info "✔ تم جمع المقاييس"
fi
