#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/monitoring_agent/elastic_fpm_watcher.sh — TICKET-011
#  يراقب Queue الـ PHP-FPM كل 30 ثانية ويُعدّل max_children ديناميكياً
#  يُشغَّل كـ systemd service دائم (raad-elastic-fpm.service)
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

POLL_INTERVAL=${RAAD_FPM_POLL:-30}
COOLDOWN_MINUTES=${RAAD_FPM_COOLDOWN:-5}
MAX_RAM_PCT=${RAAD_FPM_MAX_RAM_PCT:-70}
# مجلد root فقط — /tmp كان يسمح لأي مستخدم cPanel بزرع محتوى يُقيَّم داخل $(( )) كـ root
COOLDOWN_DIR="${RAAD_DATA_DIR}/fpm_cooldown"
mkdir -p "$COOLDOWN_DIR" && chmod 700 "$COOLDOWN_DIR"
COOLDOWN_FILE="${COOLDOWN_DIR}/cooldown"

log_info "Elastic FPM Watcher بدأ — polling كل ${POLL_INTERVAL}s"


# cPanel EA4 (pools لكل دومين): رفع max_children هنا يكتب system_pool_defaults.yaml فيغيّر
# **كل** مواقع السيرفر دفعة واحدة — وهذا ما ترفضه واجهة الضبط أصلًا (TuningController).
# الحد يُضبط لكل موقع من «تشخيص PHP». لا نعمل هنا إطلاقًا، والخروج 0 كي لا يعيد systemd التشغيل.
if cpanel_fpm_pools_managed; then
    log_warn "Elastic FPM: السيرفر يستخدم pools لكل دومين (cPanel EA4) — لا تعديل تلقائي على مستوى السيرفر. اضبط كل موقع من «تشخيص PHP»."
    exit 0
fi

