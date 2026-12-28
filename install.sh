#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  Raad — install.sh
#  يُشغَّل مرة واحدة من SSH كـ root لتثبيت الإضافة وتسجيلها في WHM
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

# ── الثوابت ───────────────────────────────────────────────────────────────
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
VERSION="$(cat "${REPO_DIR}/VERSION" 2>/dev/null || echo "unknown")"
INSTALL_DIR="/opt/raad"
WHM_CGI_DIR="/usr/local/cpanel/whostmgr/docroot/cgi/raad"
APPCONFIG_DEST="/var/cpanel/apps/raad.conf"
REGISTER_APPCONFIG="/usr/local/cpanel/bin/register_appconfig"

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'
CYAN='\033[0;36m'; BOLD='\033[1m'; NC='\033[0m'

log_info()    { echo -e "${GREEN}[✔]${NC} $*"; }
log_warn()    { echo -e "${YELLOW}[⚠]${NC} $*"; }
log_error()   { echo -e "${RED}[✘]${NC} $*" >&2; }
log_section() { echo -e "\n${BOLD}${CYAN}══ $* ══${NC}\n"; }

# ── التحقق من الصلاحيات ────────────────────────────────────────────────────
if [[ $EUID -ne 0 ]]; then
    log_error "يجب تشغيل هذا السكربت بصلاحيات root"
    exit 1
fi

# ── الإزالة: install.sh --uninstall [--purge] [--yes] [--dry-run] ─────────────
if [[ "${1:-}" == "--uninstall" ]]; then
    shift
    exec bash "${REPO_DIR}/uninstall.sh" "$@"
fi

# ── الإعداد الأول لقاعدة البيانات: --db-setup يطبّقه بلا سؤال، و--no-db-setup يتخطاه ──
# ── وكذلك إضافات Apache وPHP الأساسية: --ea-setup و--no-ea-setup ──
DB_SETUP=ask
EA_SETUP=ask
for a in "$@"; do
    case "$a" in
        --db-setup)    DB_SETUP=apply ;;
        --no-db-setup) DB_SETUP=skip ;;
        --ea-setup)    EA_SETUP=apply ;;
        --no-ea-setup) EA_SETUP=skip ;;
        *) log_warn "خيار غير معروف تُجوهل: $a (المتاح: --db-setup | --no-db-setup | --ea-setup | --no-ea-setup | --uninstall)" ;;
    esac
done

# ── التحقق من وجود WHM ────────────────────────────────────────────────────
if [[ ! -f "$REGISTER_APPCONFIG" ]]; then
    log_error "لم يُعثر على cPanel/WHM. هذه الإضافة تتطلب WHM."
    exit 1
fi

log_section "تثبيت Raad v${VERSION}"

# ── ترحيل تثبيت Server Forge القديم (الاسم السابق لرعد) — قبل أي نسخ ──────────
bash "${REPO_DIR}/modules/lib/migrate_legacy.sh"

# ── إنشاء المجلدات ────────────────────────────────────────────────────────
log_info "إنشاء مجلدات النظام..."
mkdir -p \
    "${INSTALL_DIR}/data" \
    "${INSTALL_DIR}/snapshots" \
    "${INSTALL_DIR}/modules/lib" \
    "${INSTALL_DIR}/modules/stack_installer" \
    "${INSTALL_DIR}/modules/webserver_composer" \
    "${INSTALL_DIR}/modules/php_manager" \
    "${INSTALL_DIR}/modules/db_tuner" \
    "${INSTALL_DIR}/modules/cache_manager" \
    "${INSTALL_DIR}/modules/security_hardener" \
    "${INSTALL_DIR}/modules/monitoring_agent" \
    "${INSTALL_DIR}/modules/maintenance" \
    "${INSTALL_DIR}/modules/migrate" \
    "${INSTALL_DIR}/bin" \
    "${INSTALL_DIR}/wordpress" \
    "${INSTALL_DIR}/templates/nginx" \
    "${INSTALL_DIR}/templates/apache" \
    "${INSTALL_DIR}/templates/litespeed" \
    "${INSTALL_DIR}/templates/php" \
    "${INSTALL_DIR}/config" \
    "${INSTALL_DIR}/engine" \
    "${INSTALL_DIR}/dashboard"

