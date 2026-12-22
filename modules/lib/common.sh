#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/lib/common.sh — مكتبة مشتركة لكل موديولات Raad
#  يُستدعى من كل سكربت: source "$(dirname "$0")/../lib/common.sh"
# ══════════════════════════════════════════════════════════════════════════════

# cron يشغّل بـ PATH=/usr/bin:/bin فقط، وnginx وhttpd وwhmapi في /usr/sbin وغيرها — كل وحدة تحتاج PATH كاملًا
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin${PATH:+:$PATH}"

# ── الثوابت ───────────────────────────────────────────────────────────────
readonly RAAD_INSTALL_DIR="${RAAD_INSTALL_DIR:-/opt/raad}"
readonly RAAD_SNAPSHOTS_DIR="${RAAD_SNAPSHOTS_DIR:-${RAAD_INSTALL_DIR}/snapshots}"
readonly RAAD_DATA_DIR="${RAAD_DATA_DIR:-${RAAD_INSTALL_DIR}/data}"
readonly RAAD_LOG="${RAAD_LOG:-/var/log/raad.log}"
# السجل لـ root وحده: فيه مسارات وإعدادات ومخرجات dnf، وكان يُنشأ 0644 فيقرؤه أي مستخدم
# (وحتى v2.9.0 كان فيه توكن إدارة برق نصًّا). المستدعون root؛ غير ذلك لا نلمس شيئًا.
if [[ $EUID -eq 0 && -n "$RAAD_LOG" && "$RAAD_LOG" != /dev/* ]]; then
    [[ -e "$RAAD_LOG" ]] || ( umask 077; : >> "$RAAD_LOG" ) 2>/dev/null || true
    [[ -f "$RAAD_LOG" && -O "$RAAD_LOG" ]] && chmod 0600 "$RAAD_LOG" 2>/dev/null || true
fi
# ملاحظة: RAAD_LAST_BACKUP_FILE أُزيل (إصلاح C2) — كل سكربت يلتقط مسار النسخة في متغيّر محلي خاص به

# ── Logging ────────────────────────────────────────────────────────────────
log_info() {
    local msg
    msg="[INFO]  $(date -Is) $*"
    echo "$msg"
    echo "$msg" >> "$RAAD_LOG" 2>/dev/null || true
}

log_warn() {
    local msg
    msg="[WARN]  $(date -Is) $*"
    echo "$msg" >&2
    echo "$msg" >> "$RAAD_LOG" 2>/dev/null || true
}

log_error() {
    local msg
    msg="[ERROR] $(date -Is) $*"
    echo "$msg" >&2
    echo "$msg" >> "$RAAD_LOG" 2>/dev/null || true
}

log_section() {
    echo ""
    echo "══ $* ══"
    echo ""
}

# ── Backup & Restore ───────────────────────────────────────────────────────

# إنشاء نسخة احتياطية من ملف قبل التعديل عليه
# يُعيد مسار النسخة الاحتياطية أو سلسلة فارغة
# ملف غير موجود: يُعلَن أنه سيُنشأ (@@RAAD_CREATED@@) كي يحذفه زر «تراجع» — وإلا بقي وقال الزر «نجح»
backup_file() {
    local file="$1"
    if [[ ! -f "$file" ]]; then
        [[ -e "$file" || -L "$file" ]] || echo "@@RAAD_CREATED@@ ${file}" >&2
        return 0
    fi

    mkdir -p "$RAAD_SNAPSHOTS_DIR"
    local dest n=1
    dest="${RAAD_SNAPSHOTS_DIR}/$(basename "$file").$(date +%s).bak"
    # نسختان لنفس الملف في نفس الثانية كانت تستبدل الأولى بصمت — لاحقة رقمية فريدة
    while [[ -e "$dest" ]]; do
        dest="${RAAD_SNAPSHOTS_DIR}/$(basename "$file").$(date +%s).${n}.bak"
        n=$(( n + 1 ))
    done

    if cp -a "$file" "$dest"; then
        chmod 600 "$dest"
        # C2 FIX: لا كتابة في ملف حالة عام — المستدعي يلتقط المسار من stdout مباشرة
        # الرسالة إلى stderr — stdout يحمل المسار فقط، وإلا التقط المستدعي سطرين
        log_info "Backup: $file → $dest" >&2
        # عقد مع CommandRunner (PHP): سطر واحد على stderr يُمكّن التراجع من الواجهة
        # الصيغة ثابتة: @@RAAD_BACKUP@@ <backup_path> <original_file_path>
        echo "@@RAAD_BACKUP@@ ${dest} ${file}" >&2
        echo "$dest"   # ← المستدعي يفعل: my_bak=$(backup_file "$file")
    else
        log_error "Failed to backup $file"
        return 1
    fi
}

# C2 FIX: restore_last_backup() أُزيلت — استخدم restore_specific_backup() بدلاً منها
# المستدعي يحتفظ بمسار النسخة في متغيّر محلي ويمرّره مباشرة:
#   HTTPD_BAK=$(backup_file "$HTTPD_CONF")
#   restore_specific_backup "$HTTPD_BAK" "$HTTPD_CONF"

# استعادة نسخة احتياطية محددة
restore_specific_backup() {
    local backup_path="$1"
    local target="$2"

    # التحقق الأمني: يجب أن تكون النسخة داخل مجلد snapshots
    local real_snap; real_snap=$(realpath "$backup_path" 2>/dev/null || true)
    local real_dir;  real_dir=$(realpath "$RAAD_SNAPSHOTS_DIR" 2>/dev/null || true)

    if [[ -z "$real_snap" || ! "$real_snap" == "${real_dir}/"* ]]; then
        log_error "Security: backup path outside snapshots dir: $backup_path"
        return 1
    fi

    # النسخة 0600 (قد تحمل كلمات مرور): فوق ملف قائم نستعيد المحتوى وحده ونُبقي صلاحياته
    # ومالكه — cp -a كان يجعل my.cnf المستعاد 0600 فلا يقرؤه MySQL ويقلع بالافتراضيات.
    if [[ -f "$target" ]]; then
        cp --no-preserve=mode,ownership "$real_snap" "$target"
    else
        cp -a "$real_snap" "$target"
    fi && log_info "Restored: $real_snap → $target"
}

# ── Template Rendering ─────────────────────────────────────────────────────

# يُعوِّض متغيرات البيئة ${VAR} داخل ملف قالب ويكتب النتيجة في dest
render_template() {
    local tpl="$1"
    local dest="$2"

    if [[ ! -f "$tpl" ]]; then
        log_error "Template not found: $tpl"
        return 1
    fi

    # قائمة صريحة: بدونها يستبدل envsubst متغيرات nginx نفسها ($uri, $host...) بفراغ
    envsubst '${DOMAIN} ${DOCROOT} ${PHP_FPM_SOCKET} ${APACHE_BACKEND_IP}' < "$tpl" > "$dest"
    log_info "Rendered: $tpl → $dest"
}

# ── PHP-FPM: العمل الجاري والطابور من جداول المقابس في النواة ──────────────────
# fpm_socket_stats [regex] — يطبع "<active> <queue>" لكل مقابس FPM التي يطابق مسارها regex.
# على cPanel لكل دومين pool ومقبس خاص (…/usr/var/run/php-fpm/<hash>.sock) ولا صفحة
# /fpm-status-X عبر HTTP إطلاقًا — فكان curl إليها يعيد دائمًا لا شيء (0 عامل، 0 طابور).
# هنا: LISTEN Recv-Q = اتصالات تنتظر عاملًا (listen queue)، وكل ESTAB على مقبس FPM =
# طلب يعالجه عامل الآن. لا يُشغّل PHP ولا يطلب صفحة — قراءة /proc/net/unix عبر ss.
fpm_socket_stats() {
    local re="${1:-^(/opt/cpanel/ea-php[0-9]+/root/usr/var/run/php-fpm/|/(var/)?run/php-fpm/)}"
    local ss_bin="${RAAD_SS_BIN:-ss}"
    if ! command -v "$ss_bin" &>/dev/null; then
        echo "0 0"
        return 1
    fi
    "$ss_bin" -xanH 2>/dev/null | awk -v re="$re" '
        $5 ~ re && $5 ~ /\.sock$/ {
            if ($2 == "LISTEN") q += $3
            else if ($2 == "ESTAB") a++
        }
        END { printf "%d %d\n", a, q }'
}

# ── Health Checks ──────────────────────────────────────────────────────────

# التحقق من أن php-fpm يستجيب
health_check_php_fpm() {
    # سليم = خدمة ea-phpXX-php-fpm تعمل ولها مقبس واحد على الأقل في وضع LISTEN.
    # (صفحة http://127.0.0.1/fpm-status-X لا وجود لها على cPanel — كانت تفشل دائمًا)
    local ver="${1:-8.3}" short svc listening
    short="${ver//./}"
    svc="ea-php${short}-php-fpm"
    if ! systemctl is-active --quiet "$svc" 2>/dev/null; then
        log_error "PHP-FPM $ver: الخدمة ${svc} لا تعمل"
        return 1
    fi
    listening=$("${RAAD_SS_BIN:-ss}" -xlnH 2>/dev/null \
        | awk -v d="/opt/cpanel/ea-php${short}/root/usr/var/run/php-fpm/" 'index($5, d) == 1 { n++ } END { print n + 0 }')
    if [[ "${listening:-0}" -gt 0 ]]; then
        log_info "PHP-FPM $ver: healthy (${listening} مقبس يستمع)"
        return 0
    fi
    log_error "PHP-FPM $ver: لا مقبس FPM يستمع في /opt/cpanel/ea-php${short}/root/usr/var/run/php-fpm/"
    return 1
}

# التحقق من أن Nginx يستجيب
health_check_nginx() {
    if curl -sf --max-time 5 -o /dev/null "http://127.0.0.1/"; then
        log_info "Nginx: healthy"
        return 0
    else
        log_error "Nginx: health check failed"
        return 1
    fi
}

# التحقق من أن Apache يستجيب
health_check_apache() {
    if curl -sf --max-time 5 -o /dev/null "http://127.0.0.1:8080/"; then
        log_info "Apache: healthy"
        return 0
    else
        log_error "Apache: health check failed on port 8080"
        return 1
    fi
}

# ── cPanel / WHM Helpers ───────────────────────────────────────────────────
# المصدر الموثوق: /etc/userdatadomains — سطر لكل دومين بالصيغة:
#   domain: user==owner==type==parent==docroot==ip:port==...
# (type ∈ main|sub|addon|parked ؛ docroot هو الحقل الخامس بعد التقسيم على ==)
readonly RAAD_USERDATADOMAINS="${RAAD_USERDATADOMAINS:-/etc/userdatadomains}"

# يطبع الحقل رقم $2 (1=user … 5=docroot) لدومين مطابق تماماً — لا مطابقة جزئية
# (grep -F "dom:" كان يطابق sub.dom: أيضاً)
_cpanel_userdatadomains_field() {
    local domain="$1" idx="$2"
    [[ -r "$RAAD_USERDATADOMAINS" ]] || return 1
    awk -v d="$domain" -v i="$idx" '
        {
            p = index($0, ": ")
            if (p == 0) next
            if (substr($0, 1, p - 1) != d) next
            n = split(substr($0, p + 2), f, "==")
            if (i <= n) { print f[i]; found = 1 }
            exit
        }
        END { exit(found ? 0 : 1) }
    ' "$RAAD_USERDATADOMAINS"
}

# قراءة قائمة الدومينات النشطة (main/addon/sub) التي لها document root
# الدومينات المتوقفة (parked) تشارك docroot الأب ولا تحتاج vhost مستقلاً،
# والـ wildcard (*.example.com) لا تصلح كاسم ملف/‏server_name بهذه الصيغة
# raad_warm_url_ok <url> <domain> — هل يجوز لتسخين الكاش (بصلاحية root) طلب هذا الرابط؟
# الرابط يأتي من sitemap.xml يكتبه صاحب الموقع، أي مُدخل غير موثوق: نقبل فقط
# http(s)://<domain أو www.domain>[:443|:80]/مسار بلا مسافات ولا محارف تحكم ولا userinfo.
# هذا يمنع حقن خيارات curl (رابط يبدأ بـ "-" مثل -K/-o) وطلب عناوين داخلية (SSRF:
# 127.0.0.1:2087، 169.254.169.254، file://، gopher://) أو دومين عميل آخر.
raad_warm_url_ok() {
    local url="$1" domain="${2,,}" rest host
    [[ -n "$url" && -n "$domain" && ${#url} -le 2048 ]] || return 1
    [[ "$url" =~ ^https?:// ]] || return 1
    [[ "$url" =~ [[:space:][:cntrl:]\\] ]] && return 1
    rest="${url#*://}"
    host="${rest%%[/?#]*}"
    [[ "$host" == *@* ]] && return 1
    host="${host,,}"
    host="${host%:443}"; host="${host%:80}"
    [[ "$host" == "$domain" || "$host" == "www.${domain}" ]]
}

cpanel_list_active_domains() {
    [[ -r "$RAAD_USERDATADOMAINS" ]] || return 0
    awk '
        {
            p = index($0, ": ")
            if (p == 0) next
            d = substr($0, 1, p - 1)
            n = split(substr($0, p + 2), f, "==")
            if (n < 5) next
            if (f[3] != "main" && f[3] != "addon" && f[3] != "sub") next
            if (f[5] == "") next
            if (d ~ /^\*/ || d ~ /^localhost/ || d ~ /\.cpanel\.net$/) next
            if (!(d in seen)) { seen[d] = 1; print d }
        }
    ' "$RAAD_USERDATADOMAINS"
}

