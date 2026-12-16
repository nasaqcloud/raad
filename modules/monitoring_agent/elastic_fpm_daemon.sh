#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/monitoring_agent/elastic_fpm_daemon.sh — TICKET-011 (Daemon Edition)
#  نسخة محسّنة من elastic_fpm_watcher.sh تُسجّل نفسها كـ systemd service
#
#  الاستخدام:
#    --install   يكتب ملف الـ unit ويُمكّن الخدمة ثم يخرج
#    (بدون flag)  يشغّل حلقة المراقبة (الوضع الافتراضي عند تشغيل الـ service)
#
#  الإصلاحات المُدرجة:
#    H2 — اكتشاف إصدارات PHP ديناميكياً من /opt/cpanel/ea-php*/
#    H4 — تحديث pm.start_servers / pm.min_spare_servers / pm.max_spare_servers معاً
#    C4 — فشل systemctl reload يُسجَّل ويُعيد القيمة السابقة (لا || true صامت)
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

# ── ثوابت الـ service ──────────────────────────────────────────────────────
readonly UNIT_NAME="raad-elastic-fpm"
readonly UNIT_FILE="/etc/systemd/system/${UNIT_NAME}.service"
readonly DAEMON_PATH="/opt/raad/modules/monitoring_agent/elastic_fpm_daemon.sh"

# ── مسار ملف الـ unit (heredoc) ────────────────────────────────────────────
UNIT_CONTENT="[Unit]
Description=Raad — Elastic FPM Watcher
After=network.target

[Service]
Type=simple
ExecStart=${DAEMON_PATH}
Restart=on-failure
RestartSec=10
User=root

[Install]
WantedBy=multi-user.target"

# ══════════════════════════════════════════════════════════════════════════════
#  --install : تسجيل الـ daemon كـ systemd service
# ══════════════════════════════════════════════════════════════════════════════
if [[ "${1:-}" == "--install" ]]; then
    require_root

    log_section "تثبيت systemd service: ${UNIT_NAME}"

    # كتابة ملف الـ unit
    log_info "كتابة ${UNIT_FILE}"
    printf '%s\n' "$UNIT_CONTENT" > "$UNIT_FILE"
    chmod 644 "$UNIT_FILE"

    # إعادة تحميل systemd وتمكين الخدمة وتشغيلها
    log_info "تحميل systemd وتمكين الخدمة وتشغيلها"
    systemctl daemon-reload
    systemctl enable "${UNIT_NAME}"
    systemctl restart "${UNIT_NAME}"

    log_info "تم تثبيت ${UNIT_NAME} بنجاح وهو يعمل الآن"
    exit 0
fi

# ══════════════════════════════════════════════════════════════════════════════
#  وضع الـ Daemon: حلقة مراقبة PHP-FPM
# ══════════════════════════════════════════════════════════════════════════════
require_root

# ── متغيرات الضبط (قابلة للتجاوز عبر متغيرات البيئة) ─────────────────────
POLL_INTERVAL=${RAAD_FPM_POLL:-30}          # الفاصل الزمني بين كل فحص (ثانية)
COOLDOWN_MINUTES=${RAAD_FPM_COOLDOWN:-5}    # فترة الانتظار بعد كل تعديل (دقيقة)
MAX_RAM_PCT=${RAAD_FPM_MAX_RAM_PCT:-70}     # الحد الأقصى من RAM للـ FPM (%)
MIN_CHILDREN=5                             # الحد الأدنى المطلق لـ max_children
# مجلد root فقط — /tmp كان يسمح لأي مستخدم cPanel بزرع محتوى يُقيَّم داخل $(( )) كـ root
COOLDOWN_DIR="${RAAD_DATA_DIR}/fpm_cooldown"
mkdir -p "$COOLDOWN_DIR" && chmod 700 "$COOLDOWN_DIR"
COOLDOWN_FILE="${COOLDOWN_DIR}/cooldown"

log_info "Elastic FPM Daemon بدأ — polling كل ${POLL_INTERVAL}s"

