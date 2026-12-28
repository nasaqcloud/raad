#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/maintenance/self_update.sh — تحديث رعد وإعادة تثبيته والعودة عنه
#
#  الاستخدام: self_update.sh check                 المثبَّت والمنشور (لا تغيير)
#             self_update.sh update    [--force] [خيارات install.sh]
#             self_update.sh reinstall [--force] [خيارات install.sh]   ولو كان الإصدار نفسه
#             self_update.sh rollback              ملفات رعد كما كانت قبل آخر تحديث
#
#  قبل التحديث تُحفظ ملفات رعد في backups/self، وإن فشل المثبّت تعود تلقائيًا.
#  الإعدادات والقياسات (data و snapshots وconfig/*.json) لا تُمس، لا في التحديث ولا في العودة.
#
#  المثبّت يستبدل هذا الملف ويعيد تشغيل cpsrvd، فيعمل السكربت من نسخة منه، وحين يُطلب من
#  اللوحة يعمل في وحدة systemd مستقلة كي لا يتوقف في منتصفه مع cpsrvd.
#
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail

HOME_DIR="${RAAD_INSTALL_DIR:-/opt/raad}"
# من مكان التثبيت لا من مكان الملف: السكربت يعمل من نسخة في data/self-update
# shellcheck source=../lib/common.sh
source "$HOME_DIR/modules/lib/common.sh" || exit 1
WHM_DIR="${RAAD_WHM_DIR:-/usr/local/cpanel/whostmgr/docroot/cgi/raad}"
DEFAULT_URL="https://nasaqcloud.com/downloads/raad"
RUN_DIR="$HOME_DIR/data/self-update"
BACKUPS="$HOME_DIR/backups/self"
STATE="$HOME_DIR/data/self_update.json"
KEEP=3

say()  { echo "[✔] $*"; }
warn() { echo "[⚠] $*"; }
fail() { echo "[✘] $*" >&2; exit 1; }
usage() { echo "الاستخدام: self_update.sh check | update [--force] | reinstall [--force] | rollback" >&2; exit 2; }

INNER=0
[[ "${1:-}" == --inner ]] && { INNER=1; shift; }
ACTION="${1:-}"
[[ $# -gt 0 ]] && shift
case "$ACTION" in check|update|reinstall|rollback) ;; *) usage ;; esac
FORCE=0; INSTALL_ARGS=()
for a in "$@"; do
    case "$a" in
        --force) FORCE=1 ;;
        --db-setup|--no-db-setup|--ea-setup|--no-ea-setup) INSTALL_ARGS+=("$a") ;;
        *) echo "خيار غير معروف: $a" >&2; usage ;;
    esac
done
[[ -n "${RAAD_CLI_TEST:-}" ]] || require_root

base_url() {
    local u="${RAAD_DOWNLOAD_URL:-}"
    if [[ -z "$u" ]]; then
        # المفتاح نفسه الذي يقرؤه UpdateCheck.php: [update] url، وhttps فقط
        u=$(awk -F= '/^\[/ { on = ($0 ~ /^\[update\]/) } on && $1 ~ /^[ \t]*url[ \t]*$/ { gsub(/[ \t"\r]/, "", $2); print $2; exit }' "$HOME_DIR/config/plugin.conf" 2>/dev/null)
        [[ "$u" =~ ^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$ ]] || u="$DEFAULT_URL"
    fi
    echo "${u%/}"
}
version_of() { head -1 "$1" 2>/dev/null | tr -d ' \r\n'; }
older() { [[ "$1" != "$2" && "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -1)" == "$1" ]]; }

