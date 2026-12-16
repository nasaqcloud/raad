#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/monitoring_agent/server_tools.sh — أدوات تشخيص للقراءة فقط (صفحة «الحالة»)
#
#  الاستخدام: server_tools.sh <tool>
#
#    system_info      ملخص النظام (مثل Engintron info)
#    nginx_test       nginx -t
#    apache_test      httpd -t / apachectl -t
#    nginx_errorlog   آخر 200 سطر من error.log
#    nginx_accesslog  آخر 200 سطر من access.log
#    nginx_status     صفحة stub_status (نمط Nginx + Apache)
#    connections      الاتصالات القائمة على 80/443 لكل IP
#    top_processes    أعلى 25 عملية استهلاكًا للمعالج
#    top_php          عمليات PHP-FPM / lsphp لكل مستخدم ومجمع
#    php_raw          عينات خام من ملفات cPanel/PHP-FPM لمعايرة «تشخيص PHP» (بلا أسرار)
#    disk             المساحة + حجم كاش Nginx واللقطات
#
#  القواعد: لا شيء هنا يغيّر النظام. كل أمر خارجي محدود بـ timeout 10،
#  وكل مخرجات محدودة الحجم (أسطر وعرض) كي لا تُغرق الواجهة.
#  رمز الخروج: 0 نجاح · 1 فشل الأداة (مثل nginx -t) · 2 وسيط غير صالح
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

T=10                   # مهلة كل أمر خارجي (ثوانٍ)
MAX_LINES=400          # أقصى أسطر لأي مقطع
MAX_COLS=400           # أقصى عرض للسطر
NGINX_LOG_DIR="${RAAD_NGINX_LOG_DIR:-/var/log/nginx}"
NGINX_CACHE_DIR="${RAAD_NGINX_CACHE_DIR:-/var/cache/nginx}"
# جذر وهمي للاختبارات فقط (php_raw) — الإنتاج: فارغ
RAW_ROOT="${RAAD_RAW_ROOT:-}"

usage() {
    local msg="${1:-}"
    [[ -n "$msg" ]] && echo "✘ ${msg}" >&2
    echo "الاستخدام: server_tools.sh <system_info|nginx_test|apache_test|nginx_errorlog|nginx_accesslog|nginx_status|connections|top_processes|top_php|php_raw|disk>" >&2
    exit 2
}

# ── التحقق الصارم من الوسيط ────────────────────────────────────────────────
[[ $# -eq 1 ]] || usage "المطلوب وسيط واحد: اسم الأداة"
TOOL="$1"
case "$TOOL" in
    system_info|nginx_test|apache_test|nginx_errorlog|nginx_accesslog|nginx_status|connections|top_processes|top_php|php_raw|disk) ;;
    *) usage "أداة غير معروفة: ${TOOL}" ;;
esac

require_root

# ── أدوات مساعدة ──────────────────────────────────────────────────────────
# تقييد حجم المخرجات: أسطر ثم عرض (cut بالبايت آمن — الواجهة تستبدل UTF-8 المكسور)
cap() {
    head -n "${1:-$MAX_LINES}" | cut -c "1-${MAX_COLS}"
}

hr() {
    echo ""
    echo "── $* ──"
}

# أمر خارجي بمهلة ثابتة
t() {
    timeout "$T" "$@"
}

# ذيل ملف سجل بحجم محدود
tail_log() {
    local file="$1" label="$2"
    if [[ ! -f "$file" ]]; then
        echo "– ${label}: الملف غير موجود (${file})"
        return 0
    fi
    echo "${label}: ${file} — $(du -h "$file" 2>/dev/null | cut -f1) — آخر 200 سطر"
    echo ""
    t tail -n 200 "$file" 2>&1 | cap 200
    return 0
}

