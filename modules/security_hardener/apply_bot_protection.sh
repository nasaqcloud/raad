#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/apply_bot_protection.sh
#  يُولّد ملف bot_protection.conf ديناميكياً حسب الإعدادات المخزّنة في DB
#  الاستخدام: apply_bot_protection.sh [--category <cat> --action enable|disable]
#             apply_bot_protection.sh --status
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

DB_PATH="${RAAD_DATA_DIR}/metrics.db"
CONF_OUT="${RAAD_BOT_CONF:-${RAAD_INSTALL_DIR}/templates/nginx/bot_protection.conf}"
CONF_DIR=$(dirname "$CONF_OUT")

# ── قراءة الإعدادات من DB ─────────────────────────────────────────────────
get_setting() {
    local key="$1" default="${2:-1}"
    local val
    val=$(sqlite3 "$DB_PATH" \
        "SELECT value FROM current_config WHERE key = '${key}' LIMIT 1" 2>/dev/null || echo "")
    echo "${val:-$default}"
}

set_setting() {
    local key="$1" value="$2"
    sqlite3 "$DB_PATH" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('${key}', '${value}')" 2>/dev/null
}

# ── الحالة الحالية ─────────────────────────────────────────────────────────
if [[ "${1:-}" == "--status" ]]; then
    echo "{"
    echo "  \"chinese_bots\": $(get_setting bot_chinese 1),"
    echo "  \"ai_crawlers\": $(get_setting bot_ai_crawlers 1),"
    echo "  \"seo_bots\": $(get_setting bot_seo 1),"
    echo "  \"spam_scrapers\": $(get_setting bot_spam 1),"
    echo "  \"vuln_scanners\": $(get_setting bot_scanners 1),"
    echo "  \"empty_ua\": $(get_setting bot_empty_ua 1),"
    echo "  \"content_scrapers\": $(get_setting bot_content_scrapers 1),"
    echo "  \"sensitive_files\": $(get_setting bot_sensitive_files 1)"
    echo "}"
    exit 0
fi

# AUDIT FIX (High 2.1): تحقق صريح من $CATEGORY داخل هذا السكربت نفسه
# (defense-in-depth) قبل استخدامه في بناء استعلام SQL. سابقاً كان الاعتماد
# فقط على تحقق خارجي في BotProtectionController::toggle() (PHP)، ما يعني
# أن أي استدعاء مستقبلي مباشر لهذا السكربت (cron، CLI إدارية، مسار API جديد
# لا يستخدم نفس التحقق) كان يفتح الباب أمام حقن SQL كامل عبر sqlite3
# (مثل ATTACH DATABASE لكتابة ملفات عشوائية على القرص).
readonly VALID_CATEGORIES="chinese ai_crawlers seo spam scanners empty_ua content_scrapers sensitive_files"
validate_category() {
    local cat="$1"
    [[ " $VALID_CATEGORIES " == *" $cat "* ]] || { log_error "فئة غير معروفة: $cat"; exit 1; }
}

# ── تحديث إعداد فئة محددة ─────────────────────────────────────────────────
CATEGORY=""
ACTION=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --category) CATEGORY="$2"; shift 2 ;;
        --action)   ACTION="$2";   shift 2 ;;
        *) shift ;;
    esac
done

if [[ -n "$CATEGORY" && -n "$ACTION" ]]; then
    validate_category "$CATEGORY"
    case "$ACTION" in
        enable)  set_setting "bot_${CATEGORY}" "1" ;;
        disable) set_setting "bot_${CATEGORY}" "0" ;;
        *) log_error "Action must be 'enable' or 'disable'"; exit 1 ;;
    esac
    log_info "Bot protection: ${CATEGORY} → ${ACTION}"
fi

# ── توليد ملف bot_protection.conf ─────────────────────────────────────────
mkdir -p "$CONF_DIR"

