#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/db_tuner/db_maintain.sh — صيانة قاعدة البيانات بضغطة (من «الفحص الشامل»)
#
#  الاستخدام:
#    db_maintain.sh optimize <db> <table>   OPTIMIZE TABLE لجدول مجزّأ
#    db_maintain.sh convert  <db> <table>   MyISAM → InnoDB (نسخة SQL كاملة أولاً)
#    db_maintain.sh remove_anonymous        حذف الحسابات بلا اسم (تعريفها يُحفظ أولاً)
#    db_maintain.sh drop_test_db            حذف قاعدة test إن كانت فارغة فقط
#    db_maintain.sh drop_index <db> <table> <index>       حذف فهرس يغني عنه غيره (أمر إعادته يُحفظ أولاً)
#    db_maintain.sh clean_transients <db> <options>       حذف القيم المؤقتة المنتهية فقط
#    db_maintain.sh clean_oembed <db> <posts>             حذف صفوف oembed_cache (نسخة أولاً)
#    db_maintain.sh autoload_off|autoload_on <db> <options> <option>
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
OPTION_RE='^[A-Za-z0-9_.:-]{1,191}$'
UNDO_FILE="${RAAD_DB_UNDO_FILE:-${RAAD_INSTALL_DIR}/data/db_undo.tsv}"
# خيارات نواة ووردبريس وفهارسها — نسخة مطابقة لـ DbWpReport.php (اختبار يقارنهما)
CORE_OPTIONS=" siteurl home blogname blogdescription active_plugins template stylesheet cron rewrite_rules sidebars_widgets permalink_structure sticky_posts uninstall_plugins current_theme default_role db_version initial_db_version wp_page_for_privacy_policy active_sitewide_plugins can_compress_scripts recently_activated nav_menu_options "
CORE_INDEXES="options:option_name options:autoload posts:post_name posts:type_status_date posts:type_status_author posts:post_parent posts:post_author postmeta:post_id postmeta:meta_key comments:comment_post_ID comments:comment_approved_date_gmt comments:comment_date_gmt comments:comment_parent comments:comment_author_email commentmeta:comment_id commentmeta:meta_key terms:slug terms:name termmeta:term_id termmeta:meta_key term_taxonomy:term_id_taxonomy term_taxonomy:taxonomy term_relationships:term_taxonomy_id users:user_login_key users:user_nicename users:user_email usermeta:user_id usermeta:meta_key links:link_visible blogs:domain blogs:lang_id site:domain sitemeta:meta_key sitemeta:site_id signups:activation_key signups:user_email signups:user_login_email signups:domain_path"

usage() {
    echo "✘ ${1:-وسائط غير صالحة}" >&2
    echo "الاستخدام: db_maintain.sh optimize|convert <db> <table> | remove_anonymous | drop_test_db" >&2
    echo "           db_maintain.sh drop_index <db> <table> <index> | clean_transients <db> <options> | clean_oembed <db> <posts>" >&2
    echo "           db_maintain.sh autoload_off|autoload_on <db> <options> <option>" >&2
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
    drop_index|clean_transients|clean_oembed|autoload_off|autoload_on)
        case "$ACTION" in clean_*) n=3 ;; *) n=4 ;; esac
        [[ $# -eq $n ]] || usage "${ACTION}: عدد الوسائط غير صحيح"
        DB="$2"; TBL="$3"; NAME="${4:-}"
        valid_ident "$DB"  || usage "اسم قاعدة غير مقبول"
        valid_ident "$TBL" || usage "اسم جدول غير مقبول"
        case "$ACTION" in
            drop_index)   [[ "$NAME" =~ $IDENT_RE && "${NAME^^}" != PRIMARY ]] || usage "اسم فهرس غير مقبول" ;;
            autoload_*)   [[ "$NAME" =~ $OPTION_RE ]] || usage "اسم خيار غير مقبول"
                          [[ "$TBL" == *options ]] || usage "الجدول ليس جدول options" ;;
            clean_transients) [[ "$TBL" == *options ]] || usage "الجدول ليس جدول options" ;;
            clean_oembed) [[ "$TBL" == *posts ]] || usage "الجدول ليس جدول posts" ;;
        esac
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

# ── تنظيف ووردبريس الاختياري ──────────────────────────────────────────────
# need_wp <بادئة> <جدول>…: الجداول الثلاثة موجودة بالبادئة نفسها، فلا نلمس poll_options لتطبيق آخر
need_wp() {
    local px="$1" t e
    for t in options posts postmeta; do
        e=$(engine "$DB" "${px}${t}")
        case "${e,,}" in
            innodb|myisam|aria) ;;
            *) log_error "${DB} ليست قاعدة ووردبريس بالبادئة «${px}» — لم يتغير شيء"; exit 1 ;;
        esac
    done
}