chmod 700 "${INSTALL_DIR}/data" "${INSTALL_DIR}/snapshots" "${INSTALL_DIR}/config"

# ── نسخ الموديولات ────────────────────────────────────────────────────────
log_info "نسخ الموديولات..."
# برق (Barq) إضافة اختيارية: التثبيت من المستودع لا يضعها إلا بـ RAAD_WITH_BARQ=1.
# تثبيت قائم يحملها (ترقية) لا يُمَس.
HAD_BARQ=0
[[ -d "${INSTALL_DIR}/modules/barq" ]] && HAD_BARQ=1
# --remove-destination: ملف جديد بدل الكتابة فوق سكربت يعمل الآن (bash يقرأ السكربت أثناء تنفيذه)
cp -r --remove-destination "${REPO_DIR}/modules/"* "${INSTALL_DIR}/modules/"
if [[ $HAD_BARQ -eq 0 && "${RAAD_WITH_BARQ:-0}" != "1" ]]; then
    rm -rf "${INSTALL_DIR}/modules/barq"
fi
# bot_protection.conf في مجلد التثبيت مُولَّد من إعدادات المستخدم (apply_bot_protection.sh)
# ومُدرَج في كل vhost — لا نستبدله بالقالب الافتراضي عند التحديث
BOT_CONF="${INSTALL_DIR}/templates/nginx/bot_protection.conf"
BOT_CONF_KEEP=""
if [[ -f "$BOT_CONF" ]]; then
    BOT_CONF_KEEP=$(mktemp)
    cp -a "$BOT_CONF" "$BOT_CONF_KEEP"
fi
cp -r "${REPO_DIR}/templates/"*  "${INSTALL_DIR}/templates/"
if [[ -n "$BOT_CONF_KEEP" ]]; then
    cp -a "$BOT_CONF_KEEP" "$BOT_CONF"
    rm -f "$BOT_CONF_KEEP"
    log_info "bot_protection.conf الحالي محفوظ (لم يُستبدل بالقالب)"
fi
cp -r "${REPO_DIR}/engine/"*     "${INSTALL_DIR}/engine/"
cp -r "${REPO_DIR}/dashboard/"*  "${INSTALL_DIR}/dashboard/"
cp    "${REPO_DIR}/config/"*     "${INSTALL_DIR}/config/"
cp    "${REPO_DIR}/VERSION"      "${INSTALL_DIR}/VERSION"
# نسخة تطوير: أعلى قسم في CHANGELOG أحدث من VERSION. التحديث من الموقع سيعيدها إلى المنشور
# ويمحو ما فيها، فيرفضه self_update.sh بلا --force
CHANGELOG_VER=$(sed -nE 's/^## \[([0-9]+\.[0-9]+\.[0-9]+)\].*/\1/p' "${REPO_DIR}/CHANGELOG.md" 2>/dev/null | head -1 || true)
if [[ -n "$CHANGELOG_VER" && "$CHANGELOG_VER" != "$VERSION" ]]; then
    echo "$CHANGELOG_VER" > "${INSTALL_DIR}/data/dev_build"
    log_warn "نسخة تطوير (${CHANGELOG_VER} غير منشورة) — التحديث التلقائي متوقف عليها"
else
    rm -f "${INSTALL_DIR}/data/dev_build"
