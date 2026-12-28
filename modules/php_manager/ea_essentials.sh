#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/php_manager/ea_essentials.sh — إضافات Apache وPHP الأساسية (EasyApache 4)
#
#  الاستخدام: ea_essentials.sh plan  [wordpress|store|custom] [ext...]   عرض الناقص (لا تغيير)
#             ea_essentials.sh apply [wordpress|store|custom] [ext...]   تثبيته
#             ea_essentials.sh undo                                      إزالة ما أضافه رعد فقط
#             ea_essentials.sh installer     من install.sh: يعرض ويسأل. بلا طرفية لا يغيّر شيئاً
#
#  إضافة فقط: قبل التنفيذ تُحاكى العملية، وأي إزالة لحزمة توقفها. لا يتغيّر MPM ولا معالج PHP
#  ولا إصدار أي موقع، ولا يُشغَّل PHP-FPM.
#
#  رموز الخروج: 0 نجاح أو لا شيء · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=../lib/common.sh
source "$HERE/../lib/common.sh"

STATE="${RAAD_INSTALL_DIR:-/opt/raad}/data/ea_essentials.json"
DECLINED="${RAAD_INSTALL_DIR:-/opt/raad}/data/ea_essentials.declined"
EA4_CUSTOM="${RAAD_EA4_CUSTOM:-/etc/cpanel/ea4/profiles/custom}"
TTY_DEV="${RAAD_TTY:-/dev/tty}"