# الحصول على اسم المستخدم لدومين معين
cpanel_get_user_for_domain() {
    local domain="$1" user
    user=$(_cpanel_userdatadomains_field "$domain" 1 2>/dev/null || true)
    echo "${user:-nobody}"
}

# الحصول على document root لدومين معين
cpanel_get_docroot() {
    local domain="$1" docroot user
    docroot=$(_cpanel_userdatadomains_field "$domain" 5 2>/dev/null || true)
    if [[ -n "$docroot" ]]; then
        echo "$docroot"
        return 0
    fi

    # fallback: ملف userdata الخاص بالدومين (/var/cpanel/userdata/<user>/<domain>)
    user=$(cpanel_get_user_for_domain "$domain")
    local userdata_file="/var/cpanel/userdata/${user}/${domain}"
    if [[ -f "$userdata_file" ]]; then
        docroot=$(awk '/^documentroot:/{print $2; exit}' "$userdata_file" 2>/dev/null || true)
    fi
    echo "${docroot:-/home/${user}/public_html}"
}

# IP الذي يرتبط به VirtualHost الخاص بالدومين في Apache (الحقل 6: ip:port)
# vhosts cPanel مربوطة بـ IP الحساب — Nginx/Varnish يجب أن يتصلا بهذا الـ IP
# (الاتصال بـ 127.0.0.1 يصل لـ vhost الافتراضي للسيرفر وليس لموقع الدومين)
cpanel_get_ip_for_domain() {
    local domain="$1" ipport ip=""
    ipport=$(_cpanel_userdatadomains_field "$domain" 6 2>/dev/null || true)
    ip="${ipport%:*}"
    if [[ ! "$ip" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; then
        ip=$(cpanel_get_main_ip)
    fi
    echo "$ip"
}

# IP الرئيسي للسيرفر كما يعرفه cPanel (fallback: 127.0.0.1)
cpanel_get_main_ip() {
    local ip="" f="${RAAD_MAINIP_FILE:-/var/cpanel/mainip}"
    [[ -r "$f" ]] && ip=$(tr -d '[:space:]' < "$f")
    [[ "$ip" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || ip="127.0.0.1"
    echo "$ip"
}

# الحصول على إصدار PHP الفعلي المُعيَّن لدومين معين من MultiPHP Manager
# إصلاح H2: بدل افتراض 8.3 دائماً — الناتج دائماً بصيغة "8.3"
cpanel_get_php_version_for_domain() {
    local domain="$1"
    local user pkg=""
    user=$(cpanel_get_user_for_domain "$domain")

    # المسار الأول: /var/cpanel/userdata/<user>/<domain> (يحتوي phpversion: ea-php83)
    local userdata_file="/var/cpanel/userdata/${user}/${domain}"
    if [[ -f "$userdata_file" ]]; then
        pkg=$(awk '/^phpversion:/{gsub(/["\047]/, "", $2); print $2; exit}' "$userdata_file" 2>/dev/null || true)
    fi

    # المسار الثاني: الإصدار الافتراضي للسيرفر من /etc/cpanel/ea4/php.conf (YAML: default: ea-php83)
    if [[ ! "$pkg" =~ ^ea-php[0-9]+$ && -f /etc/cpanel/ea4/php.conf ]]; then
        pkg=$(awk '/^default:/{gsub(/["\047]/, "", $2); print $2; exit}' /etc/cpanel/ea4/php.conf 2>/dev/null || true)
    fi

    if [[ "$pkg" =~ ^ea-php([0-9])([0-9]+)$ ]]; then
        echo "${BASH_REMATCH[1]}.${BASH_REMATCH[2]}"
        return 0
    fi

    # Fallback آمن
    echo "8.3"
}

# مسار socket الخاص بـ pool PHP-FPM لدومين معين (EA4: pool مستقل لكل دومين)
# /opt/cpanel/ea-phpXX/root/etc/php-fpm.d/<domain>.conf → listen = .../php-fpm/<hash>.sock
# يُعيد 1 إن لم يكن للدومين pool (PHP-FPM غير مُفعَّل له في MultiPHP Manager)
cpanel_get_fpm_socket_for_domain() {
    local domain="$1" ver short pool_conf sock
    ver=$(cpanel_get_php_version_for_domain "$domain")
    short="${ver//./}"
    pool_conf="/opt/cpanel/ea-php${short}/root/etc/php-fpm.d/${domain}.conf"
    [[ -f "$pool_conf" ]] || return 1
    sock=$(awk -F= '/^[[:space:]]*listen[[:space:]]*=/{gsub(/[[:space:]"]/, "", $2); print $2; exit}' "$pool_conf" 2>/dev/null || true)
    [[ -n "$sock" ]] || return 1
    echo "$sock"
}

# التحقق من كل الدومينات النشطة بعد التغيير
# يُرسَل الطلب إلى السيرفر المحلي نفسه (--resolve) وليس عبر DNS العام (قد يشير
# لـ CDN أو سيرفر آخر)، ويتبع إعادة التوجيه (HTTP→HTTPS) حتى الرد الفعلي من
# الـ backend — 301 من Nginx وحده لا يُثبت أن Apache/PHP يعمل خلفه.
# الفشل = تعذّر الاتصال (000) أو خطأ 5xx (502/503/504 = الـ backend لا يستجيب)
verify_all_domains() {
    local failed=0
    local domains
    domains=$(cpanel_list_active_domains)

    if [[ -z "$domains" ]]; then
        log_warn "لم تُعثر على دومينات للتحقق — تخطي"
        return 0
    fi

    log_info "التحقق من الدومينات..."
    while IFS= read -r domain; do
        [[ -z "$domain" ]] && continue
        local code
        code=$(curl -k -L --max-redirs 3 -o /dev/null -s -w "%{http_code}" --max-time 8 \
                    --resolve "${domain}:80:127.0.0.1"      --resolve "${domain}:443:127.0.0.1" \
                    --resolve "www.${domain}:80:127.0.0.1"  --resolve "www.${domain}:443:127.0.0.1" \
                    "http://${domain}/" 2>/dev/null || true)
        [[ "$code" =~ ^[0-9]{3}$ ]] || code="000"
        if [[ "$code" != "000" && "$code" -lt 500 ]]; then
            log_info "  ✔ ${domain} → ${code}"
        else
            log_error "  ✘ ${domain} → ${code}"
            failed=1
        fi
    done <<< "$domains"

    return $failed
}

# ── cPanel: منافذ Apache ────────────────────────────────────────────────────
# cPanel يُعيد توليد httpd.conf (rebuildhttpdconf / تحديثات EA4) — أي تعديل
# مباشر على Listen يضيع. الطريقة الصحيحة: apache_port / apache_ssl_port في
# /var/cpanel/cpanel.config (Tweak Settings) ثم /scripts/rebuildhttpdconf.
readonly RAAD_CPANEL_CONFIG="${RAAD_CPANEL_CONFIG_PATH:-/var/cpanel/cpanel.config}"   # المتغير للاختبارات فقط

# يطبع "<apache_port> <apache_ssl_port>" الحاليين (الافتراضي 0.0.0.0:80 0.0.0.0:443)
cpanel_get_apache_ports() {
    local http_port="" ssl_port=""
    if [[ -f "$RAAD_CPANEL_CONFIG" ]]; then
        http_port=$(awk -F= '$1=="apache_port"{print $2; exit}' "$RAAD_CPANEL_CONFIG" 2>/dev/null || true)
        ssl_port=$(awk -F= '$1=="apache_ssl_port"{print $2; exit}' "$RAAD_CPANEL_CONFIG" 2>/dev/null || true)
    fi
    echo "${http_port:-0.0.0.0:80} ${ssl_port:-0.0.0.0:443}"
}

# اختبار صياغة إعداد Apache
apache_configtest() {
    if command -v apachectl &>/dev/null; then
        apachectl configtest >/dev/null 2>&1 && return 0
    fi
    /usr/sbin/httpd -t >/dev/null 2>&1
}

# يضبط apache_port/apache_ssl_port (صيغة IP:PORT) ثم يعيد بناء httpd.conf ويختبره
# لا يعيد تشغيل Apache — المستدعي يقرر التوقيت (يجب تحرير 80/443 قبل تشغيل Nginx)
cpanel_set_apache_ports() {
    local http_port="$1" ssl_port="$2"
    local whmapi="${RAAD_WHMAPI_BIN:-/usr/local/cpanel/bin/whmapi1}"

    if [[ ! "$http_port" =~ ^[0-9.]+:[0-9]+$ || ! "$ssl_port" =~ ^[0-9.]+:[0-9]+$ ]]; then
        log_error "صيغة منفذ غير صحيحة: '$http_port' / '$ssl_port' (المتوقع IP:PORT)"
        return 1
    fi

    if [[ -x "$whmapi" ]]; then
        # whmapi1 يخرج بالرمز 0 حتى حين يرفض الطلب (رخصة غير مفعّلة مثلاً): النتيجة في metadata.result
        local key val out reason
        for key in apache_port apache_ssl_port; do
            [[ "$key" == "apache_port" ]] && val="$http_port" || val="$ssl_port"
            out=$("$whmapi" set_tweaksetting key="$key" value="$val" 2>&1) || true
            if ! grep -qE '^[[:space:]]+result:[[:space:]]*1[[:space:]]*$' <<< "$out"; then
                reason=$(grep -m1 -E '^[[:space:]]+reason:' <<< "$out" | sed -E 's/^[[:space:]]+reason:[[:space:]]*//')
                log_error "whmapi1 set_tweaksetting ${key} رُفض: ${reason:-بلا سبب} (هل رخصة cPanel مفعّلة؟)"
                return 1
            fi
        done
    elif [[ -f "$RAAD_CPANEL_CONFIG" ]]; then
        # بديل عند غياب whmapi1: تعديل الملف مباشرة (sed -i يحدّث mtime → يُبطل cpanel.config.cache)
        local key val
        for key in apache_port apache_ssl_port; do
            [[ "$key" == "apache_port" ]] && val="$http_port" || val="$ssl_port"
            if grep -q "^${key}=" "$RAAD_CPANEL_CONFIG"; then
                sed -i "s/^${key}=.*/${key}=${val}/" "$RAAD_CPANEL_CONFIG"
            else
                echo "${key}=${val}" >> "$RAAD_CPANEL_CONFIG"
            fi
        done
    else
        log_error "لم يُعثر على whmapi1 ولا ${RAAD_CPANEL_CONFIG} — هل هذا سيرفر cPanel؟"
        return 1
    fi

    # تحقق فعلي: ما في cpanel.config الآن هو ما طلبناه، لا ما قاله الأمر
    local now_ports
    now_ports=$(cpanel_get_apache_ports)
    if [[ "$now_ports" != "${http_port} ${ssl_port}" ]]; then
        log_error "cPanel لم يحفظ منافذ Apache: المطلوب ${http_port} ${ssl_port} والموجود ${now_ports}"
        return 1
    fi

    if [[ -x /scripts/rebuildhttpdconf ]]; then
        /scripts/rebuildhttpdconf >/dev/null 2>&1 || { log_error "rebuildhttpdconf فشل"; return 1; }
    else
        log_error "/scripts/rebuildhttpdconf غير موجود"
        return 1
    fi

    apache_configtest || { log_error "Apache configtest فشل بعد تغيير المنافذ"; return 1; }
    log_info "منافذ Apache (cPanel): HTTP=${http_port} | SSL=${ssl_port}"
}

# إعادة تشغيل Apache (تغيير Listen يتطلب restart وليس reload)
apache_restart() {
    if [[ -x /scripts/restartsrv_httpd ]]; then
        /scripts/restartsrv_httpd >/dev/null 2>&1 && return 0
    fi
    systemctl restart httpd
}

# ── تتبّع الملفات المُعدَّلة (تراجع كامل عن مجموعة ملفات) ─────────────────
# كل عنصر "backup|file" — backup فارغ يعني أن الملف جديد ويُحذف عند التراجع
# ملاحظة: تُستدعى track_file مباشرة (ليس داخل $(...)) كي تُحدِّث المصفوفة
RAAD_TRACKED_FILES=()

track_file() {
    local f="$1" bak=""
    bak=$(backup_file "$f") || return 1
    RAAD_TRACKED_FILES+=("${bak}|${f}")
}

restore_tracked_files() {
    local entry bak f
    for entry in "${RAAD_TRACKED_FILES[@]}"; do
        bak="${entry%%|*}"
        f="${entry#*|}"
        if [[ -n "$bak" ]]; then
            restore_specific_backup "$bak" "$f" || log_error "فشل استعادة $f"
        else
            rm -f "$f"
        fi
    done
}

# ── Apache (EA4): mod_remoteip ──────────────────────────────────────────────
# خلف Nginx يرى Apache كل الطلبات من 127.0.0.1 — mod_remoteip يُعيد IP العميل
# الحقيقي (مهم لـ .htaccess allow/deny و ModSecurity و cPHulk والسجلات)
readonly RAAD_APACHE_REMOTEIP_CONF="/etc/apache2/conf.d/raad-remoteip.conf"

apache_ensure_remoteip() {
    if ! /usr/sbin/httpd -M 2>/dev/null | grep 'remoteip_module' >/dev/null; then
        if ! rpm -q ea-apache24-mod_remoteip &>/dev/null; then
            log_info "تثبيت ea-apache24-mod_remoteip (EA4)..."
            if command -v dnf &>/dev/null; then
                log_info "تثبيت وحدة Apache mod_remoteip..."
                dnf install -y ea-apache24-mod_remoteip 2>&1 | tee -a "${RAAD_LOG:-/dev/null}" || true
            else
                log_info "تثبيت وحدة Apache mod_remoteip..."
                yum install -y ea-apache24-mod_remoteip 2>&1 | tee -a "${RAAD_LOG:-/dev/null}" || true
            fi
        fi
        if ! /usr/sbin/httpd -M 2>/dev/null | grep 'remoteip_module' >/dev/null; then
            log_error "mod_remoteip غير متاح (ea-apache24-mod_remoteip) — ثبّته عبر EasyApache 4"
            return 1
        fi
    fi

    # Nginx يتصل بـ Apache عبر IP الحساب (vhosts cPanel مربوطة بالـ IP) — لذا عناوين
    # السيرفر المحلية كلها وكلاء موثوقون، وليس 127.0.0.1 فقط
    local proxies="127.0.0.1 ::1" addr
    for addr in $(hostname -I 2>/dev/null || true); do
        [[ "$addr" =~ ^[0-9a-fA-F:.]+$ ]] && proxies+=" ${addr}"
    done

    track_file "$RAAD_APACHE_REMOTEIP_CONF" || return 1
    cat > "$RAAD_APACHE_REMOTEIP_CONF" <<REMOTEIP
# Raad — IP العميل الحقيقي خلف Nginx/Varnish المحلي
<IfModule remoteip_module>
    RemoteIPHeader X-Forwarded-For
    RemoteIPInternalProxy ${proxies}
</IfModule>
REMOTEIP
    if ! apache_configtest; then
        log_error "Apache configtest فشل بعد إضافة إعداد mod_remoteip"
        return 1
    fi
}

# ── Apache كخدمة cPanel (تعطيل/تفعيل مع مراقبة chkservd) ──────────────────
# بدون إيقاف المراقبة يُعيد chkservd تشغيل httpd تلقائياً ويخطف 80/443
apache_service_disable() {
    systemctl stop httpd 2>/dev/null || true
    if [[ -x /usr/local/cpanel/bin/whmapi1 ]]; then
        /usr/local/cpanel/bin/whmapi1 configureservice service=httpd enabled=0 monitored=0 >/dev/null 2>&1 || true
    fi
    systemctl disable httpd 2>/dev/null || true
}

apache_service_enable() {
    if [[ -x /usr/local/cpanel/bin/whmapi1 ]]; then
        /usr/local/cpanel/bin/whmapi1 configureservice service=httpd enabled=1 monitored=1 >/dev/null 2>&1 || true
    fi
    systemctl enable httpd 2>/dev/null || true
}

# ── Nginx: صلاحيات الوصول لملفات cPanel ─────────────────────────────────────
# public_html مملوك user:nobody (0750) وsockets PHP-FPM بمجموعة nobody (0660) —
# عامل Nginx يحتاج عضوية مجموعة nobody وإلا 403 للملفات الثابتة و502 لـ PHP
nginx_ensure_cpanel_access() {
    local nginx_user
    nginx_user=$(awk '$1=="user"{gsub(/;/, "", $2); print $2; exit}' /etc/nginx/nginx.conf 2>/dev/null || true)
    nginx_user="${nginx_user:-nginx}"
    [[ "$nginx_user" == "nobody" ]] && return 0
    id "$nginx_user" &>/dev/null || return 0
    getent group nobody &>/dev/null || return 0
    if ! id -nG "$nginx_user" 2>/dev/null | tr ' ' '\n' | grep -x nobody >/dev/null; then
        usermod -a -G nobody "$nginx_user" && \
            log_info "أُضيف المستخدم ${nginx_user} لمجموعة nobody (قراءة public_html وsockets PHP-FPM)"
    fi
}

# ── Nginx: تعريفات مشتركة (مكان واحد فقط) ───────────────────────────────────
# limit_req_zone بنفس الاسم مرتين = خطأ قاتل في nginx -t؛ لذا تُعرَّف هنا فقط
readonly RAAD_NGINX_ZONES_CONF="/etc/nginx/conf.d/raad-zones.conf"
readonly RAAD_NGINX_SNIPPETS_DIR="/etc/nginx/raad"
readonly RAAD_NGINX_FCGI_SNIPPET="${RAAD_NGINX_SNIPPETS_DIR}/fastcgi_cache.conf"

nginx_ensure_sf_zones() {
    cat > "$RAAD_NGINX_ZONES_CONF" <<'NGINX_ZONES'
# Raad — Rate Limiting Zones (المصدر الوحيد لهذه التعريفات)
limit_req_zone $binary_remote_addr zone=wp_login:10m rate=5r/m;
limit_req_zone $binary_remote_addr zone=api:10m      rate=30r/m;
NGINX_ZONES
}

# ── استثناء /.well-known/ من حظر البوتات (AutoSSL) ──────────────────────────
# ملف حظر البوتات مُدرَج على مستوى server، وكانت كل فئة فيه «if ($http_user_agent …)».
# أي if في سياق server يُنفَّذ في طور rewrite قبل اختيار أي location، فلا يمكن لـ
# «location ^~ /.well-known/» أن يُلغي حظراً وقع قبله. لو طابق يوماً مُتحقِّق شهادة
# (Let's Encrypt/Sectigo) أي نمط في أي فئة ⇒ تفشل AutoSSL بصمت وتنتهي شهادات كل
# المواقع، وهو عطب لا يُشخَّص من أعراضه. وnginx لا يدعم شرطاً مركّباً في if.
# الحل: خريطة على مستوى http تُبدِّل قيمة الـ User-Agent المستخدَمة في الفحص إلى
# رمز حرفي ثابت على مسارات /.well-known/، فتبقى كل فئة «if» واحدة بنفس نمطها
# بالحرف، ويبقى تبديل الفئات مستقلاً — ولا تحظر أي فئة مسارات التحقق أبداً.
#
#   • $uri هو المسار بعد فك الترميز والتطبيع، وهو ما يخدمه nginx فعلاً.
#   • المطابقة بـ «~» (حسّاسة لحالة الأحرف) ومُثبَّتة بـ ^ ⇒ «/foo/.well-known/x»
#     أو «/.WELL-KNOWN/x» لا يُستثنيان (الاستثناء للبادئة فقط).
#   • الرمز غير فارغ ⇒ فئة «User-Agent فارغ» تبقى عاملة خارج /.well-known/
#     ولا تُطلق داخله.
#   • الملف في conf.d (سياق http في كل الأنماط) واسمه في KEEP_CONFS داخل
#     nginx_sync.sh كي لا يُنقل جانباً في نمط nginx_apache، ومجلده من
#     RAAD_NGINX_DIR كباقي مسارات رعد (فلا شيء مثبَّت على /etc/nginx).
readonly RAAD_NGINX_BOT_MAPS_NAME="conf.d/raad-bot-maps.conf"

nginx_ensure_bot_maps() {
    # RAAD_NGINX_DIR يُقرأ داخل الدالة لا عند source: nginx_sync.sh يضبطه بعده
    local conf="${RAAD_NGINX_DIR:-/etc/nginx}/${RAAD_NGINX_BOT_MAPS_NAME}"
    mkdir -p "$(dirname "$conf")" || return 1
    cat > "$conf" <<'NGINX_BOT_MAPS'
# ══════════════════════════════════════════════════════════════════════════════
#  Raad — خرائط حظر البوتات (سياق http) — المصدر الوحيد لتعريف $raad_ua
#  ⚠️ لا تعدّل يدوياً: يُعاد كتابته من nginx_ensure_bot_maps() في common.sh
#
#  $raad_ua = $http_user_agent في العادة، ورمز ثابت على /.well-known/.
#  كل «if» في bot_protection.conf يفحص $raad_ua لا $http_user_agent، فلا تُحجب
#  مسارات تحقق AutoSSL (acme-challenge) ولا security.txt بأي فئة ولا بأي UA.
#  إزالة هذا الملف أو إعادة أي فئة إلى $http_user_agent = عودة العطب.
# ══════════════════════════════════════════════════════════════════════════════
map $uri $raad_ua {
    default              $http_user_agent;
    "~^/\.well-known/"   "raad-well-known-exempt";
}
NGINX_BOT_MAPS
    chmod 644 "$conf"
}

# snippet يُدرَج داخل location PHP في vhosts (nginx-only)؛ فارغ حتى يُفعَّل
# FastCGI Cache عبر configure_fastcgi_cache.sh — وجوده ضروري لنجاح include
nginx_ensure_sf_snippets() {
    mkdir -p "$RAAD_NGINX_SNIPPETS_DIR" "$RAAD_NGINX_SNIPPETS_DIR/main.d"
    if [[ ! -f "$RAAD_NGINX_FCGI_SNIPPET" ]]; then
        echo "# Raad — FastCGI Cache (معطَّل — يُفعَّل عبر configure_fastcgi_cache.sh)" \
            > "$RAAD_NGINX_FCGI_SNIPPET"
    fi
}

# ── PHP-FPM pools (EA4) ─────────────────────────────────────────────────────
# EA4 لا يستخدم php-fpm.d/www.conf لمواقع العملاء: لكل دومين pool مستقل يُولَّد
# من /var/cpanel/ApachePHPFPM/system_pool_defaults.yaml عبر php_fpm_config --rebuild
readonly RAAD_FPM_POOL_DEFAULTS="/var/cpanel/ApachePHPFPM/system_pool_defaults.yaml"
readonly RAAD_PHP_FPM_CONFIG="/usr/local/cpanel/scripts/php_fpm_config"

cpanel_fpm_pools_managed() {
    [[ -x "$RAAD_PHP_FPM_CONFIG" && -d /var/cpanel/ApachePHPFPM ]]
}

# عدد pools الدومينات الفعلية (لتقسيم ميزانية الذاكرة عليها) — 1 كحد أدنى
fpm_pool_count() {
    local count
    count=$(find /opt/cpanel/ea-php*/root/etc/php-fpm.d -maxdepth 1 -name '*.conf' ! -name 'www.conf' 2>/dev/null | wc -l)
    [[ "$count" -lt 1 ]] && count=1
    echo "$count"
}

# pm.max_children الحالي — $1=php_short (83)
fpm_get_max_children() {
    local short="$1" v=""
    if cpanel_fpm_pools_managed; then
        v=$(awk -F: '$1=="pm_max_children"{gsub(/[[:space:]"\047]/, "", $2); print $2; exit}' "$RAAD_FPM_POOL_DEFAULTS" 2>/dev/null || true)
        [[ "$v" =~ ^[0-9]+$ ]] || v=5   # افتراضي cPanel
    else
        v=$(grep -oP '^pm\.max_children\s*=\s*\K\d+' "/opt/cpanel/ea-php${short}/root/etc/php-fpm.d/www.conf" 2>/dev/null | head -1 || true)
        [[ "$v" =~ ^[0-9]+$ ]] || v=10
    fi
    echo "$v"
}

# يطبّق pm.max_children — $1=php_short $2=max
# EA4: القيمة تُكتَب في system_pool_defaults.yaml (لكل pool دومين) ثم rebuild + restart
# fallback: www.conf (+ قيم pm.* المشتقة) ثم reload للخدمة
fpm_set_max_children() {
    local short="$1" max="$2"
    [[ "$max" =~ ^[0-9]+$ ]] || { log_error "قيمة max_children غير صالحة: $max"; return 1; }

    if cpanel_fpm_pools_managed; then
        [[ -s "$RAAD_FPM_POOL_DEFAULTS" ]] || echo "---" > "$RAAD_FPM_POOL_DEFAULTS"
        if grep -q '^pm_max_children:' "$RAAD_FPM_POOL_DEFAULTS"; then
            sed -i "s/^pm_max_children:.*/pm_max_children: ${max}/" "$RAAD_FPM_POOL_DEFAULTS"
        else
            echo "pm_max_children: ${max}" >> "$RAAD_FPM_POOL_DEFAULTS"
        fi
        "$RAAD_PHP_FPM_CONFIG" --rebuild >/dev/null 2>&1 || { log_error "php_fpm_config --rebuild فشل"; return 1; }
        if [[ -x /scripts/restartsrv_apache_php_fpm ]]; then
            /scripts/restartsrv_apache_php_fpm >/dev/null 2>&1 || { log_error "restartsrv_apache_php_fpm فشل"; return 1; }
        else
            systemctl reload "ea-php${short}-php-fpm" || return 1
        fi
        return 0
    fi

    local pool="/opt/cpanel/ea-php${short}/root/etc/php-fpm.d/www.conf"
    [[ -f "$pool" ]] || { log_error "لا pool لتعديله: $pool"; return 1; }
    local pm_start pm_min pm_max
    pm_start=$(( max / 4 ))       ; [[ $pm_start -lt 2 ]] && pm_start=2
    pm_min=$(( max * 15 / 100 ))  ; [[ $pm_min   -lt 1 ]] && pm_min=1
    pm_max=$(( max / 2 ))         ; [[ $pm_max   -lt 2 ]] && pm_max=2
    sed -i \
        -e "s/^pm\.max_children\s*=.*/pm.max_children = ${max}/" \
        -e "s/^pm\.start_servers\s*=.*/pm.start_servers = ${pm_start}/" \
        -e "s/^pm\.min_spare_servers\s*=.*/pm.min_spare_servers = ${pm_min}/" \
        -e "s/^pm\.max_spare_servers\s*=.*/pm.max_spare_servers = ${pm_max}/" \
        "$pool"
    if systemctl is-active --quiet "ea-php${short}-php-fpm" 2>/dev/null; then
        systemctl reload "ea-php${short}-php-fpm" || return 1
    fi
}

# ── Redis ───────────────────────────────────────────────────────────────────
# كلمة مرور Redis من redis.conf (requirepass) — فارغة إن لم تُضبط
raad_redis_password() {
    local conf
    # Valkey (بديل Redis في AlmaLinux 10 / EL10) يقرأ /etc/valkey/valkey.conf — configure_redis.sh يكتبه هناك
    for conf in /etc/redis/redis.conf /etc/redis.conf /etc/valkey/valkey.conf; do
        if [[ -f "$conf" ]]; then
            awk '$1=="requirepass"{print $2; exit}' "$conf" 2>/dev/null | tr -d '"'
            return 0
        fi
    done
}

# ── برق ↔ Redis ──────────────────────────────────────────────────────────────
# برق في قاعدة مستقلة (/2): «تفريغ الكاش» في رعد ينفّذ FLUSHDB على القاعدة 0
# (كاش كائنات ووردبريس) وكان يمسح فهرس برق معه. وكلمة المرور من requirepass إن
# وُجدت — بدونها يرد Redis بـ NOAUTH فيتحول برق إلى BYPASS دائم.
BARQ_REDIS_DB="${RAAD_BARQ_REDIS_DB:-2}"

# ترميز URL لكلمة المرور (requirepass قد يحوي أي محرف إن ضبطه المدير يدويًا)
raad_urlencode() {
    local LC_ALL=C   # بايت بايت: é في UTF-8 هي %C3%A9 لا %E9
    local s="$1" out="" c i n
    for (( i=0; i<${#s}; i++ )); do
        c="${s:i:1}"
        case "$c" in
            [A-Za-z0-9._~-]) out+="$c" ;;
            *) printf -v n '%d' "'$c"; printf -v c '%%%02X' $(( n & 255 )); out+="$c" ;;
        esac
    done
    printf '%s' "$out"
}

barq_redis_url() {
    local pass BARQ_REDIS_DB="${1:-$BARQ_REDIS_DB}"
    pass="$(raad_redis_password 2>/dev/null || true)"
    if [[ -n "$pass" ]]; then
        printf 'redis://:%s@127.0.0.1:6379/%s' "$(raad_urlencode "$pass")" "$BARQ_REDIS_DB"
    else
        printf 'redis://127.0.0.1:6379/%s' "$BARQ_REDIS_DB"
    fi
}

# يضبط store.redis في barq.yaml على العنوان الصحيح. rc 0 = تغيّر (يحتاج إعادة
# تشغيل المحرك)، rc 1 = كما هو أو لا barq.yaml.
# عنوان وضعه المدير بنفسه (socket، منفذ أو خادم آخر، مستخدم ACL) لا يُمَس؛ وقاعدة اختارها
# غير 0 تبقى وتُحدَّث كلمة المرور وحدها.
barq_sync_redis_url() {
    local yaml="${1:-${RAAD_BARQ_YAML:-/etc/barq/barq.yaml}}" want cur db=""
    [[ -f "$yaml" ]] || return 1
    cur="$(sed -n 's/^[[:space:]]*redis:[[:space:]]*"\{0,1\}\([^"[:space:]]*\)"\{0,1\}[[:space:]]*$/\1/p' "$yaml" | head -1)"
    if [[ -n "$cur" ]]; then
        [[ "$cur" =~ ^redis://(:[^@]*@)?(127\.0\.0\.1|localhost):6379(/([0-9]*))?$ ]] || return 1
        db="${BASH_REMATCH[4]}"
        [[ "$db" == 0 ]] && db=""
    fi
    want="$(barq_redis_url "$db")"
    [[ "$cur" == "$want" ]] && return 1
    backup_file "$yaml" >/dev/null || return 1
    # want من [A-Za-z0-9%:/@.~_-] فقط — لا | ولا & يكسران sed
    sed -i "s|^\([[:space:]]*\)redis:.*|\1redis: \"$want\"|" "$yaml"
    return 0
}

# ── Service Management ─────────────────────────────────────────────────────

service_reload() {
    local svc="$1"
    if systemctl is-active --quiet "$svc" 2>/dev/null; then
        systemctl reload "$svc"
        log_info "Reloaded: $svc"
    else
        log_warn "Service not active: $svc"
    fi
}

service_restart() {
    local svc="$1"
    systemctl restart "$svc"
    log_info "Restarted: $svc"
}

service_running() {
    systemctl is-active --quiet "$1" 2>/dev/null
}

# ── OS Detection ───────────────────────────────────────────────────────────
detect_os() {
    if [[ -f /etc/almalinux-release ]]; then
        echo "almalinux"
    elif [[ -f /etc/cloudlinux-release ]]; then
        echo "cloudlinux"
    elif [[ -f /etc/centos-release ]]; then
        echo "centos"
    elif [[ -f /etc/os-release ]]; then
        grep -oP '(?<=^ID=).+' /etc/os-release | tr -d '"' | head -1
    else
        echo "unknown"
    fi
}

# ── Validation Guards ──────────────────────────────────────────────────────

require_root() {
    if [[ $EUID -ne 0 ]]; then
        log_error "يجب تشغيل هذا السكربت بصلاحيات root"
        exit 1
    fi
}

# وكيل آخر يدير 80/443 (نفس مؤشرات Compatibility.php) — أنماط Nginx ترفض العمل فوقه.
# RAAD_SYS_ROOT جذر وهمي للاختبارات فقط. يطبع اسم التعارض ويعيد 1، أو 0 إن لم يوجد.
raad_proxy_conflict() {
    local r="${RAAD_SYS_ROOT:-}"
    if [[ -e "$r/var/cpanel/apps/engintron.conf" || -e "$r/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php" ]]; then
        echo "Engintron"; return 1
    fi
    if [[ -e "$r/etc/nginx/ea-nginx" || -e "$r/etc/nginx/conf.d/ea-nginx.conf" ]]; then
        echo "ea-nginx (cPanel)"; return 1
    fi
    # إضافة WHM أو الترخيص — لا httpd_config.xml (نمط nginx_litespeed في رعد يكتبه أيضًا)
    if [[ -e "$r/usr/local/cpanel/whostmgr/docroot/cgi/lsws" || -e "$r/usr/local/lsws/conf/license.key" ]]; then
        echo "LiteSpeed Enterprise"; return 1
    fi
    return 0
}

# يوقف السكربت قبل أي تغيير إن وُجد وكيل آخر على 80/443
require_no_proxy_conflict() {
    local who
    if ! who=$(raad_proxy_conflict); then
        log_error "${who} يدير المنفذين 80/443 على هذا السيرفر — لم يتغير شيء."
        case "$who" in
            Engintron|ea-nginx*) log_error "للانتقال إلى رعد بنسخة احتياطية وتراجع تلقائي: raad migrate (أو زر «الانتقال إلى رعد» في WHM)" ;;
        esac
        exit 1
    fi
}

# أنماط الويب سيرفر تثبّت Nginx بنفسها عند الحاجة (كما يفعل Engintron) — كل شيء من الواجهة
ensure_nginx_installed() {
    command -v nginx &>/dev/null && return 0
    log_info "Nginx غير مثبت — التثبيت من مستودع nginx.org الرسمي..."
    if ! bash "${RAAD_INSTALL_DIR}/modules/stack_installer/install_nginx.sh"; then
        log_error "فشل تثبيت Nginx — راجع ${RAAD_LOG}"
        exit 1
    fi
    command -v nginx &>/dev/null || { log_error "Nginx لم يُثبَّت"; exit 1; }
}

require_command() {
    local cmd="$1"
    if ! command -v "$cmd" &>/dev/null; then
        log_error "الأمر '$cmd' غير موجود — يرجى تثبيته أولاً"
        exit 1
    fi
}

# ── تشفير الأسرار المخزَّنة في SQLite (AUDIT FIX: Medium 3.2) ───────────────
# سابقاً كانت أسرار مثل كلمة مرور Redis تُخزَّن كنص صريح في current_config —
# محمية فقط بصلاحية الملف 600. نفس القاعدة تُنسَخ احتياطياً (metrics.db.bak)
# أثناء التحديثات وقد تنتهي داخل أرشيفات دعم فني لاحقاً. الحل: تشفير بسيط
# بمفتاح مشتق من /etc/machine-id (فريد لكل سيرفر ولا يُنسَخ مع القاعدة نفسها)
# عبر openssl — خط دفاع إضافي وليس بديلاً عن صلاحيات الملف الصارمة.
raad_secret_key() {
    local machine_id
    machine_id=$(cat /etc/machine-id 2>/dev/null || cat /var/lib/dbus/machine-id 2>/dev/null || echo "raad-fallback-key")
    echo -n "raad-pro:${machine_id}" | sha256sum | awk '{print $1}'
}

# يُشفّر قيمة نصية ويطبع الناتج كنص base64 قابل للتخزين في عمود TEXT
raad_encrypt() {
    local plaintext="$1" key
    key=$(raad_secret_key)
    if ! command -v openssl &>/dev/null; then
        log_warn "openssl غير متوفر — سيُخزَّن السر كنص صريح (غير موصى به)"
        echo -n "$plaintext"
        return
    fi
    echo -n "$plaintext" | openssl enc -aes-256-cbc -pbkdf2 -salt -a -A -pass "pass:${key}" 2>/dev/null
}

# يفك تشفير قيمة أُنتجت عبر raad_encrypt؛ يعيد القيمة كما هي إن لم تكن مشفّرة
# (توافق خلفي مع قواعد بيانات أُنشئت قبل هذا الإصلاح)
raad_decrypt() {
    local ciphertext="$1" key
    key=$(raad_secret_key)
    if ! command -v openssl &>/dev/null; then
        echo -n "$ciphertext"
        return
    fi
    openssl enc -aes-256-cbc -pbkdf2 -d -a -A -pass "pass:${key}" 2>/dev/null <<< "$ciphertext" \
        || echo -n "$ciphertext"
}