fi
# أداة سطر الأوامر (raad) وإضافة ووردبريس (تُنسخ إلى المواقع بـ raad wp install)
cp --remove-destination "${REPO_DIR}/bin/raad" "${INSTALL_DIR}/bin/raad"   # «raad update» يعمل من هذا الملف نفسه
chmod 755 "${INSTALL_DIR}/bin/raad"
ln -sfn "${INSTALL_DIR}/bin/raad" /usr/local/bin/raad
cp -r "${REPO_DIR}/wordpress/"*  "${INSTALL_DIR}/wordpress/"
chmod -R a+rX "${INSTALL_DIR}/wordpress"
# أداة الإزالة داخل مجلد التثبيت: تعمل حتى بعد حذف نسخة المستودع (bash /opt/raad/uninstall.sh)
cp    "${REPO_DIR}/uninstall.sh" "${INSTALL_DIR}/uninstall.sh"
chmod 750 "${INSTALL_DIR}/uninstall.sh"
# ترجمات الواجهة (i18n): النص العربي مفتاح وlang/<code>.json الترجمة — اختيار اللغة في config/ui.json
mkdir -p "${INSTALL_DIR}/lang"
cp    "${REPO_DIR}/lang/"*.json  "${INSTALL_DIR}/lang/"
# واجهة WHM: ملف التصميم والخطوط المحلية — index.php يخدمها عبر ?raad_asset= (قائمة بيضاء)
mkdir -p "${INSTALL_DIR}/assets/fonts"
cp    "${REPO_DIR}/assets/raad-ui.css"        "${INSTALL_DIR}/assets/"
cp -r "${REPO_DIR}/assets/vendor"             "${INSTALL_DIR}/assets/"
cp    "${REPO_DIR}/assets/fonts/"*.woff2      "${INSTALL_DIR}/assets/fonts/"
cp    "${REPO_DIR}/assets/fonts/"LICENSE-*    "${INSTALL_DIR}/assets/fonts/"
chmod -R a+rX "${INSTALL_DIR}/assets"
# ── [agentB] مخطط DB: يُنسَخ ليستطيع DB::getInstance() و learning_loop.py تهيئته
#    تلقائياً عند غياب sqlite3 CLI (لا يُلمَس metrics.db نفسه هنا) ──────────
cp    "${REPO_DIR}/data/schema.sql" "${INSTALL_DIR}/data/schema.sql"
mkdir -p "${INSTALL_DIR}/data/migrations"
cp    "${REPO_DIR}/data/migrations/"*.sql "${INSTALL_DIR}/data/migrations/" 2>/dev/null || true
# ── [/agentB] ─────────────────────────────────────────────────────────────

# ── إعداد الصلاحيات ───────────────────────────────────────────────────────
log_info "إعداد الصلاحيات..."
find "${INSTALL_DIR}/modules" -name "*.sh" -exec chmod 750 {} \;
find "${INSTALL_DIR}/engine"  -name "*.py" -exec chmod 750 {} \;
chmod 640 "${INSTALL_DIR}/config/"*

# Phase 1 & Phase 2 — explicit chmod +x for new scripts not covered above
chmod +x "${INSTALL_DIR}/modules/cache_manager/configure_redis.sh"
chmod +x "${INSTALL_DIR}/modules/cache_manager/configure_fastcgi_cache.sh"
chmod +x "${INSTALL_DIR}/modules/db_tuner/db_tune.sh"
chmod +x "${INSTALL_DIR}/modules/db_tuner/db_first_setup.sh"
chmod +x "${INSTALL_DIR}/modules/db_tuner/db_sample.sh"
chmod +x "${INSTALL_DIR}/modules/db_tuner/db_watch.sh"
chmod +x "${INSTALL_DIR}/modules/cache_manager/wp_cron.sh"
chmod +x "${INSTALL_DIR}/modules/security_hardener/configure_modsecurity.sh"
chmod +x "${INSTALL_DIR}/modules/security_hardener/configure_fail2ban.sh"
chmod +x "${INSTALL_DIR}/modules/security_hardener/apply_bot_protection.sh"
chmod +x "${INSTALL_DIR}/modules/php_manager/ea_essentials.sh"
chmod +x "${INSTALL_DIR}/modules/maintenance/self_update.sh"
rm -f "${INSTALL_DIR}/modules/php_manager/install_extensions.sh"   # استُبدل بـ ea_essentials.sh
chmod +x "${INSTALL_DIR}/modules/webserver_composer/install_litespeed.sh"
# برق (Barq) إضافة اختيارية: الحزمة العامة لا تحملها. إن وُجدت (تثبيت من المستودع
# أو الإضافة نفسها): barq_ctl.sh تستدعيه اللوحة عبر CommandRunner، وbarq_apache.sh
# يستدعيه nginx_sync.sh داخل دورة التوليد، وinstall_barq.sh يستدعيه barq_ctl.sh install
if [[ -d "${INSTALL_DIR}/modules/barq" ]]; then
    chmod +x "${INSTALL_DIR}/modules/barq/"*.sh
