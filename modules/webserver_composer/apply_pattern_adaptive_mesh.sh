#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/apply_pattern_adaptive_mesh.sh
#  النمط الأذكى: يُحلّل مواصفات السيرفر والحمل الحالي ويختار
#  النمط الأمثل تلقائياً من بين الأنماط المتوفرة
#
#  منطق الاختيار:
#  ┌──────────────────┬─────────────────────────────────────────────┐
#  │ RAM < 2GB        │ nginx_apache (أخف نمط ممكن)                │
#  │ RAM 2-8GB        │ nginx_apache (افتراضي) أو nginx_only        │
#  │ RAM 8-16GB       │ full_hybrid (Varnish) أو nginx_only         │
#  │ RAM > 16GB       │ full_hybrid أو nginx_litespeed (لو OLS مثبت)│
#  │ + إذا كان الـ    │ adaptive يُضيف FastCGI Cache دائماً          │
#  │   cache_hit < 50%│ على أي نمط مختار                            │
#  └──────────────────┴─────────────────────────────────────────────┘
#
#  C3 FIX: الملف لم يكن موجوداً رغم إدراجه في ALLOWED_SCRIPTS
#  C2 FIX: backup في متغيّرات محلية — لا حالة عامة
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root
require_no_proxy_conflict

# لا تعطيل لـ nginx_sync هنا: كل سكربت نمط بديل يعطّله بنفسه عند الانتقال الفعلي.
# تعطيله قبل التقييم (حتى 3.1.0) كان يحذف raad.conf ثم يخرج «لا حاجة للتغيير» إن
# بقي nginx_apache هو الأفضل — فتبقى Nginx بلا إعداد وكل المواقع معطلة.

log_section "Adaptive Mesh — اختيار النمط الأمثل تلقائياً"

# ── 1. قراءة مواصفات السيرفر ─────────────────────────────────────────────
TOTAL_RAM_MB=$(free -m | awk '/Mem:/{print $2}')
CPU_CORES=$(nproc 2>/dev/null || grep -c ^processor /proc/cpuinfo)
LOAD_AVG=$(awk '{printf "%.1f", $1}' /proc/loadavg)
LOAD_NORM=$(awk -v la="$LOAD_AVG" -v c="$CPU_CORES" 'BEGIN{printf "%.0f", (la/c)*100}')

log_info "مواصفات: RAM=${TOTAL_RAM_MB}MB | CPU=${CPU_CORES} cores | Load=${LOAD_AVG} (${LOAD_NORM}% normalized)"

# ── 2. قراءة بيانات الأداء من SQLite (إن توفرت) ─────────────────────────
RAAD_DB="${RAAD_DATA_DIR}/metrics.db"
CACHE_HIT_RATIO=50  # افتراضي
AVG_PHP_QUEUE=0
CURRENT_PATTERN=""