# remember <نوع> <اسم> <بيانات التراجع> — سجل التراجع يُكتب **قبل** التغيير، وفشله يوقفه
remember() {
    mkdir -p "$(dirname "$UNDO_FILE")" \
        && ( umask 077; printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$(date +%s)" "$1" "$DB" "$TBL" "$2" "$3" >> "$UNDO_FILE" ) \
        || { log_error "تعذّر حفظ سجل التراجع (${UNDO_FILE}) — لم يتغير شيء"; exit 1; }
}

# index_sig <index>: أعمدته بالترتيب مع طول البادئة واتجاه الترتيب، عمود في كل سطر
index_sig() {
    q "SELECT CONCAT(COALESCE(COLUMN_NAME,'?expr'),':',COALESCE(SUB_PART,''),':',COALESCE(COLLATION,'')) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}' AND INDEX_NAME='$1' ORDER BY SEQ_IN_INDEX"
}

do_drop_index() {
    local eng meta sig first pair other osig covered="" hidden="0" col def fk
    eng=$(engine "$DB" "$TBL")
    [[ -n "$eng" ]] || { log_error "الجدول ${DB}.${TBL} غير موجود"; exit 1; }
    for pair in $CORE_INDEXES; do
        [[ "$TBL" == *"${pair%%:*}" && "$NAME" == "${pair#*:}" ]] && { log_error "${NAME} من فهارس ووردبريس الأصلية — لن يُحذف"; exit 1; }
    done
    meta=$(q "SELECT DISTINCT CONCAT(NON_UNIQUE,':',INDEX_TYPE) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}' AND INDEX_NAME='${NAME}'")
    [[ -n "$meta" ]] || { log_error "الفهرس ${NAME} غير موجود في ${DB}.${TBL}"; exit 1; }
    [[ "$meta" == "1:BTREE" ]] || { log_error "${NAME} فهرس UNIQUE أو من نوع خاص — لن يُحذف"; exit 1; }
    sig=$(index_sig "$NAME"); first="${sig%%:*}"
    [[ -n "$sig" && "$sig" != *'?expr'* && "$first" =~ $IDENT_RE ]] || { log_error "تعذّرت قراءة أعمدة ${NAME}"; exit 1; }
    fk=$(q "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_NAME IS NOT NULL AND ((TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}' AND COLUMN_NAME='${first}') OR (REFERENCED_TABLE_SCHEMA='${DB}' AND REFERENCED_TABLE_NAME='${TBL}' AND REFERENCED_COLUMN_NAME='${first}'))") || exit 1
    [[ "$fk" == 0 ]] || { log_error "العمود ${first} في مفتاح أجنبي — لن يُحذف الفهرس"; exit 1; }
    # عمود الإخفاء يختلف: MySQL ‏IS_VISIBLE، وMariaDB ‏IGNORED (10.6+)
    col=$(q "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='information_schema' AND TABLE_NAME='STATISTICS' AND COLUMN_NAME IN ('IS_VISIBLE','IGNORED')" | head -1)
    case "$col" in IS_VISIBLE) hidden="IS_VISIBLE='NO'" ;; IGNORED) hidden="IGNORED='YES'" ;; esac
    while IFS= read -r other; do
        [[ -n "$other" && "$other" != "$NAME" && "$other" =~ $IDENT_RE ]] || continue
        osig=$(index_sig "$other")
        [[ "$osig" == "$sig" || "$osig" == "$sig"$'\n'* ]] && { covered="$other"; break; }
    done < <(q "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='${DB}' AND TABLE_NAME='${TBL}' AND INDEX_TYPE='BTREE' AND NOT (${hidden})")
    [[ -n "$covered" ]] || { log_error "لا فهرس آخر يغني عن ${NAME} الآن — لن يُحذف"; exit 1; }

    # التعريف الأصلي حرفياً من SHOW CREATE TABLE (‏-r: بلا تهريب للأسطر)
    def=$("$MYSQL_BIN" --batch --raw --skip-column-names -e "SHOW CREATE TABLE \`${DB}\`.\`${TBL}\`" | grep -F "  KEY \`${NAME}\` (" | head -1)
    def="${def#  }"; def="${def%,}"
    [[ "$def" == "KEY \`${NAME}\` ("*")"* && "$def" != *$'\t'* ]] || { log_error "تعذّر حفظ تعريف ${NAME} — لم يُحذف"; exit 1; }
    remember index "$NAME" "$def"
    log_info "حذف ${NAME} من ${DB}.${TBL} — يغني عنه ${covered}"
    # مهلة قصيرة: ALTER ينتظر الاستعلامات الجارية ويوقف كل ما بعده أثناء انتظاره
    if ! q "SET SESSION lock_wait_timeout=10; ALTER TABLE \`${DB}\`.\`${TBL}\` DROP INDEX \`${NAME}\`"; then
        log_error "لم يُحذف الفهرس (الجدول مشغول أو رُفض الأمر) — لم يتغير شيء. حاول وقت هدوء الموقع."
        exit 1
    fi
    [[ -z "$(index_sig "$NAME")" ]] || { log_error "الفهرس ما زال موجوداً بعد الأمر"; exit 1; }
    log_info "✔ حُذف ${NAME}"
    log_info "للتراجع: mysql -e 'ALTER TABLE \`${DB}\`.\`${TBL}\` ADD ${def}'"
}

