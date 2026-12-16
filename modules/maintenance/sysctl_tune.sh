#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/maintenance/sysctl_tune.sh — ضبط النواة لسيرفر ويب، مع تراجع
#
#  الاستخدام:
#    sysctl_tune.sh apply key=value [key=value ...]   (المفاتيح من القائمة أدناه فقط)
#    sysctl_tune.sh revert
#
#  apply: يحفظ القيم الحالية لكل مفتاح في ${RAAD_SNAPSHOTS_DIR}/sysctl-before-<ts>.conf،
#  يكتب /etc/sysctl.d/90-raad.conf (القيم الجديدة + ما كان فيه من مفاتيح أخرى من رعد)، ويطبّق
#  كل مفتاح على حدة (فشل مفتاح في حاوية VPS لا يُسقط البقية).
#  revert: يعيد القيم من أقدم لقطة قبل أول تطبيق ويحذف 90-raad.conf.
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

R="${RAAD_SYS_ROOT:-}"
CONF="${R}/etc/sysctl.d/90-raad.conf"
SYSCTL_BIN="${RAAD_SYSCTL_BIN:-sysctl}"
SNAP_DIR="${RAAD_SNAPSHOTS_DIR}/sysctl"

# القائمة البيضاء وصيغة القيمة (يجب أن تطابق SysctlProfile::KEYS)
declare -A ALLOWED=(
    [net.core.somaxconn]='^[0-9]{1,7}$'
    [net.ipv4.tcp_max_syn_backlog]='^[0-9]{1,7}$'
    [net.core.netdev_max_backlog]='^[0-9]{1,7}$'
    [net.ipv4.tcp_fin_timeout]='^[0-9]{1,3}$'
    [net.ipv4.tcp_tw_reuse]='^[0-2]$'
    [net.ipv4.ip_local_port_range]='^[0-9]{4,5} [0-9]{4,5}$'
    [net.ipv4.tcp_slow_start_after_idle]='^[01]$'
    [net.ipv4.tcp_syncookies]='^[0-2]$'
    [net.ipv4.tcp_mtu_probing]='^[0-2]$'
    [net.core.default_qdisc]='^(fq|fq_codel|pfifo_fast)$'
    [net.ipv4.tcp_congestion_control]='^(bbr|cubic|reno)$'
    [vm.swappiness]='^[0-9]{1,3}$'
    [fs.file-max]='^[0-9]{1,10}$'
    [fs.inotify.max_user_watches]='^[0-9]{1,9}$'
)

usage() { echo "✘ ${1:-}" >&2; echo "الاستخدام: sysctl_tune.sh apply key=value... | revert" >&2; exit 2; }

