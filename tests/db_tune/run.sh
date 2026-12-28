#!/usr/bin/env bash
# tests/db_tune/run.sh — db_tune.sh والإعداد الأول على خوادم حقيقية داخل Docker، مع إعادة تشغيل فعلية.
#   tests/db_tune/run.sh [صورة…]      الافتراضي: mariadb:10.6 mariadb:10.11 mariadb:11.4 mysql:8.0
# يحاكي ترتيب cPanel: ‏!includedir قبل [mysqld] في my.cnf، فتُقرأ قيمة cPanel بعد ملف رعد.
# تُبنى فوق كل صورة طبقة فيها PHP وlogrotate (الشبكة للبناء الأول فقط). إن فشل البناء تُستعمل الصورة
# الأصلية وتُتخطى فحوص الإعداد الأول بإعلان صريح.
# كل حاوية بلا شبكة وبلا منافذ وتُحذف بعد الاختبار. لكل صورة خمس حاويات (الضبط، والإعداد الأول، وتنظيف ووردبريس، وعيّنة الاستعلامات، والمتابعة التلقائية)، وأربع
# حاويات في الوقت نفسه (JOBS=…) كي لا يُثقل القرص.
set -uo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
IMAGES=("$@"); [[ ${#IMAGES[@]} -gt 0 ]] || IMAGES=(mariadb:10.6 mariadb:10.11 mariadb:11.4 mysql:8.0)
JOBS="${JOBS:-4}"; PARTS="${PARTS:-tune setup wp sample watch}"
OUT=$(mktemp -d); LBL="raad-dbtest-run=$$"
# عند القطع في المنتصف: لا تبقى حاويات هذا التشغيل (بعلامته وحدها)
cleanup() { docker ps -q --filter "label=$LBL" | xargs -r docker kill >/dev/null 2>&1; rm -rf "$OUT"; }
trap cleanup EXIT; trap 'exit 130' INT TERM

for img in "${IMAGES[@]}"; do
    timeout 300 docker build -q --build-arg BASE="$img" -t "raad-dbtest:${img//[:\/]/-}" "$REPO/tests/db_tune" >/dev/null 2>&1 &
done
wait
for img in "${IMAGES[@]}"; do
    t="raad-dbtest:${img//[:\/]/-}"
    docker image inspect "$t" >/dev/null 2>&1 || t="$img"
    for part in $PARTS; do
        while (( $(jobs -rp | wc -l) >= JOBS )); do wait -n || true; done
        timeout 170 docker run --rm --label "$LBL" --network none --memory 900m --entrypoint bash \
            -v "$REPO/modules:/opt/raad/modules:ro" -v "$REPO/tests/db_tune/inside.sh:/inside.sh:ro" \
            -v "$REPO/dashboard:/opt/raad/dashboard:ro" \
            -v "$REPO/data/schema.sql:/opt/raad/data/schema.sql:ro" \
            -v "$REPO/lang:/opt/raad/lang:ro" "$t" /inside.sh "$part" > "$OUT/${img//[:\/]/_}.$part" 2>&1 &
    done
done
wait
rc=0
for img in "${IMAGES[@]}"; do
    for part in $PARTS; do
        f="$OUT/${img//[:\/]/_}.$part"
        echo "== ${img} (${part}): $(grep -c '^PASS' "$f") ناجح · $(grep -c '^FAIL' "$f") فاشل"
        grep '^SKIP' "$f"
        grep -q '^DONE' "$f" || { rc=1; echo "لم يكتمل:"; tail -20 "$f"; }
        grep -A12 '^FAIL' "$f" && rc=1
    done
done
exit $rc
