#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/maintenance/disk_cleanup.sh — تنظيف القرص الآمن
#
#  الاستخدام: disk_cleanup.sh journal|pkg_cache|rotated_logs|tmp|core_dumps|raad_snapshots
#
#  المعايير هنا هي نفسها في DiskReport.php بالضبط (تقدير الواجهة = ما يُحذف هنا):
#    journal         journalctl --vacuum-size=200M
#    pkg_cache       dnf/yum clean all
#    rotated_logs    *.gz|xz|bz2|zst أو لاحقة تاريخ/رقم، أقدم من 7 أيام: /var/log وأرشيف cPanel
#    tmp             /tmp و/var/tmp: ملفات لم تُقرأ ولم تُعدَّل منذ 10 أيام (عدا systemd-private-*)
#    core_dumps      /var/lib/systemd/coredump/*
#    raad_snapshots  ملفات ${RAAD_SNAPSHOTS_DIR} الأقدم من 30 يوماً
#
#  لا يتبع روابط رمزية، لا يعبر أنظمة ملفات (-xdev)، لا يلمس السجلات الحالية ولا /home.
#  رموز الخروج: 0 نجاح · 1 فشل · 2 وسائط غير صالحة
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

R="${RAAD_SYS_ROOT:-}"
[[ $# -eq 1 ]] || { echo "الاستخدام: disk_cleanup.sh journal|pkg_cache|rotated_logs|tmp|core_dumps|raad_snapshots" >&2; exit 2; }
TARGET="$1"
case "$TARGET" in
    journal|pkg_cache|rotated_logs|tmp|core_dumps|raad_snapshots) ;;
    *) echo "✘ هدف غير معروف: ${TARGET}" >&2; exit 2 ;;
esac
[[ -n "${RAAD_MAINT_TEST:-}" ]] || require_root

# del_found <find-args...> — يحذف ما تطابقه find (ملفات عادية فقط) ويطبع العدد والحجم
del_found() {
    # الحذف داخل find نفسه: unlinkat من واصف المجلد الذي فُحص. «rm بالمسار» بعد الفحص كان
    # يتيح لمستخدم أن يبدّل مجلده في /tmp برابط إلى /etc بين الخطوتين فيحذف root ملفات النظام.
    # -delete يعني -depth فلا يعمل معه -prune: الاستثناء بـ -not -path.
    local n=0 bytes=0 size
    while read -r size; do
        n=$((n + 1)); bytes=$((bytes + size))
    done < <(find "$@" -delete -printf '%s\n' 2>/dev/null)
    log_info "✔ حُذف ${n} ملف — $((bytes / 1048576)) MB"
}

existing() { local d; for d in "$@"; do [[ -d "$d" && ! -L "$d" ]] && printf '%s\0' "$d"; done; }

case "$TARGET" in
    journal)
        command -v journalctl >/dev/null || { log_error "journalctl غير متاح"; exit 1; }
        journalctl --vacuum-size=200M 2>&1 | tail -n 5 ;;
    pkg_cache)
        if command -v dnf >/dev/null; then dnf -q clean all 2>&1 | tail -n 3
        elif command -v yum >/dev/null; then yum -q clean all 2>&1 | tail -n 3
        else log_error "لا dnf ولا yum"; exit 1; fi
        log_info "✔ نُظّف كاش الحزم" ;;
    rotated_logs)
        mapfile -d '' dirs < <(existing "${R}/var/log" "${R}/usr/local/cpanel/logs/archive")
        [[ ${#dirs[@]} -gt 0 ]] || { log_info "لا مجلدات سجلات"; exit 0; }
        del_found "${dirs[@]}" -xdev -type f -mtime +7 \
            -regextype posix-extended -regex '.*(\.(gz|xz|bz2|zst)|[-.][0-9]{8}|\.[0-9]+)$' ;;
    tmp)
        mapfile -d '' dirs < <(existing "${R}/tmp" "${R}/var/tmp")
        [[ ${#dirs[@]} -gt 0 ]] || { log_info "لا مجلدات مؤقتة"; exit 0; }
        del_found "${dirs[@]}" -xdev -type f -atime +10 -mtime +10 -not -path '*/systemd-private-*/*' ;;
    core_dumps)
        mapfile -d '' dirs < <(existing "${R}/var/lib/systemd/coredump")
        [[ ${#dirs[@]} -gt 0 ]] || { log_info "لا تفريغات انهيار"; exit 0; }
        del_found "${dirs[@]}" -xdev -type f ;;
    raad_snapshots)
        mapfile -d '' dirs < <(existing "${RAAD_SNAPSHOTS_DIR}")
        [[ ${#dirs[@]} -gt 0 ]] || { log_info "لا نسخ"; exit 0; }
        del_found "${dirs[@]}" -xdev -type f -mtime +30 ;;
esac
exit 0