fi
chmod +x "${INSTALL_DIR}/modules/webserver_composer/apply_pattern_nginx_litespeed.sh"
chmod +x "${INSTALL_DIR}/modules/webserver_composer/apply_pattern_adaptive_mesh.sh"
chmod +x "${INSTALL_DIR}/modules/monitoring_agent/elastic_fpm_watcher.sh"
chmod +x "${INSTALL_DIR}/engine/alert_sender.py"

# ── تثبيت WHM Plugin (مضمّن بالكامل — مثل إنجينترون: بلا منفذ/proxy) ──────
log_info "تثبيت WHM Plugin..."
mkdir -p "$WHM_CGI_DIR" "${INSTALL_DIR}/whm-plugin"
# مصدر AppConfig الدائم داخل مجلد التثبيت — لا نكتب في /var/cpanel/apps بأنفسنا:
# unregister_appconfig يحذف /var/cpanel/apps/raad.conf، فالتسجيل منه بعدها يفشل دائمًا
# بـ "The 'conf_file' must be readable" (WHM_PLUGIN_INTEGRATION_GUIDE.md — الفخ 3).
# register_appconfig ينسخ الملف إلى /var/cpanel/apps بنفسه.
APPCONFIG_SRC="${INSTALL_DIR}/whm-plugin/raad.conf"
cp "${REPO_DIR}/whm-plugin/raad.conf" "$APPCONFIG_SRC"
chmod 644 "$APPCONFIG_SRC"
cp "${REPO_DIR}/whm-plugin/index.php"        "${WHM_CGI_DIR}/index.php"
# أيقونة WHM: AppConfig يشير لـ icon=raad.png والتي يبحث عنها WHM في addon_plugins
WHM_ICON_DIR="/usr/local/cpanel/whostmgr/docroot/addon_plugins"
if [[ -f "${REPO_DIR}/whm-plugin/icon.png" ]]; then
    cp "${REPO_DIR}/whm-plugin/icon.png" "${WHM_CGI_DIR}/icon.png"
    mkdir -p "$WHM_ICON_DIR"
    cp "${REPO_DIR}/whm-plugin/icon.png" "${WHM_ICON_DIR}/raad.png"
    chmod 644 "${WHM_ICON_DIR}/raad.png"
fi

# نسخ ملفات الواجهة الثابتة (css/js) كملفات حقيقية داخل مجلد WHM CGI —
# index.php يخدم صفحة index.html ديناميكياً بعد التحقق من root، بينما
# css/js تُخدَم مباشرةً كملفات ثابتة (لا حاجة لسيرفر PHP منفصل ولا لأي
# منفذ خارجي). هذا هو نفس أسلوب إنجينترون: كل شيء داخل مجلد الإضافة.
log_info "نسخ ملفات الواجهة (css/js)..."
rm -rf "${WHM_CGI_DIR}/css" "${WHM_CGI_DIR}/js"
cp -r "${REPO_DIR}/dashboard/frontend/css" "${WHM_CGI_DIR}/css"
cp -r "${REPO_DIR}/dashboard/frontend/js"  "${WHM_CGI_DIR}/js"
find "${WHM_CGI_DIR}/css" "${WHM_CGI_DIR}/js" -type f -exec chmod 644 {} \;
find "${WHM_CGI_DIR}/css" "${WHM_CGI_DIR}/js" -type d -exec chmod 755 {} \;

chmod 755 "$WHM_CGI_DIR"
chmod 755 "${WHM_CGI_DIR}/index.php"

# ── تسجيل AppConfig في WHM ────────────────────────────────────────────────
log_info "تسجيل الإضافة في WHM..."
# إلغاء أي تسجيل قديم أولًا لتنظيف الكاش (يحذف نسخة /var/cpanel/apps — لذا نسجّل من المصدر الدائم)
/usr/local/cpanel/bin/unregister_appconfig raad >/dev/null 2>&1 || true
if ! "$REGISTER_APPCONFIG" "$APPCONFIG_SRC"; then
    log_error "فشل تسجيل الإضافة في WHM من ${APPCONFIG_SRC}"
    exit 1
fi
# تحقق فعلي بدل افتراض النجاح
IS_REGISTERED_BIN="/usr/local/cpanel/bin/is_registered_with_appconfig"
if [[ -x "$IS_REGISTERED_BIN" ]] && [[ "$("$IS_REGISTERED_BIN" whostmgr raad 2>/dev/null)" != "1" ]]; then
    log_error "register_appconfig انتهى لكن الإضافة غير مسجّلة في WHM — راجع ${APPCONFIG_SRC}"
    exit 1
