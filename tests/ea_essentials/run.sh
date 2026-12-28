#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/ea_essentials/run.sh — على AlmaLinux 9 بحزم EasyApache 4 الحقيقية من cPanel:
#    الإضافات الأساسية (عرض، تثبيت، تراجع، رفض الحذف)، وتثبيت PHP، وتحديث رعد وإعادة تثبيته والعودة
#
#  يحتاج Docker والإنترنت. KEEP=1 يُبقي الحاوية للفحص
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/../.." && pwd)"
IMG=raad-ea-test; BASE="raad-ea-test-$$"
docker build -q -t "$IMG" "$HERE" >/dev/null || exit 1
[[ -n "${KEEP:-}" ]] || trap 'docker rm -f "$BASE-ea" "$BASE-update" >/dev/null 2>&1' EXIT

part() { # جزآن مستقلان، كل واحد في حاويته
    local name="$BASE-$1"
    docker run -d --name "$name" --privileged --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw --tmpfs /run \
        -v "$REPO:/src:ro" "$IMG" >/dev/null || return 1
    for _ in $(seq 1 40); do [[ "$(docker exec "$name" systemctl is-system-running 2>/dev/null)" =~ ^(running|degraded)$ ]] && break; sleep 0.5; done
    docker exec "$name" bash /src/tests/ea_essentials/inside.sh "$1"
}
LOGS=$(mktemp -d); rc=0
part ea > "$LOGS/ea" 2>&1 & A=$!
part update > "$LOGS/update" 2>&1 & B=$!
wait "$A" || rc=1
wait "$B" || rc=1
cat "$LOGS/ea" "$LOGS/update"; rm -rf "$LOGS"
exit $rc