while true; do
    # H2 FIX: اكتشاف إصدارات PHP ديناميكياً — ليس قائمة 8.3/8.4 ثابتة
    for phpdir in /opt/cpanel/ea-php*/; do
        [[ -d "$phpdir" ]] || continue
        ver=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9])([0-9]+)$/\1.\2/p')  # ea-php83 → 8.3؛ sed لا يفشل عند عدم التطابق
        [[ -z "$ver" ]] && continue
        PHP_SHORT="${ver//./}"
        FPM_SVC="ea-php${PHP_SHORT}-php-fpm"
        FPM_POOL="/opt/cpanel/ea-php${PHP_SHORT}/root/etc/php-fpm.d/www.conf"

        # تجاهل لو لا يوجد ما يُعدَّل (لا pools مُدارة من cPanel ولا www.conf)
        if ! cpanel_fpm_pools_managed && [[ ! -f "$FPM_POOL" ]]; then continue; fi
        ! systemctl is-active --quiet "$FPM_SVC" 2>/dev/null && continue

        # الطلبات الجارية والطابور من جداول المقابس (لا صفحة /fpm-status عبر HTTP)
        read -r ACTIVE QUEUE < <(fpm_socket_stats "^/opt/cpanel/ea-php${PHP_SHORT}/root/usr/var/run/php-fpm/" || true)
        [[ "$ACTIVE" =~ ^[0-9]+$ && "$QUEUE" =~ ^[0-9]+$ ]] || continue
        CURRENT_MAX=$(fpm_get_max_children "$PHP_SHORT")

        # حساب الحد الأقصى الآمن من RAM المتاح
        AVAIL_RAM_MB=$(free -m | awk '/Mem:/{print $7}')
        AVG_PROC_KB=$(ps -o rss= -C "php-fpm${PHP_SHORT}" 2>/dev/null | \
            awk '{sum+=$1; n++} END{if(n>0) printf "%d", sum/n; else print "40960"}')
        AVG_PROC_MB=$(( AVG_PROC_KB / 1024 ))
        [[ $AVG_PROC_MB -lt 20 ]] && AVG_PROC_MB=20

        MAX_SAFE=$(( AVAIL_RAM_MB * MAX_RAM_PCT / 100 / AVG_PROC_MB ))
        # EA4: القيمة تُطبَّق على كل pool دومين — نقسم الحد الآمن على عدد الـ pools
        cpanel_fpm_pools_managed && MAX_SAFE=$(( MAX_SAFE / $(fpm_pool_count) ))
        [[ $MAX_SAFE -lt 5 ]] && MAX_SAFE=5

        # ── رفع max_children إن كانت هناك Queue ───────────────────────────
        if [[ "$QUEUE" -gt 0 ]]; then
            # التحقق من Cooldown
            COOLDOWN_KEY="${COOLDOWN_FILE}_${PHP_SHORT}_up"
            LAST_CHANGE=0
            [[ -f "$COOLDOWN_KEY" ]] && LAST_CHANGE=$(cat "$COOLDOWN_KEY")
            [[ "$LAST_CHANGE" =~ ^[0-9]+$ ]] || LAST_CHANGE=0
            NOW=$(date +%s)
            ELAPSED=$(( (NOW - LAST_CHANGE) / 60 ))

            if [[ $ELAPSED -ge $COOLDOWN_MINUTES ]]; then
                NEW_MAX=$(( ACTIVE + 5 ))
                [[ $NEW_MAX -gt $MAX_SAFE ]] && NEW_MAX=$MAX_SAFE

                if [[ $NEW_MAX -gt $CURRENT_MAX ]]; then
                    # H4/C2/C4 FIX: تحديث كل pm.* معاً + reload داخل fpm_set_max_children
                    # (EA4: system_pool_defaults.yaml + php_fpm_config --rebuild)
                    if ! fpm_set_max_children "$PHP_SHORT" "$NEW_MAX"; then
                        log_warn "Elastic FPM: فشل تطبيق ${FPM_SVC} — إعادة القيمة السابقة"
                        # تجاهل فشل إعادة التطبيق الثاني (الخدمة لا تزال تعمل)
                        fpm_set_max_children "$PHP_SHORT" "$CURRENT_MAX" || true
                    else
                        echo "$NOW" > "$COOLDOWN_KEY"
                        log_info "Elastic FPM: PHP $ver max_children ${CURRENT_MAX}→${NEW_MAX} (queue=${QUEUE})"
                        sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
                            "INSERT INTO change_log (module, action, old_value, new_value, reason, applied_by)
                             VALUES ('elastic_fpm', 'adjust_max_children', '${CURRENT_MAX}', '${NEW_MAX}',
                                     'queue_saturation queue=${QUEUE}', 'auto_tuner')" 2>/dev/null || true
                    fi
                fi
            fi
        fi

        # ── خفض max_children تدريجياً في أوقات الهدوء ────────────────────
        if [[ "$QUEUE" -eq 0 && "$ACTIVE" -lt $(( CURRENT_MAX / 2 )) ]]; then
            COOLDOWN_KEY="${COOLDOWN_FILE}_${PHP_SHORT}_down"
            LAST_CHANGE=0
            [[ -f "$COOLDOWN_KEY" ]] && LAST_CHANGE=$(cat "$COOLDOWN_KEY")
            [[ "$LAST_CHANGE" =~ ^[0-9]+$ ]] || LAST_CHANGE=0
            NOW=$(date +%s)
            ELAPSED=$(( (NOW - LAST_CHANGE) / 60 ))

            # Cool-down مضاعف للتخفيض (10 دقائق)
            if [[ $ELAPSED -ge $(( COOLDOWN_MINUTES * 2 )) ]]; then
                MIN_SAFE=5
                NEW_MAX=$(( CURRENT_MAX - 3 ))
                [[ $NEW_MAX -lt $MIN_SAFE ]] && NEW_MAX=$MIN_SAFE

                if [[ $NEW_MAX -lt $CURRENT_MAX ]]; then
                    # H4 FIX: تناسق pm.* عند الخفض أيضاً (داخل fpm_set_max_children)
                    if ! fpm_set_max_children "$PHP_SHORT" "$NEW_MAX"; then
                        log_warn "Elastic FPM: فشل reload ${FPM_SVC} (خفض) — تجاهل"
                    else
                        echo "$NOW" > "$COOLDOWN_KEY"
                        log_info "Elastic FPM: PHP $ver max_children ${CURRENT_MAX}→${NEW_MAX} (idle scale-down)"
                    fi
                fi
            fi
        fi
    done

    sleep "$POLL_INTERVAL"
done