fi
[[ -f "$APPCONFIG_DEST" ]] || log_warn "لم يُنشئ cPanel ${APPCONFIG_DEST} — قد لا تظهر الإضافة في القائمة"
log_info "الإضافة مسجّلة في WHM"

# إعادة تشغيل cpsrvd لتحديث كاش AppConfig في WHM وظهور الإضافة في القائمة فوراً
log_info "تحديث كاش WHM (إعادة تشغيل cpsrvd)..."
if [[ -x /scripts/restartsrv_cpsrvd ]]; then
    /scripts/restartsrv_cpsrvd >/dev/null 2>&1 || true
elif command -v systemctl &>/dev/null; then
    systemctl restart cpanel >/dev/null 2>&1 || true
fi

# ── تهيئة SQLite ──────────────────────────────────────────────────────────
log_info "تهيئة قاعدة البيانات..."
if command -v sqlite3 &>/dev/null; then
    sqlite3 "${INSTALL_DIR}/data/metrics.db" < "${REPO_DIR}/data/schema.sql"
    chmod 600 "${INSTALL_DIR}/data/metrics.db"
    log_info "قاعدة البيانات جاهزة"
else
    log_warn "sqlite3 غير مثبت — سيتم تهيئة قاعدة البيانات عند أول تشغيل"
fi

# ── تثبيت خدمة systemd للمراقبة ──────────────────────────────────────────
SYSTEMD_DIR="/etc/systemd/system"
if [[ -d "$SYSTEMD_DIR" ]]; then
    log_info "تثبيت خدمة المراقبة..."
    cat > "${SYSTEMD_DIR}/raad-monitor.service" <<'UNIT'
[Unit]
Description=Raad — Monitoring Agent
After=network.target mysqld.service

[Service]
Type=simple
ExecStart=/opt/raad/modules/monitoring_agent/collect_metrics.sh --daemon
Restart=always
RestartSec=60
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
UNIT

    # Elastic FPM Watcher Service (disabled by default)
    cat > "${SYSTEMD_DIR}/raad-elastic-fpm.service" <<'UNIT'
[Unit]
Description=Raad — Elastic FPM Watcher
After=network.target

[Service]
Type=simple
ExecStart=/opt/raad/modules/monitoring_agent/elastic_fpm_watcher.sh
Restart=on-failure
RestartSec=30
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
UNIT

    systemctl daemon-reload
    systemctl enable --now raad-monitor.service 2>/dev/null || \
        log_warn "لم يتمكن من تشغيل خدمة المراقبة الآن — شغّلها يدوياً لاحقاً"


    # ── لوحة التحكم: تشغّل مضمّنة داخل WHM (مثل إنجينترون) ──────────────────
    # لا يوجد منفذ منفصل ولا Nginx reverse proxy ولا تصريح IP يدوي بعد الآن.
    # index.php الموجود في مجلد WHM CGI يخدم الواجهة و الـ API معاً عبر نفس
    # الرابط المسجَّل في WHM، ويعتمد على REMOTE_USER=root الذي يضبطه WHM
    # نفسه — تماماً كما يعمل إنجينترون كملف واحد بلا خدمة خلفية منفصلة.
    log_info "لا حاجة لخدمة/منفذ منفصل للوحة التحكم — تعمل مضمّنة داخل WHM"
fi

# ── إعداد Python للـ Decision Engine ────────────────────────────────────────
if command -v python3 &>/dev/null; then
    PY_VER=$(python3 -c "import sys; print(f'{sys.version_info.major}.{sys.version_info.minor}')")
    log_info "Python ${PY_VER} مكتشف"
    # C7 FIX: لا يُجدول learning_loop.py إلا إذا كان الملف موجوداً فعلياً
    LEARNING_LOOP="${INSTALL_DIR}/engine/learning_loop.py"
    if [[ -f "$LEARNING_LOOP" ]]; then
        CRON_JOB="0 * * * * /usr/bin/python3 ${LEARNING_LOOP} >> /var/log/raad-tuner.log 2>&1"
        # «|| true»: crontab فارغ يعيد grep رمز فشل فيوقف set -e المثبّت في منتصفه
        ( { crontab -l 2>/dev/null | grep -v "learning_loop" || true; }; echo "$CRON_JOB" ) | crontab -
        log_info "Learning Loop cron مُجدوَل كل ساعة"
    else
        # حذف أي Cron قديم يشير لـ learning_loop إن وُجد
        (crontab -l 2>/dev/null | grep -v "learning_loop") | crontab - 2>/dev/null || true
        log_warn "learning_loop.py غير موجود — Cron لم يُجدوَل (سيُداف تلقائياً بعد بناء الملف)"
    fi
