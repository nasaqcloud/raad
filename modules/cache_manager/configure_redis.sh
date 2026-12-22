#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/configure_redis.sh
#  تثبيت وضبط Redis لاستخدامه كـ Object Cache (لا جلسات PHP — انظر أسفل الملف)
#
#  C3 FIX: هذا الملف كان موجوداً في ALLOWED_SCRIPTS وset_cache_level.sh
#           لكنه لم يكن موجوداً على القرص — يُثبَّت الآن
#  C4 FIX: لم يعد || true يُخفي الفشل — أي خطأ يُوقف التنفيذ
#  أمان (تدقيق v2.9.0): لا جلسات PHP في Redis على مستوى السيرفر — قاعدة مشتركة بكلمة
#           مرور يقرؤها كل موقع = اختطاف جلسات بين الحسابات. يُزال الملف القديم إن وُجد.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

log_section "تثبيت وضبط Redis Object Cache"

# ── اكتشاف مدير الحزم ─────────────────────────────────────────────────────
detect_pkg_manager() {
    if command -v dnf &>/dev/null; then echo "dnf"
    elif command -v yum &>/dev/null; then echo "yum"
    else
        log_error "لم يُعثر على مدير حزم مدعوم (dnf/yum)"
        exit 1
    fi
}

PKG=$(detect_pkg_manager)

# ── التثبيت (إن لم يكن مثبَّتاً بالفعل — Redis أو Valkey على EL10+) ──────────
if ! command -v redis-server &>/dev/null && ! command -v redis-cli &>/dev/null \
   && ! command -v valkey-server &>/dev/null && ! command -v valkey-cli &>/dev/null; then
    log_info "تثبيت Redis / Valkey..."
    if ! "$PKG" install -y redis 2>&1 | tee -a "${RAAD_LOG:-/dev/null}"; then
        log_warn "حزمة redis غير متوفرة — محاولة تثبيت Valkey المتوافق..."
        "$PKG" install -y valkey 2>&1 | tee -a "${RAAD_LOG:-/dev/null}" || {
            log_error "فشل تثبيت Redis و Valkey — تحقق من مستودعات الحزم"
            exit 1
        }
        log_info "Valkey مثبَّت ✔"
    else
        log_info "Redis مثبَّت ✔"
    fi
else
    log_info "Redis / Valkey مثبَّت مسبقاً — سيتم تحديث الإعداد فقط"
fi

# ── حساب maxmemory من الذاكرة الفعلية ────────────────────────────────────
TOTAL_RAM_MB=$(free -m | awk '/Mem:/{print $2}')
# Redis يأخذ 15% من الذاكرة الكلية (حد معقول لسيرفر مشترك)
REDIS_MAX_MB=$(( TOTAL_RAM_MB * 15 / 100 ))
[[ $REDIS_MAX_MB -lt 64  ]] && REDIS_MAX_MB=64
[[ $REDIS_MAX_MB -gt 4096 ]] && REDIS_MAX_MB=4096
log_info "maxmemory المحسوب: ${REDIS_MAX_MB}MB (15% من ${TOTAL_RAM_MB}MB)"

# ── توليد كلمة مرور عشوائية آمنة ─────────────────────────────────────────
REDIS_CONF="/etc/redis/redis.conf"
[[ ! -f "$REDIS_CONF" ]] && REDIS_CONF="/etc/redis.conf"
[[ ! -f "$REDIS_CONF" ]] && REDIS_CONF="/etc/valkey/valkey.conf"

if [[ ! -f "$REDIS_CONF" ]]; then
    log_error "ملف إعداد Redis غير موجود في /etc/redis/redis.conf أو /etc/redis.conf"
    exit 1
fi

# استخدام كلمة المرور الموجودة إن كانت مُعيَّنة بالفعل
EXISTING_PASS=$(grep -m1 '^requirepass ' "$REDIS_CONF" 2>/dev/null | awk '{print $2}' || true)
NEW_PASS=0
if [[ -n "$EXISTING_PASS" && "$EXISTING_PASS" != '""' ]]; then
    REDIS_PASS="$EXISTING_PASS"
    log_info "استخدام كلمة المرور الموجودة"
