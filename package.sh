#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  Raad (رعد) — من نسق Nasaq — package.sh
#
#  يبني حزمة الإصدار الجاهزة للرفع: dist/raad-latest.tar.gz (+ .sha256)
#
#  الاستخدام:
#    bash package.sh                                  # بناء الحزمة فقط
#    bash package.sh --upload --server user@host --path /srv/downloads/raad   # بناء ثم رفع
#    (أو RAAD_UPLOAD_SERVER و RAAD_UPLOAD_PATH — لا قيمة افتراضية لهما)
#
#  المخرجات:
#    dist/raad-latest.tar.gz
#    dist/raad-latest.tar.gz.sha256
#    dist/VERSION
#    dist/raad.sh              (إن وُجد سكربت التثبيت السريع في المستودع)
#
#  ⚠ درس v2.5.0: النسخة السابقة من هذا الملف **لم تضع tests/ في الحزمة** (بل كانت
#  تحذفها صراحةً). عند تدمير المستودع استُعيد الكود من الحزمة المنشورة، فرجع
#  المنتج كاملًا وضاعت كل الاختبارات. لذلك tests/ وtools/ الآن جزء من الحزمة،
#  وقائمة CRITICAL_PATHS ترفض إنتاج أي حزمة ناقصة.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
VERSION="$(head -1 "${SCRIPT_DIR}/VERSION" 2>/dev/null | tr -d ' \r\n' || true)"
PKG_NAME="raad"
DIST_DIR="${SCRIPT_DIR}/dist"
TARBALL_NAME="${PKG_NAME}-latest.tar.gz"
STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/raad-package.XXXXXX")"
STAGE_ROOT="${STAGING_DIR}/${PKG_NAME}"

# إعدادات الرفع
# لا سيرفر ولا مسار افتراضي في المستودع العام: يُمرَّران صراحةً (--server أو
# RAAD_UPLOAD_SERVER، وRAAD_UPLOAD_PATH) كي لا يُنشر عنوان سيرفر الرفع الخاص.
UPLOAD_SERVER="${RAAD_UPLOAD_SERVER:-}"
UPLOAD_PATH="${RAAD_UPLOAD_PATH:-}"
DOWNLOAD_URL="${RAAD_DOWNLOAD_URL:-https://nasaqcloud.com/downloads/raad}"

# مجلد التثبيت على السيرفر — يُذكر في رسائل المساعدة فقط
INSTALL_DIR_HINT="/opt/${PKG_NAME}"

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'
CYAN='\033[0;36m'; BOLD='\033[1m'; NC='\033[0m'

log_info()    { echo -e "${GREEN}[✔]${NC} $*"; }
log_warn()    { echo -e "${YELLOW}[⚠]${NC} $*"; }
log_error()   { echo -e "${RED}[✘]${NC} $*" >&2; }
log_section() { echo -e "\n${BOLD}${CYAN}══ $* ══${NC}\n"; }

cleanup() { rm -rf "$STAGING_DIR"; }
trap cleanup EXIT

die() { log_error "$*"; exit 1; }