# $raad_ua يجب أن يكون معرَّفاً في سياق http قبل أن يُدرَج هذا الملف: متغيّر غير
# معرَّف يجعل «nginx -t» يفشل فلا يقلع الخادم إطلاقاً. التعريف مصدره الوحيد
# nginx_ensure_bot_maps() (conf.d/raad-bot-maps.conf) — نكتبه هنا أيضاً كي لا
# يعتمد صحّة الإعداد على ترتيب تشغيل سكربتات التثبيت أو على ترقية سابقة.
nginx_ensure_bot_maps

# الملف الحي مُدرَج في كل vhost — نُولّد في ملف مؤقت (نفس المجلد → mv ذرّي)،
# ثم نسخة احتياطية + استبدال + nginx -t، واستعادة فورية عند الفشل
CONF_TMP=$(mktemp "${CONF_DIR}/.bot_protection.XXXXXX")
trap 'rm -f "$CONF_TMP"' EXIT

cat > "$CONF_TMP" <<'HEADER'
# ═════════════════════════════════════════════════════════════════════════════
#  Raad — Bot & AI Crawler Protection (auto-generated)
#  ⚠️ لا تعدّل هذا الملف يدوياً — يُعاد توليده عند تغيير الإعدادات
#  آخر تحديث: TIMESTAMP_PLACEHOLDER
#
#  كل فئة تفحص $raad_ua لا $http_user_agent. $raad_ua خريطة في سياق http
#  (conf.d/raad-bot-maps.conf ← nginx_ensure_bot_maps() في common.sh): قيمتها
#  $http_user_agent عادةً، ورمز ثابت غير مطابق لأي نمط على مسارات
#  ^/\.well-known/ — فلا تُحجب acme-challenge (AutoSSL) ولا security.txt بأي
#  فئة ولا بأي User-Agent. أي إعادة لـ $http_user_agent هنا = انكسار الشهادات.
# ═════════════════════════════════════════════════════════════════════════════
HEADER

sed -i "s/TIMESTAMP_PLACEHOLDER/$(date -Is)/" "$CONF_TMP"