fi

# ── فحص الأمان المُجدوَل (ملفات فقط — لا فحص تمويه) ────────────────────────
# فحص الملفات ثقيل (بصمات آلاف الملفات لكل موقع) فيُجدوَل مرة يومياً وتعرض الواجهة
# النتيجة المخزَّنة فوراً. **فحص التمويه لا يُجدوَل هنا**: يحتاج طلبات HTTP حيّة بأربع
# هويات لكل عنوان، ويبقى إجراءً صريحاً من زر «فحص التمويه الآن».
SEC_SCAN="${INSTALL_DIR}/modules/security_hardener/security_scan_cron.sh"
if [[ -f "$SEC_SCAN" ]]; then
    SEC_CRON="17 3 * * * ${SEC_SCAN} >> /var/log/raad-security-scan.log 2>&1"
    # فشل الجدولة (لا crontab على السيرفر، أو صلاحيات) لا يجوز أن يُسقِط التثبيت كله
    # تحت set -e: الفحص يبقى متاحاً من الواجهة، والجدولة وحدها هي ما يسقط.
    if (crontab -l 2>/dev/null | grep -v "security_scan_cron"; echo "$SEC_CRON") | crontab - 2>/dev/null; then
        log_info "فحص الأمان مُجدوَل يومياً 03:17 (الملفات فقط — لا فحص تمويه)"
    else
        log_warn "تعذّرت جدولة فحص الأمان في crontab — شغّله يدوياً أو من زر «إعادة الفحص» في الواجهة"
    fi
else
    (crontab -l 2>/dev/null | grep -v "security_scan_cron") | crontab - 2>/dev/null || true
fi

# ── المتابعة التلقائية لقاعدة البيانات (الافتراضي: تنبيه فقط) ─────────────────
# كل ساعة: حراسة آخر تغيير طبّقه رعد. والفحص نفسه مرة يومياً في أهدأ ساعة (db_watch.php).
if [[ -d /etc/cron.d ]]; then
    echo "23 * * * * root ${INSTALL_DIR}/modules/db_tuner/db_watch.sh tick >> /var/log/raad-db-watch.log 2>&1" > /etc/cron.d/raad-db-watch
    chmod 644 /etc/cron.d/raad-db-watch
    log_info "متابعة قاعدة البيانات مُجدوَلة (تنبيه فقط ما لم تغيّرها: raad db watch)"
fi

# ── النمط الحالي عند أول تثبيت: Apache على 80 = apache_only (الواجهة كانت تعرض unknown) ──
if [[ ! -s "${INSTALL_DIR}/data/current_pattern" ]]; then
    if grep -qE '^apache_port=.*:80$' /var/cpanel/cpanel.config 2>/dev/null \
       || ! grep -q '^apache_port=' /var/cpanel/cpanel.config 2>/dev/null; then
        echo "apache_only" > "${INSTALL_DIR}/data/current_pattern"
        log_info "النمط الحالي: Apache فقط"
    else
        log_warn "Apache ليس على المنفذ 80 (ربما Engintron أو وكيل آخر مثبت) — النمط الحالي غير معروف"
        log_warn "  إن كان Engintron أو ea-nginx: raad migrate ينقل السيرفر إلى رعد بنسخة احتياطية وتراجع تلقائي"
    fi
fi

# ── خريطة $raad_ua (استثناء /.well-known/ من حظر البوتات) في سياق http ──────
# ملف حظر البوتات يفحص $raad_ua، ومتغيّر غير معرَّف يجعل «nginx -t» يفشل فلا يقلع
# الخادم — وقوالب vhost في أنماط Nginx-only/hybrid تُدرِج الملف بلا وسيط. نكتب
# التعريف في كل تثبيت/تحديث ما دام nginx موجوداً، مهما كان النمط الحالي.
if command -v nginx &>/dev/null; then
    # shellcheck source=modules/lib/common.sh
    ( source "${INSTALL_DIR}/modules/lib/common.sh" && nginx_ensure_bot_maps ) \
        || log_warn "تعذّرت كتابة خريطة حظر البوتات (conf.d/raad-bot-maps.conf)"