# ── المسارات التي بدونها الحزمة معطوبة: لا حزمة إن غاب أي منها ───────────────
# (test_modules.sh هنا تحديدًا كي لا يتكرر فقدان الاختبارات مرة أخرى)
CRITICAL_PATHS=(
    VERSION
    install.sh
    uninstall.sh
    raad.sh
    LICENSE
    whm-plugin/raad.conf
    whm-plugin/index.php
    config/webserver.schema.json
    config/defaults.yaml
    modules/lib/common.sh
    modules/db_tuner/db_first_setup.php
    modules/db_tuner/db_first_setup.sh
    modules/db_tuner/db_sample.sh
    modules/db_tuner/db_watch.php
    modules/db_tuner/db_watch.sh
    dashboard/backend/src/Services/DbWatch.php
    modules/db_tuner/db_wp_report.php
    modules/php_manager/cgi_sites.php
    modules/php_manager/ea_essentials.php
    modules/php_manager/ea_essentials.sh
    modules/maintenance/self_update.sh
    dashboard/backend/src/Services/EaEssentials.php
    modules/cache_manager/wp_cron.sh
    modules/webserver_composer/nginx_sync.php
    modules/webserver_composer/nginx_sync.sh
    modules/migrate/migrate.sh
    modules/cache_manager/cache_purge.sh
    modules/cache_manager/barq_addon.sh
    bin/raad
    wordpress/raad-cache-helper/raad-cache-helper.php
    dashboard/backend/src/Services/CommandRunner.php
    dashboard/backend/src/Services/JobRunner.php
    dashboard/backend/src/Controllers/JobController.php
    dashboard/backend/bin/finalize-job.php
    engine/tuning_recommender.py
    data/schema.sql
    tools/sync_whm.py
    tools/i18n.py
    lang/en.json
    assets/raad-ui.css
    assets/vendor/chart.umd.js
    assets/fonts/inter-400.woff2
    assets/fonts/plex-arabic-400.woff2
    dashboard/backend/src/Services/Lang.php
    tests/test_modules.sh
)

# ── تحليل الوسائط ─────────────────────────────────────────────────────────────
DO_UPLOAD=false
while [[ $# -gt 0 ]]; do
    case "$1" in
        --upload|-u)   DO_UPLOAD=true; shift ;;
        --server|-s)   UPLOAD_SERVER="$2"; shift 2 ;;
        --path|-p)     UPLOAD_PATH="$2"; shift 2 ;;
        -h|--help)     sed -n '2,25p' "${BASH_SOURCE[0]}"; exit 0 ;;
        *)             die "خيار غير معروف: $1" ;;
    esac
done

if [[ "$DO_UPLOAD" == true ]]; then
    [[ -n "$UPLOAD_SERVER" ]] || die "حدّد سيرفر الرفع: --server user@host أو RAAD_UPLOAD_SERVER"
    [[ -n "$UPLOAD_PATH" ]]   || die "حدّد مسار الرفع: --path /path/to/downloads/raad أو RAAD_UPLOAD_PATH"
fi

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] \
    || die "ملف VERSION لا يحمل إصدارًا بصيغة x.y.z (القيمة: '${VERSION}')"

log_section "بناء حزمة رعد (Raad) v${VERSION}"

# ── فحص المصدر قبل أي نسخ ─────────────────────────────────────────────────────
MISSING=()
for p in "${CRITICAL_PATHS[@]}"; do
    [[ -e "${SCRIPT_DIR}/${p}" ]] || MISSING+=("$p")