if command -v sqlite3 &>/dev/null && [[ -f "$RAAD_DB" ]]; then
    CACHE_HIT_RATIO=$(sqlite3 "$RAAD_DB" \
        "SELECT CAST(AVG(cache_hit_ratio)*100 AS INTEGER) FROM metric_sample
         WHERE ts >= datetime('now','-48 hours')" 2>/dev/null || echo "50")
    [[ -z "$CACHE_HIT_RATIO" || "$CACHE_HIT_RATIO" == "NULL" ]] && CACHE_HIT_RATIO=50

    AVG_PHP_QUEUE=$(sqlite3 "$RAAD_DB" \
        "SELECT CAST(AVG(php_fpm_queue_len) AS INTEGER) FROM metric_sample
         WHERE ts >= datetime('now','-24 hours')" 2>/dev/null || echo "0")
    [[ -z "$AVG_PHP_QUEUE" || "$AVG_PHP_QUEUE" == "NULL" ]] && AVG_PHP_QUEUE=0

    CURRENT_PATTERN=$(sqlite3 "$RAAD_DB" \
        "SELECT value FROM current_config WHERE key='webserver_pattern'" 2>/dev/null || echo "")
fi

log_info "بيانات الأداء: cache_hit=${CACHE_HIT_RATIO}% | avg_php_queue=${AVG_PHP_QUEUE} | current_pattern=${CURRENT_PATTERN:-غير محدد}"

# ── 2.5 قراءة نوع التخزين وعدد الدومينات النشطة (AUDIT §5.2) ─────────────
# نوع التخزين: مُكتشَف فعلياً في server_profile (عبر hardware_profiler.py)
# لكنه لم يكن يُستخدَم إطلاقاً في خوارزمية الاختيار — الآن يُقرأ ويُستخدَم.
DISK_TYPE="ssd"  # افتراضي متحفّظ لو تعذّرت القراءة
if command -v sqlite3 &>/dev/null && [[ -f "$RAAD_DB" ]]; then
    DISK_TYPE=$(sqlite3 "$RAAD_DB" \
        "SELECT disk_type FROM server_profile ORDER BY id DESC LIMIT 1" 2>/dev/null || echo "ssd")
    [[ -z "$DISK_TYPE" ]] && DISK_TYPE="ssd"
fi

# عدد الدومينات النشطة: سيرفر بـ 200 دومين صغير مختلف عن سيرفر بموقع واحد ثقيل
ACTIVE_DOMAIN_COUNT=$(cpanel_list_active_domains 2>/dev/null | grep -c . || true)

log_info "بنية التخزين والدومينات: disk_type=${DISK_TYPE} | active_domains=${ACTIVE_DOMAIN_COUNT}"

# ── 3. اكتشاف الخدمات المثبَّتة ──────────────────────────────────────────
OLS_INSTALLED=0
VARNISH_INSTALLED=0
REDIS_INSTALLED=0

[[ -f /usr/local/lsws/bin/lshttpd ]] && OLS_INSTALLED=1
command -v varnishd &>/dev/null && VARNISH_INSTALLED=1 || true
command -v redis-cli &>/dev/null && REDIS_INSTALLED=1 || true

log_info "الخدمات: OLS=${OLS_INSTALLED} | Varnish=${VARNISH_INSTALLED} | Redis=${REDIS_INSTALLED}"

# ── 4. خوارزمية اختيار النمط ─────────────────────────────────────────────
#    يُعطي كل نمط نقاطاً — يُختار الأعلى
declare -A PATTERN_SCORE
PATTERN_SCORE[nginx_apache]=0
PATTERN_SCORE[nginx_only]=0
PATTERN_SCORE[full_hybrid]=0
PATTERN_SCORE[nginx_litespeed]=0

# أ) RAM
if   [[ $TOTAL_RAM_MB -lt 2048 ]]; then
    PATTERN_SCORE[nginx_apache]=$(( ${PATTERN_SCORE[nginx_apache]} + 40 ))
elif [[ $TOTAL_RAM_MB -lt 4096 ]]; then
    PATTERN_SCORE[nginx_apache]=$(( ${PATTERN_SCORE[nginx_apache]} + 20 ))
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 25 ))
elif [[ $TOTAL_RAM_MB -lt 8192 ]]; then
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 30 ))
    PATTERN_SCORE[nginx_apache]=$(( ${PATTERN_SCORE[nginx_apache]} + 15 ))
    [[ $VARNISH_INSTALLED -eq 1 ]] && PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} + 20 ))
elif [[ $TOTAL_RAM_MB -lt 16384 ]]; then
    PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} + 30 ))
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 20 ))
    [[ $OLS_INSTALLED -eq 1 ]] && PATTERN_SCORE[nginx_litespeed]=$(( ${PATTERN_SCORE[nginx_litespeed]} + 25 ))
else
    # سيرفر كبير
    [[ $OLS_INSTALLED -eq 1 ]] && PATTERN_SCORE[nginx_litespeed]=$(( ${PATTERN_SCORE[nginx_litespeed]} + 40 ))
    [[ $VARNISH_INSTALLED -eq 1 ]] && PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} + 35 ))
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 20 ))
fi

# ب) Cache hit ratio منخفض يُفضّل الأنماط ذات كاش أقوى
if [[ $CACHE_HIT_RATIO -lt 40 ]]; then
    PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} + 15 ))
    PATTERN_SCORE[nginx_litespeed]=$(( ${PATTERN_SCORE[nginx_litespeed]} + 10 ))
fi

# ج) PHP Queue مرتفع يُفضّل nginx_only (أسرع مباشرة) أو OLS
if [[ $AVG_PHP_QUEUE -gt 3 ]]; then
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 15 ))
    [[ $OLS_INSTALLED -eq 1 ]] && PATTERN_SCORE[nginx_litespeed]=$(( ${PATTERN_SCORE[nginx_litespeed]} + 20 ))
fi

# د) Load مرتفع يُفضّل الحل الأخف
if [[ $LOAD_NORM -gt 80 ]]; then
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 10 ))
    PATTERN_SCORE[nginx_apache]=$(( ${PATTERN_SCORE[nginx_apache]} - 5 ))