# Category 1: Chinese Search Engines
if [[ "$(get_setting bot_chinese 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── محركات بحث صينية ──────────────────────────────────────────────────────
if ($raad_ua ~* "baiduspider|baidu\.com|sogou|soso\.com|yisou|haosou|360spider|bytedance\.com|bytespider|yandexbot|yandex\.com|coccocbot") {
    return 403;
}
BLOCK
fi

# Category 2: AI Crawlers
if [[ "$(get_setting bot_ai_crawlers 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── AI Crawlers ────────────────────────────────────────────────────────────
# ⚠️ الأسماء هنا مطابقة لأنواع «ai» في PhpDiagnostics::BOT_MAP — التشخيص والحظر
# يجب أن يتفقا: أي زاحف يقول التشخيص إنه ai ويظهر في «أكثر الزواحف» يجب أن يحظره
# هذا السطر. اختبار test_bot_protection.sh يفشل إن انفصلا.
# meta-webindexer أُضيف بعد قياس حقيقي: 4676 طلباً في 24 دقيقة — أكبر زاحف على السيرفر،
# أكثر من meta-externalagent نفسه، وكان غائباً تماماً عن القائمة.
# applebot-extended (تدريب Apple AI) محظور، و«applebot» المجرّد (بحث Siri/Spotlight) لا —
# لا نحظر بحثاً شرعياً أبداً: googlebot و bingbot و duckduckbot و applebot تبقى مسموحة.
if ($raad_ua ~* "gptbot|chatgpt-user|oai-searchbot|claudebot|claude-web|anthropic-ai|meta-externalagent|meta-externalfetcher|meta-externalads|meta-webindexer|ccbot|google-extended|cohere-ai|perplexitybot|amazonbot|applebot-extended|bytespider|imagesiftbot|diffbot|timpibot|omgilibot|webzio-extended|pangubot|kangaroo bot|ai2bot|isscyberriskcrawler|meltwater|seekr|peer39_crawler|velenpublicwebcrawler|awario") {
    return 403;
}
BLOCK
fi

# Category 3: SEO Bots
if [[ "$(get_setting bot_seo 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── SEO Bots عدوانية ──────────────────────────────────────────────────────
if ($raad_ua ~* "ahrefs\.com|ahrefsbot|ahrefssiteaudit|semrushbot|serpstatbot|mj12bot|majestic\.com|dotbot|opensiteexplorer|screaming frog|rogerbot|exabot|linkdexbot|blexbot|dataforseobot|zoominfobot|petalbot") {
    return 403;
}
BLOCK
fi

# Category 4: Spam & Scrapers
if [[ "$(get_setting bot_spam 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── Spam & Scraper Bots ───────────────────────────────────────────────────
if ($raad_ua ~* "awariobot|awariorssbot|awariosmartbot|backlinksextendedbot|barkrowler|brandwatch\.net|criteobot|deadlinkchecker|domainstatsbot|grapeshotcrawler|imagesiftbot|lamarkbot|mixrankbot|neteasebot|netcraftsurveyagent|paperlibot|proximic|riddler|scalaj-http|seokicks|spbot|surdotlybot|trendictionbot|turnitinbot|twurly|yacybot") {
    return 403;
}
BLOCK
fi

# Category 5: Vulnerability Scanners
if [[ "$(get_setting bot_scanners 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── Vulnerability Scanners ────────────────────────────────────────────────
if ($raad_ua ~* "nikto|sqlmap|nmap|masscan|zgrab|nuclei|dirbuster|gobuster|wpscan|acunetix|nessus|openvas|burpsuite|hydra|metasploit|havij|w3af") {
    return 403;
}
BLOCK
fi

# Category 6: Empty User-Agent
if [[ "$(get_setting bot_empty_ua 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── User-Agent فارغ ───────────────────────────────────────────────────────
if ($raad_ua = "") {
    return 403;
}
BLOCK
fi

# Category 7: Content Scrapers
if [[ "$(get_setting bot_content_scrapers 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── Content Scrapers ──────────────────────────────────────────────────────
if ($raad_ua ~* "HTTrack|WebCopier|WebZIP|Teleport|wget/.*--mirror|curl/.*-O|libwww-perl|python-requests.*scraper|scrapy") {
    return 403;
}
BLOCK
fi

# Category 8: Sensitive Files
if [[ "$(get_setting bot_sensitive_files 1)" == "1" ]]; then
    cat >> "$CONF_TMP" <<'BLOCK'

# ── ملفات حساسة ──────────────────────────────────────────────────────────
location ~* \.(env|git|svn|sql|bak|old|orig|tmp|swp|DS_Store)$ {
    deny all;
    return 404;
}
BLOCK
fi

log_info "✔ bot_protection.conf تم توليده ($(wc -l < "$CONF_TMP") سطر)"

CONF_BAK=""
if [[ -f "$CONF_OUT" ]]; then
    CONF_BAK=$(backup_file "$CONF_OUT") || { log_error "فشل النسخ الاحتياطي لـ $CONF_OUT"; exit 1; }
fi
# هل تغيّر المحتوى فعلًا؟ (يقارَن قبل النقل) — عليه تعتمد إعادة التحميل في النهاية.
# سطر الطابع الزمني في الرأس يتغيّر كل مرة، فنستثنيه حتى لا يُعَد كل تشغيل «تغييرًا».
BOT_CONF_CHANGED=1
if [[ -f "$CONF_OUT" ]] \
    && diff -q <(grep -v 'آخر تحديث' "$CONF_OUT") <(grep -v 'آخر تحديث' "$CONF_TMP") >/dev/null 2>&1; then
    BOT_CONF_CHANGED=0
    log_info "محتوى قائمة الحجب لم يتغيّر — لا حاجة لإعادة تحميل Nginx"
fi
chmod 644 "$CONF_TMP"
mv -f "$CONF_TMP" "$CONF_OUT"

restore_bot_conf() {
    if [[ -n "$CONF_BAK" ]]; then
        restore_specific_backup "$CONF_BAK" "$CONF_OUT" || true
    fi
}

# ── إعادة مزامنة Nginx ────────────────────────────────────────────────────
# توليد الملف وحده لا يحمي شيئاً: سطر «include» يعيش في raad/locations.conf الذي
# يملكه مولّد nginx_sync، وقراره يعتمد على الفئات المُفعّلة (انظر bot_decision()
# في nginx_sync.php). تفعيل أول فئة يجب أن يُظهر السطر، وإطفاء آخر فئة يجب أن
# يُخفيه — وكلاهما تغيير في المولّد لا في هذا الملف، فيلزمه apply.
# لا ننتظر cron الـ 15 ثانية: المدير ضغط زراً، ويجب أن يرى النتيجة والخطأ الآن.
# nginx_sync.sh apply يفعل: generate ← nginx -t ← استبدال ← reload، وتراجع إلى
# آخر إعداد سليم عند الفشل. فلا نعيد تنفيذ ذلك المنطق هنا.
NGINX_SYNC="${RAAD_INSTALL_DIR}/modules/webserver_composer/nginx_sync.sh"
PATTERN_NOW="$(cat "${RAAD_DATA_DIR}/current_pattern" 2>/dev/null || true)"

sync_nginx() {
    [[ "$PATTERN_NOW" == "nginx_apache" && -x "$NGINX_SYNC" ]] || return 0
    bash "$NGINX_SYNC" apply
}

# إعادة تحميل صريحة عند تغيّر محتوى ملف الحجب نفسه.
# nginx_sync.sh يقارن الإعداد الذي يولّده هو، وهذا الملف مُدرَج لا مُولَّد — فتغيّر محتواه
# (فئة جديدة، أو ترقية الصيغة إلى $raad_ua) لا يظهر في المقارنة، فيقول «مطابق — لا تغيير»
# ولا يُعاد التحميل، ويبقى Nginx يعمل بالقائمة القديمة في الذاكرة. قِيس على سيرفر حقيقي:
# بعد ترقية الصيغة ظلّ مسار /.well-known/ محجوبًا حتى أُعيد التحميل يدويًا.
reload_if_conf_changed() {
    [[ "${BOT_CONF_CHANGED:-0}" == "1" ]] || return 0
    command -v nginx &>/dev/null || return 0
    systemctl is-active --quiet nginx 2>/dev/null || return 0
    if ! nginx -t 2>/dev/null; then
        log_error "nginx -t فشل قبل إعادة التحميل — لا يُعاد التحميل (الإعداد الحالي يبقى عاملًا)"
        return 1
    fi
    if systemctl reload nginx; then
        log_info "Nginx أُعيد تحميله لسريان قائمة الحجب الجديدة"
    else
        log_warn "تعذّرت إعادة تحميل Nginx — القائمة الجديدة لن تسري حتى إعادة التحميل"
    fi
}

if [[ "$PATTERN_NOW" == "nginx_apache" && -x "$NGINX_SYNC" ]]; then
    if sync_nginx; then
        log_info "Nginx أُعيد توليده ومزامنته (سطر include محدَّث حسب الفئات المُفعّلة)"
        reload_if_conf_changed
    else
        log_error "فشلت مزامنة Nginx بعد توليد bot_protection.conf — جارٍ استعادة النسخة السابقة"
        restore_bot_conf
        # إعادة المزامنة بالملف القديم كي لا يبقى Nginx على إعداد وسيط
        sync_nginx || log_error "تعذّرت إعادة المزامنة بعد الاستعادة — راجع nginx -t يدوياً"
        exit 1
    fi
else
    # نمط آخر (أو مولّد غير مثبَّت): الملف يُدرَج من قوالب vhost، فنكتفي باختبار وإعادة تحميل
    if command -v nginx &>/dev/null; then
        if ! nginx -t 2>/dev/null; then
            log_error "nginx -t فشل بعد توليد bot_protection.conf — جارٍ استعادة النسخة السابقة"
            restore_bot_conf
            exit 1
        fi
        if systemctl is-active --quiet nginx 2>/dev/null; then
            if systemctl reload nginx; then
                log_info "Nginx أُعيد تحميله"
            else
                log_error "فشل reload Nginx — جارٍ استعادة النسخة السابقة"
                restore_bot_conf
                systemctl reload nginx 2>/dev/null || true
                exit 1
            fi
        fi
    fi
fi
