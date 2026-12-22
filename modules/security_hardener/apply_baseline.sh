#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/security_hardener/apply_baseline.sh — «الحماية الأساسية»
#
#  إجراء واحد قابل للتراجع يضع الحد الأدنى من التحصين على السيرفر وكل مواقع ووردبريس.
#
#  الاستخدام:
#     apply_baseline.sh report [--level strict|balanced|wp-safe] [--items a,b,c]
#     apply_baseline.sh apply  [--level …] [--items …]
#
#  **report أولاً دائماً**: يسرد بالضبط ما سيتغيّر وما هو في مكانه أصلاً، ولا يكتب شيئاً.
#  apply لا يلمس إلا ما قال التقرير إنه يحتاج تغييراً ← تشغيله مرتين لا يغيّر شيئاً
#  في المرة الثانية، والتقرير يقول ذلك.
#
#  البنود (keys) وافتراضاتها:
#     disable_functions       (افتراضي: نعم، بمستوى wp-safe)
#     wp_config               (افتراضي: نعم) — DISALLOW_FILE_EDIT لكل موقع ووردبريس
#     wp_config_file_mods     (افتراضي: لا)  — DISALLOW_FILE_MODS أيضاً (يمنع التحديث من اللوحة)
#     nginx_hardening         (افتراضي: نعم) — منع PHP في uploads + حجب الملفات الحساسة
#     block_xmlrpc            (افتراضي: لا)  — يعطّل Jetpack وتطبيق ووردبريس للجوال
#     block_user_enumeration  (افتراضي: لا)  — بعض المواقع تحتاج صفحات الكاتب فعلاً
#     apache_hardening        (افتراضي: نعم حين لا يكون نمط Nginx مفعّلاً)
#
#  ⚠️ درس v2.7.2 الذي لا يجوز أن يُعاد:
#  بنود طبقة Nginx **لا تُكتب هنا في /etc/nginx مباشرة**. تُحوَّل إلى إعدادات في
#  config/webserver.json ثم يُستدعى nginx_sync.sh apply، لأن ملف include لا يُصدِره
#  المولّد نفسه يكون غير مرئي للمقارنة البايتية في MANAGED_FILES: لا يحدث reload،
#  والتغيير لا يسري بصمت وأنت تظن أن الحماية فعّالة.
#  وبالمثل لا نلمس أي ملف يُعيد cPanel توليده (httpd.conf، /var/cpanel/userdata):
#  حماية Apache تُكتب في مجلد الـ include المدعوم رسمياً
#  /etc/apache2/conf.d/userdata/{std,ssl}/2_4/<user>/<domain>/ ثم /scripts/rebuildhttpdconf.
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
# shellcheck source=../lib/common.sh
source "$(dirname "$0")/../lib/common.sh"

# ── مسارات قابلة للحقن (الاختبارات تبني شجرة مجلدات عادية — لا mount ولا unshare) ──
USERDATADOMAINS="${RAAD_USERDATADOMAINS:-/etc/userdatadomains}"
PHP_PREFIX="${RAAD_PHP_PREFIX:-/opt/cpanel}"
APACHE_USERDATA="${RAAD_APACHE_USERDATA_DIR:-/etc/apache2/conf.d/userdata}"
WS_JSON="${RAAD_WEBSERVER_JSON:-${RAAD_INSTALL_DIR}/config/webserver.json}"
PATTERN_FILE="${RAAD_PATTERN_FILE:-${RAAD_INSTALL_DIR}/data/current_pattern}"
NGINX_SYNC="${RAAD_NGINX_SYNC:-${RAAD_INSTALL_DIR}/modules/webserver_composer/nginx_sync.sh}"
DISABLE_FUNCS="${RAAD_DISABLE_FUNCTIONS_SH:-$(dirname "$0")/apply_disable_functions.sh}"
EA_REBUILD="${RAAD_EA_REBUILD:-/scripts/rebuildhttpdconf}"
# حتى 3.1.0 كان الافتراضي فارغًا فيُتخطّى configtest دائمًا، ولا reload بعد rebuildhttpdconf
# فتظهر «مُطبَّق» وقواعد Apache لا تسري. RAAD_APACHE_CONFTEST="" صراحةً يعطّله (اختبارات).
APACHE_CONFTEST="${RAAD_APACHE_CONFTEST-/usr/sbin/apachectl configtest}"
HTTPD_RELOAD="${RAAD_HTTPD_RELOAD:-/scripts/restartsrv_httpd --graceful}"
PHP_BIN="${RAAD_PHP_BIN:-}"

