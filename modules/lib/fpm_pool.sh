#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/lib/fpm_pool.sh — تعديل pool دومين واحد في PHP-FPM على cPanel EA4 (مكتبة مشتركة)
#  يُستدعى بعد common.sh:
#      source "$(dirname "$0")/../lib/common.sh"
#      source "$(dirname "$0")/../lib/fpm_pool.sh"
#
#  التدفق المعتمد (مُجرَّب على cPanel 11.138):
#    fp_resolve_domain → fp_locate_pool → fp_require_tools → fp_backup_yaml
#    → fp_write_yaml → fp_rebuild → fp_verify_pairs → fp_restart     (وأي فشل → fp_restore_all)
#
#  صيغة YAML مؤكَّدة من جدول /usr/local/cpanel/Cpanel/PHPFPM.pm: المفاتيح مسطّحة بأسماء التوجيهات
#  مع استبدال النقطة بـ _ (pm.max_children → pm_max_children)، والقيم عادية (pm_max_children: 8).
#  present_ifdefault = 0 في الجدول: القيمة المساوية لافتراضي cPanel تُحذف من ملف الـ pool المُولَّد،
#  لذلك التحقق يعدّ «السطر غائب والقيمة = افتراضي cPanel» نجاحاً (FP_DEFAULTS).
#
#  المتغيرات العامة التي تضبطها الدوال: FP_DOMAIN FP_USER FP_DTYPE FP_POOL_CONF FP_VER FP_YAML_DIR
#  FP_YAML FP_LOG_DIR FP_CREATED FP_YAML_BAK FP_YAML_ORIG_COPY
# ══════════════════════════════════════════════════════════════════════════════

# المتغيرات FP_* عامة يقرؤها السكربت المستدعي بعد استدعاء الدوال
# shellcheck disable=SC2034
true

# قابلة للتجاوز في الاختبارات فقط (بيئة معزولة) — الإنتاج لا يضبطها
FP_USERDATA_DIR="${RAAD_CPANEL_USERDATA:-/var/cpanel/userdata}"
FP_EA_ROOT="${RAAD_EA_ROOT:-/opt/cpanel}"
FP_CONFIG_BIN="${RAAD_PHP_FPM_CONFIG_BIN:-/usr/local/cpanel/scripts/php_fpm_config}"
FP_RESTART_BIN="${RAAD_RESTARTSRV_PHP_FPM:-/scripts/restartsrv_apache_php_fpm}"
FP_TIMEOUT=180
FP_TAG="${FP_TAG:-fpm_pool}"

# افتراضيات cPanel (قالب الـ pool) — ما يُحذف من الملف حين تساويه القيمة (present_ifdefault 0)
declare -gA FP_DEFAULTS=(
    [pm]="ondemand"
    [pm.max_children]="5"
    [pm.max_requests]="20"
    [pm.process_idle_timeout]="10"
    [pm.start_servers]="0"
    [pm.min_spare_servers]="1"
    [pm.max_spare_servers]="5"
    [request_slowlog_timeout]="0"
)

FP_DOMAIN=""; FP_USER=""; FP_DTYPE=""; FP_POOL_CONF=""; FP_VER=""; FP_YAML_DIR=""; FP_YAML=""; FP_LOG_DIR=""
FP_CREATED=0; FP_YAML_BAK=""; FP_YAML_ORIG_COPY=""

fp_say() {
    echo "$*"
    echo "[INFO]  $(date -Is) ${FP_TAG}: $*" >> "$RAAD_LOG" 2>/dev/null || true
}
fp_bad() {
    echo "✘ $*"
    echo "[ERROR] $(date -Is) ${FP_TAG}: $*" >> "$RAAD_LOG" 2>/dev/null || true
}

