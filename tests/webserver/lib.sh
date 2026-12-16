#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  tests/webserver/lib.sh — أدوات مشتركة لاختبارات Docker (run.sh و migrate.sh)
#
#  يُستدعى بـ source. لا يُشغَّل مباشرة.
#
#  ⚠ قاعدة أمان هذا المستودع: لا mount ولا unshare ولا chroot لأي مسار حقيقي،
#  ولا rm -rf لمسار من متغيّر. الحاويات مسموحة، والمستودع يُضَم للقراءة فقط (:ro).
#  كل ما يُحذف هنا مسار ثابت تحت مجلد العمل المؤقت الذي أنشأه mktemp -d.
# ══════════════════════════════════════════════════════════════════════════════

# متغيّرات تُستخدم من السكربتات المستدعية لهذه المكتبة
# shellcheck disable=SC2034
PASS=0; FAIL=0; SKIP=0
RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'; BOLD='\033[1m'

pass()    { echo -e "  ${GREEN}✔${NC} $*"; PASS=$((PASS+1)); }
fail()    { echo -e "  ${RED}✘${NC} $*"; FAIL=$((FAIL+1)); }
skip()    { echo -e "  ${YELLOW}⟳ SKIP${NC} $*"; SKIP=$((SKIP+1)); }
section() { echo -e "\n${BOLD}══ $* ══${NC}"; }

# must <الاسم> <شرط>
# لتهيئة لا معنى لما بعدها: إن فشلت نتوقف فورًا بدل أن تنهار عشرات الفحوص التالية تِباعًا
# فتبدو كأنها أخطاء في المنتج. rc=137 مثلًا = قتل لنقص الذاكرة (حاويات أخرى تشغل الجهاز).
must() {
    if eval "$2"; then
        pass "$1"
        return 0
    fi
    fail "$1"
    [[ -n "${LAST_OUT:-}" ]] && echo "$LAST_OUT" | tail -15 | sed 's/^/        /'
    echo ""
    echo -e "  ${RED}✘ فشلت التهيئة — أُوقف السويت هنا${NC}"
    echo "    ما بعد هذه الخطوة يعتمد عليها، فتشغيله يعطي فشلًا متسلسلًا مُضلِّلًا."
    echo "    الأسباب الشائعة (ليست خللًا في المنتج):"
    echo "      · نقص ذاكرة — رمز 137 يعني قتل العملية. الذاكرة المتاحة الآن:"
    echo "        $(free -m 2>/dev/null | awk '/^Mem:/{print $7" MB من "$2" MB"}')"
    echo "        أوقف الحاويات غير اللازمة: docker ps ثم docker stop <name>"
    echo "      · خادم Docker متوقف أو بلا مساحة: docker info · docker system df"
    summary
    exit 1
}

# check <الاسم> <شرط>
check() {
    if eval "$2"; then
        pass "$1"
    else
        fail "$1"
        [[ -n "${LAST_OUT:-}" ]] && echo "$LAST_OUT" | head -12 | sed 's/^/        /'
    fi
}

summary() {
    echo ""
    echo -e "${BOLD}══════════════════════════════════════════${NC}"
    echo -e "${GREEN}✔ PASS: ${PASS}${NC} | ${RED}✘ FAIL: ${FAIL}${NC} | ${YELLOW}⟳ SKIP: ${SKIP}${NC}"
    echo -e "${BOLD}══════════════════════════════════════════${NC}"
    if [[ $FAIL -eq 0 ]]; then
        echo -e "${GREEN}✔ جميع الاختبارات نجحت${NC}"
    else
        echo -e "${RED}✘ يوجد ${FAIL} اختبار فاشل — راجع الأخطاء أعلاه${NC}"
    fi
}

# ── بوابة Docker ───────────────────────────────────────────────────────────────
# الإصدارات السابقة من هذين الاختبارين كانت تطبع «فشل تشغيل الحاويات» و«0/18»
# عندما يكون Docker متوقفاً فقط — فشل زائف أهدر وقتاً في الاستعادة. الآن:
# رسالة عربية واضحة، عدّاد SKIP، وخروج 0.
docker_available() {
    command -v docker >/dev/null 2>&1 || return 1
    docker info >/dev/null 2>&1
}

require_docker_or_skip() {
    if docker_available; then
        return 0
    fi
    echo ""
    echo -e "${YELLOW}⟳ تُخطّى اختبارات Docker: خادم Docker غير متاح.${NC}"
    if command -v docker >/dev/null 2>&1; then
        echo "   الأمر docker موجود لكن 'docker info' فشل — الخدمة متوقفة أو لا صلاحية."
        echo "   شغّلها بـ:  sudo service docker start    (أو: sudo systemctl start docker)"
        echo "   وللصلاحية:  sudo usermod -aG docker \"\$USER\"  ثم أعد تسجيل الدخول."
    else
        echo "   الأمر docker غير مثبت على هذه الآلة."
    fi
    echo "   هذا تخطٍّ صريح لا فشل: الاختبارات تحتاج Apache وNginx حقيقيين."
    echo ""
    skip "كل اختبارات Docker (خادم Docker غير متاح)"
    summary
    exit 0
}

# ── نسخة واحدة في كل مرة ───────────────────────────────────────────────────────
# كلا الاختبارين يملك أسماء حاويات ثابتة (raad-test-*). تشغيل نسختين معًا يجعل
# كل واحدة تحذف حاويات الأخرى، فتظهر أعطال زائفة مبهمة
# («OCI runtime exec failed … /proc/<pid>/ns/ipc») يصعب ربطها بالسبب.
require_single_instance() {
    local lock="${TMPDIR:-/tmp}/raad-webserver-tests.lock"
    exec 8>"$lock" || return 0
    if ! flock -n 8; then
        echo ""
        echo -e "${YELLOW}⟳ نسخة أخرى من اختبارات الويب سيرفر تعمل الآن.${NC}"
        echo "   الاختبارَان يشتركان في أسماء حاويات ثابتة، فلا يجوز تشغيلهما معًا."
        echo "   انتظر انتهاء النسخة الجارية ثم أعد المحاولة."
        echo ""
        skip "كل اختبارات Docker (نسخة أخرى قيد التشغيل)"
        summary
        exit 0
    fi
}

# docker compose (الإضافة الحديثة) أو docker-compose (القديم)
detect_compose() {
    if docker compose version >/dev/null 2>&1; then
        COMPOSE=(docker compose)
    elif command -v docker-compose >/dev/null 2>&1; then
        COMPOSE=(docker-compose)
    else
        return 1
    fi
}

# ── الشهادات (بشكل cPanel: ملف combined = شهادة + مفتاح) ──────────────────────
# cPanel EA4 يكتب /var/cpanel/ssl/apache_tls/<domain>/combined فيه المفتاح
# والشهادة والسلسلة في ملف واحد — وهذا ما يقرؤه المولّد.
make_certs() {
    local dir="$1" d
    mkdir -p "$dir"
    for d in "${@:2}"; do
        mkdir -p "$dir/$d"
        openssl req -x509 -newkey rsa:2048 -nodes -days 3 \
            -subj "/CN=$d" -addext "subjectAltName=DNS:$d,DNS:www.$d,DNS:shared-cert.test" \
            -keyout "$dir/$d/key.pem" -out "$dir/$d/cert.pem" >/dev/null 2>&1
        cat "$dir/$d/key.pem" "$dir/$d/cert.pem" > "$dir/$d/combined"
        chmod 644 "$dir/$d/combined"
        rm -f "$dir/$d/key.pem" "$dir/$d/cert.pem"
    done
    # شهادة اسم السيرفر (الخادم الافتراضي لـ HTTPS) — cPanel: /var/cpanel/ssl/cpanel/mycpanel.pem
    mkdir -p "$dir/hostname"
    openssl req -x509 -newkey rsa:2048 -nodes -days 3 -subj "/CN=server.test" \
        -keyout "$dir/hostname/k.pem" -out "$dir/hostname/c.pem" >/dev/null 2>&1
    cat "$dir/hostname/k.pem" "$dir/hostname/c.pem" > "$dir/hostname/mycpanel.pem"
    chmod 644 "$dir/hostname/mycpanel.pem"
    rm -f "$dir/hostname/k.pem" "$dir/hostname/c.pem"
    # شهادة تالفة: الشهادة بلا مفتاح ⇒ المولّد يتخطّى HTTPS لهذا الدومين بتحذير
    mkdir -p "$dir/badcert.test"
    openssl req -x509 -newkey rsa:2048 -nodes -days 3 -subj "/CN=badcert.test" \
        -keyout /dev/null -out "$dir/badcert.test/combined" >/dev/null 2>&1
    chmod 644 "$dir/badcert.test/combined"
}