ALL_ITEMS=(disable_functions wp_config wp_config_file_mods nginx_hardening block_xmlrpc block_user_enumeration apache_hardening)
DEFAULT_ITEMS=(disable_functions wp_config nginx_hardening apache_hardening)

usage() {
    cat >&2 <<USAGE
الاستخدام: $0 <report|apply> [--level strict|balanced|wp-safe] [--items a,b,c]
البنود المتاحة: ${ALL_ITEMS[*]}
الافتراضية:     ${DEFAULT_ITEMS[*]}
USAGE
}

MODE="${1:-}"
case "$MODE" in
    report|apply) shift ;;
    *) log_error "الوضع يجب أن يكون report أو apply"; usage; exit 2 ;;
esac

LEVEL="wp-safe"
ITEMS=("${DEFAULT_ITEMS[@]}")
while [[ $# -gt 0 ]]; do
    case "$1" in
        --level)
            [[ $# -ge 2 ]] || { log_error "--level يحتاج قيمة"; exit 2; }
            case "$2" in
                strict|balanced|wp-safe) LEVEL="$2" ;;
                *) log_error "مستوى غير صحيح: '$2'. الخيارات: strict | balanced | wp-safe"; exit 2 ;;
            esac
            shift 2 ;;
        --items)
            [[ $# -ge 2 ]] || { log_error "--items يحتاج قائمة"; exit 2; }
            IFS=',' read -r -a ITEMS <<< "$2"
            for it in "${ITEMS[@]}"; do
                # shellcheck disable=SC2076
                [[ " ${ALL_ITEMS[*]} " == *" ${it} "* ]] || { log_error "بند غير معروف: '$it'"; usage; exit 2; }
            done
            shift 2 ;;
        *) log_error "وسيط غير معروف: '$1'"; usage; exit 2 ;;
    esac
done

has_item() {
    # shellcheck disable=SC2076
    [[ " ${ITEMS[*]} " == *" $1 "* ]]
}

CHANGES=0; OKS=0; SKIPS=0; FAILS=0
# صيغة ثابتة يقرؤها كل من الواجهة والاختبارات: ITEM|<key>|<state>|<changes>|<detail>
item() {
    printf 'ITEM|%s|%s|%s|%s\n' "$1" "$2" "$3" "$4"
    case "$2" in
        needs_change|changed) CHANGES=$(( CHANGES + 1 )) ;;
        ok)                   OKS=$(( OKS + 1 )) ;;
        skipped|unknown)      SKIPS=$(( SKIPS + 1 )) ;;
        failed)               FAILS=$(( FAILS + 1 )) ;;
    esac
}

php_bin() {
    local p
    if [[ -n "$PHP_BIN" ]]; then echo "$PHP_BIN"; return 0; fi
    for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
        [[ -n "$p" && -x "$p" ]] && { echo "$p"; return 0; }
    done
    return 1
}

# ── مواقع ووردبريس: نفس قواعد /etc/userdatadomains التي يستخدمها باقي رعد ──────
# domain: user==owner==type==parent==docroot==…
wp_sites() {
    [[ -r "$USERDATADOMAINS" ]] || return 0
    awk -F'==' '
        {
            split($0, h, ": ");
            dom = h[1];
            if (dom == "" || dom ~ /^\*/) next;
            n = index($0, ": ");
            if (n == 0) next;
            rest = substr($0, n + 2);
            split(rest, f, "==");
            if (f[3] != "main" && f[3] != "addon" && f[3] != "sub") next;
            if (f[5] == "" || substr(f[5],1,1) != "/") next;
            print dom "\t" f[1] "\t" f[5];
        }' "$USERDATADOMAINS" | sort -u | while IFS=$'\t' read -r dom user docroot; do
        if [[ -f "${docroot}/wp-config.php" ]]; then
            printf '%s\t%s\t%s\t%s\n' "$dom" "$user" "$docroot" "${docroot}/wp-config.php"
        elif [[ -f "${docroot}/wp-settings.php" && -f "$(dirname "$docroot")/wp-config.php" ]]; then
            printf '%s\t%s\t%s\t%s\n' "$dom" "$user" "$docroot" "$(dirname "$docroot")/wp-config.php"
        fi
    done
}

