#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/enable_http3.sh
#  تفعيل HTTP/3 (QUIC) كخيار متقدّم فوق أي نمط ويب سيرفر حالي يستخدم Nginx
#  كـ edge (nginx_only, nginx_apache, full_hybrid, adaptive_mesh, static_edge)
#  الاستخدام: enable_http3.sh <on|off>
#
#  AUDIT §5.2: القوالب الحالية تستخدم http2 فقط. Nginx 1.25+ يدعم
#  `listen 443 quic reuseport;`. يستحق أهمية خاصة للجمهور في السعودية/مصر
#  حيث زمن استجابة الشبكات الخلوية مرتفع نسبياً (QUIC يقلّل الـ round trips).
#
#  ملاحظة: هذا خيار متقدم منفصل عن الأنماط الأساسية بدل نمط سابع كامل — يُطبَّق
#  فوق أي نمط Nginx حالي عبر تعديل ملفات vhost المنشورة فعلياً في conf.d.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

MODE="${1:-on}"
case "$MODE" in
    on|off) ;;
    *) log_error "قيمة غير صحيحة: '$MODE'. الخيارات: on|off"; exit 1 ;;
esac

log_section "HTTP/3 (QUIC) — الوضع: $MODE"

# نمط Nginx + Apache (الافتراضي): conf.d/raad.conf يولّده nginx_sync.php ويعيد كتابته
# الـ cron كل 15 ثانية — أي تعديل هنا كان يُمحى بعد ثوانٍ والواجهة تقول «مُفعَّل».
# إلى أن يدعم المولّد HTTP/3 بنفسه: رفض صريح بدل نجاح كاذب.
PATTERN_FILE="${RAAD_PATTERN_FILE:-${RAAD_INSTALL_DIR}/data/current_pattern}"
if [[ "$MODE" == "on" && "$(cat "$PATTERN_FILE" 2>/dev/null || true)" == "nginx_apache" ]]; then
    log_error "HTTP/3 غير مدعوم بعد في نمط Nginx + Apache: إعداده يُولَّد تلقائيًا ويُعاد كل دقيقة،"
    log_error "فأي تعديل يدوي يُمحى. لا تغيير طُبِّق."
    exit 3
fi

ensure_nginx_installed

NGINX_CONF_D="/etc/nginx/conf.d"

# ── التحقق من دعم Nginx لـ HTTP/3 (يتطلب --with-http_v3_module) ──────────
if [[ "$MODE" == "on" ]]; then
    if ! nginx -V 2>&1 | grep "http_v3_module" >/dev/null; then
        log_error "نسخة Nginx الحالية غير مبنية بدعم http_v3_module."
        log_error "HTTP/3 يتطلب Nginx 1.25+ (مبني من nginx.org mainline أو حزمة تدعم QUIC صراحة)."
        log_error "لا تغيير طُبِّق — راجع: https://nginx.org/en/docs/http/ngx_http_v3_module.html"
        exit 1
    fi
fi

# raad.conf وraad-*.conf ملفات يولّدها nginx_sync — لا تُعدَّل هنا أبدًا
VHOST_FILES=$(find "$NGINX_CONF_D" -maxdepth 1 -type f -name "*.conf" \
    ! -name "raad-*" ! -name "raad.conf" 2>/dev/null || true)

if [[ -z "$VHOST_FILES" ]]; then
    log_warn "لم يُعثر على أي ملفات vhost في ${NGINX_CONF_D} — لا شيء لتعديله"
    exit 0
fi

CHANGED=0
BACKUPS=()

# reuseport مسموح مرة واحدة فقط لكل addr:port على مستوى Nginx كله — وضعه في
# كل vhost يُفشل nginx -t ("duplicate listen options"). لذا: أول vhost فقط يحمل
# reuseport (أو لا أحد إن كان موجوداً مسبقاً في ملف آخر من تشغيل سابق)
QUIC_RE='listen (\[::\]:)?443 quic( reuseport)?;'
REUSEPORT_SET=0
if grep -qE 'listen (\[::\]:)?443 quic reuseport;' $VHOST_FILES 2>/dev/null; then
    REUSEPORT_SET=1
fi