do_clean_transients() {
    local n total=0 left cond i
    need_wp "${TBL%options}"
    cond="(option_name LIKE '\\_transient\\_timeout\\_%' OR option_name LIKE '\\_site\\_transient\\_timeout\\_%') AND option_value REGEXP '^[0-9]+\$' AND option_value + 0 < UNIX_TIMESTAMP()"
    # دفعات: حذف واحد كبير يقفل صفوف options على الزوار. JOIN لا IN: الثانية تقرأ الجدول كله في الإصدارات
    # الأقدم. ونوع الاسم من الجدول نفسه، فترتيب المحارف (collation) واحد. القيمة تُحذف مع مهلتها.
    for (( i = 0; i < 2000; i++ )); do
        n=$(q "USE \`${DB}\`; CREATE TEMPORARY TABLE \`${DB}\`.\`raad_expired\` (PRIMARY KEY (tid)) SELECT option_id AS tid, REPLACE(option_name, '_transient_timeout_', '_transient_') AS vname FROM \`${DB}\`.\`${TBL}\` WHERE ${cond} LIMIT 500; DELETE o FROM \`${DB}\`.\`${TBL}\` o JOIN \`${DB}\`.\`raad_expired\` e ON o.option_name=e.vname; DELETE o FROM \`${DB}\`.\`${TBL}\` o JOIN \`${DB}\`.\`raad_expired\` e ON o.option_id=e.tid; SELECT ROW_COUNT()" | tail -1)
        [[ "$n" =~ ^[0-9]+$ ]] || { log_error "فشل الحذف بعد ${total} قيمة"; exit 1; }
        (( n == 0 )) && break
        total=$(( total + n ))
    done
    left=$(q "SELECT COUNT(*) FROM \`${DB}\`.\`${TBL}\` WHERE ${cond}")
    log_info "✔ حُذفت ${total} قيمة مؤقتة منتهية من ${DB}.${TBL} (بقي ${left})"
}