# ── 1) disable_functions ──────────────────────────────────────────────────────
php_versions() {
    local d v
    for d in "${PHP_PREFIX}"/ea-php*/root/etc/php.d; do
        [[ -d "$d" ]] || continue
        v=$(echo "$d" | sed -nE 's#.*/(ea-php[0-9]{2,3})/root/etc/php\.d$#\1#p')
        [[ -n "$v" ]] && echo "$v"
    done
}

check_disable_functions() {
    local v ini missing=0 wrong=0 total=0
    while read -r v; do
        [[ -n "$v" ]] || continue
        total=$(( total + 1 ))
        ini="${PHP_PREFIX}/${v}/root/etc/php.d/zz-raad-security.ini"
        if [[ ! -f "$ini" ]]; then
            missing=$(( missing + 1 ))
        elif ! grep -q "Security Level: ${LEVEL}\$" "$ini"; then
            wrong=$(( wrong + 1 ))
        fi
    done < <(php_versions)
    echo "$total $missing $wrong"
}

do_disable_functions() {
    local st total missing wrong
    st=$(check_disable_functions); read -r total missing wrong <<< "$st"
    if [[ "$total" -eq 0 ]]; then
        item disable_functions skipped 0 "لا إصدار PHP مثبت تحت ${PHP_PREFIX} — لا شيء يُحصَّن"
        return 0
    fi
    if [[ "$missing" -eq 0 && "$wrong" -eq 0 ]]; then
        item disable_functions ok 0 "المستوى ${LEVEL} مطبَّق على كل إصدارات PHP (${total})"
        return 0
    fi
    local detail="المستوى ${LEVEL}: ${missing} إصدار بلا ملف رعد و${wrong} بمستوى مختلف (من ${total})"
    if [[ "$MODE" == report ]]; then
        item disable_functions needs_change $(( missing + wrong )) "$detail"
        return 0
    fi
    if [[ ! -x "$DISABLE_FUNCS" ]]; then
        item disable_functions failed 0 "السكربت غير قابل للتنفيذ: $DISABLE_FUNCS"
        return 1
    fi
    if "$DISABLE_FUNCS" "$LEVEL" >&2; then
        item disable_functions changed $(( missing + wrong )) "$detail — طُبِّق"
    else
        item disable_functions failed 0 "فشل apply_disable_functions.sh بالمستوى ${LEVEL} (تراجَع بنفسه)"
        return 1
    fi
}

# ── 2) wp-config.php لكل موقع ────────────────────────────────────────────────
# wp-config.php ليس من الملفات التي يُعيد cPanel توليدها — ملف الموقع نفسه، وتعديله
# بكتلة مُعلَّمة مع نسخة احتياطية هو الطريق المدعوم (ووردبريس يقرؤه قبل كل شيء).
RAAD_WP_BEGIN='/* ══ BEGIN Raad (رعد) — الحماية الأساسية ══ */'
RAAD_WP_END='/* ══ END Raad ══ */'

wp_has_define() {
    # تعريف فعّال (لا داخل تعليق) للثابت $2 في الملف $1
    sed -e 's#/\*.*\*/##g' -e 's#//.*$##' -e 's/#.*$//' "$1" 2>/dev/null \
        | grep -Eq "define[[:space:]]*\([[:space:]]*['\"]$2['\"][[:space:]]*,[[:space:]]*(true|1|['\"](true|1)['\"])[[:space:]]*\)"
}

wp_block() {
    local mods="$1"
    echo "$RAAD_WP_BEGIN"
    echo "/* يقطع أسهل طريق لزرع كود بعد سرقة حساب مدير: محرّر الملفات في اللوحة. */"
    echo "if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) { define( 'DISALLOW_FILE_EDIT', true ); }"
    if [[ "$mods" == 1 ]]; then
        echo "/* يمنع أيضاً تثبيت/تحديث الإضافات والقوالب من اللوحة — فعّله بوعي. */"
        echo "if ( ! defined( 'DISALLOW_FILE_MODS' ) ) { define( 'DISALLOW_FILE_MODS', true ); }"
    fi
    echo "$RAAD_WP_END"
}

WP_BLOCK_AWK="$(dirname "$0")/wp_config_block.awk"