# صيغة الدومين فقط (قبل require_root — بلا قراءة ملفات)
fp_valid_domain() {
    local d="$1"
    [[ ${#d} -le 253 && "$d" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$ ]]
}

# القائمة البيضاء: الدومين في /etc/userdatadomains (main|addon|sub — لا parked) → FP_USER FP_DTYPE
fp_resolve_domain() {
    local info
    FP_DOMAIN="$1"
    info=$(awk -v d="$FP_DOMAIN" '
        {
            p = index($0, ": ")
            if (p == 0) next
            if (substr($0, 1, p - 1) != d) next
            n = split(substr($0, p + 2), f, "==")
            if (n >= 5) { print f[1] "\t" f[3]; found = 1 }
            exit
        }
        END { exit(found ? 0 : 1) }
    ' "$RAAD_USERDATADOMAINS" 2>/dev/null) || { fp_bad "الدومين غير موجود في ${RAAD_USERDATADOMAINS}: ${FP_DOMAIN}"; return 1; }
    FP_USER="${info%%$'\t'*}"
    FP_DTYPE="${info#*$'\t'}"
    case "$FP_DTYPE" in
        main|addon|sub) ;;
        *) fp_bad "الدومين من نوع ${FP_DTYPE} — يشارك pool الدومين الأب (غيّر الأب بدلاً منه)"; return 1 ;;
    esac
    [[ "$FP_USER" =~ ^[a-z0-9_][a-z0-9_.-]{0,31}$ ]] || { fp_bad "اسم مستخدم غير متوقع: ${FP_USER}"; return 1; }
    return 0
}

# ملف الـ pool والإصدار → FP_POOL_CONF FP_VER FP_YAML_DIR FP_YAML FP_LOG_DIR
fp_locate_pool() {
    local ud_ver="" f
    if [[ -f "${FP_USERDATA_DIR}/${FP_USER}/${FP_DOMAIN}" ]]; then
        ud_ver=$(awk '/^phpversion:/{gsub(/["\047]/, "", $2); print $2; exit}' "${FP_USERDATA_DIR}/${FP_USER}/${FP_DOMAIN}" 2>/dev/null || true)
    fi
    FP_POOL_CONF=""
    for f in "${FP_EA_ROOT}"/ea-php*/root/etc/php-fpm.d/"${FP_DOMAIN}".conf; do
        [[ -f "$f" ]] || continue
        if [[ -z "$FP_POOL_CONF" || "$f" == "${FP_EA_ROOT}/${ud_ver}/"* ]]; then
            FP_POOL_CONF="$f"
        fi
    done
    if [[ -z "$FP_POOL_CONF" ]]; then
        fp_bad "لا يوجد pool لـ PHP-FPM لهذا الدومين (${FP_EA_ROOT}/ea-php*/root/etc/php-fpm.d/${FP_DOMAIN}.conf) — فعّل PHP-FPM له من MultiPHP Manager"
        return 1
    fi
    FP_VER=$(echo "$FP_POOL_CONF" | sed -E 's#^.*/(ea-php[0-9]+)/root/etc/php-fpm\.d/.*$#\1#')
    [[ "$FP_VER" =~ ^ea-php[0-9]{2,3}$ ]] || { fp_bad "تعذّر استنتاج إصدار PHP من ${FP_POOL_CONF}"; return 1; }
    FP_LOG_DIR="${FP_EA_ROOT}/${FP_VER}/root/usr/var/log/php-fpm"
    FP_YAML_DIR="${FP_USERDATA_DIR}/${FP_USER}"
    FP_YAML="${FP_YAML_DIR}/${FP_DOMAIN}.php-fpm.yaml"
    fp_say "المستخدم: ${FP_USER} · النوع: ${FP_DTYPE} · الإصدار: ${FP_VER}"
    fp_say "ملف الـ pool: ${FP_POOL_CONF}"
    fp_say "ملف التخصيص: ${FP_YAML}"
    return 0
}

fp_require_tools() {
    if [[ ! -x "$FP_CONFIG_BIN" ]]; then
        fp_bad "أداة cPanel غير موجودة: ${FP_CONFIG_BIN} — لا يمكن توليد إعداد الـ pool"
        return 1
    fi
    [[ -d "$FP_YAML_DIR" ]] || { fp_bad "مجلد userdata غير موجود: ${FP_YAML_DIR}"; return 1; }
    return 0
}

# نسخة احتياطية (backup_file → سطر @@RAAD_BACKUP@@ للتراجع من الواجهة) + نسخة ثابتة من الأصل خارج userdata
# يجب على المستدعي: trap fp_cleanup EXIT
fp_backup_yaml() {
    FP_CREATED=0
    FP_YAML_BAK=""
    FP_YAML_ORIG_COPY=""
    if [[ -f "$FP_YAML" ]]; then
        FP_YAML_BAK=$(backup_file "$FP_YAML") || { fp_bad "فشل النسخ الاحتياطي لـ ${FP_YAML}"; return 1; }
        [[ -n "$FP_YAML_BAK" ]] || { fp_bad "فشل النسخ الاحتياطي لـ ${FP_YAML}"; return 1; }
        FP_YAML_ORIG_COPY=$(mktemp)
        cat "$FP_YAML" > "$FP_YAML_ORIG_COPY"
    else
        FP_CREATED=1
        backup_file "$FP_YAML"   # غير موجود: يعلن إنشاءه للتراجع من الواجهة
    fi
    return 0
}

fp_cleanup() {
    [[ -n "$FP_YAML_ORIG_COPY" ]] && rm -f "$FP_YAML_ORIG_COPY"
    return 0
}

# يطبع YAML بلا المفاتيح المذكورة (سطر واحد أو خريطة بأسطر مُزاحة) — كل ما عداها يبقى كما هو
# $1 = الملف، والباقي أسماء المفاتيح
fp_strip_keys() {
    local file="$1"; shift
    awk -v keys="$*" '
        BEGIN { n = split(keys, k, " "); for (i = 1; i <= n; i++) drop[k[i]] = 1 }
        /^[^[:space:]#][^:]*:/ {
            key = $0; sub(/:.*/, "", key); gsub(/["\047[:space:]]/, "", key)
            skip = (key in drop)
            if (skip) next
        }
        /^[[:space:]]+[^[:space:]]/ && skip { next }
        { skip = 0; print }
    ' "$file"
}

# يكتب YAML الدومين: الأصل بلا المفاتيح المذكورة + الأسطر الجديدة ($1، قد تكون فارغة)
# $1 = أسطر جديدة (نص متعدد الأسطر)، والباقي مفاتيح تُحذف أولاً
fp_write_yaml() {
    local extra="$1"; shift
    local tmp
    tmp=$(mktemp)
    {
        if [[ $FP_CREATED -eq 0 ]]; then
            fp_strip_keys "$FP_YAML_ORIG_COPY" "$@"
        else
            echo "---"
            echo "_is_present: 1"
        fi
        [[ -n "$extra" ]] && printf '%s\n' "$extra"
    } > "$tmp"
    # cat > يحافظ على المالك والصلاحيات للملف الموجود
    cat "$tmp" > "$FP_YAML"
    rm -f "$tmp"
    if [[ $FP_CREATED -eq 1 ]]; then
        chmod 644 "$FP_YAML"
    fi
    return 0
}

fp_rebuild() {
    local out rc=0
    fp_say "→ php_fpm_config --rebuild --domain=${FP_DOMAIN}"
    out=$(timeout "$FP_TIMEOUT" "$FP_CONFIG_BIN" --rebuild --domain="$FP_DOMAIN" 2>&1) || rc=$?
    if [[ $rc -ne 0 ]]; then
        [[ -n "$out" ]] && echo "$out" | tail -n 10
        fp_say "→ php_fpm_config --rebuild (كل الدومينات — الخيار --domain فشل برمز ${rc})"
        rc=0
        out=$(timeout "$FP_TIMEOUT" "$FP_CONFIG_BIN" --rebuild 2>&1) || rc=$?
    fi
    [[ -n "$out" ]] && echo "$out" | tail -n 10
    return $rc
}

# restartsrv_apache_php_fpm: يعيد تشغيل كل إصدارات PHP-FPM (ثوانٍ قليلة لكل المواقع)
fp_restart() {
    local out rc=0
    if [[ ! -x "$FP_RESTART_BIN" ]]; then
        fp_bad "أداة إعادة التشغيل غير موجودة: ${FP_RESTART_BIN}"
        return 1
    fi
    fp_say "→ $(basename "$FP_RESTART_BIN")"
    out=$(timeout "$FP_TIMEOUT" "$FP_RESTART_BIN" 2>&1) || rc=$?
    [[ -n "$out" ]] && echo "$out" | tail -n 10
    return $rc
}

# قيمة توجيه من ملف الـ pool (بلا علامات تنصيص)
fp_conf_value() {
    awk -v k="$1" '
        {
            line = $0; sub(/^[[:space:]]+/, "", line)
            if (substr(line, 1, 1) == ";") next
            eq = index(line, "=")
            if (eq == 0) next
            key = substr(line, 1, eq - 1); gsub(/[[:space:]]+$/, "", key)
            if (key != k) next
            v = substr(line, eq + 1); gsub(/^[[:space:]]+|[[:space:]]+$/, "", v); gsub(/"/, "", v)
            print v; found = 1; exit
        }
        END { exit(found ? 0 : 1) }
    ' "$FP_POOL_CONF"
}

# يتحقق من أزواج directive=value في ملف الـ pool المُولَّد:
#   - مطابقة تامة، أو Ns للقيمة N (مهل بالثواني)
#   - أو السطر غائب والقيمة = افتراضي cPanel (present_ifdefault 0) أو 0 لتوجيه بلا افتراضي معروف
#   - "directive=" (قيمة فارغة) = «غائب أو 0»
# يطبع أول زوج لم يتطابق عند الفشل
fp_verify_pairs() {
    local pair key want got present
    if grep -q 'HASH(' "$FP_POOL_CONF" 2>/dev/null; then
        echo "HASH("
        return 1
    fi
    for pair in "$@"; do
        key="${pair%%=*}"
        want="${pair#*=}"
        present=1
        got=$(fp_conf_value "$key") || present=0
        if [[ -z "$want" ]]; then
            [[ $present -eq 0 || "$got" == "0" || "$got" == "0s" ]] && continue
        elif [[ $present -eq 1 ]]; then
            [[ "$got" == "$want" || "$got" == "${want}s" ]] && continue
        else
            [[ "${FP_DEFAULTS[$key]+set}" == "set" && "${FP_DEFAULTS[$key]}" == "$want" ]] && continue
            [[ "${FP_DEFAULTS[$key]+set}" != "set" && "$want" == "0" ]] && continue
        fi
        echo "${key}: المطلوب '${want}' والموجود '${got:-غائب}'"
        return 1
    done
    return 0
}

# $1 = 1 إن أُعيد تشغيل FPM بالإعداد الجديد (فيلزم إعادة التشغيل بعد الاستعادة)
fp_restore_all() {
    local restarted="${1:-0}"
    fp_say "↩ استعادة ملف التخصيص الأصلي"
    if [[ $FP_CREATED -eq 1 ]]; then
        rm -f "$FP_YAML"
    else
        restore_specific_backup "$FP_YAML_BAK" "$FP_YAML" >/dev/null || fp_bad "فشلت الاستعادة من ${FP_YAML_BAK}"
    fi
    fp_rebuild || fp_bad "فشلت إعادة توليد إعداد الـ pool بعد الاستعادة"
    if [[ "$restarted" == "1" ]]; then
        fp_restart || fp_bad "فشلت إعادة تشغيل PHP-FPM بعد الاستعادة"
    fi
}