# ── تطبيق pm.max_children: عبر fpm_set_max_children (common.sh) ──────────
# EA4: system_pool_defaults.yaml + php_fpm_config --rebuild (pools الدومينات الفعلية)
# fallback: www.conf + قيم pm.* المشتقة (H4) ثم reload

# ── الدالة المساعدة: تسجيل التعديل في SQLite ────────────────────────────
_log_change() {
    local ver="$1" old_val="$2" new_val="$3" reason="$4"
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT INTO change_log (module, action, old_value, new_value, reason, applied_by)
         VALUES ('elastic_fpm', 'adjust_max_children', '${old_val}', '${new_val}',
                 '${reason} php=${ver}', 'auto_tuner')" 2>/dev/null || true
}

# ══════════════════════════════════════════════════════════════════════════════
#  الحلقة الرئيسية
# ══════════════════════════════════════════════════════════════════════════════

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

        # تجاهل لو لا يوجد ما يُعدَّل (لا pools مُدارة من cPanel ولا www.conf) أو الخدمة متوقفة
        if ! cpanel_fpm_pools_managed && [[ ! -f "$FPM_POOL" ]]; then continue; fi
        ! systemctl is-active --quiet "$FPM_SVC" 2>/dev/null && continue

        # الطلبات الجارية والطابور من جداول المقابس (لا صفحة /fpm-status عبر HTTP)
        read -r ACTIVE QUEUE < <(fpm_socket_stats "^/opt/cpanel/ea-php${PHP_SHORT}/root/usr/var/run/php-fpm/" || true)
        [[ "$ACTIVE" =~ ^[0-9]+$ && "$QUEUE" =~ ^[0-9]+$ ]] || continue
        CURRENT_MAX=$(fpm_get_max_children "$PHP_SHORT")

        # ── حساب الحد الأقصى الآمن من RAM المتاح ────────────────────────
        AVAIL_RAM_MB=$(free -m | awk '/Mem:/{print $7}')
        AVG_PROC_KB=$(ps -o rss= -C "php-fpm${PHP_SHORT}" 2>/dev/null | \
            awk '{sum+=$1; n++} END{if(n>0) printf "%d", sum/n; else print "40960"}')
        AVG_PROC_MB=$(( AVG_PROC_KB / 1024 ))
        [[ $AVG_PROC_MB -lt 20 ]] && AVG_PROC_MB=20

        # MAX_SAFE: الحد الأقصى بناءً على MAX_RAM_PCT من الـ RAM المتاح
        MAX_SAFE=$(( AVAIL_RAM_MB * MAX_RAM_PCT / 100 / AVG_PROC_MB ))
        # EA4: القيمة تُطبَّق على كل pool دومين — نقسم الحد الآمن على عدد الـ pools
        cpanel_fpm_pools_managed && MAX_SAFE=$(( MAX_SAFE / $(fpm_pool_count) ))
        [[ $MAX_SAFE -lt $MIN_CHILDREN ]] && MAX_SAFE=$MIN_CHILDREN

        # ══════════════════════════════════════════════════════════════════
        #  رفع max_children: عندما يوجد queue غير صفري
        # ══════════════════════════════════════════════════════════════════
        if [[ "$QUEUE" -gt 0 ]]; then

            # فحص فترة الـ cooldown للرفع
            COOLDOWN_KEY="${COOLDOWN_FILE}_${PHP_SHORT}_up"
            LAST_CHANGE=0
            [[ -f "$COOLDOWN_KEY" ]] && LAST_CHANGE=$(cat "$COOLDOWN_KEY")
            [[ "$LAST_CHANGE" =~ ^[0-9]+$ ]] || LAST_CHANGE=0
            NOW=$(date +%s)
            ELAPSED=$(( (NOW - LAST_CHANGE) / 60 ))

            if [[ $ELAPSED -ge $COOLDOWN_MINUTES ]]; then
                # رفع +5 من الحد الحالي
                NEW_MAX=$(( CURRENT_MAX + 5 ))
                [[ $NEW_MAX -gt $MAX_SAFE ]] && NEW_MAX=$MAX_SAFE

                if [[ $NEW_MAX -gt $CURRENT_MAX ]]; then
                    # H4/C4 FIX: تطبيق + reload داخل fpm_set_max_children؛ الفشل يُعيد القيمة السابقة
                    if ! fpm_set_max_children "$PHP_SHORT" "$NEW_MAX"; then
                        log_error "Elastic FPM: فشل reload ${FPM_SVC} (رفع) — إعادة max_children إلى ${CURRENT_MAX}"

                        # إعادة القيمة السابقة لـ max_children (وقيم pm.* المقابلة لها)
                        fpm_set_max_children "$PHP_SHORT" "$CURRENT_MAX" || \
                            log_warn "Elastic FPM: فشل reload ${FPM_SVC} بعد استعادة القيمة السابقة"
                    else
                        echo "$NOW" > "$COOLDOWN_KEY"
                        log_info "Elastic FPM [رفع]: PHP $ver max_children ${CURRENT_MAX}→${NEW_MAX} (queue=${QUEUE}, safe_max=${MAX_SAFE})"
                        _log_change "$ver" "$CURRENT_MAX" "$NEW_MAX" "queue_saturation queue=${QUEUE}"
                    fi
                else
                    log_warn "Elastic FPM: PHP $ver وصلت الحد الآمن (MAX_SAFE=${MAX_SAFE}), queue=${QUEUE}"
                fi
            fi
        fi

        # ══════════════════════════════════════════════════════════════════
        #  خفض max_children: queue=0 والـ active أقل من نصف الحد الأقصى
        # ══════════════════════════════════════════════════════════════════
        if [[ "$QUEUE" -eq 0 && "$ACTIVE" -lt $(( CURRENT_MAX / 2 )) ]]; then

            # فحص فترة الـ cooldown للخفض (ضعف وقت الرفع لتجنب التذبذب)
            COOLDOWN_KEY="${COOLDOWN_FILE}_${PHP_SHORT}_down"
            LAST_CHANGE=0
            [[ -f "$COOLDOWN_KEY" ]] && LAST_CHANGE=$(cat "$COOLDOWN_KEY")
            [[ "$LAST_CHANGE" =~ ^[0-9]+$ ]] || LAST_CHANGE=0
            NOW=$(date +%s)
            ELAPSED=$(( (NOW - LAST_CHANGE) / 60 ))

            # Cooldown مضاعف للتخفيض
            if [[ $ELAPSED -ge $(( COOLDOWN_MINUTES * 2 )) ]]; then
                NEW_MAX=$(( CURRENT_MAX - 3 ))
                [[ $NEW_MAX -lt $MIN_CHILDREN ]] && NEW_MAX=$MIN_CHILDREN

                if [[ $NEW_MAX -lt $CURRENT_MAX ]]; then
                    # H4/C4 FIX: تطبيق + reload داخل fpm_set_max_children؛ الفشل يُعيد القيمة السابقة
                    if ! fpm_set_max_children "$PHP_SHORT" "$NEW_MAX"; then
                        log_error "Elastic FPM: فشل reload ${FPM_SVC} (خفض) — إعادة max_children إلى ${CURRENT_MAX}"

                        # إعادة القيمة السابقة لـ max_children (وقيم pm.* المقابلة لها)
                        fpm_set_max_children "$PHP_SHORT" "$CURRENT_MAX" || \
                            log_warn "Elastic FPM: فشل reload ${FPM_SVC} بعد استعادة القيمة السابقة (خفض)"
                    else
                        echo "$NOW" > "$COOLDOWN_KEY"
                        log_info "Elastic FPM [خفض]: PHP $ver max_children ${CURRENT_MAX}→${NEW_MAX} (idle scale-down, active=${ACTIVE})"
                        _log_change "$ver" "$CURRENT_MAX" "$NEW_MAX" "idle_scale_down active=${ACTIVE}"
                    fi
                fi
            fi
        fi

    done  # نهاية حلقة إصدارات PHP

    sleep "$POLL_INTERVAL"
done