fi

# ── ترقية ملف حظر البوتات إلى صيغة $raad_ua (استثناء /.well-known/) ──────────
# BOT_CONF_KEEP أعلاه يحفظ ملف المستخدم المُولَّد، وهو ضروري كي لا تُفقد فئاته.
# لكن ملفًا بالصيغة القديمة ($http_user_agent) يتجاهل الخريطة، فيبقى مسار تحقق
# AutoSSL محجوبًا على سيرفر مُحدَّث — والإصلاح يُشحن ولا يسري، بلا أي إشعار.
# الملف مُولَّد بالكامل من الفئات المخزَّنة في قاعدة البيانات، فإعادة توليده آمنة
# ومتوقَّعة (رأسه نفسه يقول: لا تعدّله يدويًا، يُعاد توليده عند تغيير الإعدادات).
if [[ -f "$BOT_CONF" ]] && grep -q 'http_user_agent' "$BOT_CONF" && ! grep -q 'raad_ua' "$BOT_CONF"; then
    log_info "ملف حظر البوتات بالصيغة القديمة — يُعاد توليده ليُستثنى /.well-known/ (تحقق AutoSSL)"
    if "${INSTALL_DIR}/modules/security_hardener/apply_bot_protection.sh" >/dev/null 2>&1; then
        if grep -q 'raad_ua' "$BOT_CONF"; then
            log_info "✔ تمّت الترقية — مسار تحقق الشهادات لم يعد يُحجب بأي فئة"
        else
            log_warn "أُعيد التوليد لكن الصيغة لم تتغيّر — راجع ${INSTALL_DIR}/templates/nginx/bot_protection.conf"
        fi
    else
        # لا نُفشل التثبيت: الصيغة القديمة تعمل ولا تُسقط nginx، والخطر مؤجَّل لا آنيّ
        log_warn "تعذّرت إعادة توليد ملف حظر البوتات — ما زال بالصيغة القديمة،"
        log_warn "  ومسار /.well-known/ قد يُحجب لزاحف محجوب. الحل: افتح تبويب «حماية البوتات» وأعد حفظ الفئات."
    fi
fi

# ── مسح كاش Nginx من ووردبريس: طابور محلي بلا شبكة ولا مفاتيح ───────────────
# كل مستخدم يكتب طلبه في /var/spool/raad-purge (1733: كتابة للجميع، ولا أحد يحذف ملف غيره)،
# ورعد يقرأ مالك الملف من النواة فلا يمسح إلا دومينات صاحبه (PurgeSpool.php).
# systemd path يعالج الطلب فورًا، وcron كل دقيقة احتياطًا إن توقف.
PURGE_SPOOL=/var/spool/raad-purge
mkdir -p "$PURGE_SPOOL"
chown root:root "$PURGE_SPOOL"
chmod 1733 "$PURGE_SPOOL"
mkdir -p "${INSTALL_DIR}/data/purge-state" "${INSTALL_DIR}/backups"
chmod 700 "${INSTALL_DIR}/data/purge-state" "${INSTALL_DIR}/backups"
chmod 750 "${INSTALL_DIR}/modules/cache_manager/cache_purge.sh" "${INSTALL_DIR}/modules/cache_manager/wp_helper.sh" \
          "${INSTALL_DIR}/modules/migrate/migrate.sh"
if [[ -d /etc/systemd/system ]] && command -v systemctl >/dev/null 2>&1; then
    cat > /etc/systemd/system/raad-purge.service <<'UNIT'
[Unit]
Description=Raad — purge Nginx cache requests from WordPress sites

[Service]
Type=oneshot
ExecStart=/opt/raad/modules/cache_manager/cache_purge.sh spool
TimeoutStartSec=120
Nice=5
UNIT
    cat > /etc/systemd/system/raad-purge.path <<'UNIT'
[Unit]
Description=Raad — watch the WordPress purge spool

