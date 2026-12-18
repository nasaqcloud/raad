#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  Raad (رعد) — raad.sh — المثبّت السريع
#
#    curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash
#    curl -sSL https://nasaqcloud.com/downloads/raad/raad.sh | bash -s -- --uninstall
#
#  يُنزّل raad-latest.tar.gz وبصمته، ويرفض المتابعة إن لم تتطابق البصمة، ثم يشغّل
#  install.sh من النسخة المُنزّلة. لا يغيّر شيئًا قبل اجتياز كل الفحوص.
#  RAAD_DOWNLOAD_URL يغيّر مصدر التنزيل (مرآة خاصة).
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

URL="${RAAD_DOWNLOAD_URL:-https://nasaqcloud.com/downloads/raad}"
TARBALL="raad-latest.tar.gz"

RED='\033[0;31m'; GREEN='\033[0;32m'; NC='\033[0m'
say() { echo -e "${GREEN}[✔]${NC} $*"; }
die() { echo -e "${RED}[✘]${NC} $*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "شغّل المثبّت بصلاحيات root"

# الإزالة لا تحتاج تنزيلًا: الأداة موجودة داخل التثبيت نفسه
for a in "$@"; do
    if [[ "$a" == "--uninstall" ]]; then
        [[ -f /opt/raad/uninstall.sh ]] || die "رعد غير مثبت (/opt/raad/uninstall.sh غير موجود)"
        args=()
        for b in "$@"; do [[ "$b" == "--uninstall" ]] || args+=("$b"); done
        exec bash /opt/raad/uninstall.sh ${args[@]+"${args[@]}"}
    fi
done

[[ -x /usr/local/cpanel/bin/register_appconfig ]] || die "هذا السيرفر بلا cPanel/WHM — رعد إضافة WHM فقط"
if [[ -r /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    case "${VERSION_ID%%.*}" in
        8|9|10) ;;
        *) die "نظام غير مدعوم: ${PRETTY_NAME:-?} — المدعوم AlmaLinux/Rocky/CloudLinux 8 أو 9 أو 10" ;;
    esac
fi
for c in curl tar sha256sum; do
    command -v "$c" >/dev/null 2>&1 || die "الأمر ${c} غير موجود"
done

WORK=$(mktemp -d /tmp/raad-install.XXXXXX)
trap 'rm -rf "$WORK"' EXIT

say "تنزيل رعد من ${URL} ..."
curl -fsSL --retry 3 -o "${WORK}/${TARBALL}" "${URL}/${TARBALL}" || die "تعذّر تنزيل ${URL}/${TARBALL}"
curl -fsSL --retry 3 -o "${WORK}/${TARBALL}.sha256" "${URL}/${TARBALL}.sha256" || die "تعذّر تنزيل ملف البصمة"
( cd "$WORK" && sha256sum -c "${TARBALL}.sha256" >/dev/null 2>&1 ) \
    || die "بصمة SHA-256 لا تطابق الملف المُنزّل — توقف التثبيت ولم يتغير شيء"
say "البصمة مطابقة"

tar xzf "${WORK}/${TARBALL}" -C "$WORK"
[[ -f "${WORK}/raad/install.sh" ]] || die "الحزمة لا تحتوي raad/install.sh"
bash "${WORK}/raad/install.sh" "$@"