# wp_config_write <user> <src> <dst> — يكتب المحتوى في الملف نفسه (inode والصلاحيات كما هي)
# **بهوية صاحب الموقع** لا root: أي وصلة رمزية زُرعت بين الفحص والكتابة لا تصل إلا لما
# يملك الحساب الكتابة فيه أصلًا. المصدر يُفتح بصلاحية root (إعادة توجيه) فيبقى 0600.
wp_config_write() {
    local user="$1" src="$2" dst="$3"
    if [[ $EUID -eq 0 ]]; then
        id -u "$user" >/dev/null 2>&1 || return 1
        command -v runuser >/dev/null 2>&1 || return 1
        runuser -u "$user" -- /bin/sh -c 'cat > "$1"' sh "$dst" < "$src"
    else
        cat "$src" > "$dst"
    fi
}

# wp_config_read <user> <cfg> <out> — يقرأ الملف **بهوية صاحب الموقع** إلى ملف مؤقت لـ root.
# root كان يفحص الرابط والمالك ثم يفتح المسار مرة أخرى: مستخدم يبدّل ملفه برابط بين الخطوتين
# يحصل على محتوى /etc/shadow داخل ملفه. بهويته لا يصل إلا لما يقرؤه أصلًا. المهلة لـ FIFO.
WP_CONFIG_MAX=1048576
as_site_user() {
    local user="$1"; shift
    if [[ $EUID -eq 0 ]]; then
        id -u "$user" >/dev/null 2>&1 && command -v runuser >/dev/null 2>&1 || return 1
        runuser -u "$user" -- "$@"
    else
        "$@"
    fi
}
wp_config_read() {
    local size
    as_site_user "$1" timeout 10 head -c $(( WP_CONFIG_MAX + 1 )) -- "$2" > "$3" 2>/dev/null || return 1
    size=$(stat -c %s "$3")
    (( size > 0 && size <= WP_CONFIG_MAX ))
}

# نسخة احتياطية من المحتوى المقروء (لا من المسار)، بنفس عقد backup_file مع الواجهة
wp_config_backup() {
    local content="$1" cfg="$2" dest
    mkdir -p "$RAAD_SNAPSHOTS_DIR"
    dest=$(umask 077; mktemp "${RAAD_SNAPSHOTS_DIR}/wp-config.php.$(date +%s).XXXXXX.bak") || return 1
    cat "$content" > "$dest" || { rm -f "$dest"; return 1; }
    log_info "Backup: $cfg → $dest" >&2
    echo "@@RAAD_BACKUP@@ ${dest} ${cfg}" >&2
    echo "$dest"
}