usage() { echo "الاستخدام: ea_essentials.sh plan|apply [wordpress|store|custom] [ext...] | undo | installer" >&2; exit 2; }
[[ $# -ge 1 ]] || usage
MODE="$1"; shift
case "$MODE" in
    plan|apply) ;;
    undo|installer) [[ $# -eq 0 ]] || usage ;;
    *) usage ;;
esac
[[ -n "${RAAD_CLI_TEST:-}" ]] || require_root

# رفضه المستخدم من قبل: التحديثات لا تعيد السؤال (raad php essentials يبقى متاحاً)
[[ "$MODE" == installer && -f "$DECLINED" ]] && exit 0

PHP=""
for p in /usr/local/cpanel/3rdparty/bin/php "$(command -v php 2>/dev/null || true)"; do
    [[ -n "$p" && -x "$p" ]] && { PHP="$p"; break; }
done
[[ -n "$PHP" ]] || { echo "لم يُعثر على PHP" >&2; exit 1; }

WORK=$(mktemp -d) || exit 1
trap 'rm -rf "$WORK"' EXIT

installed() { rpm -qa --qf '%{NAME}\n' 'ea-*' | sort -u; }

# أسماء الحزم في قسم من ملخص dnf («Removing:»…) — LC_ALL=C يثبّت النص
section_pkgs() {
    awk -v want="$1" '
        /^[A-Z][A-Za-z ]*:/ { on = (index($0, want) == 1); next }
        /^$|^Transaction Summary|^=/ { on = 0 }
        on && /^ [^ ]/ { print $1 }   # سطر الأسماء الطويلة ينكسر، والتتمة بمسافات أكثر' "$2"
}

# <رسالة الفشل>
apache_ok_or() {
    apache_configtest && return 0
    log_error "$1"
    return 1
}

write_profile() {
    local dir="${EA4_CUSTOM%/*}"
    [[ -d "$dir" ]] || return 0
    mkdir -p "$EA4_CUSTOM"
    if "$PHP" "$HERE/ea_essentials.php" profile "$WORK/profile.json"; then
        install -m 644 "$WORK/profile.json" "$EA4_CUSTOM/raad-essentials.json" \
            && log_info "حُفظ بروفايل «Raad essentials» — تجده في WHM ⇐ EasyApache 4"
    fi
}

# <ملف أسماء> — يرفض إن كانت الإزالة تجرّ حزمة ليست في الملف
remove_pkgs() {
    local pkgs extra
    mapfile -t pkgs < "$1"
    [[ ${#pkgs[@]} -gt 0 ]] || return 0
    LC_ALL=C dnf --assumeno --setopt=clean_requirements_on_remove=0 remove "${pkgs[@]}" > "$WORK/rm-sim" 2>&1 || true
    extra=$({ section_pkgs "Removing" "$WORK/rm-sim"; section_pkgs "Removing dependent" "$WORK/rm-sim"; } | sort -u | grep -vxF -f "$1" || true)
    if [[ -n "$extra" ]]; then
        log_error "إضافات أخرى تعتمد عليها، فلم يُحذف شيء: $(tr '\n' ' ' <<< "$extra")"
        return 1
    fi
    dnf -y --setopt=clean_requirements_on_remove=0 remove "${pkgs[@]}"
}

apply() {
    local pkgs removed v ext miss
    mapfile -t pkgs < "$WORK/pkgs"
    exec 9> "${RAAD_INSTALL_DIR:-/opt/raad}/data/.ea-essentials.lock"
    flock -n 9 || { log_error "عملية أخرى تثبّت الإضافات الآن"; return 1; }

    apache_ok_or "إعداد Apache فيه خطأ قبل أن نبدأ. أصلحه أولًا (httpd -t)، ولم يتغيّر شيء." || return 1

    log_section "تثبيت ${#pkgs[@]} حزمة ناقصة"
    LC_ALL=C dnf --assumeno install "${pkgs[@]}" > "$WORK/sim" 2>&1 || true
    if ! grep -q '^Transaction Summary' "$WORK/sim"; then
        tail -5 "$WORK/sim" >&2
        log_error "تعذّر حساب التثبيت، ولم يتغيّر شيء"
        return 1
    fi
    removed=$(section_pkgs "Removing" "$WORK/sim" | sort -u | tr '\n' ' ')
    if [[ -n "${removed// /}" ]]; then
        log_error "التثبيت سيزيل حزمًا موجودة (${removed}) — توقفنا ولم يتغيّر شيء"
        return 1
    fi
    if section_pkgs "Upgrading" "$WORK/sim" | grep -q .; then
        log_warn "يشمل هذا تحديث حزم PHP أو Apache المثبّتة إلى آخر إصدار فرعي في المستودع"
    fi
    grep -E '^(Total download size|Install |Upgrade )' "$WORK/sim" || true

    installed > "$WORK/before"
    dnf -y install "${pkgs[@]}" || { log_error "فشل التثبيت"; record; return 1; }
    record

    # أدوات cPanel (universal-hooks) تعيد بناء httpd.conf وتشغيل Apache بعد كل حزمة ea-*
    if ! apache_ok_or "إعداد Apache لم يعد سليمًا — تُزال الحزم التي أُضيفت الآن"; then
        if remove_pkgs "$WORK/new" && apache_configtest; then
            forget "$WORK/new"
            apache_restart || true
            log_warn "عاد السيرفر كما كان"
        else
            log_error "تعذّرت الإعادة التلقائية. راجع: httpd -t"
        fi
        return 1
    fi
    [[ -d /etc/dnf/universal-hooks ]] || apachectl graceful >/dev/null 2>&1 || true

    miss=0
    for v in $(sed -nE 's/^ea-php([0-9]{2})-php-.*/\1/p' "$WORK/pkgs" | sort -u); do
        rpm -qa --qf '%{NAME}\n' "ea-php${v}-php-*" > "$WORK/now"
        while read -r ext; do
            grep -qx "$ext" "$WORK/now" || { log_warn "لم تُثبَّت: ${ext}"; miss=1; }
        done < <(grep "^ea-php${v}-php-" "$WORK/pkgs")
        # خطأ تحميل إضافة يظهر هنا قبل أن يراه زائر
        if "/opt/cpanel/ea-php${v}/root/usr/bin/php" -v 2>&1 | grep -qi 'warning'; then
            log_warn "PHP ${v:0:1}.${v:1} يعرض تحذيرًا عند البدء: ea-php${v} -v"
            miss=1
        fi
    done
    write_profile
    rm -f "$DECLINED"
    if [[ $miss -eq 0 ]]; then log_info "✔ اكتمل. للتراجع: raad php essentials --undo"; fi
    return $miss
}

# ما أُضيف فعلًا (مع التبعيات) = بعد − قبل؛ يُدمج مع ما سبق كي يعيد «تراجع» كل ما أضافه رعد
record() {
    comm -13 "$WORK/before" <(installed) > "$WORK/new"
    [[ -s "$WORK/new" ]] || return 0
    state_php 'foreach ($new as $p) { $s["added"][] = $p; } $s["at"] = date("c"); $s["profile"] = $argv[3];' "$WORK/new" "$PROFILE"
}
forget() { state_php '$s["added"] = array_diff($s["added"], $new);' "$1" ""; }
# <كود> <ملف أسماء> <profile>
state_php() {
    mkdir -p "$(dirname "$STATE")"
    "$PHP" -r '
        $s = json_decode((string) @file_get_contents($argv[1]), true);
        $s = is_array($s) ? $s : []; $s["added"] = is_array($s["added"] ?? null) ? $s["added"] : [];
        $new = array_filter(array_map("trim", file($argv[2]) ?: []));
        '"$1"'
        $s["added"] = array_values(array_unique($s["added"]));
        file_put_contents($argv[1], json_encode($s)); chmod($argv[1], 0600);' -- "$STATE" "$2" "$3"
}

undo() {
    [[ -f "$STATE" ]] || { echo "لا إضافات ثبّتها رعد للتراجع عنها"; return 0; }
    installed > "$WORK/now"
    "$PHP" -r '$s = json_decode((string) file_get_contents($argv[1]), true); foreach (($s["added"] ?? []) as $p) { if (preg_match("/^ea-[a-z0-9._+-]+$/i", (string) $p)) { echo $p, "\n"; } }' -- "$STATE" \
        | sort -u | comm -12 - "$WORK/now" > "$WORK/mine"
    if [[ ! -s "$WORK/mine" ]]; then
        rm -f "$STATE"
        echo "لا إضافات ثبّتها رعد للتراجع عنها"
        return 0
    fi
    log_section "إزالة $(wc -l < "$WORK/mine") حزمة أضافها رعد"
    remove_pkgs "$WORK/mine" || return 1
    rm -f "$STATE"
    apache_ok_or "إعداد Apache فيه خطأ بعد الإزالة. راجع: httpd -t" || return 1
    write_profile
    log_info "✔ أُزيلت الإضافات التي ثبّتها رعد فقط"
}

if [[ "$MODE" == undo ]]; then undo; exit; fi

PROFILE="${1:-wordpress}"
rc=0
timeout 200 "$PHP" "$HERE/ea_essentials.php" plan "$WORK/pkgs" "$@" > "$WORK/plan" || rc=$?
case "$rc" in
    0) ;;
    3) [[ "$MODE" == installer ]] || { cat "$WORK/plan"; echo; echo "✔ كل الإضافات الأساسية مثبّتة"; }
       exit 0 ;;
    4) [[ "$MODE" == installer ]] && exit 0
       cat "$WORK/plan" >&2; exit 1 ;;
    2) usage ;;
    *) echo "تعذّر فحص الإضافات الأساسية" >&2; exit 1 ;;
esac
echo "إضافات Apache وPHP الأساسية (+ = ناقصة):"
cat "$WORK/plan"
echo

case "$MODE" in
    plan)  echo "لم يتغير شيء. للتثبيت: raad php essentials${1:+ $*} --yes"; exit 0 ;;
    apply) apply; exit ;;
esac

# installer: سؤال على الطرفية فقط (curl | bash يشغل stdin بالسكربت نفسه)
LATER="لم يتغير شيء. لتثبيتها متى شئت: raad php essentials --yes"
if [[ ! -t 1 && -z "${RAAD_TTY:-}" ]] || ! ( : < "$TTY_DEV" ) 2>/dev/null; then
    echo "$LATER"; exit 0
fi
printf 'تثبيت الناقص الآن؟ إضافة فقط بلا حذف، ويعيد cPanel تشغيل Apache مرة. [y/N] '
ans=""
read -r -t 120 ans < "$TTY_DEV" || { echo; echo "$LATER"; exit 0; }
case "$ans" in
    y|Y|yes|YES|Yes|نعم) apply ;;
    *) mkdir -p "$(dirname "$DECLINED")" && : > "$DECLINED"; echo "$LATER" ;;
esac
