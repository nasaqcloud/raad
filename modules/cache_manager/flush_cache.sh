#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/flush_cache.sh
#  تفريغ طبقات الكاش: FastCGI + Redis + OPcache (عبر reload FPM)
#  الاستخدام: flush_cache.sh <all|fastcgi|redis|opcache>
#
#  B9 FIX: هذا السكربت يُعوِّض exec() المباشر في CacheController::flush()
#          ليضمن تسجيل كل عملية flush في change_log عبر CommandRunner
#
#  AUDIT §5.1: تفريغ الكاش دون إعادة تسخينه يعني thundering herd — أول عدد
#  كبير من الزوار بعد أي flush يضربون PHP مباشرة. الوسيط الثاني <warm|nowarm>
#  اختياري: عند warm نُشغّل curl بالتوازي على أهم صفحات كل دومين نشط (من
#  sitemap.xml إن وُجد) فور الـ flush لتسخين FastCGI Cache مقدَّماً.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

TARGET="${1:-all}"
WARM="${2:-nowarm}"
WARM_CONCURRENCY="${RAAD_CACHE_WARM_CONCURRENCY:-10}"
WARM_URLS_PER_DOMAIN="${RAAD_CACHE_WARM_URLS:-20}"

case "$WARM" in
    warm|nowarm) ;;
    *) log_error "قيمة غير صحيحة لخيار التسخين: '$WARM'. الخيارات: warm|nowarm"; exit 1 ;;
esac

log_section "Flush Cache — المستهدف: $TARGET | تسخين تلقائي: $WARM"

FLUSH_FASTCGI=0
FLUSH_REDIS=0
FLUSH_OPCACHE=0

case "$TARGET" in
    all)     FLUSH_FASTCGI=1; FLUSH_REDIS=1; FLUSH_OPCACHE=1 ;;
    fastcgi) FLUSH_FASTCGI=1 ;;
    redis)   FLUSH_REDIS=1 ;;
    opcache) FLUSH_OPCACHE=1 ;;
    *)
        log_error "هدف غير صحيح: '$TARGET'. الخيارات: all | fastcgi | redis | opcache"
        exit 1
        ;;
esac

EXIT_CODE=0

# ── تفريغ كاش Nginx: FastCGI (raad) وكاش نمط Nginx + Apache (raad_dynamic/raad_static) ──
# النمط الافتراضي (nginx_sync.php) يكتب كاشه في raad_dynamic وraad_static لا في raad —
# بدونهما كان «تفريغ الكاش» يقول نجح والصفحات القديمة ما زالت تُخدَم.
if [[ $FLUSH_FASTCGI -eq 1 ]]; then
    NGX_CACHE_ROOT="${RAAD_NGINX_CACHE_DIR:-/var/cache/nginx}"
    FOUND_DIRS=0
    COUNT=0
    for zone in raad raad_dynamic raad_static; do
        FCACHE_DIR="${NGX_CACHE_ROOT}/${zone}"
        [[ -d "$FCACHE_DIR" && ! -L "$FCACHE_DIR" ]] || continue
        FOUND_DIRS=$(( FOUND_DIRS + 1 ))
        n=$(find "$FCACHE_DIR" -xdev -type f | wc -l)
        COUNT=$(( COUNT + n ))
        find "$FCACHE_DIR" -xdev -type f -delete 2>/dev/null || {
            log_warn "فشل حذف بعض ملفات ${FCACHE_DIR} — قد تكون محمية"
            EXIT_CODE=1
        }
    done
    if [[ $FOUND_DIRS -gt 0 ]]; then
        echo "fastcgi: flushed (${COUNT} ملف)"
        log_info "كاش Nginx: حُذف ${COUNT} ملف من ${FOUND_DIRS} مجلد"
    else
        echo "fastcgi: not_configured"
        log_warn "لا مجلد كاش Nginx لرعد في ${NGX_CACHE_ROOT} (raad، raad_dynamic، raad_static)"
    fi
fi

# ── كاش صفحات برق (إضافة اختيارية): الدومينات المفعَّلة له لا تمر على كاش Nginx أعلاه ──
if [[ $FLUSH_FASTCGI -eq 1 && -f "${RAAD_BARQ_YAML:-/etc/barq/barq.yaml}" ]]; then
    BARQ_OUT=$("$(dirname "$0")/cache_purge.sh" barq) || EXIT_CODE=1
    BARQ_OUT=$(grep -m1 '^barq: ' <<< "$BARQ_OUT" || echo "barq: failed")
    echo "$BARQ_OUT"
    log_info "كاش صفحات برق: ${BARQ_OUT#barq: }"
fi

# ── تفريغ Redis ───────────────────────────────────────────────────────────
if [[ $FLUSH_REDIS -eq 1 ]]; then
    # requirepass مُفعَّل (configure_redis.sh) — بدون مصادقة يرد Redis بـ NOAUTH دائماً
    # REDISCLI_AUTH بدل -a كي لا تظهر كلمة المرور في ps. FLUSHDB على القاعدة 0
    # (الكاش) فقط — الجلسات في القاعدة 1 فلا يُسجَّل خروج كل المستخدمين
    REDISCLI_AUTH="$(raad_redis_password || true)"
    export REDISCLI_AUTH
    [[ -z "$REDISCLI_AUTH" ]] && unset REDISCLI_AUTH
    REDIS_CLI=""
    command -v redis-cli &>/dev/null && REDIS_CLI="redis-cli"
    [[ -z "$REDIS_CLI" ]] && command -v valkey-cli &>/dev/null && REDIS_CLI="valkey-cli"
    if [[ -n "$REDIS_CLI" ]] && "$REDIS_CLI" PING 2>/dev/null | grep -q PONG; then
        if "$REDIS_CLI" -n 0 FLUSHDB 2>/dev/null | grep -q OK; then
            echo "redis: flushed"
            log_info "Redis: FLUSHDB نجح"
        else
            echo "redis: failed"
            log_warn "Redis: FLUSHDB فشل"
            EXIT_CODE=1
        fi
    else
        echo "redis: not_installed"
        log_warn "Redis غير مثبت أو لا يستجيب"
    fi
