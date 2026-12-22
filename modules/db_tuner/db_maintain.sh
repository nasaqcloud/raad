#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/db_tuner/db_maintain.sh — صيانة قاعدة البيانات بضغطة (من «الفحص الشامل»)
#
#  الاستخدام:
#    db_maintain.sh optimize <db> <table>   OPTIMIZE TABLE لجدول مجزّأ
#    db_maintain.sh convert  <db> <table>   MyISAM → InnoDB (نسخة SQL كاملة أولاً)
#    db_maintain.sh remove_anonymous        حذف الحسابات بلا اسم (تعريفها يُحفظ أولاً)
#    db_maintain.sh drop_test_db            حذف قاعدة test إن كانت فارغة فقط
#
#  الواجهة لا تمرّر إلا جداول ظهرت في الفحص نفسه (DbDiagnosticsController::maintain)، وهنا
#  تحقق ثانٍ مستقل: المعرّف ASCII ضيّق، لا مخططات نظام، والجدول موجود وبالمحرك المتوقع.
#
#  لا شيء هنا يعيد تشغيل MariaDB/MySQL. الاتصال عبر /root/.my.cnf (افتراضي عميل mysql لـ root).
#  النسخ في ${RAAD_SNAPSHOTS_DIR}/db (0600) مع أمر الاستعادة مطبوعاً.
#
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

MYSQL_BIN="${RAAD_MYSQL_BIN:-mysql}"
MYSQLDUMP_BIN="${RAAD_MYSQLDUMP_BIN:-mysqldump}"
GZIP_BIN="${RAAD_GZIP_BIN:-gzip}"
DUMP_DIR="${RAAD_SNAPSHOTS_DIR}/db"
IDENT_RE='^[A-Za-z0-9_$]{1,64}$'
HOST_RE='^[A-Za-z0-9._%:-]{1,255}$'

usage() {
    echo "✘ ${1:-وسائط غير صالحة}" >&2
    echo "الاستخدام: db_maintain.sh optimize|convert <db> <table> | remove_anonymous | drop_test_db" >&2
    exit 2
}

# q <sql>: نتيجة بلا عناوين؛ الفشل يعيد غير الصفر
q() { "$MYSQL_BIN" --batch --skip-column-names -e "$1"; }

valid_ident() {
    [[ "$1" =~ $IDENT_RE ]] || return 1
    case "${1,,}" in information_schema|performance_schema|mysql|sys) return 1 ;; esac
    return 0
}