do_clean_oembed() {
    local px="${TBL%posts}" meta max cond n total=0 dump i
    meta="${px}postmeta"
    need_wp "$px"
    # الحد الأعلى يُثبَّت قبل النسخة: صف يُضاف بعدها لا يُحذف
    max=$(q "SELECT COALESCE(MAX(ID),0) FROM \`${DB}\`.\`${TBL}\` WHERE post_type='oembed_cache'")
    [[ "$max" =~ ^[0-9]+$ ]] || { log_error "تعذّرت قراءة ${DB}.${TBL}"; exit 1; }
    (( max > 0 )) || { log_info "لا صفوف oembed_cache — لا شيء لفعله"; return 0; }
    cond="post_type='oembed_cache' AND ID<=${max}"
    mkdir -p "$DUMP_DIR" && chmod 700 "$DUMP_DIR"
    dump="${DUMP_DIR}/${DB}.${TBL}.oembed.$(ts).sql.gz"
    log_info "نسخة احتياطية: ${dump}"
    ( umask 077; set -o pipefail
      { "$MYSQLDUMP_BIN" --single-transaction --skip-lock-tables --no-create-info --skip-triggers --insert-ignore --where="$cond" "$DB" "$TBL" \
        && "$MYSQLDUMP_BIN" --single-transaction --skip-lock-tables --no-create-info --skip-triggers --insert-ignore \
             --where="post_id IN (SELECT ID FROM \`${DB}\`.\`${TBL}\` WHERE ${cond})" "$DB" "$meta"; } | "$GZIP_BIN" -c > "$dump" ) \
        || { rm -f "$dump"; log_error "فشلت النسخة الاحتياطية — لم يُحذف شيء"; exit 1; }
    if ! gzip -t "$dump" 2>/dev/null || [[ "$(gunzip -c "$dump" | grep -c '^-- Dump completed')" != 2 ]] \
       || ! gunzip -c "$dump" | grep '^INSERT ' >/dev/null; then
        rm -f "$dump"; log_error "النسخة الاحتياطية ناقصة أو تالفة — لم يُحذف شيء"; exit 1
    fi
    for (( i = 0; i < 5000; i++ )); do
        n=$(q "USE \`${DB}\`; CREATE TEMPORARY TABLE \`${DB}\`.\`raad_oembed\` (PRIMARY KEY (ID)) SELECT ID FROM \`${DB}\`.\`${TBL}\` WHERE ${cond} LIMIT 500; DELETE m FROM \`${DB}\`.\`${meta}\` m JOIN \`${DB}\`.\`raad_oembed\` e ON m.post_id=e.ID; DELETE p FROM \`${DB}\`.\`${TBL}\` p JOIN \`${DB}\`.\`raad_oembed\` e ON p.ID=e.ID; SELECT ROW_COUNT()" | tail -1)
        [[ "$n" =~ ^[0-9]+$ ]] || { log_error "توقف الحذف بعد ${total} صف. للاستعادة: gunzip -c ${dump} | mysql ${DB}"; exit 1; }
        (( n == 0 )) && break
        total=$(( total + n ))
    done
    log_info "✔ حُذف ${total} صف oembed_cache من ${DB}.${TBL}"
    log_info "للتراجع: gunzip -c ${dump} | mysql ${DB}"
}

do_autoload() {
    local px="${TBL%options}" old new
    need_wp "$px"
    old=$(q "SELECT autoload FROM \`${DB}\`.\`${TBL}\` WHERE option_name='${NAME}' LIMIT 1")
    [[ -n "$old" ]] || { log_error "الخيار ${NAME} غير موجود في ${DB}.${TBL}"; exit 1; }
    if [[ "$ACTION" == autoload_off ]]; then
        [[ "$CORE_OPTIONS" != *" ${NAME} "* && "$NAME" != "${px}user_roles" && "$NAME" != theme_mods_* && "$NAME" != widget_* ]] \
            || { log_error "${NAME} من خيارات ووردبريس الأساسية — لن يُغيَّر"; exit 1; }
        case "$old" in
            yes|on|auto-on|auto) ;;
            *) log_info "${NAME} لا يُحمَّل تلقائياً أصلاً — لا شيء لفعله"; return 0 ;;
        esac
        remember autoload "$NAME" "$old"
        new=no      # تفهمها كل إصدارات ووردبريس، قبل 6.6 وبعدها
    else
        case "$old" in no|off) ;; *) log_info "${NAME} يُحمَّل تلقائياً أصلاً — لا شيء لفعله"; return 0 ;; esac
        new=$(awk -F'\t' -v d="$DB" -v t="$TBL" -v n="$NAME" '$2=="autoload" && $3==d && $4==t && $5==n {v=$6} END{print v}' "$UNDO_FILE" 2>/dev/null)
        case "$new" in
            yes|on|auto-on|auto) ;;
            *) log_error "لا قيمة محفوظة لـ ${NAME}: لم يوقفه رعد"; exit 1 ;;
        esac
    fi
    q "UPDATE \`${DB}\`.\`${TBL}\` SET autoload='${new}' WHERE option_name='${NAME}'" || { log_error "فشل التعديل"; exit 1; }
    [[ "$(q "SELECT autoload FROM \`${DB}\`.\`${TBL}\` WHERE option_name='${NAME}' LIMIT 1")" == "$new" ]] || { log_error "لم تتغير القيمة"; exit 1; }
    log_info "✔ ${DB}: ${NAME} — autoload من ${old} إلى ${new}. قيمة الخيار نفسها لم تُمس."
    [[ "$ACTION" == autoload_on ]] || log_info "للتراجع: ${0} autoload_on ${DB} ${TBL} ${NAME}"
}

case "$ACTION" in
    drop_index)       do_drop_index ;;
    clean_transients) do_clean_transients ;;
    clean_oembed)     do_clean_oembed ;;
    autoload_off|autoload_on) do_autoload ;;
    optimize)         do_optimize ;;
    convert)          do_convert ;;
    remove_anonymous) do_remove_anonymous ;;
    drop_test_db)     do_drop_test_db ;;
esac
exit 0
