#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tools/build_barq_addon.sh — بناء حزمة إضافة برق (Barq) التي يثبّتها
#  modules/cache_manager/barq_addon.sh
#
#    bash tools/build_barq_addon.sh [--engine <barq/engine>] [--version <v>] [--out <dir>]
#
#  المخرجات في <out> (افتراضيًا dist/):
#    barq-addon-<v>.tar.gz و barq-addon-latest.tar.gz (نسخة منه) + ملف .sha256 لكلٍّ
#  المحتوى: barq-addon/VERSION و barq-addon/modules/barq/{*.sh,bin/barq-engine}
#  الثنائي Go ثابت (CGO_ENABLED=0) لـ linux/amd64، والأرشيف قابل لإعادة الإنتاج بايتيًا.
#  الرفع إلى nasaqcloud.com/downloads/barq/ خطوة منفصلة لا يفعلها هذا السكربت.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENGINE="${BARQ_ENGINE_SRC:-$HOME/code/projects/barq/code/engine}"
VERSION=""
OUT="$REPO/dist"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --engine)  ENGINE="${2:?}"; shift 2 ;;
        --version) VERSION="${2:?}"; shift 2 ;;
        --out)     OUT="${2:?}"; shift 2 ;;
        *) echo "خيار غير معروف: $1" >&2; exit 2 ;;
    esac
done

die() { echo "build_barq_addon: $*" >&2; exit 1; }
[[ -f "$ENGINE/go.mod" ]] || die "مصدر المحرك غير موجود: $ENGINE (مرّر --engine)"
[[ -f "$REPO/modules/barq/barq_ctl.sh" ]] || die "modules/barq غير موجود في $REPO"
command -v go >/dev/null || die "Go غير مثبَّت"

if [[ -z "$VERSION" ]]; then
    VERSION=$(git -C "$ENGINE" describe --tags --always --dirty 2>/dev/null || echo dev)
fi
[[ "$VERSION" =~ ^[0-9A-Za-z.+-]+$ ]] || die "إصدار غير صالح: $VERSION"

STAGE=$(mktemp -d "${TMPDIR:-/tmp}/barq-addon-build.XXXXXX")
trap 'rm -rf "$STAGE"' EXIT
DEST="$STAGE/barq-addon/modules/barq"
mkdir -p "$DEST/bin"

echo "▶ بناء barq-engine ${VERSION} (linux/amd64)"
( cd "$ENGINE" && CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath \
    -ldflags "-s -w -buildid= -X barq/engine/internal/api.Version=${VERSION}" \
    -o "$DEST/bin/barq-engine" ./cmd/barq )

cp "$REPO"/modules/barq/*.sh "$DEST/"
printf '%s\n' "$VERSION" > "$STAGE/barq-addon/VERSION"
find "$STAGE/barq-addon" -type d -exec chmod 0755 {} +
find "$STAGE/barq-addon" -type f -exec chmod 0644 {} +
chmod 0755 "$DEST"/*.sh "$DEST/bin/barq-engine"

mkdir -p "$OUT"
PKG="$OUT/barq-addon-${VERSION}.tar.gz"
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime='2026-01-01 00:00:00Z' \
    -C "$STAGE" -cf - barq-addon | gzip -n -9 > "$PKG"
cp "$PKG" "$OUT/barq-addon-latest.tar.gz"
( cd "$OUT" && sha256sum "barq-addon-${VERSION}.tar.gz" > "barq-addon-${VERSION}.tar.gz.sha256" \
             && sha256sum "barq-addon-latest.tar.gz" > "barq-addon-latest.tar.gz.sha256" )
printf '%s\n' "$VERSION" > "$OUT/barq-VERSION"

echo "✔ $(du -h "$PKG" | cut -f1)  $PKG"
cat "$OUT/barq-addon-${VERSION}.tar.gz.sha256"