# ── الأدوات ────────────────────────────────────────────────────────────────
tool_system_info() {
    local os="" f
    for f in /etc/cloudlinux-release /etc/almalinux-release /etc/redhat-release; do
        if [[ -f "$f" ]]; then os=$(head -n1 "$f"); break; fi
    done
    if [[ -z "$os" && -f /etc/os-release ]]; then
        os=$(sed -n 's/^PRETTY_NAME=//p' /etc/os-release | tr -d '"')
    fi
    echo "=== معلومات النظام ==="
    echo ""
    echo "Hostname : $(hostname 2>/dev/null)"
    echo "OS       : ${os:-unknown}"
    echo "Kernel   : $(uname -r)"
    if [[ -f /usr/local/cpanel/version ]]; then
        echo "cPanel   : $(head -n1 /usr/local/cpanel/version)"
    else
        echo "cPanel   : غير مثبت"
    fi
    echo "Uptime   : $(uptime -p 2>/dev/null || cut -d' ' -f1 /proc/uptime)"
    echo "Load     : $(cut -d' ' -f1-3 /proc/loadavg)"
    echo "CPU      : $(nproc 2>/dev/null || grep -c ^processor /proc/cpuinfo) × $(grep -m1 'model name' /proc/cpuinfo 2>/dev/null | cut -d: -f2 | sed 's/^ *//')"
    echo "Date     : $(date '+%Y-%m-%d %H:%M:%S %Z')"
    if [[ -f "${RAAD_INSTALL_DIR}/VERSION" ]]; then
        echo "Raad     : $(head -n1 "${RAAD_INSTALL_DIR}/VERSION") — pattern: $(cat "${RAAD_DATA_DIR}/current_pattern" 2>/dev/null || echo unknown)"
    fi

    hr "الذاكرة (MB)"
    t free -m 2>&1 | cap 10

    hr "المساحة"
    t df -hPT -x tmpfs -x devtmpfs -x squashfs -x overlay 2>&1 | cap 40

    hr "المستخدمون المتصلون"
    local who_out
    who_out=$(t who 2>&1 | cap 30)
    echo "${who_out:-لا أحد}"
    return 0
}

tool_nginx_test() {
    if ! command -v nginx &>/dev/null; then
        echo "– Nginx غير مثبت"
        return 0
    fi
    echo "\$ nginx -t"
    local out rc=0
    out=$(t nginx -t 2>&1) || rc=$?
    echo "$out" | cap
    echo ""
    if [[ $rc -eq 0 ]]; then
        echo "✔ إعداد Nginx سليم"
    else
        echo "✘ إعداد Nginx فيه أخطاء (رمز الخروج ${rc})"
    fi
    return $rc
}

tool_apache_test() {
    local cmd=()
    if command -v apachectl &>/dev/null; then
        cmd=(apachectl -t)
    elif command -v httpd &>/dev/null; then
        cmd=(httpd -t)
    elif [[ -x /usr/sbin/httpd ]]; then
        cmd=(/usr/sbin/httpd -t)
    else
        echo "– Apache غير مثبت"
        return 0
    fi
    echo "\$ ${cmd[*]}"
    local out rc=0
    out=$(t "${cmd[@]}" 2>&1) || rc=$?
    echo "$out" | cap
    echo ""
    if [[ $rc -eq 0 ]]; then
        echo "✔ إعداد Apache سليم"
    else
        echo "✘ إعداد Apache فيه أخطاء (رمز الخروج ${rc})"
    fi
    return $rc
}

tool_nginx_errorlog() {
    tail_log "${NGINX_LOG_DIR}/error.log" "سجل أخطاء Nginx"
}

tool_nginx_accesslog() {
    tail_log "${NGINX_LOG_DIR}/access.log" "سجل وصول Nginx"
}