# يُدرج أسطر QUIC بعد أول سطر "listen ... 443 ssl" في الملف (IPv6 فقط إن وُجد listen [::]:443)
add_quic_lines() {
    local file="$1" opt="$2" has_v6=0 tmp
    grep -qE 'listen \[::\]:443 ssl' "$file" && has_v6=1
    tmp=$(mktemp "${file}.sf.XXXXXX")
    awk -v opt="$opt" -v v6="$has_v6" '
        function emit() {
            print "    listen 443 quic" opt ";"
            if (v6 == 1) print "    listen [::]:443 quic" opt ";"
            print "    http3 on;"
            print "    add_header Alt-Svc '\''h3=\":443\"; ma=86400'\'' always;"
            done = 1
        }
        {
            is443 = ($0 ~ /^[[:space:]]*listen[[:space:]]+(\[::\]:)?443[[:space:]]+ssl/)
            # الإدراج بعد آخر سطر متتالٍ من أسطر listen 443 ssl في أول server يحويها
            if (in_block && !is443 && !done) emit()
            print
            if (!done && is443) in_block = 1
        }
        END { if (in_block && !done) emit() }
    ' "$file" > "$tmp"
    cat "$tmp" > "$file"
    rm -f "$tmp"
}

while IFS= read -r vhost_file; do
    [[ -z "$vhost_file" ]] && continue

    # لا نلمس ملفات لا تحتوي أصلاً على listen 443 ssl (مثال: HTTP فقط)
    grep -qE 'listen (\[::\]:)?443 ssl' "$vhost_file" 2>/dev/null || continue

    if [[ "$MODE" == "on" ]]; then
        # تجنّب الإضافة المزدوجة لو طُبِّق الأمر أكثر من مرة
        grep -qE "$QUIC_RE" "$vhost_file" && continue

        bak=$(backup_file "$vhost_file") || { log_warn "فشل backup لـ $vhost_file — تخطي"; continue; }
        BACKUPS+=("${bak}:${vhost_file}")

        opt=""
        if [[ $REUSEPORT_SET -eq 0 ]]; then
            opt=" reuseport"
            REUSEPORT_SET=1
        fi
        add_quic_lines "$vhost_file" "$opt"
        log_info "  +HTTP/3: $(basename "$vhost_file")${opt:+ (reuseport)}"
        CHANGED=$(( CHANGED + 1 ))
    else
        grep -qE "$QUIC_RE" "$vhost_file" || continue

        bak=$(backup_file "$vhost_file") || { log_warn "فشل backup لـ $vhost_file — تخطي"; continue; }
        BACKUPS+=("${bak}:${vhost_file}")

        # إزالة أسطر QUIC/HTTP3 المُضافة سابقاً فقط
        sed -i -E \
            -e '/listen (\[::\]:)?443 quic( reuseport)?;/d' \
            -e '/^\s*http3 on;/d' \
            -e '/add_header Alt-Svc .h3=":443"; ma=86400. always;/d' \
            "$vhost_file"
        log_info "  -HTTP/3: $(basename "$vhost_file")"
        CHANGED=$(( CHANGED + 1 ))
    fi
done <<< "$VHOST_FILES"

if [[ $CHANGED -eq 0 ]]; then
    log_info "لا تغييرات مطلوبة (الحالة المطلوبة مُطبَّقة بالفعل على كل الـ vhosts)"
    exit 0
fi

# ── اختبار وإعادة تحميل — تراجع كامل عن كل الملفات لو فشل ────────────────
if ! nginx -t 2>/dev/null; then
    log_error "خطأ في إعداد Nginx بعد تعديل HTTP/3 — جارٍ التراجع عن كل الملفات"
    for entry in "${BACKUPS[@]}"; do
        restore_specific_backup "${entry%%:*}" "${entry#*:}" || true
    done
    exit 1
fi

systemctl reload nginx || {
    log_error "فشل reload Nginx — جارٍ التراجع عن كل الملفات"
    for entry in "${BACKUPS[@]}"; do
        restore_specific_backup "${entry%%:*}" "${entry#*:}" || true
    done
    exit 1
}

sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('http3_enabled', '$([[ "$MODE" == "on" ]] && echo 1 || echo 0)')" \
    2>/dev/null || true

log_info "✔ HTTP/3 (QUIC): ${MODE} — طُبِّق على ${CHANGED} vhost"
exit 0