ACTION="${1:-}"
declare -A SET=()
case "$ACTION" in
    apply)
        shift
        [[ $# -ge 1 && $# -le ${#ALLOWED[@]} ]] || usage "apply يحتاج key=value"
        for kv in "$@"; do
            k="${kv%%=*}"; v="${kv#*=}"
            [[ "$kv" == *=* && -n "${ALLOWED[$k]+x}" ]] || usage "مفتاح غير مسموح: ${k}"
            [[ "$v" =~ ${ALLOWED[$k]} ]] || usage "قيمة غير مقبولة لـ ${k}: ${v}"
            SET[$k]="$v"
        done ;;
    revert) [[ $# -eq 1 ]] || usage "revert لا يقبل وسائط" ;;
    *) usage "إجراء غير معروف: ${ACTION}" ;;
esac
[[ -n "${RAAD_MAINT_TEST:-}" ]] || require_root

cur() { cat "${R}/proc/sys/${1//.//}" 2>/dev/null | tr -s '[:space:]' ' ' | sed 's/ $//'; }
setkey() {
    if [[ -n "$R" ]]; then printf '%s\n' "$2" > "${R}/proc/sys/${1//.//}"   # جذر وهمي (اختبار)
    else "$SYSCTL_BIN" -q -w "$1=$2" >/dev/null 2>&1; fi
}

if [[ "$ACTION" == apply ]]; then
    mkdir -p "$SNAP_DIR" "$(dirname "$CONF")" && chmod 700 "$SNAP_DIR"
    snap="${SNAP_DIR}/sysctl-before-$(date +%Y%m%d-%H%M%S).conf"
    ( umask 077; for k in "${!SET[@]}"; do v=$(cur "$k"); [[ -n "$v" ]] && echo "${k} = ${v}"; done > "$snap" )
    log_info "القيم السابقة محفوظة: ${snap}"
    # يُحفظ ما في الملف من مفاتيح سابقة لرعد ولا تشملها هذه الدفعة
    declare -A KEEP=()
    if [[ -f "$CONF" ]]; then
        while IFS='=' read -r k v; do
            k="${k// /}"; v="$(echo "$v" | sed 's/^ *//;s/ *$//')"
            [[ -n "$k" && "$k" != \#* && -n "${ALLOWED[$k]+x}" && -z "${SET[$k]+x}" ]] && KEEP[$k]="$v"
        done < "$CONF"
    fi
    {
        echo "# Raad (رعد) — ضبط النواة لسيرفر ويب. أُنشئ $(date -Is)"
        echo "# للتراجع: WHM » Raad » الصيانة » sysctl » تراجع، أو: ${RAAD_INSTALL_DIR}/modules/maintenance/sysctl_tune.sh revert"
        for k in $(printf '%s\n' "${!KEEP[@]}" "${!SET[@]}" | sort -u); do
            echo "${k} = ${SET[$k]:-${KEEP[$k]}}"
        done
    } > "${CONF}.tmp" && mv -f "${CONF}.tmp" "$CONF" && chmod 644 "$CONF"
    ok=0; bad=0
    for k in $(printf '%s\n' "${!SET[@]}" | sort); do
        if setkey "$k" "${SET[$k]}" && [[ "$(cur "$k")" == "${SET[$k]}" ]]; then
            log_info "✔ ${k} = ${SET[$k]}"; ok=$((ok + 1))
        else
            log_warn "✘ ${k}: لم يقبله النظام (حاوية VPS أو نواة لا تدعمه) — يبقى $(cur "$k")"; bad=$((bad + 1))
        fi
    done
    log_info "طُبّق ${ok} وفشل ${bad}. الملف ${CONF#"$R"} يعيد تطبيقها بعد كل إقلاع."
    [[ $ok -gt 0 || $bad -eq 0 ]] || exit 1
    exit 0
fi

# revert: أقدم لقطة تمثل حالة ما قبل رعد لكل مفتاح (اللقطات اللاحقة قد تحمل قيم رعد نفسها)
declare -A ORIG=()
shopt -s nullglob
snaps=("${SNAP_DIR}"/sysctl-before-*.conf)
for (( i=${#snaps[@]}-1; i>=0; i-- )); do   # من الأحدث للأقدم: الأقدم يكتب أخيراً فيفوز
    while IFS='=' read -r k v; do
        k="${k// /}"; v="$(echo "$v" | sed 's/^ *//;s/ *$//')"
        [[ -n "${ALLOWED[$k]+x}" && "$v" =~ ${ALLOWED[$k]} ]] && ORIG[$k]="$v"
    done < "${snaps[$i]}"
done
if [[ ${#ORIG[@]} -eq 0 && ! -f "$CONF" ]]; then
    log_info "لا ضبط من رعد لإزالته"
    exit 0
fi
rm -f "$CONF"
for k in $(printf '%s\n' "${!ORIG[@]}" | sort); do
    if setkey "$k" "${ORIG[$k]}"; then log_info "↺ ${k} = ${ORIG[$k]}"; else log_warn "تعذّرت إعادة ${k}"; fi
done
mkdir -p "${SNAP_DIR}/reverted" && mv -f "${snaps[@]}" "${SNAP_DIR}/reverted/" 2>/dev/null || true
log_info "✔ أُزيل 90-raad.conf وأُعيدت القيم الأصلية"
exit 0