done
if [[ ${#MISSING[@]} -gt 0 ]]; then
    log_error "مسارات حيوية مفقودة من المستودع — لن تُنتَج أي حزمة:"
    printf '        · %s\n' "${MISSING[@]}" >&2
    exit 1
fi
log_info "كل المسارات الحيوية موجودة (${#CRITICAL_PATHS[@]} مسارًا)"

# ── التجهيز ───────────────────────────────────────────────────────────────────
rm -rf "$DIST_DIR"
mkdir -p "$STAGE_ROOT" "$DIST_DIR"

log_info "نسخ ملفات المشروع..."
for f in VERSION install.sh uninstall.sh raad.sh README.md LICENSE INSTALL.md CHANGELOG.md SECURITY.md; do
    [[ -f "${SCRIPT_DIR}/${f}" ]] && cp "${SCRIPT_DIR}/${f}" "$STAGE_ROOT/"
done

# tests وtools داخل الحزمة عمدًا: هما ما لم يكن قابلًا للاستعادة في v2.5.0
for dir in assets bin config dashboard data engine lang modules templates whm-plugin wordpress tools tests; do
    if [[ -d "${SCRIPT_DIR}/${dir}" ]]; then
        cp -r "${SCRIPT_DIR}/${dir}" "$STAGE_ROOT/"
    else
        die "مجلد مطلوب غير موجود: ${dir}"
    fi
done

# ── تنظيف ملفات التطوير من الحزمة (لا تُحذف tests/ ولا tools/) ────────────────
find "$STAGING_DIR" -name '.git' -type d -prune -exec rm -rf {} + 2>/dev/null || true
find "$STAGING_DIR" -name '__pycache__' -type d -prune -exec rm -rf {} + 2>/dev/null || true
find "$STAGING_DIR" -type d -name 'node_modules' -prune -exec rm -rf {} + 2>/dev/null || true
find "$STAGING_DIR" -type f \( -name '.gitignore' -o -name '*.bak' -o -name '*.pyc' \
    -o -name '.DS_Store' -o -name '*.orig' -o -name '*.rej' \) -delete 2>/dev/null || true
rm -rf "${STAGE_ROOT}/dist"
# برق (Barq) إضافة اختيارية منفصلة: محرّكه ليس في المستودع، فلا يُشحن مع رعد.
# بدون modules/barq تُخفى بطاقته وإعداداته (BarqController::addonInstalled).
rm -rf "${STAGE_ROOT}/modules/barq"
# بيانات وقت التشغيل لا تُشحن (قاعدة القياسات، الإعدادات المحفوظة، اللقطات)
rm -f  "${STAGE_ROOT}/data/metrics.db" "${STAGE_ROOT}/config/webserver.json"
rm -rf "${STAGE_ROOT}/snapshots" "${STAGE_ROOT}/data/jobs"

# ── التحقق من الحزمة المُجهَّزة (نفس القائمة، بعد النسخ والتنظيف) ──────────────
MISSING=()
for p in "${CRITICAL_PATHS[@]}"; do
    [[ -e "${STAGE_ROOT}/${p}" ]] || MISSING+=("$p")
done
if [[ ${#MISSING[@]} -gt 0 ]]; then
    log_error "مسارات حيوية سقطت أثناء التجهيز — لن تُنتَج أي حزمة:"
    printf '        · %s\n' "${MISSING[@]}" >&2
    exit 1
fi

# ── عدّ الملفات ───────────────────────────────────────────────────────────────
FILE_COUNT=$(find "$STAGE_ROOT" -type f | wc -l)
TEST_COUNT=$(find "${STAGE_ROOT}/tests" -type f | wc -l)
TOOL_COUNT=$(find "${STAGE_ROOT}/tools" -type f | wc -l)
MOD_COUNT=$(find "${STAGE_ROOT}/modules" -name '*.sh' -type f | wc -l)
log_info "جُهِّز ${FILE_COUNT} ملفًا — منها ${MOD_COUNT} موديول shell، ${TEST_COUNT} ملف اختبار، ${TOOL_COUNT} أداة"
[[ "$TEST_COUNT" -ge 1 ]] || die "مجلد tests/ فارغ في الحزمة — هذا هو الخطأ الذي أضاع الاختبارات"
[[ "$TOOL_COUNT" -ge 1 ]] || die "مجلد tools/ فارغ في الحزمة"

# ── بناء الأرشيف (مُستقرّ: ترتيب أسماء ثابت) ──────────────────────────────────
log_info "إنشاء الأرشيف..."
tar --sort=name --owner=0 --group=0 --numeric-owner \
    -czf "${DIST_DIR}/${TARBALL_NAME}" -C "$STAGING_DIR" "$PKG_NAME" 2>/dev/null \
  || tar -czf "${DIST_DIR}/${TARBALL_NAME}" -C "$STAGING_DIR" "$PKG_NAME"

# ── بصمة SHA-256 + التحقق منها بعد الكتابة ────────────────────────────────────
log_info "توليد بصمة SHA-256 والتحقق منها..."
( cd "$DIST_DIR" && sha256sum "$TARBALL_NAME" > "${TARBALL_NAME}.sha256" )
( cd "$DIST_DIR" && sha256sum -c "${TARBALL_NAME}.sha256" >/dev/null ) \
    || die "فشل التحقق من بصمة SHA-256 — الأرشيف أو ملف البصمة معطوب"
log_info "البصمة مُتحقَّق منها ✔"

# ── التحقق من محتوى الأرشيف نفسه (لا من مجلد التجهيز) ─────────────────────────
log_info "التحقق من محتوى الأرشيف..."
ARCHIVE_LIST=$(tar tzf "${DIST_DIR}/${TARBALL_NAME}")
for p in "${CRITICAL_PATHS[@]}"; do
    grep -qx "${PKG_NAME}/${p}" <<< "$ARCHIVE_LIST" \
        || die "الأرشيف لا يحتوي ${PKG_NAME}/${p}"
done
grep -q "^${PKG_NAME}/tests/" <<< "$ARCHIVE_LIST" || die "الأرشيف بلا مجلد tests/"
grep -q "^${PKG_NAME}/tools/" <<< "$ARCHIVE_LIST" || die "الأرشيف بلا مجلد tools/"
! grep -q "^${PKG_NAME}/modules/barq/" <<< "$ARCHIVE_LIST" || die "الأرشيف يحمل modules/barq — برق إضافة منفصلة لا تُشحن مع رعد"
ARCHIVE_FILES=$(grep -cve '/$' <<< "$ARCHIVE_LIST")
log_info "الأرشيف يحتوي ${ARCHIVE_FILES} ملفًا، وكل المسارات الحيوية داخله"

# ── VERSION وسكربت التثبيت السريع بجانب الأرشيف ───────────────────────────────
cp "${SCRIPT_DIR}/VERSION" "${DIST_DIR}/VERSION"
UPLOAD_FILES=("$TARBALL_NAME" "${TARBALL_NAME}.sha256" VERSION)
if [[ -f "${SCRIPT_DIR}/${PKG_NAME}.sh" ]]; then
    cp "${SCRIPT_DIR}/${PKG_NAME}.sh" "${DIST_DIR}/${PKG_NAME}.sh"
    UPLOAD_FILES+=("${PKG_NAME}.sh")
else
    log_warn "لا يوجد ${PKG_NAME}.sh في المستودع — لن يُرفع سكربت التثبيت السريع"
fi

# ── الملخّص ───────────────────────────────────────────────────────────────────
TARBALL_SIZE=$(du -sh "${DIST_DIR}/${TARBALL_NAME}" | cut -f1)
CHECKSUM=$(cut -d' ' -f1 < "${DIST_DIR}/${TARBALL_NAME}.sha256")

log_section "الحزمة جاهزة"
echo -e "  ${BOLD}الملف:${NC}     ${DIST_DIR}/${TARBALL_NAME}"
echo -e "  ${BOLD}الحجم:${NC}     ${TARBALL_SIZE}"
echo -e "  ${BOLD}الملفات:${NC}   ${ARCHIVE_FILES}"
echo -e "  ${BOLD}SHA-256:${NC}   ${CHECKSUM:0:16}…"
echo -e "  ${BOLD}الإصدار:${NC}   v${VERSION}"
echo -e "  ${BOLD}التثبيت:${NC}   ${INSTALL_DIR_HINT}"
echo ""

# ── الرفع ─────────────────────────────────────────────────────────────────────
if [[ "$DO_UPLOAD" == true ]]; then
    log_section "الرفع إلى ${UPLOAD_SERVER}:${UPLOAD_PATH}"
    ssh "$UPLOAD_SERVER" "mkdir -p '${UPLOAD_PATH}'"
    for file in "${UPLOAD_FILES[@]}"; do
        log_info "رفع ${file}..."
        scp "${DIST_DIR}/${file}" "${UPLOAD_SERVER}:${UPLOAD_PATH}/${file}"
    done
    ssh "$UPLOAD_SERVER" "chmod 644 ${UPLOAD_PATH}/*"
    log_section "اكتمل الرفع"
    echo -e "  ${BOLD}أمر التثبيت:${NC}"
    echo -e "  ${CYAN}curl -sSL ${DOWNLOAD_URL}/${PKG_NAME}.sh | bash${NC}"
    echo ""
else
    echo -e "  ${BOLD}للرفع:${NC} ${CYAN}bash package.sh --upload --server user@host --path /path/to/downloads/raad${NC}"
    echo -e "  ${BOLD}أو يدويًا:${NC} scp dist/* user@host:/path/to/downloads/raad/"
    echo ""
fi