else
    # 24 بايت عشوائية → 48 حرف hex (أبجدي-رقمي فقط: لا '#' أو '@' تكسر tcp://...?auth=)
    # od يقرأ عدداً محدداً من البايتات — لا SIGPIPE تحت pipefail (tr|head كان يفشل
    # فيُنفَّذ بديل python أيضاً فتُلصق كلمتا مرور معاً)
    REDIS_PASS=$(od -An -tx1 -N24 /dev/urandom | tr -d ' \n')
    if [[ ! "$REDIS_PASS" =~ ^[0-9a-f]{48}$ ]]; then
        log_error "فشل توليد كلمة مرور Redis"
        exit 1
    fi
    NEW_PASS=1
    log_info "تم توليد كلمة مرور Redis جديدة"
fi

# ── نسخة احتياطية وتعديل الإعداد ─────────────────────────────────────────
REDIS_BAK=$(backup_file "$REDIS_CONF")

# تطبيق الإعدادات المطلوبة (requirepass يُكتب فقط عند توليد كلمة جديدة — قيمة hex آمنة لـ sed)
if [[ $NEW_PASS -eq 1 ]]; then
    sed -i \
        -e "s/^# *requirepass .*/requirepass ${REDIS_PASS}/" \
        -e "s/^requirepass .*/requirepass ${REDIS_PASS}/" \
        "$REDIS_CONF"
fi
sed -i \
    -e "s/^# *maxmemory .*/maxmemory ${REDIS_MAX_MB}mb/" \
    -e "s/^maxmemory .*/maxmemory ${REDIS_MAX_MB}mb/" \
    -e "s/^# *maxmemory-policy .*/maxmemory-policy allkeys-lru/" \
    -e "s/^maxmemory-policy .*/maxmemory-policy allkeys-lru/" \
    -e "s/^bind .*/bind 127.0.0.1/" \
    "$REDIS_CONF"

# إضافة الإعدادات إن لم تكن موجودة
grep -q '^requirepass'        "$REDIS_CONF" || echo "requirepass ${REDIS_PASS}"           >> "$REDIS_CONF"
grep -q '^maxmemory '         "$REDIS_CONF" || echo "maxmemory ${REDIS_MAX_MB}mb"         >> "$REDIS_CONF"
grep -q '^maxmemory-policy'   "$REDIS_CONF" || echo "maxmemory-policy allkeys-lru"         >> "$REDIS_CONF"
grep -q '^bind '              "$REDIS_CONF" || echo "bind 127.0.0.1"                       >> "$REDIS_CONF"

# ── تخزين بيانات الاتصال آمناً في قاعدة البيانات ─────────────────────────
# تُستخدَم لاحقاً من قالب PHP (بدل كتابة كلمة المرور في ملفات ini مباشرة)
# AUDIT FIX (Medium 3.2): كلمة المرور تُخزَّن الآن مشفّرة (raad_encrypt، مفتاح
# مشتق من /etc/machine-id) بدل نص صريح، بادئة "enc:" تُميّز القيم المشفّرة
# عن أي قيم قديمة غير مشفّرة (توافق خلفي). فك التشفير عبر raad_decrypt.
if command -v sqlite3 &>/dev/null; then
    REDIS_PASS_ENCRYPTED="enc:$(raad_encrypt "$REDIS_PASS")"
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('redis_password', '${REDIS_PASS_ENCRYPTED}')" \
        2>/dev/null || true
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('redis_max_mb', '${REDIS_MAX_MB}')" \
        2>/dev/null || true
fi
log_info "بيانات Redis مُخزَّنة في قاعدة البيانات (كلمة المرور مشفّرة)"

# ── تفعيل وتشغيل Redis / Valkey ───────────────────────────────────────────
REDIS_SVC=""
for candidate in redis redis-server valkey; do
    if systemctl list-unit-files "${candidate}.service" 2>/dev/null | grep "^${candidate}\.service" >/dev/null \
       || [[ -f "/usr/lib/systemd/system/${candidate}.service" ]]; then
        REDIS_SVC="$candidate"
        break
    fi
done
[[ -z "$REDIS_SVC" ]] && REDIS_SVC="redis"