fi

# د-2) نوع التخزين (AUDIT §5.2 — SSD/NVMe المكتشَف فعلياً لكنه لم يكن يُستخدَم)
# HDD: I/O بطيء لكاش FastCGI المبني على القرص → نُفضّل طبقة كاش في الذاكرة
#      (Varnish عبر full_hybrid) لتقليل الاعتماد على قراءة/كتابة القرص البطيء
# NVMe: I/O سريع جداً → طبقة Varnish الإضافية في full_hybrid أقل أهمية؛
#       نمط أخف (nginx_only) يكفي لأن قراءة FastCGI Cache من NVMe شبه فورية
case "$DISK_TYPE" in
    hdd)
        PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} + 15 ))
        ;;
    nvme)
        PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 10 ))
        PATTERN_SCORE[nginx_apache]=$(( ${PATTERN_SCORE[nginx_apache]} + 5 ))
        ;;
    *) ;;  # ssd: لا تعديل — سلوك متوازن كالافتراضي الحالي
esac

# د-3) عدد الدومينات النشطة (AUDIT §5.2 — سيرفر بـ 200 دومين صغير يختلف عن
#      سيرفر بموقع واحد ثقيل، ولم يكن هذا المعامل مُستخدَماً إطلاقاً)
# دومينات كثيرة (استضافة مشتركة نموذجية): الأنماط الأبسط (نمط واحد على كل
# الدومينات دون Varnish منفصل لكل vhost) أسهل صيانة وأقل استهلاكاً للذاكرة
if [[ $ACTIVE_DOMAIN_COUNT -gt 50 ]]; then
    PATTERN_SCORE[nginx_apache]=$(( ${PATTERN_SCORE[nginx_apache]} + 15 ))
    PATTERN_SCORE[nginx_only]=$(( ${PATTERN_SCORE[nginx_only]} + 15 ))
    PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} - 10 ))
elif [[ $ACTIVE_DOMAIN_COUNT -gt 0 && $ACTIVE_DOMAIN_COUNT -le 3 ]]; then
    # موقع واحد أو موقعان ثقيلان — استثمار كامل طاقة الكاش يستحق العناء
    PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} + 15 ))
    [[ $OLS_INSTALLED -eq 1 ]] && PATTERN_SCORE[nginx_litespeed]=$(( ${PATTERN_SCORE[nginx_litespeed]} + 10 ))
fi

# هـ) لو OLS غير مثبَّت — نُلغي نمط nginx_litespeed تماماً
[[ $OLS_INSTALLED -eq 0 ]] && PATTERN_SCORE[nginx_litespeed]=-999

# و) لو Varnish غير مثبَّت — نُقلّص نقاط full_hybrid
[[ $VARNISH_INSTALLED -eq 0 ]] && PATTERN_SCORE[full_hybrid]=$(( ${PATTERN_SCORE[full_hybrid]} - 20 ))

# ── 5. اختيار الفائز ──────────────────────────────────────────────────────
BEST_PATTERN=""
BEST_SCORE=-9999
for pattern in nginx_apache nginx_only full_hybrid nginx_litespeed; do
    score=${PATTERN_SCORE[$pattern]}
    log_info "  نمط '${pattern}': ${score} نقطة"
    if [[ $score -gt $BEST_SCORE ]]; then
        BEST_SCORE=$score
        BEST_PATTERN=$pattern
    fi
done

log_info "✦ النمط المختار: ${BEST_PATTERN} (${BEST_SCORE} نقطة)"

# تحقق أن النمط لم يتغير (تجنّب إعادة تطبيق نفس الإعداد)
if [[ "$BEST_PATTERN" == "$CURRENT_PATTERN" ]]; then
    log_info "النمط الحالي هو '${BEST_PATTERN}' بالفعل — لا حاجة للتغيير"
    # لكن تحقق من FastCGI Cache