# ── التحقق من الوسائط قبل أي شيء ─────────────────────────────────────────
ACTION="${1:-}"
case "$ACTION" in
    optimize|convert)
        [[ $# -eq 3 ]] || usage "${ACTION} يحتاج <db> <table>"
        DB="$2"; TBL="$3"
        valid_ident "$DB"  || usage "اسم قاعدة غير مقبول: ${DB}"
        valid_ident "$TBL" || usage "اسم جدول غير مقبول: ${TBL}"
        ;;
    remove_anonymous|drop_test_db)
        [[ $# -eq 1 ]] || usage "${ACTION} لا يقبل وسائط" ;;
    *) usage "إجراء غير معروف: ${ACTION}" ;;
esac

[[ -n "${RAAD_DB_MAINTAIN_TEST:-}" ]] || require_root
q "SELECT 1" >/dev/null 2>&1 || { log_error "تعذّر الاتصال بـ MariaDB/MySQL (/root/.my.cnf)"; exit 1; }

ts() { date +%Y%m%d-%H%M%S; }

# engine <db> <table> — المحرك أو فارغ إن لم يوجد الجدول
engine() {
    q "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1' AND TABLE_NAME='$2' AND TABLE_TYPE='BASE TABLE'" 2>/dev/null | head -1
}

# ── OPTIMIZE ─────────────────────────────────────────────────────────────
do_optimize() {
    local eng before after out
    eng=$(engine "$DB" "$TBL")
    [[ -n "$eng" ]] || { log_error "الجدول ${DB}.${TBL} غير موجود"; exit 1; }
    before=$(q "SELECT DATA_LENGTH+INDEX_LENGTH, DATA_FREE FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}'")
    log_info "OPTIMIZE TABLE \`${DB}\`.\`${TBL}\` (${eng}) — قبل: الحجم/الفارغ بالبايت ${before//$'\t'/ / }"
    if ! out=$(q "OPTIMIZE TABLE \`${DB}\`.\`${TBL}\`" 2>&1); then
        log_error "فشل OPTIMIZE: ${out}"
        exit 1
    fi
    echo "$out"
    # OPTIMIZE يُبلغ الأخطاء كصفوف نتيجة لا كرمز خروج
    if grep -qiE $'\terror\t' <<<"$out"; then
        log_error "OPTIMIZE أبلغ خطأ — راجع المخرجات أعلاه"
        exit 1
    fi
    q "ANALYZE TABLE \`${DB}\`.\`${TBL}\`" >/dev/null 2>&1 || true
    after=$(q "SELECT DATA_LENGTH+INDEX_LENGTH, DATA_FREE FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}'")
    log_info "✔ اكتمل — بعد: الحجم/الفارغ بالبايت ${after//$'\t'/ / }"
}

# ── MyISAM → InnoDB ──────────────────────────────────────────────────────
do_convert() {
    local eng rows_before rows_after dump size avail
    eng=$(engine "$DB" "$TBL")
    [[ -n "$eng" ]] || { log_error "الجدول ${DB}.${TBL} غير موجود"; exit 1; }
    [[ "${eng,,}" == "myisam" ]] || { log_error "الجدول ${DB}.${TBL} ليس MyISAM (المحرك: ${eng}) — لا شيء لتحويله"; exit 1; }

    # مساحة القرص: نسخة SQL + نسخة الجدول الجديدة أثناء ALTER ≈ ضعف حجمه
    size=$(q "SELECT DATA_LENGTH+INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}'" | head -1)
    mkdir -p "$DUMP_DIR" && chmod 700 "$DUMP_DIR"
    avail=$(df -PB1 "$DUMP_DIR" 2>/dev/null | awk 'NR==2{print $4}')
    if [[ "$size" =~ ^[0-9]+$ && "$avail" =~ ^[0-9]+$ ]] && (( avail < size * 3 )); then
        log_error "مساحة القرص الحرة (${avail} بايت) أقل من ثلاثة أضعاف حجم الجدول (${size}) — أُلغي التحويل"
        exit 1
    fi

    rows_before=$(q "SELECT COUNT(*) FROM \`${DB}\`.\`${TBL}\`") || { log_error "تعذّر عدّ الصفوف"; exit 1; }
    dump="${DUMP_DIR}/${DB}.${TBL}.$(ts).sql.gz"
    log_info "نسخة احتياطية: ${dump}"
    ( umask 077
      "$MYSQLDUMP_BIN" --lock-tables --add-drop-table --triggers "$DB" "$TBL" | "$GZIP_BIN" -c > "$dump"
      rc=("${PIPESTATUS[@]}"); (( rc[0] == 0 && rc[1] == 0 )) ) \
        || { rm -f "$dump"; log_error "فشلت النسخة الاحتياطية (mysqldump أو الكتابة على القرص) — لم يُغيَّر شيء"; exit 1; }
    # نسخة مقطوعة (قرص ممتلئ) تبدو ملفًا عاديًا: نفك ضغطها كاملة ونتأكد أن فيها الجدول
    if ! gzip -t "$dump" 2>/dev/null || [[ "$(gunzip -c "$dump" | grep -c '^CREATE TABLE')" == 0 ]]; then
        rm -f "$dump"; log_error "النسخة الاحتياطية ناقصة أو تالفة — لم يُغيَّر شيء"; exit 1
    fi
    chmod 600 "$dump"

    log_info "ALTER TABLE \`${DB}\`.\`${TBL}\` ENGINE=InnoDB (${rows_before} صف) — الكتابة على الجدول متوقفة أثناء التحويل"
    if ! q "ALTER TABLE \`${DB}\`.\`${TBL}\` ENGINE=InnoDB"; then
        log_error "فشل ALTER — الجدول بقي MyISAM كما هو. النسخة محفوظة: ${dump}"
        exit 1
    fi
    eng=$(engine "$DB" "$TBL")
    rows_after=$(q "SELECT COUNT(*) FROM \`${DB}\`.\`${TBL}\`")
    if [[ "${eng,,}" != "innodb" || "$rows_after" != "$rows_before" ]]; then
        log_error "تحقق فاشل بعد التحويل (المحرك ${eng}، الصفوف ${rows_after} من ${rows_before})."
        log_error "للاستعادة: gunzip -c ${dump} | mysql ${DB}"
        exit 1
    fi
    log_info "✔ ${DB}.${TBL} أصبح InnoDB — ${rows_after} صف كما كان."
    log_info "للتراجع: gunzip -c ${dump} | mysql ${DB}"
}

# ── حذف الحسابات المجهولة ─────────────────────────────────────────────────
do_remove_anonymous() {
    local hosts h snap grants n=0
    hosts=$(q "SELECT Host FROM mysql.user WHERE User=''") || { log_error "تعذّرت قراءة mysql.user"; exit 1; }
    if [[ -z "$hosts" ]]; then
        log_info "لا حسابات مجهولة — لا شيء لفعله"
        return 0
    fi
    mkdir -p "$DUMP_DIR" && chmod 700 "$DUMP_DIR"
    snap="${DUMP_DIR}/anonymous-users.$(ts).sql"
    ( umask 077; : > "$snap" )
    while IFS= read -r h; do
        [[ "$h" =~ $HOST_RE ]] || { log_warn "مضيف بصيغة غير متوقعة تُخطّي: ${h}"; continue; }
        grants=$(q "SHOW GRANTS FOR ''@'${h}'" 2>/dev/null) && [[ -n "$grants" ]] \
            && printf '%s\n' "CREATE USER IF NOT EXISTS ''@'${h}';" "${grants//$'\n'/;$'\n'};" >> "$snap" \
            || { log_error "تعذّر حفظ تعريف ''@${h} — لم يُحذف"; exit 1; }
        if q "DROP USER ''@'${h}'"; then
            log_info "✔ حُذف ''@${h}"
            n=$((n + 1))
        else
            log_error "فشل حذف ''@${h}"
            exit 1
        fi
    done <<<"$hosts"
    log_info "حُذف ${n} حساب مجهول. تعريفها محفوظ في ${snap} (للتراجع: mysql < ${snap})"
}

# ── حذف قاعدة test الفارغة ────────────────────────────────────────────────
do_drop_test_db() {
    local exists tables snap
    exists=$(q "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='test'") || exit 1
    if [[ "$exists" != "1" ]]; then
        log_info "لا قاعدة test — لا شيء لفعله"
        return 0
    fi
    tables=$(q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='test'") || exit 1
    if [[ "$tables" != "0" ]]; then
        log_error "قاعدة test فيها ${tables} جدول — لن تُحذف تلقائياً. راجعها يدوياً."
        exit 1
    fi
    mkdir -p "$DUMP_DIR" && chmod 700 "$DUMP_DIR"
    snap="${DUMP_DIR}/test-db-grants.$(ts).tsv"
    ( umask 077; q "SELECT * FROM mysql.db WHERE Db='test' OR Db='test\\_%'" > "$snap" 2>/dev/null ) \
        || { log_error "تعذّر حفظ صلاحيات test — لم يُحذف شيء"; exit 1; }
    q "DROP DATABASE \`test\`" || { log_error "فشل DROP DATABASE test"; exit 1; }
    # صلاحيات test% الافتراضية التي تسمح لأي مستخدم بإنشاء test_* (كما يفعل mysql_secure_installation)
    q "DELETE FROM mysql.db WHERE Db='test' OR Db='test\\_%'" && q "FLUSH PRIVILEGES" >/dev/null || \
        log_warn "تعذّر حذف صلاحيات test% من mysql.db — احذفها يدوياً"
    log_info "✔ حُذفت قاعدة test الفارغة. صلاحياتها السابقة محفوظة في ${snap}"
}

case "$ACTION" in
    optimize)         do_optimize ;;
    convert)          do_convert ;;
    remove_anonymous) do_remove_anonymous ;;
    drop_test_db)     do_drop_test_db ;;
esac
exit 0
