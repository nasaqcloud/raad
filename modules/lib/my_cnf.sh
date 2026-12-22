#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/lib/my_cnf.sh — تعديل إعداد MariaDB/MySQL بأمان على سيرفر حيّ (مكتبة مشتركة)
#  يُستدعى بعد common.sh:
#      source "$(dirname "$0")/../lib/common.sh"
#      source "$(dirname "$0")/../lib/my_cnf.sh"
#
#  المبدأ: هذه قاعدة بيانات إنتاج — لا إعادة تشغيل ضمنية أبداً.
#    mc_locate → mc_backup_all → mc_write → mc_validate → mc_apply_dynamic
#    (وإعادة التشغيل فقط بطلب صريح: mc_restart_verified، وأي فشل → mc_restore_all)
#
#  المتغيّرات التي تُحدَّد: MC_MY_CNF MC_RAAD_CNF MC_MY_BAK MC_RAAD_BAK MC_RAAD_CREATED
#                        MC_SERVICE MC_DYNAMIC_APPLIED MC_DYNAMIC_FAILED MC_STATIC_PENDING
# ══════════════════════════════════════════════════════════════════════════════

# shellcheck disable=SC2034
true

# قابلة للتجاوز في الاختبارات فقط (بيئة معزولة) — الإنتاج لا يضبطها
MC_MY_CNF="${RAAD_MY_CNF:-/etc/my.cnf}"
MC_CNF_D="${RAAD_MY_CNF_D:-/etc/my.cnf.d}"
MC_RAAD_CNF="${RAAD_RAAD_CNF:-${MC_CNF_D}/zz-raad-mysql.cnf}"
MC_MYSQL_BIN="${RAAD_MYSQL_BIN:-mysql}"
MC_MYSQLD_BIN="${RAAD_MYSQLD_BIN:-mysqld}"
MC_SYSTEMCTL="${RAAD_SYSTEMCTL:-systemctl}"
MC_RESTART_TIMEOUT="${RAAD_MYSQL_RESTART_TIMEOUT:-90}"
MC_TAG="${MC_TAG:-my_cnf}"

MC_MY_BAK=""; MC_RAAD_BAK=""; MC_RAAD_CREATED=0; MC_SERVICE=""
MC_DYNAMIC_APPLIED=(); MC_DYNAMIC_FAILED=(); MC_STATIC_PENDING=()

# المفاتيح المُدارة ومداها — يجب أن تطابق DbTuning::KEYS حرفياً
# النوع: size | int | num | enum | path   ·   dyn: 1 = يُطبَّق بـ SET GLOBAL
declare -gA MC_TYPE=(
    [innodb_buffer_pool_size]=size        [key_buffer_size]=size
    [max_connections]=int                 [tmp_table_size]=size
    [max_heap_table_size]=size            [slow_query_log]=enum
    [long_query_time]=num                 [slow_query_log_file]=path
    [innodb_log_file_size]=size           [innodb_flush_log_at_trx_commit]=enum
    [query_cache_size]=size               [query_cache_type]=enum
    [table_open_cache]=int                [thread_cache_size]=int
)
declare -gA MC_MIN=(
    [innodb_buffer_pool_size]=33554432    [key_buffer_size]=0
    [max_connections]=10                  [tmp_table_size]=1048576
    [max_heap_table_size]=16384           [long_query_time]=0
    [innodb_log_file_size]=4194304        [query_cache_size]=0
    [table_open_cache]=400                [thread_cache_size]=0
)
declare -gA MC_MAX=(
    [innodb_buffer_pool_size]=68719476736 [key_buffer_size]=17179869184
    [max_connections]=10000               [tmp_table_size]=4294967296
    [max_heap_table_size]=4294967296      [long_query_time]=3600
    [innodb_log_file_size]=17179869184    [query_cache_size]=1073741824
    [table_open_cache]=1000000            [thread_cache_size]=16384
)
declare -gA MC_ENUM=(
    [slow_query_log]="ON OFF"
    [innodb_flush_log_at_trx_commit]="0 1 2"
    [query_cache_type]="ON OFF DEMAND"
)
# 1 = ديناميكي (SET GLOBAL) · 0 = ثابت (يلزم إعادة تشغيل)
declare -gA MC_DYN=(
    [innodb_buffer_pool_size]=0           [key_buffer_size]=1
    [max_connections]=1                   [tmp_table_size]=1
    [max_heap_table_size]=1               [slow_query_log]=1
    [long_query_time]=1                   [slow_query_log_file]=1
    [innodb_log_file_size]=0              [innodb_flush_log_at_trx_commit]=1
    [query_cache_size]=1                  [query_cache_type]=0
    [table_open_cache]=1                  [thread_cache_size]=1
)