do_wp_config() {
    local want_mods=0
    has_item wp_config_file_mods && want_mods=1
    local n_sites=0 n_need=0 n_done=0 n_fail=0 detail=""
    local dom user docroot cfg orig=""

    while IFS=$'\t' read -r dom user docroot cfg; do
        [[ -n "${cfg:-}" ]] || continue
        n_sites=$(( n_sites + 1 ))
        [[ -n "$orig" ]] || orig=$(umask 077; mktemp "${TMPDIR:-/tmp}/raad-wpcfg.XXXXXX") || return 1
        # رابط رمزي أو ملف لا يملكه الحساب: لا يُعدَّل. القراءة نفسها بهوية الحساب، فالفحص
        # هنا للرسالة الواضحة لا للحماية.
        local readable=1
        [[ ! -L "$cfg" && -f "$cfg" && "$(stat -c %U "$cfg" 2>/dev/null)" == "$user" ]] || readable=0
        [[ $readable -eq 1 ]] && { wp_config_read "$user" "$cfg" "$orig" || readable=0; }
        local need=0
        if [[ $readable -eq 0 ]]; then
            need=1
        else
            wp_has_define "$orig" DISALLOW_FILE_EDIT || need=1
            if [[ "$want_mods" == 1 ]]; then
                wp_has_define "$orig" DISALLOW_FILE_MODS || need=1
            fi
        fi
        [[ "$need" == 0 ]] && continue
        n_need=$(( n_need + 1 ))
        detail="${detail}${detail:+، }${dom}"
        [[ "$MODE" == report ]] && continue
        if [[ $readable -eq 0 ]]; then
            log_warn "${dom}: wp-config.php رابط رمزي أو لا يملكه الحساب ${user} أو تتعذّر قراءته — تخطٍّ"
            n_fail=$(( n_fail + 1 ))
            continue
        fi
        # النسخة الجديدة تُبنى وتُفحص صياغتها في ملف مؤقت خاص بـ root (0600) **خارج** مجلد الموقع:
        # ملف بجانب wp-config.php باسم .raad.<pid> كان يُقرأ من المتصفح نصًا بكلمة مرور القاعدة.
        local bak tmp blkf php ok=0
        bak=$(wp_config_backup "$orig" "$cfg") || { n_fail=$(( n_fail + 1 )); continue; }
        tmp=$(umask 077; mktemp "${TMPDIR:-/tmp}/raad-wpcfg.XXXXXX") || { n_fail=$(( n_fail + 1 )); continue; }
        blkf=$(umask 077; mktemp "${TMPDIR:-/tmp}/raad-wpblk.XXXXXX") || { rm -f "$tmp"; n_fail=$(( n_fail + 1 )); continue; }
        php=$(php_bin || true)
        if wp_block "$want_mods" > "$blkf" \
           && awk -v b="$RAAD_WP_BEGIN" -v e="$RAAD_WP_END" -f "$WP_BLOCK_AWK" "$blkf" "$orig" > "$tmp" 2>/dev/null \
           && [[ -s "$tmp" ]]; then
            if [[ -n "$php" ]] && ! "$php" -l "$tmp" >/dev/null 2>&1; then
                log_error "${dom}: wp-config.php بعد التعديل غير سليم صياغياً — لم يُكتب شيء"
            elif wp_config_write "$user" "$tmp" "$cfg" \
                 && wp_config_read "$user" "$cfg" "$blkf" && cmp -s "$tmp" "$blkf"; then
                ok=1
            else
                # كتابة ناقصة (حصة القرص ممتلئة مثلًا): المحتوى الأصلي يعود
                wp_config_write "$user" "$bak" "$cfg" || true
                log_error "${dom}: لم تكتمل كتابة wp-config.php — استُعيدت النسخة"
            fi
        fi
        rm -f "$tmp" "$blkf"
        if [[ $ok -eq 1 ]]; then n_done=$(( n_done + 1 )); else n_fail=$(( n_fail + 1 )); fi
    done < <(wp_sites)
    [[ -n "$orig" ]] && rm -f "$orig"

    local key="wp_config"
    if [[ "$n_sites" -eq 0 ]]; then
        item "$key" skipped 0 "لا مواقع ووردبريس في ${USERDATADOMAINS}"
        return 0
    fi
    if [[ "$n_need" -eq 0 ]]; then
        item "$key" ok 0 "DISALLOW_FILE_EDIT$([[ "$want_mods" == 1 ]] && echo ' و DISALLOW_FILE_MODS') معرَّف في كل المواقع (${n_sites})"
        return 0
    fi
    if [[ "$MODE" == report ]]; then
        item "$key" needs_change "$n_need" "يحتاج تعريف DISALLOW_FILE_EDIT$([[ "$want_mods" == 1 ]] && echo '/DISALLOW_FILE_MODS') في ${n_need} من ${n_sites} موقعاً: ${detail}"
        return 0
    fi
    if [[ "$n_fail" -gt 0 ]]; then
        item "$key" failed "$n_done" "طُبِّق على ${n_done} وفشل على ${n_fail} (غير قابل للكتابة أو صياغة غير سليمة — استُعيدت النسخة)"
        return 1
    fi
    item "$key" changed "$n_done" "عُرِّف في ${n_done} موقعاً: ${detail}"
}

# ── 3,4,5) بنود طبقة Nginx: إعداد في webserver.json ثم nginx_sync.sh apply ────
ws_get() {
    local key="$1" php; php=$(php_bin) || { echo unknown; return 0; }
    "$php" -r '
        $f = $argv[1]; $k = $argv[2];
        $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        if (!is_array($j) || !array_key_exists($k, $j)) { echo "unset"; exit; }
        echo $j[$k] === true ? "true" : ($j[$k] === false ? "false" : "other");
    ' "$WS_JSON" "$key" 2>/dev/null || echo unknown
}