tool_nginx_status() {
    if ! command -v nginx &>/dev/null; then
        echo "– Nginx غير مثبت"
        return 0
    fi
    if ! pgrep -x nginx >/dev/null 2>&1; then
        echo "– Nginx لا يعمل حاليًا"
        return 0
    fi
    local pattern body code
    pattern=$(cat "${RAAD_DATA_DIR}/current_pattern" 2>/dev/null || echo unknown)
    body=$(t curl -s --max-time 3 -w '\n%{http_code}' http://127.0.0.1/nginx_status 2>/dev/null || true)
    code="${body##*$'\n'}"
    body="${body%$'\n'*}"
    if [[ "$code" == "200" && "$body" == *"Active connections"* ]]; then
        echo "صفحة حالة Nginx (stub_status) — http://127.0.0.1/nginx_status"
        echo ""
        echo "$body" | cap 20
        return 0
    fi
    echo "– صفحة حالة Nginx غير متاحة (HTTP ${code:-000})"
    if [[ "$pattern" != "nginx_apache" ]]; then
        echo "  تتوفر /nginx_status مع نمط «Nginx + Apache» فقط — النمط الحالي: ${pattern}"
    else
        echo "  النمط nginx_apache فعّال — تحقّق من أن الإعداد مُولَّد (nginx_sync) وأن «فرض HTTPS» لا يحوّل الطلب"
    fi
    return 0
}

tool_connections() {
    if ! command -v ss &>/dev/null; then
        echo "– الأمر ss غير متوفر (iproute)"
        return 0
    fi
    local pairs total80 total443 total ips
    # الأعمدة مع state established: Recv-Q Send-Q Local:Port Peer:Port → "منفذ<TAB>IP"
    pairs=$(t ss -Htn state established '( sport = :80 or sport = :443 )' 2>/dev/null | awk '
        NF >= 4 {
            lport = $3; sub(/.*:/, "", lport)
            peer = $4; sub(/:[0-9]+$/, "", peer)
            gsub(/^\[|\]$/, "", peer); sub(/^::ffff:/, "", peer)
            print lport "\t" peer
        }') || true
    total80=$(printf '%s\n' "$pairs" | grep -c $'^80\t' || true)
    total443=$(printf '%s\n' "$pairs" | grep -c $'^443\t' || true)
    total=$(( total80 + total443 ))
    ips=$(printf '%s\n' "$pairs" | awk -F'\t' 'NF == 2 { print $2 }' | sort -u | grep -c . || true)

    echo "=== الاتصالات القائمة (established) على المنفذين 80 و 443 ==="
    echo ""
    echo "  :80   → ${total80}"
    echo "  :443  → ${total443}"
    echo "  Total → ${total}"
    echo "  Unique IPs → ${ips}"
    echo ""
    if [[ $total -eq 0 ]]; then
        echo "لا توجد اتصالات قائمة حاليًا."
        return 0
    fi
    echo "أعلى 30 عنوانًا:"
    printf '%7s  %-40s %6s %6s\n' "CONN" "IP" ":80" ":443"
    printf '%s\n' "$pairs" | awk -F'\t' '
        NF == 2 { n[$2]++; if ($1 == "80") a[$2]++; else b[$2]++ }
        END { for (ip in n) printf "%d\t%s\t%d\t%d\n", n[ip], ip, a[ip] + 0, b[ip] + 0 }' \
        | sort -t $'\t' -k1,1rn | head -n 30 \
        | awk -F'\t' '{ printf "%7d  %-40s %6d %6d\n", $1, $2, $3, $4 }'
    return 0
}

tool_top_processes() {
    echo "=== أعلى 25 عملية حسب استهلاك المعالج ==="
    echo ""
    t ps -eo pid,user:16,pcpu,pmem,rss,etime,args --sort=-pcpu 2>&1 | head -n 26 | cut -c 1-220
    return 0
}

tool_top_php() {
    local all header rows
    all=$(t ps -eo pid,user:24,pcpu,pmem,rss,etime,args --sort=-pcpu 2>/dev/null) || true
    header=$(printf '%s\n' "$all" | head -n 1)
    # العمود 7 = أول كلمة من الأمر: "php-fpm:" أو "lsphp" أو ".../lsphp:..." — لا نطابق باقي الوسائط
    rows=$(printf '%s\n' "$all" | awk 'NR > 1 && $7 ~ /(^|\/)(php-fpm|lsphp)/')
    echo "=== عمليات PHP (PHP-FPM / lsphp) ==="
    echo ""
    if [[ -z "$rows" ]]; then
        echo "لا توجد عمليات PHP-FPM أو lsphp تعمل حاليًا."
        return 0
    fi
    local summary
    # سطر لكل (مستخدم، مجمع): CPU<TAB>المستخدم<TAB>المجمع<TAB>العدد<TAB>RAM_MB
    summary=$(printf '%s\n' "$rows" | awk '
        {
            user = $2; cpu = $3; rss = $5
            pool = "-"
            if (match($0, /pool [^ ]+/)) pool = substr($0, RSTART + 5, RLENGTH - 5)
            else if ($0 ~ /master process/) pool = "(master)"
            else if ($0 ~ /lsphp/) pool = "(lsphp)"
            key = user "\t" pool
            cnt[key]++; c[key] += cpu; m[key] += rss
        }
        END { for (k in cnt) printf "%.1f\t%s\t%d\t%.0f\n", c[k], k, cnt[k], m[k] / 1024 }')
    printf '%s\n' "$summary" | awk -F'\t' '
        { n += $4; c += $1; m += $5 }
        END { printf "المجموع: %d عملية · CPU %.1f%% · RAM %d MB\n\n", n, c, m }'
    printf '%-24s %-28s %6s %8s %10s\n' "USER" "POOL" "PROCS" "CPU%" "RAM MB"
    printf '%s\n' "$summary" | sort -t $'\t' -k1,1rn | head -n 40 \
        | awk -F'\t' '{ printf "%-24s %-28s %6d %8.1f %10d\n", $2, $3, $4, $1, $5 }'
    echo ""
    echo "── أعلى 25 عملية PHP ──"
    echo "$header"
    printf '%s\n' "$rows" | head -n 25 | cut -c 1-220
    return 0
}

# عينات خام لمعايرة «تشخيص PHP» على السيرفر الحقيقي: الصيغ الفعلية لملفات cPanel وسجلات FPM.
# لا نطبع wp-config.php ولا كلمات مرور؛ سجلات الوصول فيها عناوين IP للزوار → 3 أسطر فقط.
tool_php_raw() {
    local R="$RAW_ROOT" f n c pools=() confs=() dom user
    echo "=== عينات PHP الخام (للمعايرة) — $(date '+%Y-%m-%d %H:%M:%S %Z') ==="
    echo "cPanel: $(head -n1 "${R}/usr/local/cpanel/version" 2>/dev/null || echo '—')"
    echo "TZ (/etc/localtime): $(readlink "${R}/etc/localtime" 2>/dev/null || echo '—')"

    hr "/etc/cpanel/ea4/php.conf"
    if [[ -f "${R}/etc/cpanel/ea4/php.conf" ]]; then cap 40 < "${R}/etc/cpanel/ea4/php.conf"; else echo "– غير موجود"; fi

    hr "/etc/userdatadomains (أول 6 أسطر)"
    if [[ -f "${R}/etc/userdatadomains" ]]; then
        head -n 6 "${R}/etc/userdatadomains" | cut -c "1-${MAX_COLS}"
        echo "… الأنواع: $(awk -F'==' '{print $3}' "${R}/etc/userdatadomains" | sort | uniq -c | tr -s ' ' | tr '\n' ' ')"
    else
        echo "– غير موجود"
    fi

    hr "/var/cpanel/ApachePHPFPM/system_pool_defaults.yaml"
    if [[ -f "${R}/var/cpanel/ApachePHPFPM/system_pool_defaults.yaml" ]]; then
        cap 60 < "${R}/var/cpanel/ApachePHPFPM/system_pool_defaults.yaml"
    else
        echo "– غير موجود (القيم الافتراضية المضمّنة في cPanel)"
    fi

    hr "ملفات الـ pools (php-fpm.d)"
    for f in "${R}"/opt/cpanel/ea-php*/root/etc/php-fpm.d/*.conf; do
        [[ -f "$f" ]] || continue
        [[ "$(basename "$f")" == "www.conf" ]] && continue
        confs+=("$f")
    done
    echo "العدد: ${#confs[@]}"
    printf '%s\n' "${confs[@]}" | head -n 15 | sed "s#^${R}##"
    # نفضّل pool فيه سجل بطء مفعّل (لمعايرة صيغته) ثم أول pool آخر
    local picked=()
    for f in "${confs[@]}"; do
        grep -qE '^\s*request_slowlog_timeout\s*=\s*[1-9]' "$f" 2>/dev/null && { picked+=("$f"); break; }
    done
    for f in "${confs[@]}"; do
        [[ ${#picked[@]} -ge 2 ]] && break
        [[ ${#picked[@]} -eq 1 && "${picked[0]}" == "$f" ]] && continue
        picked+=("$f")
    done
    for f in "${picked[@]}"; do
        hr "${f#"$R"}"
        cap 80 < "$f"
        pools+=("$(basename "$f" .conf)")
    done

    hr "userdata للدومينات أعلاه"
    for dom in "${pools[@]}"; do
        user=$(awk -v d="$dom" '{p=index($0,": "); if (p && substr($0,1,p-1)==d) { split(substr($0,p+2),a,"=="); print a[1]; exit }}' "${R}/etc/userdatadomains" 2>/dev/null || true)
        [[ "$user" =~ ^[a-z0-9_][a-z0-9_.-]*$ ]] || { echo "– ${dom}: المستخدم غير معروف"; continue; }
        echo "# /var/cpanel/userdata/${user}/${dom}"
        grep -E '^(phpversion|documentroot|servername|serveralias|user):' "${R}/var/cpanel/userdata/${user}/${dom}" 2>/dev/null | cut -c "1-${MAX_COLS}" || echo "  (لا أسطر مطابقة)"
    done

    # ملفات تخصيص كل pool (صغيرة جدًا) — حتى 20 ملفًا
    hr "php-fpm.yaml لكل pool (حتى 20)"
    n=0
    for f in "${confs[@]}"; do
        [[ $n -ge 20 ]] && { echo "… (اكتفينا بـ 20)"; break; }
        dom=$(basename "$f" .conf)
        user=$(awk -v d="$dom" '{p=index($0,": "); if (p && substr($0,1,p-1)==d) { split(substr($0,p+2),a,"=="); print a[1]; exit }}' "${R}/etc/userdatadomains" 2>/dev/null || true)
        [[ "$user" =~ ^[a-z0-9_][a-z0-9_.-]*$ ]] || { echo "– ${dom}: المستخدم غير معروف"; continue; }
        n=$(( n + 1 ))
        if [[ -f "${R}/var/cpanel/userdata/${user}/${dom}.php-fpm.yaml" ]]; then
            echo "# /var/cpanel/userdata/${user}/${dom}.php-fpm.yaml"
            cap 20 < "${R}/var/cpanel/userdata/${user}/${dom}.php-fpm.yaml"
        else
            echo "# ${user}/${dom}: لا يوجد .php-fpm.yaml"
        fi
    done

    # سجلات أخطاء PHP للمواقع (من php_admin_value[error_log] في كل pool): الأسماء والأحجام فقط
    hr "سجلات أخطاء PHP للمواقع (~/logs — الاسم والحجم فقط)"
    local logdirs=()
    [[ ${#confs[@]} -gt 0 ]] && mapfile -t logdirs < <(awk -F'=' '/^[[:space:]]*php_admin_value\[error_log\][[:space:]]*=/{v=$2; gsub(/^[[:space:]"]+|[[:space:]"]+$/, "", v); sub(/\/[^\/]*$/, "", v); print v}' "${confs[@]}" 2>/dev/null | sort -u | head -n 20)
    if [[ ${#logdirs[@]} -eq 0 ]]; then
        echo "– لا يوجد php_admin_value[error_log] في ملفات الـ pools"
    fi
    for f in "${logdirs[@]}"; do
        [[ "$f" == /* ]] || continue
        echo "# ${f}"
        if [[ -d "${R}${f}" ]]; then
            find "${R}${f}" -maxdepth 1 -type f -name '*.php.error.log*' -printf '  %s bytes  %f\n' 2>/dev/null | head -n 10
        else
            echo "  (المجلد غير موجود)"
        fi
    done

    hr "سجلات أخطاء PHP-FPM (آخر 30 سطرًا لكل إصدار)"
    for f in "${R}"/opt/cpanel/ea-php*/root/usr/var/log/php-fpm/error.log; do
        [[ -f "$f" ]] || continue
        echo "# ${f#"$R"} — $(du -h "$f" 2>/dev/null | cut -f1)"
        t tail -n 30 "$f" 2>&1 | cap 30
        echo ""
    done
    ls -la "${R}"/opt/cpanel/ea-php*/root/usr/var/log/php-fpm/ 2>/dev/null | cap 40

    hr "سجلات البطء (آخر 60 سطرًا — أول ملفين)"
    n=0
    for f in "${R}"/opt/cpanel/ea-php*/root/usr/var/log/php-fpm/*slow*; do
        [[ -f "$f" ]] || continue
        echo "# ${f#"$R"}"
        t tail -n 60 "$f" 2>&1 | cap 60
        n=$(( n + 1 ))
        [[ $n -ge 2 ]] && break
    done
    [[ $n -eq 0 ]] && echo "– لا توجد سجلات بطء في مجلد السجلات الافتراضي"
    echo "التوجيهات في ملفات الـ pools:"
    [[ ${#confs[@]} -gt 0 ]] && grep -hE '^\s*(request_slowlog_timeout|slowlog)\s*=' "${confs[@]}" 2>/dev/null | sort | uniq -c | head -n 10 || echo "  (لا يوجد)"

    hr "جدول توجيهات cPanel في PHPFPM.pm (slowlog / request_slowlog_timeout)"
    if [[ -f "${R}/usr/local/cpanel/Cpanel/PHPFPM.pm" ]]; then
        t grep -n -B3 -A12 -E "'(slowlog|request_slowlog_timeout)'" "${R}/usr/local/cpanel/Cpanel/PHPFPM.pm" 2>/dev/null | cut -c 1-240 | head -n 60
    else
        echo "– /usr/local/cpanel/Cpanel/PHPFPM.pm غير موجود"
    fi

    hr "قالب cPanel لـ PHP-FPM (اسم مفاتيح YAML لسجل البطء)"
    t grep -rn -m 3 -E 'slowlog|request_terminate' "${R}/usr/local/cpanel/Cpanel/PHPFPM" "${R}/usr/local/cpanel/Cpanel/PHPFPM.pm" "${R}/usr/local/cpanel/shared/templates" 2>/dev/null | cut -c 1-240 | head -n 20 || true

    hr "عمليات php-fpm (cmdline — 4 عينات)"
    n=0
    for f in "${R}"/proc/[0-9]*/cmdline; do
        c=$(tr '\0' ' ' < "$f" 2>/dev/null | cut -c 1-200) || continue
        [[ "$c" == php-fpm* ]] || continue
        echo "$(basename "$(dirname "$f")"): ${c}"
        n=$(( n + 1 ))
        [[ $n -ge 4 ]] && break
    done
    [[ $n -eq 0 ]] && echo "– لا توجد عمليات php-fpm"

    # فحص CPU خام: هل تتغيّر utime+stime فعلاً بين قراءتين؟ (لمقارنة ما يراه «تشخيص PHP» تحت cpsrvd)
    hr "فحص CPU الخام — utime+stime لعمليات pool مرتين بفاصل ثانية"
    echo "pid namespace: self=$(readlink "${R}/proc/self/ns/pid" 2>/dev/null || echo '—') · init=$(readlink "${R}/proc/1/ns/pid" 2>/dev/null || echo '—')"
    echo "uid=$(id -u) · CLK_TCK=$(getconf CLK_TCK 2>/dev/null || echo '?') · nproc=$(nproc 2>/dev/null || echo '?') · uptime=$(cut -d' ' -f1 "${R}/proc/uptime" 2>/dev/null || echo '—')"
    local cpids=() c1 c2 t1 t2 pid
    for f in "${R}"/proc/[0-9]*/cmdline; do
        c=$(tr '\0' ' ' < "$f" 2>/dev/null) || continue
        [[ "$c" == "php-fpm: pool "* ]] || continue
        cpids+=("$(basename "$(dirname "$f")")")
        [[ ${#cpids[@]} -ge 5 ]] && break
    done
    # مجموع jiffies من سطر cpu (user..steal) · ticks العملية = الحقلان 14+15 وstarttime = 22
    cpu_total() { awk '/^cpu /{s=0; for (i=2; i<=9; i++) s+=$i; print s; exit}' "${R}/proc/stat" 2>/dev/null; }
    # comm قد يحتوي ") " — sed الجشع يحذف حتى آخر ") "
    proc_ticks() { sed -E 's/^.*\) //' "${R}/proc/$1/stat" 2>/dev/null | awk 'NF >= 20 {print $12+$13, $20}'; }
    if [[ ${#cpids[@]} -eq 0 ]]; then
        echo "– لا توجد عمليات php-fpm: pool الآن"
    else
        declare -A first=()
        c1=$(cpu_total)
        for pid in "${cpids[@]}"; do first[$pid]=$(proc_ticks "$pid"); done
        sleep 1
        c2=$(cpu_total)
        printf '%-8s %-28s %8s %8s %6s %10s\n' PID POOL T1 T2 DELTA STARTTIME
        for pid in "${cpids[@]}"; do
            t1=${first[$pid]%% *}
            t2=$(proc_ticks "$pid")
            if [[ -z "$t2" ]]; then
                printf '%-8s %-28s %8s %8s %6s\n' "$pid" "$(tr '\0' ' ' < "${R}/proc/$pid/cmdline" 2>/dev/null | cut -c 15-42)" "${t1:-?}" "exited" "-"
                continue
            fi
            printf '%-8s %-28s %8s %8s %6s %10s\n' "$pid" "$(tr '\0' ' ' < "${R}/proc/$pid/cmdline" 2>/dev/null | cut -c 15-42)" \
                "${t1:-?}" "${t2%% *}" "$(( ${t2%% *} - ${t1:-0} ))" "${t2##* }"
        done
        echo "cpu total delta: $(( ${c2:-0} - ${c1:-0} )) jiffies في ثانية (المتوقع ≈ CLK_TCK × nproc)"
    fi

    hr "مجلد domlogs"
    for f in "${R}/etc/apache2/logs/domlogs" "${R}/usr/local/apache/domlogs"; do
        echo "# ${f#"$R"} → $(readlink -f "$f" 2>/dev/null || echo '—')"
    done
    ls -la "${R}/etc/apache2/logs/domlogs/" 2>/dev/null | head -n 30 | cut -c "1-${MAX_COLS}"
    for f in "${R}"/etc/apache2/logs/domlogs/*; do
        [[ -f "$f" && -s "$f" ]] || continue
        case "$f" in *bytes_log|*ftpxferlog*|*.offset|*.bkup*) continue ;; esac
        hr "أول 3 أسطر من ${f#"$R"}"
        head -n 3 "$f" | cut -c "1-${MAX_COLS}"
        break
    done

    hr "OPcache (php.d)"
    for f in "${R}"/opt/cpanel/ea-php*/root/etc/php.d/*opcache*.ini; do
        [[ -f "$f" ]] || continue
        echo "# ${f#"$R"}"
        grep -E '^\s*(zend_extension|opcache\.)' "$f" 2>/dev/null | cap 20
    done
    return 0
}

tool_disk() {
    echo "=== المساحة ==="
    echo ""
    t df -hP -x tmpfs -x devtmpfs -x squashfs -x overlay 2>&1 | cap 40
    hr "الـ inodes (/)"
    t df -iP / 2>&1 | cap 5

    hr "كاش Nginx ولقطات رعد"
    local paths=() p
    for p in "${NGINX_CACHE_DIR}"/raad_*; do
        [[ -e "$p" ]] && paths+=("$p")
    done
    [[ -d "$RAAD_SNAPSHOTS_DIR" ]] && paths+=("$RAAD_SNAPSHOTS_DIR")
    if [[ ${#paths[@]} -eq 0 ]]; then
        echo "لا يوجد كاش Nginx لرعد ولا مجلد لقطات بعد."
        return 0
    fi
    local out rc=0
    out=$(t du -sh "${paths[@]}" 2>/dev/null) || rc=$?
    echo "$out" | cap 40
    [[ $rc -eq 124 ]] && echo "(انتهت مهلة ${T} ثوانٍ — الأحجام أعلاه جزئية)"
    return 0
}

# ── التنفيذ ────────────────────────────────────────────────────────────────
case "$TOOL" in
    system_info)     tool_system_info ;;
    nginx_test)      tool_nginx_test ;;
    apache_test)     tool_apache_test ;;
    nginx_errorlog)  tool_nginx_errorlog ;;
    nginx_accesslog) tool_nginx_accesslog ;;
    nginx_status)    tool_nginx_status ;;
    connections)     tool_connections ;;
    top_processes)   tool_top_processes ;;
    top_php)         tool_top_php ;;
    php_raw)         tool_php_raw ;;
    disk)            tool_disk ;;
esac