[Path]
DirectoryNotEmpty=/var/spool/raad-purge
MakeDirectory=yes
DirectoryMode=1733

[Install]
WantedBy=multi-user.target
UNIT
    systemctl daemon-reload
    systemctl enable --now raad-purge.path >/dev/null 2>&1 \
        || log_warn "تعذّر تشغيل raad-purge.path — المسح من ووردبريس يعمل كل دقيقة عبر cron"
fi
echo '* * * * * root /opt/raad/modules/cache_manager/cache_purge.sh spool >/dev/null 2>&1' > /etc/cron.d/raad-purge
chmod 644 /etc/cron.d/raad-purge
# CloudLinux CageFS: المجلد غير مرئي داخل قفص المستخدم ما لم يُضف إلى cagefs.mp
if [[ -f /etc/cagefs/cagefs.mp ]] && ! grep -qx "$PURGE_SPOOL" /etc/cagefs/cagefs.mp; then
    echo "$PURGE_SPOOL" >> /etc/cagefs/cagefs.mp
    command -v cagefsctl >/dev/null 2>&1 && { cagefsctl --remount-all >/dev/null 2>&1 || log_warn "CageFS: شغّل cagefsctl --remount-all"; }
fi

# ── تحديث وهناك نمط Nginx + Apache مفعّل: إعادة توليد إعداد Nginx بمولّد الإصدار الجديد ──
if [[ "$(cat "${INSTALL_DIR}/data/current_pattern" 2>/dev/null || true)" == "nginx_apache" ]]; then
    log_info "نمط Nginx + Apache مفعّل — تحديث إعداد Nginx..."
    "${INSTALL_DIR}/modules/webserver_composer/nginx_sync.sh" enable \
        || log_warn "تعذّر تحديث إعداد Nginx — الإعداد السابق ما زال يعمل (راجع ${INSTALL_DIR}/data/webserver_state.json)"
fi

# الحزمة العامة لا تحمل برق، فإصلاحات سكربتاته ومحركه وbarq.yaml لا تصل إلا بأمره
if [[ -d "${INSTALL_DIR}/modules/barq" ]]; then
    log_warn "برق مثبَّت: تحديث رعد لا يحدّثه. لتصل إصلاحاته شغّل: raad barq install"
fi

# ── الإعداد الأول لقاعدة البيانات: يعرض القيم ويسأل. بلا طرفية وبلا --db-setup لا يتغير شيء ──
case "$DB_SETUP" in
    apply) "${INSTALL_DIR}/modules/db_tuner/db_first_setup.sh" apply \
               || log_warn "لم يُطبَّق الإعداد الأول لقاعدة البيانات — راجعه بـ: raad db setup" ;;
    ask)   "${INSTALL_DIR}/modules/db_tuner/db_first_setup.sh" installer \
               || log_warn "تعذّر الإعداد الأول لقاعدة البيانات — راجعه لاحقًا بـ: raad db setup" ;;
esac

# ── إضافات Apache وPHP الأساسية: يعرض الناقص ويسأل. بلا طرفية وبلا --ea-setup لا يتغير شيء ──
case "$EA_SETUP" in
    apply) "${INSTALL_DIR}/modules/php_manager/ea_essentials.sh" apply \
               || log_warn "لم تكتمل إضافات PHP الأساسية — راجعها بـ: raad php essentials" ;;
    ask)   "${INSTALL_DIR}/modules/php_manager/ea_essentials.sh" installer \
               || log_warn "تعذّر فحص إضافات PHP الأساسية — راجعها لاحقًا بـ: raad php essentials" ;;
esac

echo
log_section "التثبيت اكتمل بنجاح"
log_info "الإصدار: v${VERSION}"
log_info "مسار التثبيت: ${INSTALL_DIR}"
log_info "WHM Plugin: يظهر في WHM → Plugins → Raad"
log_info "الوصول: من داخل WHM مباشرة — بلا منفذ منفصل وبلا تصريح IP (مثل إنجينترون)"
log_info "سطر الأوامر: raad help  (raad status · raad purge · raad cache · raad db · raad php · raad update · raad migrate)"
log_info "الإزالة: bash ${INSTALL_DIR}/uninstall.sh  (أو --dry-run لعرض ما سيحدث فقط)"
echo