else
    # ── 6. تطبيق النمط المختار ─────────────────────────────────────────────
    COMPOSER_DIR="${RAAD_INSTALL_DIR}/modules/webserver_composer"
    PATTERN_SCRIPT=""

    case "$BEST_PATTERN" in
        nginx_apache)     PATTERN_SCRIPT="${COMPOSER_DIR}/apply_pattern_nginx_apache.sh" ;;
        nginx_only)       PATTERN_SCRIPT="${COMPOSER_DIR}/apply_pattern_nginx_only.sh" ;;
        full_hybrid)      PATTERN_SCRIPT="${COMPOSER_DIR}/apply_pattern_full_hybrid.sh" ;;
        nginx_litespeed)  PATTERN_SCRIPT="${COMPOSER_DIR}/apply_pattern_nginx_litespeed.sh" ;;
    esac

    if [[ -x "$PATTERN_SCRIPT" ]]; then
        log_info "تطبيق النمط: $BEST_PATTERN عبر: $PATTERN_SCRIPT"
        "$PATTERN_SCRIPT" || {
            log_error "فشل تطبيق نمط ${BEST_PATTERN} — لا تغيير"
            exit 1
        }
    else
        log_error "سكربت النمط غير موجود أو غير قابل للتنفيذ: ${PATTERN_SCRIPT}"
        exit 1
    fi
fi

# ── 7. إضافة FastCGI Cache إن كان cache_hit منخفضاً ──────────────────────
FCGI_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_fastcgi_cache.sh"
REDIS_SCRIPT="${RAAD_INSTALL_DIR}/modules/cache_manager/configure_redis.sh"

if [[ $CACHE_HIT_RATIO -lt 50 ]]; then
    log_info "cache_hit=${CACHE_HIT_RATIO}% < 50% — تفعيل FastCGI Cache تلقائياً"
    if [[ -x "$FCGI_SCRIPT" ]]; then
        # اختر مستوى الكاش بناءً على الـ RAM
        if   [[ $TOTAL_RAM_MB -gt 16384 ]]; then FCGI_LEVEL="maxturbo"
        elif [[ $TOTAL_RAM_MB -gt 8192  ]]; then FCGI_LEVEL="high"
        else                                      FCGI_LEVEL="medium"; fi
        # AUDIT §5.2: HDD بطيء — لا نضغط عليه بكاش maxturbo (2GB+ كتابة/قراءة
        # مستمرة على قرص دوّار)؛ نُسقفه عند "high" كحد أقصى
        if [[ "$DISK_TYPE" == "hdd" && "$FCGI_LEVEL" == "maxturbo" ]]; then
            log_warn "DISK_TYPE=hdd — تقليص مستوى FastCGI Cache من maxturbo إلى high تجنّباً لضغط I/O على قرص دوّار"
            FCGI_LEVEL="high"
        fi
        "$FCGI_SCRIPT" "$FCGI_LEVEL" || log_warn "فشل تفعيل FastCGI Cache — تخطي"
    fi
fi

# إضافة Redis إن كانت Queue مرتفعة وRam كافية
if [[ $AVG_PHP_QUEUE -gt 2 && $TOTAL_RAM_MB -gt 4096 && $REDIS_INSTALLED -eq 0 ]]; then
    log_info "queue=${AVG_PHP_QUEUE} مرتفعة + Redis غير مثبَّت — تثبيت Redis..."
    [[ -x "$REDIS_SCRIPT" ]] && "$REDIS_SCRIPT" || log_warn "فشل تثبيت Redis — تخطي"
fi

# ── 8. تسجيل القرار ───────────────────────────────────────────────────────
sqlite3 "$RAAD_DB" \
    "INSERT OR REPLACE INTO current_config (key, value)
     VALUES ('webserver_pattern', '${BEST_PATTERN}'),
            ('adaptive_mesh_score', '${BEST_SCORE}'),
            ('adaptive_mesh_last_run', datetime('now'))" 2>/dev/null || true

sqlite3 "$RAAD_DB" \
    "INSERT INTO change_log (module, action, old_value, new_value, reason, applied_by)
     VALUES ('webserver_composer', 'adaptive_mesh',
             '${CURRENT_PATTERN:-none}', '${BEST_PATTERN}',
             'RAM=${TOTAL_RAM_MB}MB|cores=${CPU_CORES}|cache_hit=${CACHE_HIT_RATIO}%|queue=${AVG_PHP_QUEUE}|disk=${DISK_TYPE}|domains=${ACTIVE_DOMAIN_COUNT}',
             'adaptive_mesh')" 2>/dev/null || true

log_info "✔ Adaptive Mesh: نمط '${BEST_PATTERN}' مُطبَّق (score=${BEST_SCORE})"
log_info "  RAM=${TOTAL_RAM_MB}MB | CPU=${CPU_CORES} | cache_hit=${CACHE_HIT_RATIO}% | queue=${AVG_PHP_QUEUE} | disk=${DISK_TYPE} | domains=${ACTIVE_DOMAIN_COUNT}"
exit 0