mc_say() {
    echo "$*"
    echo "[INFO]  $(date -Is) ${MC_TAG}: $*" >> "$RAAD_LOG" 2>/dev/null || true
}
mc_bad() {
    echo "✘ $*"
    echo "[ERROR] $(date -Is) ${MC_TAG}: $*" >> "$RAAD_LOG" 2>/dev/null || true
}

mc_keys() { printf '%s\n' "${!MC_TYPE[@]}" | sort; }

# «128M» / «1G» / «134217728» → بايت على stdout (أو فشل)
mc_parse_bytes() {
    local v="${1:-}" n suffix
    [[ "$v" =~ ^([0-9]+)([KkMmGgTt]?)[Bb]?$ ]] || return 1
    n="${BASH_REMATCH[1]}"; suffix="${BASH_REMATCH[2]}"
    case "${suffix,,}" in
        k) echo $(( n * 1024 )) ;;
        m) echo $(( n * 1048576 )) ;;
        g) echo $(( n * 1073741824 )) ;;
        t) echo $(( n * 1099511627776 )) ;;
        *) echo "$n" ;;
    esac
}

# تحقق قيمة واحدة حسب نوع المفتاح — تطبع القيمة المطبَّعة أو تفشل برسالة على stderr
mc_validate_value() {
    local k="$1" v="$2" t b lo hi allowed a
    t="${MC_TYPE[$k]:-}"
    [[ -n "$t" ]] || { echo "مفتاح غير مسموح: ${k}" >&2; return 1; }
    case "$t" in
        enum)
            allowed="${MC_ENUM[$k]}"
            for a in $allowed; do
                [[ "${v^^}" == "$a" ]] && { echo "$a"; return 0; }
            done
            if [[ "$allowed" == "ON OFF" ]]; then
                [[ "$v" == "1" ]] && { echo "ON"; return 0; }
                [[ "$v" == "0" ]] && { echo "OFF"; return 0; }
            fi
            echo "${k}: القيم المسموحة ${allowed}" >&2; return 1 ;;
        int)
            [[ "$v" =~ ^(0|[1-9][0-9]{0,9})$ ]] || { echo "${k}: عدد صحيح مطلوب" >&2; return 1; }
            lo="${MC_MIN[$k]}"; hi="${MC_MAX[$k]}"
            (( v >= lo && v <= hi )) || { echo "${k}: خارج المدى ${lo}–${hi}" >&2; return 1; }
            echo "$v"; return 0 ;;
        num)
            [[ "$v" =~ ^[0-9]{1,6}(\.[0-9]{1,6})?$ ]] || { echo "${k}: عدد مطلوب" >&2; return 1; }
            # مقارنة بالجزء الصحيح تكفي للمدى 0–3600
            lo="${MC_MIN[$k]}"; hi="${MC_MAX[$k]}"
            (( ${v%%.*} >= lo && ${v%%.*} <= hi )) || { echo "${k}: خارج المدى ${lo}–${hi}" >&2; return 1; }
            echo "$v"; return 0 ;;
        size)
            b=$(mc_parse_bytes "$v") || { echo "${k}: حجم غير صالح (أمثلة: 128M، 1G)" >&2; return 1; }
            lo="${MC_MIN[$k]}"; hi="${MC_MAX[$k]}"
            (( b >= lo && b <= hi )) || { echo "${k}: خارج المدى ${lo}–${hi} بايت" >&2; return 1; }
            echo "$b"; return 0 ;;
        path)
            [[ "$v" =~ ^/[A-Za-z0-9._/-]{1,200}$ ]] || { echo "${k}: مسار مطلق بسيط مطلوب" >&2; return 1; }
            [[ "$v" == *..* || "$v" == *//* ]] && { echo "${k}: مسار غير مسموح" >&2; return 1; }
            [[ "$v" == *.log ]] || { echo "${k}: يجب أن ينتهي بـ .log" >&2; return 1; }
            echo "$v"; return 0 ;;
    esac
    echo "${k}: نوع غير معروف" >&2; return 1
}

# ملف my.cnf الرئيسي + ضمان !includedir (وإلا تُتجاهل ملفاتنا كلياً)
mc_locate() {
    local f
    if [[ ! -f "$MC_MY_CNF" ]]; then
        for f in /etc/my.cnf /etc/mysql/my.cnf; do
            [[ -f "$f" ]] && { MC_MY_CNF="$f"; break; }
        done
    fi
    if [[ ! -f "$MC_MY_CNF" ]]; then
        mc_say "لم يُعثر على my.cnf — سيُنشأ: ${MC_MY_CNF}"
        mkdir -p "$(dirname "$MC_MY_CNF")" || return 1
        : > "$MC_MY_CNF"
    fi
    mkdir -p "$MC_CNF_D" || return 1
    mc_say "ملف الإعداد الرئيسي: ${MC_MY_CNF}"
    mc_say "ملف Raad: ${MC_RAAD_CNF}"
    return 0
}

# نسخة احتياطية للملفين (سطر @@RAAD_BACKUP@@ لكل منهما → تراجع من الواجهة)
mc_backup_all() {
    MC_MY_BAK=$(backup_file "$MC_MY_CNF") || { mc_bad "فشل النسخ الاحتياطي لـ ${MC_MY_CNF}"; return 1; }
    if [[ -f "$MC_RAAD_CNF" ]]; then
        MC_RAAD_CREATED=0
        MC_RAAD_BAK=$(backup_file "$MC_RAAD_CNF") || { mc_bad "فشل النسخ الاحتياطي لـ ${MC_RAAD_CNF}"; return 1; }
        [[ -n "$MC_RAAD_BAK" ]] || { mc_bad "فشل النسخ الاحتياطي لـ ${MC_RAAD_CNF}"; return 1; }
    else
        MC_RAAD_CREATED=1
        MC_RAAD_BAK=""
        backup_file "$MC_RAAD_CNF"   # غير موجود: يعلن إنشاءه للتراجع من الواجهة
    fi
    return 0
}

# يضمن سطر !includedir في my.cnf (بعد النسخ الاحتياطي)
mc_ensure_includedir() {
    local dir="${MC_CNF_D%/}"
    if grep -qE "^[[:space:]]*!includedir[[:space:]]+${dir//\//\\/}/?[[:space:]]*$" "$MC_MY_CNF"; then
        return 0
    fi
    printf '\n# Raad\n!includedir %s\n' "$dir" >> "$MC_MY_CNF"
    mc_say "أُضيف '!includedir ${dir}' إلى ${MC_MY_CNF}"
    return 0
}

# يطبع مفاتيح [mysqld] غير المُدارة من ملف Raad الحالي (تبقى كما هي)
mc_unmanaged_lines() {
    [[ -f "$MC_RAAD_CNF" ]] || return 0
    awk -v keys="$(printf '%s ' "${!MC_TYPE[@]}")" '
        BEGIN { n = split(keys, k, " "); for (i = 1; i <= n; i++) if (k[i] != "") managed[k[i]] = 1 }
        /^[[:space:]]*\[/ { sec = $0; gsub(/[][[:space:]]/, "", sec); next }
        sec != "mysqld" { next }
        /^[[:space:]]*($|#|;)/ { next }
        {
            line = $0
            key = line; sub(/=.*/, "", key); gsub(/[[:space:]]/, "", key); gsub(/-/, "_", key)
            if (key in managed) next
            if (key == "") next
            print line
        }
    ' "$MC_RAAD_CNF"
}

# القيمة الحالية لمفتاح مُدار من ملف Raad (أو فارغة)
mc_current_file_value() {
    awk -v want="$1" '
        /^[[:space:]]*\[/ { sec = $0; gsub(/[][[:space:]]/, "", sec); next }
        sec != "mysqld" { next }
        {
            line = $0
            key = line; sub(/=.*/, "", key); gsub(/[[:space:]]/, "", key); gsub(/-/, "_", key)
            if (key != want) next
            v = line; sub(/^[^=]*=/, "", v); gsub(/^[[:space:]]+|[[:space:]]+$/, "", v)
            print v; exit
        }
    ' "$MC_RAAD_CNF" 2>/dev/null
}

# يكتب ملف Raad: المفاتيح غير المُدارة كما هي + المفاتيح المُدارة (الموجودة سابقاً والجديدة)
# $1 = اسم مصفوفة ترابطية (مفتاح→قيمة) بالقيم الجديدة
mc_write() {
    local -n _new="$1"
    local tmp k v prev
    tmp=$(mktemp) || return 1
    {
        echo "# Raad — ضبط MariaDB/MySQL بحسب القياس (لا بحسب حجم الذاكرة)"
        echo "# يُولَّد من «تشخيص قواعد البيانات» — المفاتيح غير المُدارة أدناه تُحفظ كما هي"
        echo "# آخر تعديل: $(date -Is)"
        echo ""
        echo "[mysqld]"
        for k in $(mc_keys); do
            if [[ -n "${_new[$k]+x}" ]]; then
                printf '%s = %s\n' "$k" "${_new[$k]}"
            else
                prev=$(mc_current_file_value "$k")
                [[ -n "$prev" ]] && printf '%s = %s\n' "$k" "$prev"
            fi
        done
        v=$(mc_unmanaged_lines)
        if [[ -n "$v" ]]; then
            echo ""
            echo "# ── مفاتيح لا يديرها Raad (محفوظة كما وُجدت) ──"
            printf '%s\n' "$v"
        fi
    } > "$tmp"
    cat "$tmp" > "$MC_RAAD_CNF"
    rm -f "$tmp"
    chmod 644 "$MC_RAAD_CNF"
    return 0
}

# فحص نحوي للإعداد قبل أي إعادة تشغيل — لا يلمس الخادم الحي
mc_validate() {
    local err rc=0
    err=$(mktemp)
    if "$MC_MYSQLD_BIN" --defaults-file="$MC_RAAD_CNF" --validate-config >/dev/null 2>"$err"; then
        mc_say "mysqld --validate-config: ✔"
    elif "$MC_MYSQLD_BIN" --defaults-file="$MC_RAAD_CNF" --help --verbose >/dev/null 2>"$err"; then
        mc_say "فحص الإعداد عبر mysqld --help --verbose: ✔"
    else
        rc=1
        mc_bad "الإعداد الجديد يحتوي خطأً نحوياً"
        [[ -s "$err" ]] && tail -5 "$err" | sed 's/^/     /'
    fi
    rm -f "$err"
    return $rc
}

mc_service() {
    local svc
    for svc in mariadb mysqld mysql; do
        if "$MC_SYSTEMCTL" is-active --quiet "$svc" 2>/dev/null; then
            MC_SERVICE="$svc"
            echo "$svc"
            return 0
        fi
    done
    MC_SERVICE=""
    return 1
}

mc_alive() {
    "$MC_MYSQL_BIN" --batch --skip-column-names -e "SELECT 1" >/dev/null 2>&1
}

# تطبيق المفاتيح الديناميكية بـ SET GLOBAL (بلا إعادة تشغيل)
# $1 = اسم مصفوفة ترابطية بالقيم الجديدة (المفاتيح الثابتة تُتجاهل هنا)
mc_apply_dynamic() {
    local -n _s="$1"
    local k v sql
    MC_DYNAMIC_APPLIED=(); MC_DYNAMIC_FAILED=(); MC_STATIC_PENDING=()
    for k in $(mc_keys); do
        [[ -n "${_s[$k]+x}" ]] || continue
        if [[ "${MC_DYN[$k]}" != "1" ]]; then
            MC_STATIC_PENDING+=("${k}=${_s[$k]}")
            continue
        fi
        v="${_s[$k]}"
        case "${MC_TYPE[$k]}" in
            enum)
                if [[ "$k" == "slow_query_log" ]]; then
                    sql="SET GLOBAL slow_query_log = $([[ "$v" == ON ]] && echo 1 || echo 0)"
                else
                    sql="SET GLOBAL ${k} = ${v}"
                fi ;;
            path) sql="SET GLOBAL ${k} = '${v}'" ;;
            *)    sql="SET GLOBAL ${k} = ${v}" ;;
        esac
        if "$MC_MYSQL_BIN" --batch --skip-column-names -e "$sql" >/dev/null 2>&1; then
            MC_DYNAMIC_APPLIED+=("${k}=${v}")
        else
            MC_DYNAMIC_FAILED+=("${k}=${v}")
        fi
    done
    return 0
}

# إعادة تشغيل بطلب صريح فقط + انتظار عودة الخدمة، وإلا استعادة وإعادة تشغيل ثانية
mc_restart_verified() {
    local svc waited=0
    # الخدمة التي فشلت إعادة تشغيلها ليست «نشطة»: نتذكّر اسمها، وإلا لا تُطلب إعادة التشغيل
    # الثانية بعد استعادة الإعداد وتبقى قاعدة البيانات متوقفة.
    svc=$(mc_service) || svc="${MC_RESTART_SVC:-}"
    [[ -n "$svc" ]] || { mc_bad "لا خدمة MariaDB/MySQL نشطة — لا إعادة تشغيل"; return 1; }
    MC_RESTART_SVC="$svc"
    "$MC_SYSTEMCTL" reset-failed "$svc" >/dev/null 2>&1 || true
    mc_say "→ ${MC_SYSTEMCTL} restart ${svc}"
    if ! "$MC_SYSTEMCTL" restart "$svc" >/dev/null 2>&1; then
        mc_bad "فشل أمر إعادة التشغيل"
        return 1
    fi
    while (( waited < MC_RESTART_TIMEOUT )); do
        if mc_alive; then
            mc_say "✔ ${svc} عاد ويستجيب للاستعلامات بعد ${waited} ثانية"
            return 0
        fi
        sleep 1
        waited=$(( waited + 1 ))
    done
    mc_bad "${svc} لم يعد خلال ${MC_RESTART_TIMEOUT} ثانية"
    return 1
}

# استعادة الملفين إلى ما كانا عليه
mc_restore_all() {
    mc_say "↩ استعادة ملفات الإعداد الأصلية"
    if [[ $MC_RAAD_CREATED -eq 1 ]]; then
        rm -f "$MC_RAAD_CNF"
    elif [[ -n "$MC_RAAD_BAK" ]]; then
        restore_specific_backup "$MC_RAAD_BAK" "$MC_RAAD_CNF" >/dev/null || mc_bad "فشلت استعادة ${MC_RAAD_CNF}"
    fi
    if [[ -n "$MC_MY_BAK" ]]; then
        restore_specific_backup "$MC_MY_BAK" "$MC_MY_CNF" >/dev/null || mc_bad "فشلت استعادة ${MC_MY_CNF}"
    fi
    return 0
}