ws_set() {
    local key="$1" val="$2" php; php=$(php_bin) || return 1
    track_file "$WS_JSON" || return 1
    mkdir -p "$(dirname "$WS_JSON")" || return 1
    "$php" -r '
        $f = $argv[1]; $k = $argv[2]; $v = $argv[3] === "true";
        $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : [];
        if (!is_array($j)) { fwrite(STDERR, "webserver.json ليس JSON صالحاً — لا تعديل\n"); exit(1); }
        $j[$k] = $v;
        $tmp = $f . ".raad." . getmypid();
        if (file_put_contents($tmp, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) { exit(1); }
        chmod($tmp, 0640);
        if (!rename($tmp, $f)) { @unlink($tmp); exit(1); }
    ' "$WS_JSON" "$key" "$val"
}

# بند Nginx واحد: المفتاح في webserver.json + القيمة المطلوبة + اسم البند في التقرير
nginx_item() {
    local key="$1" want="$2" label="$3" cur
    cur=$(ws_get "$key")
    # القيمة الافتراضية في المخطط هي ما يسري عند غياب المفتاح — نعتبر unset = ليس مضبوطاً صراحةً
    if [[ "$cur" == "$want" ]]; then
        item "$key" ok 0 "${label}: مضبوط على ${want} في webserver.json"
        return 0
    fi
    if [[ "$MODE" == report ]]; then
        item "$key" needs_change 1 "${label}: الحالي «${cur}» ← المطلوب «${want}» (يُكتب في webserver.json ثم يُعاد توليد إعداد Nginx)"
        return 0
    fi
    if ws_set "$key" "$want"; then
        item "$key" changed 1 "${label}: ${cur} ← ${want}"
        return 0
    fi
    item "$key" failed 0 "${label}: تعذّرت الكتابة في ${WS_JSON}"
    return 1
}

nginx_pattern_active() {
    [[ "$(cat "$PATTERN_FILE" 2>/dev/null || true)" == "nginx_apache" ]]
}

# ── 6) Apache وحده: مجلد include المدعوم من cPanel، ثم إعادة بناء httpd.conf ───
# نكتب حماية مكافئة لبنود Nginx في المسار الوحيد الذي يحترمه cPanel عبر التحديثات.
# **لا نكتب أبداً في httpd.conf ولا في /var/cpanel/userdata**: cPanel يُعيد توليدهما.
APACHE_CONF_NAME="raad-hardening.conf"

apache_block() {
    cat <<'APACHE'
# ══ Raad (رعد) — الحماية الأساسية (مولَّد، لا تعدّله يدوياً) ══
# cPanel يحترم هذا المجلد عبر التحديثات ويُدرِجه في vhost الدومين عند
# /scripts/rebuildhttpdconf — وهو الطريق المدعوم الوحيد. لا تكتب في httpd.conf.

# منع تنفيذ PHP داخل مجلد الرفع (الموضع الأشهر للأبواب الخلفية)
<Directory "~" "^.*/wp-content/(uploads|blogs\.dir)/">
    <FilesMatch "\.(?i:php[0-9]?|phtml|phps|phar|inc)$">
        Require all denied
    </FilesMatch>
</Directory>

# ملفات حساسة لا يطلبها زائر سليم أبداً
<FilesMatch "(?i:^wp-config\.php$|^\.user\.ini$|^readme\.html$|^license\.txt$|\.(sql|sql\.gz|bak|old|orig|save|swp|swo|log)$|~$)">
    Require all denied
</FilesMatch>
APACHE
}

# استعادة ملفات هذا البند وحده: restore_tracked_files تستعيد كل ما تتبّعته الجلسة،
# فكان فشل Apache يُرجع ملفات wp-config وwebserver.json لبنود نجحت قبله.
restore_tracked_from() {
    local from="$1" i entry bak f
    for (( i=${#RAAD_TRACKED_FILES[@]}-1; i>=from; i-- )); do
        entry="${RAAD_TRACKED_FILES[$i]}"; bak="${entry%%|*}"; f="${entry#*|}"
        if [[ -n "$bak" ]]; then
            restore_specific_backup "$bak" "$f" || log_error "فشل استعادة $f"
        else
            rm -f "$f"
        fi
    done
    RAAD_TRACKED_FILES=("${RAAD_TRACKED_FILES[@]:0:from}")
}

# بعد الاستعادة: httpd.conf بُني على ملفات أُزيلت الآن — نعيد بناءه كي يطابق القرص
apache_rollback() {
    restore_tracked_from "$1"
    if [[ -x "$EA_REBUILD" ]]; then
        "$EA_REBUILD" >&2 || log_error "فشل ${EA_REBUILD} بعد الاستعادة — راجع httpd.conf يدويًا"
    fi
}

do_apache_hardening() {
    local track_from=${#RAAD_TRACKED_FILES[@]}
    if nginx_pattern_active; then
        item apache_hardening skipped 0 "نمط Nginx أمام Apache مفعَّل — بنود التحصين تأتي من مولّد Nginx لا من Apache"
        return 0
    fi
    if [[ ! -d "$APACHE_USERDATA" ]]; then
        if [[ -d /var/cpanel/users ]] && [[ -z "$(ls -A /var/cpanel/users 2>/dev/null)" ]]; then
            item apache_hardening skipped 0 "لا حسابات cPanel بعد — لا مواقع لتحصينها (مجلد include يُنشأ مع أول حساب)"
        else
            item apache_hardening skipped 0 "مجلد include الخاص بـ cPanel غير موجود: ${APACHE_USERDATA} (ليس سيرفر EA4؟)"
        fi
        return 0
    fi
    local n_need=0 n_done=0 n_fail=0 detail="" dom user docroot cfg sub target
    local want; want=$(apache_block)

    while IFS=$'\t' read -r dom user docroot cfg; do
        [[ -n "${user:-}" && -n "${dom:-}" ]] || continue
        for sub in std ssl; do
            target="${APACHE_USERDATA}/${sub}/2_4/${user}/${dom}/${APACHE_CONF_NAME}"
            if [[ -f "$target" ]] && [[ "$(cat "$target")" == "$want" ]]; then
                continue
            fi
            n_need=$(( n_need + 1 ))
            detail="${detail}${detail:+، }${sub}/${dom}"
            [[ "$MODE" == report ]] && continue
            track_file "$target" || { n_fail=$(( n_fail + 1 )); continue; }
            if mkdir -p "$(dirname "$target")" && printf '%s\n' "$want" > "$target" && chmod 644 "$target"; then
                n_done=$(( n_done + 1 ))
            else
                n_fail=$(( n_fail + 1 ))
            fi
        done
    done < <(wp_sites)

    if [[ "$n_need" -eq 0 ]]; then
        item apache_hardening ok 0 "ملف include الخاص برعد موجود ومطابق لكل موقع (std و ssl)"
        return 0
    fi
    if [[ "$MODE" == report ]]; then
        item apache_hardening needs_change "$n_need" "سيُكتب ${n_need} ملف include في ${APACHE_USERDATA}/{std,ssl}/2_4/USER/DOMAIN/ ثم يُعاد بناء إعداد Apache عبر rebuildhttpdconf: ${detail}"
        return 0
    fi
    # إعادة البناء ثم اختبار الصياغة — أي فشل يستعيد كل ما كُتب
    if [[ -x "$EA_REBUILD" ]]; then
        if ! "$EA_REBUILD" >&2; then
            log_error "فشل ${EA_REBUILD} — استعادة ملفات include"
            apache_rollback "$track_from"
            item apache_hardening failed 0 "فشل إعادة بناء httpd.conf — تُرِك الإعداد كما كان"
            return 1
        fi
    else
        log_warn "${EA_REBUILD} غير موجود — ملفات include كُتبت ولن تسري حتى إعادة بناء httpd.conf"
        item apache_hardening failed "$n_done" "كُتب ${n_done} ملف include ولم يسرِ: ${EA_REBUILD} غير موجود"
        return 1
    fi
    local conftest_bin="${APACHE_CONFTEST%% *}"
    if [[ -n "$APACHE_CONFTEST" && -x "$conftest_bin" ]]; then
        # shellcheck disable=SC2086 # الأمر ووسيطه في متغيّر واحد عمدًا
        if ! $APACHE_CONFTEST >&2; then
            log_error "اختبار صياغة Apache فشل — استعادة ملفات include"
            apache_rollback "$track_from"
            item apache_hardening failed 0 "اختبار صياغة Apache فشل — تُرِك الإعداد كما كان"
            return 1
        fi
    elif [[ -n "$APACHE_CONFTEST" ]]; then
        log_warn "أداة اختبار صياغة Apache غير موجودة (${conftest_bin}) — تُخطّي configtest"
    fi
    # بلا reload لا يسري شيء: rebuildhttpdconf يكتب httpd.conf فقط
    # shellcheck disable=SC2086
    if ! $HTTPD_RELOAD >&2; then
        log_error "فشل إعادة تحميل Apache (${HTTPD_RELOAD}) — استعادة ملفات include"
        apache_rollback "$track_from"
        $HTTPD_RELOAD >&2 || true
        item apache_hardening failed 0 "فشل إعادة تحميل Apache — تُرِك الإعداد كما كان"
        return 1
    fi
    if [[ "$n_fail" -gt 0 ]]; then
        item apache_hardening failed "$n_done" "كُتب ${n_done} وفشل ${n_fail}"
        return 1
    fi
    item apache_hardening changed "$n_done" "كُتب ${n_done} ملف include وأُعيد تحميل Apache: ${detail}"
}

# ── التشغيل ───────────────────────────────────────────────────────────────────
if [[ "$MODE" == apply ]]; then
    require_root
fi

log_section "الحماية الأساسية — الوضع: ${MODE} · المستوى: ${LEVEL} · البنود: ${ITEMS[*]}"
printf 'MODE|%s|%s\n' "$MODE" "$LEVEL"

RC=0
has_item disable_functions      && { do_disable_functions      || RC=1; }
has_item wp_config              && { do_wp_config              || RC=1; }
has_item nginx_hardening        && { nginx_item wp_hardening true 'تحصين ووردبريس في طبقة Nginx' || RC=1; }
has_item block_xmlrpc           && { nginx_item block_xmlrpc true 'حظر xmlrpc.php' || RC=1; }
has_item block_user_enumeration && { nginx_item block_user_enumeration true 'منع تعداد المستخدمين' || RC=1; }

# إعادة توليد إعداد Nginx مرة واحدة بعد كل تغييرات الإعدادات — المولّد هو من يكتب
# ملفات /etc/nginx (MANAGED_FILES) ويقارنها بايتياً ويعمل reload عند الاختلاف.
NGINX_SYNCED=0
if [[ "$MODE" == apply ]] && (( CHANGES > 0 )); then
    if has_item nginx_hardening || has_item block_xmlrpc || has_item block_user_enumeration; then
        if nginx_pattern_active; then
            if [[ -x "$NGINX_SYNC" ]]; then
                if "$NGINX_SYNC" apply >&2; then
                    NGINX_SYNCED=1
                    item nginx_sync changed 1 "أُعيد توليد إعداد Nginx وتحميله (المولّد يكتب MANAGED_FILES ويقارنها بايتياً)"
                else
                    log_error "فشل nginx_sync.sh apply — استعادة الإعدادات"
                    restore_tracked_files
                    item nginx_sync failed 0 "فشل توليد إعداد Nginx — استُعيد webserver.json ولم يسرِ شيء"
                    RC=1
                fi
            else
                item nginx_sync failed 0 "nginx_sync.sh غير قابل للتنفيذ: ${NGINX_SYNC} — الإعداد محفوظ ولم يسرِ"
                RC=1
            fi
        else
            item nginx_sync skipped 0 "نمط Nginx أمام Apache غير مفعَّل — الإعداد محفوظ ويسري عند تفعيل النمط"
        fi
    fi
fi

has_item apache_hardening && { do_apache_hardening || RC=1; }

printf 'SUMMARY|changes=%s|ok=%s|skipped=%s|failed=%s|nginx_synced=%s\n' \
    "$CHANGES" "$OKS" "$SKIPS" "$FAILS" "$NGINX_SYNCED"

if [[ "$MODE" == report ]]; then
    if (( CHANGES > 0 )); then
        log_info "التقرير: ${CHANGES} بنداً يحتاج تغييراً · ${OKS} في مكانه أصلاً · ${SKIPS} غير منطبق"
    else
        log_info "التقرير: لا شيء يحتاج تغييراً — كل البنود المطلوبة في مكانها أصلاً"
    fi
else
    log_info "التطبيق: ${CHANGES} بنداً تغيّر · ${OKS} كان في مكانه أصلاً · ${FAILS} فشل"
    if (( CHANGES > 0 )); then
        log_warn "بعد أي إجراء أمني: فرّغ كاش Nginx ثم تحقق بطلب جديد — الملف المحذوف يظل يُخدَم من الكاش."
    fi
fi
exit "$RC"