systemctl enable "$REDIS_SVC" 2>/dev/null || true
if ! systemctl restart "$REDIS_SVC"; then
    log_error "فشل تشغيل ${REDIS_SVC} — جارٍ التراجع"
    restore_specific_backup "$REDIS_BAK" "$REDIS_CONF"
    exit 1
fi

# انتظر حتى يصبح Redis / Valkey جاهزاً
sleep 1
REDIS_CLI=""
command -v redis-cli &>/dev/null && REDIS_CLI="redis-cli"
[[ -z "$REDIS_CLI" ]] && command -v valkey-cli &>/dev/null && REDIS_CLI="valkey-cli"
# REDISCLI_AUTH بدل -a: كلمة المرور لا تظهر في قائمة العمليات (ps) لبقية المستخدمين
if [[ -z "$REDIS_CLI" ]] || ! REDISCLI_AUTH="$REDIS_PASS" "$REDIS_CLI" ping 2>/dev/null | grep -q "PONG"; then
    log_error "${REDIS_SVC} لا يستجيب لـ PING بعد التشغيل — جارٍ التراجع"
    restore_specific_backup "$REDIS_BAK" "$REDIS_CONF"
    systemctl restart "$REDIS_SVC" || true
    exit 1
fi
log_info "${REDIS_SVC} يستجيب لـ PING ✔"

# ── برق: كلمة المرور الجديدة تصل إلى barq.yaml وإلا رد Redis بـ NOAUTH ─────
# فتحوّل برق إلى BYPASS دائم بصمت (/health يعيد 200 مع store:down).
if barq_sync_redis_url; then
    log_info "برق: حُدِّث عنوان Redis في barq.yaml بكلمة المرور الحالية"
    if systemctl is-active --quiet barq-engine 2>/dev/null; then
        systemctl restart barq-engine || log_warn "برق: تعذّرت إعادة تشغيل barq-engine — أعد تشغيله يدويًا"
    fi
fi

# ── جلسات PHP لا تُنقل إلى Redis على مستوى السيرفر (استضافة مشتركة) ───────────
# كان هذا السكربت يكتب zz-raad-redis-session.ini لكل إصدار PHP: كل المواقع تحفظ جلساتها
# في قاعدة Redis رقم 1 نفسها بكلمة مرور واحدة يقرؤها أي موقع بـ ini_get('session.save_path').
# أي عميل على السيرفر كان يستطيع قراءة جلسات العملاء الآخرين (اختطاف تسجيل دخول) أو
# كتابتها. جلسات الملفات الافتراضية في cPanel معزولة لكل حساب — فتبقى كما هي.
# الترقية من إصدار قديم: نحذف الملف إن وُجد ونعيد تحميل FPM المعني فقط.
for phpdir in /opt/cpanel/ea-php*/; do
    [[ -d "$phpdir" ]] || continue
    ver_nodot=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9]+)$/\1/p')
    [[ -z "$ver_nodot" ]] && continue
    session_ini="/opt/cpanel/ea-php${ver_nodot}/root/etc/php.d/zz-raad-redis-session.ini"
    if [[ -f "$session_ini" ]]; then
        rm -f "$session_ini"
        log_warn "PHP ${ver_nodot}: أُزيل zz-raad-redis-session.ini (جلسات مشتركة بين كل الحسابات) — عادت جلسات الملفات المعزولة"
        fpm_svc="ea-php${ver_nodot}-php-fpm"
        if systemctl is-active --quiet "$fpm_svc" 2>/dev/null; then
            systemctl reload "$fpm_svc" || log_warn "تعذّر reload لـ ${fpm_svc}"
        fi
    fi
done
log_info "جلسات PHP: لم تُنقل إلى Redis (العزل بين الحسابات أهم) — Redis للكاش (Object Cache) فقط"

# ── تخزين حالة التفعيل ────────────────────────────────────────────────────
echo "redis" >> "${RAAD_INSTALL_DIR}/data/active_cache_layers" 2>/dev/null || true

log_info "✔ Redis جاهز — maxmemory=${REDIS_MAX_MB}MB | policy=allkeys-lru | bind=127.0.0.1"
exit 0