CURRENT=$(version_of "$HOME_DIR/VERSION")
[[ "$CURRENT" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "رعد غير مثبّت في ${HOME_DIR}"
URL=$(base_url)

latest() {
    local v
    v=$(curl -fsSL --retry 2 --max-time 30 "$URL/VERSION" 2>/dev/null | head -1 | tr -d ' \r\n')
    [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || return 1
    echo "$v"
}

if [[ "$ACTION" == check ]]; then
    L=$(latest) || fail "تعذّر الوصول إلى ${URL}/VERSION"
    echo "المثبَّت: ${CURRENT}"
    echo "المنشور: ${L}"
    [[ -f "$HOME_DIR/data/dev_build" ]] && echo "نسخة تطوير: التحديث يعيدها إلى المنشور ويمحو ما فيها"
    if older "$CURRENT" "$L"; then echo "للتحديث: raad update"; else echo "أنت على آخر إصدار. لإصلاح الملفات: raad reinstall"; fi
    exit 0
fi

# ── التشغيل من نسخة، وفي وحدة مستقلة إن لم تكن هناك طرفية ────────────────────
if [[ $INNER -eq 0 ]]; then
    mkdir -p "$RUN_DIR" && chmod 700 "$RUN_DIR" || fail "تعذّر إنشاء ${RUN_DIR}"
    COPY=$(mktemp "$RUN_DIR/run.XXXXXX") || fail "تعذّر إنشاء ملف مؤقت"
    cp "$0" "$COPY"
    CMD=(bash "$COPY" --inner "$ACTION")
    [[ $FORCE -eq 1 ]] && CMD+=(--force)
    CMD+=(${INSTALL_ARGS[@]+"${INSTALL_ARGS[@]}"})
    if [[ -t 1 ]] || ! command -v systemd-run >/dev/null 2>&1 || [[ ! -d /run/systemd/system ]]; then
        exec "${CMD[@]}"
    fi
    LOG="$COPY.log"; DONE="$COPY.rc"; : > "$LOG"
    UNIT="raad-self-update-${COPY##*.}"
    # shellcheck disable=SC2016
    systemd-run --quiet --collect --unit="$UNIT" \
        --setenv=RAAD_INSTALL_DIR="$HOME_DIR" --setenv=RAAD_WHM_DIR="$WHM_DIR" --setenv=RAAD_DOWNLOAD_URL="$URL" \
        --setenv=HOME=/root \
        /bin/bash -c 'log=$1 done=$2; shift 2; "$@" >>"$log" 2>&1 </dev/null; echo $? > "$done.tmp"; mv "$done.tmp" "$done"' _ "$LOG" "$DONE" "${CMD[@]}" \
        || { rm -f "$COPY" "$LOG"; fail "تعذّر بدء التحديث، ولم يتغيّر شيء"; }
    off=0
    for _ in $(seq 1 1800); do
        finished=0; [[ -f "$DONE" ]] && finished=1
        size=$(stat -c %s "$LOG" 2>/dev/null || echo "$off")
        if [[ $size -gt $off ]]; then tail -c +$(( off + 1 )) "$LOG" | head -c $(( size - off )); off=$size; fi
        [[ $finished -eq 1 ]] && break
        sleep 1
    done
    rc=$(cat "$DONE" 2>/dev/null || echo 1)
    cp "$LOG" "$RUN_DIR/last.log" 2>/dev/null
    rm -f "$COPY" "$LOG" "$DONE"
    exit "$rc"
fi
[[ "$0" == "$RUN_DIR"/run.* ]] && trap 'rm -f "$0"' EXIT

exec 9> "$RUN_DIR/lock"
flock -n 9 || fail "تحديث آخر يعمل الآن"

# <ok 0|1> <to>
result() {
    printf '{"at":"%s","action":"%s","from":"%s","to":"%s","ok":%s}\n' "$(date -Is)" "$ACTION" "$CURRENT" "$2" \
        "$([[ $1 -eq 1 ]] && echo true || echo false)" > "$STATE"
    chmod 600 "$STATE"
}

backup() {
    local tag="" out rel=()
    [[ -f "$HOME_DIR/data/dev_build" ]] && tag="-dev"
    mkdir -p "$BACKUPS" && chmod 700 "$HOME_DIR/backups" "$BACKUPS" || return 1
    out="$BACKUPS/raad-${CURRENT}${tag}-$(date +%Y%m%d%H%M%S).tar.gz"
    rel=("${HOME_DIR#/}")
    [[ -d "$WHM_DIR" ]] && rel+=("${WHM_DIR#/}")
    if ! tar -C / -czf "$out.tmp" --exclude="${HOME_DIR#/}/data" --exclude="${HOME_DIR#/}/snapshots" \
            --exclude="${HOME_DIR#/}/backups" "${rel[@]}"; then
        rm -f "$out.tmp"; return 1
    fi
    chmod 600 "$out.tmp" && mv "$out.tmp" "$out" || return 1
    find "$BACKUPS" -maxdepth 1 -name 'raad-*.tar.gz' -printf '%T@ %p\n' | sort -rn | tail -n +$(( KEEP + 1 )) | cut -d' ' -f2- | xargs -r rm -f --
    BACKUP="$out"
}

# <نسخة> — إعدادات المستخدم المكتوبة منذ النسخة تبقى كما هي الآن
restore() {
    local h="${HOME_DIR#/}" w="${WHM_DIR#/}" stage rc=0
    stage=$(mktemp -d "$RUN_DIR/restore.XXXXXX") || return 1
    # إلى مجلد مؤقت أولًا: نسخة تالفة تُكتشف قبل لمس أي ملف
    tar -C "$stage" -xzf "$1" --anchored \
        --exclude="$h/config/ui.json" --exclude="$h/config/cache_hosts.json" --exclude="$h/config/webserver.json" \
        --exclude="$h/templates/nginx/bot_protection.conf" || rc=1
    [[ $rc -eq 0 && -s "$stage/$h/VERSION" ]] || { rm -rf "$stage"; return 1; }
    cp -a --remove-destination "$stage/$h/." "$HOME_DIR/" || rc=1
    [[ ! -d "$stage/$w" ]] || cp -a --remove-destination "$stage/$w/." "$WHM_DIR/" || rc=1
    rm -rf "$stage"
    [[ $rc -eq 0 ]] || return 1
    if [[ "${1##*/}" == *-dev-* ]]; then echo restored > "$HOME_DIR/data/dev_build"; else rm -f "$HOME_DIR/data/dev_build"; fi
    command -v systemctl >/dev/null 2>&1 && systemctl try-restart raad-monitor.service >/dev/null 2>&1
    return 0
}

regen_nginx() {
    [[ "$(cat "$HOME_DIR/data/current_pattern" 2>/dev/null)" == nginx_apache ]] || return 0
    bash "$HOME_DIR/modules/webserver_composer/nginx_sync.sh" apply >/dev/null 2>&1 \
        || warn "تعذّر تحديث إعداد Nginx — الإعداد السابق ما زال يعمل (raad doctor)"
}

if [[ "$ACTION" == rollback ]]; then
    B=$(find "$BACKUPS" -maxdepth 1 -name 'raad-*.tar.gz' -printf '%T@ %p\n' 2>/dev/null | sort -rn | head -1 | cut -d' ' -f2-)
    [[ -n "$B" ]] || fail "لا توجد نسخة سابقة محفوظة"
    say "العودة إلى ${B##*/}"
    restore "$B" || { result 0 "$CURRENT"; fail "تعذّرت العودة من ${B}"; }
    rm -f "$B"      # العودة التالية تذهب إلى ما قبلها، لا إلى النسخة نفسها
    regen_nginx
    TO=$(version_of "$HOME_DIR/VERSION")
    result 1 "$TO"
    say "رعد الآن على الإصدار ${TO}. إعداداتك كما هي."
    exit 0
fi

LATEST=$(latest) || fail "تعذّر الوصول إلى ${URL} — لم يتغيّر شيء"
if [[ $FORCE -eq 0 ]]; then
    [[ -f "$HOME_DIR/data/dev_build" ]] \
        && fail "هذه نسخة تطوير فيها ما لم يُنشر بعد، وتحديثها من الموقع يمحوه. لم يتغيّر شيء. (للمتابعة رغم ذلك: --force)"
    older "$LATEST" "$CURRENT" \
        && fail "المنشور (${LATEST}) أقدم من المثبَّت (${CURRENT}) — لم يتغيّر شيء"
fi
if [[ "$ACTION" == update && "$LATEST" == "$CURRENT" && $FORCE -eq 0 ]]; then
    say "رعد على آخر إصدار (${CURRENT}). لإصلاح ملفاته: raad reinstall"
    exit 0
fi

say "المثبَّت ${CURRENT} — المنشور ${LATEST}"
BACKUP=""
backup || fail "تعذّر حفظ نسخة من رعد (المساحة؟) — لم يتغيّر شيء"
say "نسخة من الملفات الحالية: ${BACKUP}"

SH=$(mktemp)
if ! curl -fsSL --retry 3 --max-time 60 -o "$SH" "$URL/raad.sh"; then
    rm -f "$SH" "$BACKUP"
    fail "تعذّر تنزيل المثبّت — لم يتغيّر شيء"
fi
rc=0
RAAD_DOWNLOAD_URL="$URL" bash "$SH" ${INSTALL_ARGS[@]+"${INSTALL_ARGS[@]}"} 9>&- || rc=$?
rm -f "$SH"
TO=$(version_of "$HOME_DIR/VERSION")
if [[ $rc -ne 0 || "$TO" != "$LATEST" || ! -s "$WHM_DIR/index.php" ]]; then
    warn "لم يكتمل التثبيت — نعيد ملفات الإصدار ${CURRENT}"
    if restore "$BACKUP"; then
        rm -f "$BACKUP"
        regen_nginx
        result 0 "$CURRENT"
        fail "فشل التحديث، ورعد كما كان على ${CURRENT}"
    fi
    result 0 "$TO"
    fail "فشل التحديث وتعذّرت الإعادة. النسخة محفوظة في ${BACKUP}"
fi
result 1 "$TO"
if [[ "$TO" == "$CURRENT" ]]; then say "أُعيد تثبيت رعد ${TO}. إعداداتك كما هي."; else say "تحدّث رعد من ${CURRENT} إلى ${TO}. للعودة: raad update --rollback"; fi