fi

# ── إعادة تحميل OPcache عبر PHP-FPM reload ───────────────────────────────
if [[ $FLUSH_OPCACHE -eq 1 ]]; then
    # H2 FIX: اكتشاف إصدارات PHP ديناميكياً
    for phpdir in /opt/cpanel/ea-php*/; do
        [[ -d "$phpdir" ]] || continue
        ver=$(basename "$phpdir" | sed -nE 's/^ea-php([0-9])([0-9]+)$/\1.\2/p')  # ea-php83 → 8.3؛ sed لا يفشل عند عدم التطابق
        [[ -z "$ver" ]] && continue
        PHP_SHORT="${ver//./}"
        FPM_SVC="ea-php${PHP_SHORT}-php-fpm"

        if systemctl is-active --quiet "$FPM_SVC" 2>/dev/null; then
            if systemctl reload "$FPM_SVC" 2>/dev/null; then
                echo "opcache_php${ver}: reset"
                log_info "OPcache PHP $ver: reload ناجح"
            else
                echo "opcache_php${ver}: failed"
                log_warn "OPcache PHP $ver: reload فشل"
                EXIT_CODE=1
            fi
        else
            echo "opcache_php${ver}: inactive"
        fi
    done
fi

# ── تسخين الكاش (Cache Warming) — اختياري ─────────────────────────────────
# يعمل فقط إذا فُرِّغ FastCGI Cache فعلياً (لا فائدة من التسخين لو لم يُفرَّغ)
if [[ "$WARM" == "warm" && $FLUSH_FASTCGI -eq 1 ]]; then
    log_section "Cache Warming — تسخين أهم الصفحات بالتوازي"

    if ! command -v curl &>/dev/null; then
        log_warn "curl غير متوفر — تخطي التسخين"
    else
        DOMAINS=$(cpanel_list_active_domains 2>/dev/null || true)
        if [[ -z "$DOMAINS" ]]; then
            log_warn "لم تُعثر على دومينات نشطة — تخطي التسخين"
        else
            WARM_URLS_FILE=$(mktemp)
            trap 'rm -f "$WARM_URLS_FILE"' EXIT

            while IFS= read -r domain; do
                [[ -z "$domain" ]] && continue

                # نحاول جلب sitemap.xml للدومين واستخراج أول N رابط <loc>.
                # sitemap يكتبه صاحب الموقع (غير موثوق) ونحن root: https فقط، حجم محدود،
                # وكل رابط يمر على raad_warm_url_ok (نفس الدومين، لا خيار curl، لا SSRF).
                SITEMAP_URLS=""
                while IFS= read -r u; do
                    raad_warm_url_ok "$u" "$domain" || continue
                    SITEMAP_URLS+="${u}"$'\n'
                done < <(curl -fsSL --proto =https --proto-redir =https --max-redirs 3 \
                            --max-filesize 5242880 --max-time 5 -- "https://${domain}/sitemap.xml" 2>/dev/null \
                    | grep -oE '<loc>[^<]+</loc>' \
                    | sed -E 's#</?loc>##g' \
                    | head -n "$WARM_URLS_PER_DOMAIN" || true)

                if [[ -n "$SITEMAP_URLS" ]]; then
                    printf '%s' "$SITEMAP_URLS" >> "$WARM_URLS_FILE"
                else
                    # لا sitemap؟ على الأقل نسخّن الصفحة الرئيسية
                    echo "https://${domain}/" >> "$WARM_URLS_FILE"
                fi
            done <<< "$DOMAINS"

            TOTAL_URLS=$(wc -l < "$WARM_URLS_FILE" 2>/dev/null || echo 0)
            if [[ "$TOTAL_URLS" -gt 0 ]]; then
                log_info "تسخين ${TOTAL_URLS} رابط بالتوازي (concurrency=${WARM_CONCURRENCY})..."
                # xargs -P للتوازي — كل طلب بمهلة قصيرة، لا يُفشل السكربت لو فشل رابط واحد
                # (فشل تسخين رابط واحد لا يعني فشل عملية الـ flush نفسها ككل)
                xargs -a "$WARM_URLS_FILE" -P "$WARM_CONCURRENCY" -I{} \
                    curl -s -o /dev/null -w '%{http_code} %{url_effective}\n' \
                         --proto =http,https --max-redirs 0 \
                         --max-time 10 -H "User-Agent: RaadPro-CacheWarmer/1.0" -- "{}" \
                    >> "$RAAD_LOG" 2>&1 || log_warn "بعض روابط التسخين فشلت — راجع $RAAD_LOG للتفاصيل"
                echo "warm: ${TOTAL_URLS} url(s) warmed"
                log_info "✔ Cache Warming اكتمل (${TOTAL_URLS} رابط)"
            else
                log_warn "لا روابط للتسخين"
            fi
        fi
    fi
fi

[[ $EXIT_CODE -eq 0 ]] && log_info "✔ Flush Cache اكتمل بنجاح" || log_warn "⚠ Flush Cache اكتمل مع تحذيرات"
exit $EXIT_CODE
