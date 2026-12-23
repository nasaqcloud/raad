#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/cache_manager/barq_addon.sh — تثبيت إضافة برق (Barq) الاختيارية وإزالتها
#
#  برق لا يُشحن مع رعد: هذا السكربت (المشحون مع رعد) هو الطريق الوحيد لإضافته.
#  الإضافة حزمة واحدة barq-addon-<v>.tar.gz فيها modules/barq/ وثنائي المحرك
#  (modules/barq/bin/barq-engine)، تُنزَّل من nasaqcloud.com ويُتحقَّق من SHA-256 قبل فكّها.
#
#    install [--url <base>] | [--file <pkg> [--sha256 <hex>]]
#        يضع modules/barq. لا يشغّل أي خدمة ولا يمرّ أي موقع على برق: المحرك يُثبَّت
#        عند تفعيل أول دومين (barq_ctl.sh install). إن كان المحرك مثبَّتًا قبلها يُحدَّث ثنائيه.
#    remove [--purge]
#        يرفض ما دام أي دومين مطلوبًا لبرق. يوقف المحرك ويحذف خدمته وثنائيه وmodules/barq.
#        --purge يحذف أيضًا /etc/barq و/var/cache/barq و/var/log/barq ومستخدم barq.
#    status
#    token <domain>     توكن يمسح كاش هذا الموقع وحده (لإضافة كاش نسق)
#    rotate-token       توكن إدارة جديد (يُبطل كل توكنات المواقع)
#
#  ‏RAAD_BARQ_ROOT بادئة لكل مسار نظام — للاختبارات فقط.
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

ROOT="${RAAD_BARQ_ROOT:-}"
RAAD_HOME="${RAAD_INSTALL_DIR:-/opt/raad}"
MOD="$RAAD_HOME/modules/barq"
STATE="$RAAD_HOME/data/webserver_state.json"
BASE_URL="${RAAD_BARQ_ADDON_URL:-https://nasaqcloud.com/downloads/barq}"
PKG_NAME="barq-addon-latest.tar.gz"
BARQ_BIN="${ROOT}/usr/local/bin/barq-engine"
UNIT="${ROOT}/etc/systemd/system/barq-engine.service"
STORE_UNIT="${ROOT}/etc/systemd/system/barq-store.service"
PREFIX="barq-addon"

MODE="${1:-}"; shift || true
URL="$BASE_URL"; FILE=""; SHA=""; PURGE=0
if [[ "$MODE" == token || "$MODE" == rotate-token ]]; then
    require_root
    [[ -f "$MOD/barq_ctl.sh" ]] || { log_error "برق غير مثبَّت: raad barq install" >&2; exit 1; }
    grep -q 'do_rotate_token' "$MOD/barq_ctl.sh" || { log_error "إضافة برق المثبَّتة أقدم من توكن الموقع — حدّثها: raad barq install" >&2; exit 1; }
    if [[ "$MODE" == token ]]; then exec bash "$MOD/barq_ctl.sh" token --domain "${1:-}"; fi
    exec bash "$MOD/barq_ctl.sh" rotate-token
fi
while [[ $# -gt 0 ]]; do
    case "$1" in
        --url)    URL="${2:?}"; shift 2 ;;
        --file)   FILE="${2:?}"; shift 2 ;;
        --sha256) SHA="${2:?}"; shift 2 ;;
        --purge)  PURGE=1; shift ;;
        *) log_error "خيار غير معروف: $1"; exit 2 ;;
    esac
done

# جذر اختبار (RAAD_BARQ_ROOT) لا يحتاج root؛ غير ذلك require_root من common.sh
need_root() { [[ -n "$ROOT" ]] || require_root; }

installed_version() {
    [[ -f "$MOD/barq_ctl.sh" ]] || return 1
    cat "$MOD/VERSION" 2>/dev/null || echo "?"
}

# الدومينات التي يطلبها إعداد برق الآن (requested) أو يمرّ فعلًا عليه (active)، من قرار المولّد
barq_domains_in_use() {
    [[ -f "$STATE" ]] || return 0
    local php
    php=$(command -v php 2>/dev/null || true)
    [[ -x /usr/local/cpanel/3rdparty/bin/php ]] && php=/usr/local/cpanel/3rdparty/bin/php
    [[ -n "$php" ]] || { python3 - "$STATE" <<'PY'
import json,sys
b=(json.load(open(sys.argv[1])) or {}).get('barq') or {}
print(' '.join(sorted(set((b.get('requested') or [])+(b.get('active') or [])))))
PY
        return 0; }
    "$php" -r '$s=json_decode((string)@file_get_contents($argv[1]),true); $b=is_array($s["barq"]??null)?$s["barq"]:[];
        $d=array_unique(array_merge((array)($b["requested"]??[]),(array)($b["active"]??[]))); sort($d); echo implode(" ",$d);' "$STATE"
}

elf_x86_64() { # ELF و e_machine = 0x3e
    [[ "$(head -c 4 "$1" 2>/dev/null | od -An -tx1 | tr -d ' \n')" == "7f454c46" ]] || return 1
    [[ "$(od -An -tx1 -j18 -N1 "$1" | tr -d ' \n')" == "3e" ]]
}

# ── install ──────────────────────────────────────────────────────────────────
do_install() {
    need_root
    [[ -d "$RAAD_HOME/modules" ]] || { log_error "رعد غير مثبَّت في $RAAD_HOME"; exit 1; }
    case "$(uname -m)" in
        x86_64|amd64) ;;
        *) log_error "برق متاح لـ x86_64 فقط حاليًا (هذا السيرفر: $(uname -m))"; exit 1 ;;
    esac

    local pkg want got
    # عام لا local: فخّ EXIT يعمل بعد خروج الدالة من نطاقها
    BARQ_TMP=$(mktemp -d "${TMPDIR:-/tmp}/barq-addon.XXXXXX")
    trap 'rm -rf "${BARQ_TMP:-}"' EXIT
    local tmp="$BARQ_TMP"
    pkg="$tmp/pkg.tar.gz"

    if [[ -n "$FILE" ]]; then
        [[ -f "$FILE" ]] || { log_error "الحزمة غير موجودة: $FILE"; exit 1; }
        cp -- "$FILE" "$pkg" || { log_error "تعذّر نسخ الحزمة (القرص ممتلئ؟)"; exit 1; }
        want="$SHA"
        [[ -z "$want" && -f "$FILE.sha256" ]] && want=$(awk '{print $1; exit}' "$FILE.sha256")
        [[ -n "$want" ]] || { log_error "لا بصمة SHA-256: مرّر --sha256 أو ضع $FILE.sha256 بجانبها"; exit 1; }
    else
        URL="${URL%/}"
        log_info "تنزيل إضافة برق من ${URL}/${PKG_NAME}"
        curl -fsSL --max-time 300 -o "$pkg" "${URL}/${PKG_NAME}" \
            || { log_error "تعذّر تنزيل الحزمة"; exit 1; }
        want=$(curl -fsSL --max-time 30 "${URL}/${PKG_NAME}.sha256" | awk '{print $1; exit}') \
            || { log_error "تعذّر تنزيل بصمة الحزمة"; exit 1; }
    fi

    [[ "$want" =~ ^[0-9a-fA-F]{64}$ ]] || { log_error "بصمة SHA-256 غير صالحة"; exit 1; }
    got=$(sha256sum "$pkg" | awk '{print $1}')
    if [[ "${got,,}" != "${want,,}" ]]; then
        log_error "البصمة لا تطابق — الحزمة لم تُفكّ (المتوقَّع ${want}، الفعلي ${got})"
        exit 1
    fi
    log_info "✔ البصمة مطابقة (${got})"

    # قبل الفكّ: ملفات ومجلدات عادية فقط، وكلها تحت barq-addon/، بلا مسار مطلق ولا «..»
    local listing bad
    listing=$(tar -tzvf "$pkg" 2>/dev/null) || { log_error "الحزمة ليست أرشيف tar.gz صالحًا"; exit 1; }
    bad=$(awk '{t=substr($1,1,1); if (t!="-" && t!="d") print}' <<< "$listing")
    [[ -z "$bad" ]] || { log_error "الحزمة تحمل روابط أو ملفات خاصة — رُفضت"; exit 1; }
    bad=$(tar -tzf "$pkg" | grep -vE "^${PREFIX}(/|$)" ; tar -tzf "$pkg" | grep -E '(^|/)\.\.(/|$)')
    [[ -z "$bad" ]] || { log_error "الحزمة تحمل مسارات خارج ${PREFIX}/ — رُفضت"; exit 1; }

    tar -xzf "$pkg" -C "$tmp" --no-same-owner --no-same-permissions \
        || { log_error "تعذّر فكّ الحزمة (القرص ممتلئ؟) — لم يتغيّر شيء"; exit 1; }
    local src="$tmp/$PREFIX/modules/barq"
    [[ -f "$src/barq_ctl.sh" && -f "$src/install_barq.sh" ]] || { log_error "الحزمة ناقصة: لا modules/barq"; exit 1; }
    elf_x86_64 "$src/bin/barq-engine" || { log_error "ثنائي المحرك في الحزمة ليس ELF x86_64"; exit 1; }
    local ver
    ver=$(tr -cd '0-9A-Za-z.+-' < "$tmp/$PREFIX/VERSION" 2>/dev/null)
    [[ -n "$ver" ]] || ver="?"
    printf '%s\n' "$ver" > "$src/VERSION" || { log_error "تعذّرت كتابة VERSION"; exit 1; }

    local prev
    prev=$(installed_version || true)
    # التبديل: كل خطوة تُفحص. حتى 3.1.0 كان فشل mv (قرص ممتلئ) يواصل إلى حذف
    # $MOD.old ويطبع نجاحًا — فتختفي الإضافة كلها والمواقع المفعَّلة بلا موديول.
    rm -rf -- "$MOD.new" "$MOD.old"
    if ! cp -a -- "$src" "$MOD.new"; then
        rm -rf -- "$MOD.new"; log_error "تعذّر نسخ الإضافة إلى $MOD.new (القرص ممتلئ؟) — لم يتغيّر شيء"; exit 1
    fi
    chown -R root:root "$MOD.new" 2>/dev/null || true
    find "$MOD.new" -type d -exec chmod 0755 {} +
    find "$MOD.new" -type f -exec chmod 0644 {} +
    chmod 0755 "$MOD.new"/*.sh "$MOD.new/bin/barq-engine" \
        || { rm -rf -- "$MOD.new"; log_error "تعذّر ضبط صلاحيات الإضافة — لم يتغيّر شيء"; exit 1; }
    if [[ -d "$MOD" ]] && ! mv -- "$MOD" "$MOD.old"; then
        rm -rf -- "$MOD.new"; log_error "تعذّر نقل الإضافة الحالية جانبًا — لم يتغيّر شيء"; exit 1
    fi
    if ! mv -- "$MOD.new" "$MOD"; then
        [[ -d "$MOD.old" ]] && mv -- "$MOD.old" "$MOD"
        rm -rf -- "$MOD.new"; log_error "تعذّر وضع الإضافة الجديدة — استُعيدت السابقة"; exit 1
    fi
    rm -rf -- "$MOD.old"

    if [[ -n "$prev" ]]; then
        log_info "✔ برق: حُدِّثت الإضافة ${prev} ← ${ver}"
    else
        log_info "✔ برق ${ver}: الإضافة مثبَّتة"
    fi

    # محرك مثبَّت من قبل: يُحدَّث ثنائيه الآن (install_barq.sh idempotent ويعيد تشغيله إن تغيّر)
    if [[ -x "$BARQ_BIN" && -z "$ROOT" ]]; then
        log_info "تحديث ثنائي المحرك المثبَّت..."
        bash "$MOD/install_barq.sh" --binary "$MOD/bin/barq-engine" || { log_error "فشل تحديث المحرك"; exit 1; }
    else
        log_info "لا موقع يمرّ على برق بعد. فعّله لدومين من «رعد ← الكاش ← برق»؛ يُثبَّت المحرك عند أول تفعيل."
    fi
}

# ── remove ───────────────────────────────────────────────────────────────────
do_remove() {
    need_root
    if ! installed_version >/dev/null; then
        log_info "برق غير مثبَّت — لا شيء يُزال"
        [[ $PURGE -eq 1 ]] || return 0
    fi

    local inuse
    inuse=$(barq_domains_in_use)
    if [[ -n "$inuse" ]]; then
        log_error "برق ما زال مفعَّلًا لهذه الدومينات: ${inuse}"
        log_error "عطّله لها أولًا من «الكاش ← برق»، ثم أعد الإزالة."
        exit 1
    fi

    if [[ -f "$UNIT" ]]; then
        [[ -z "$ROOT" ]] && systemctl disable --now barq-engine >/dev/null 2>&1 9>&- || true
        rm -f -- "$UNIT"
        [[ -z "$ROOT" ]] && systemctl daemon-reload >/dev/null 2>&1 9>&- || true
        log_info "✔ أُوقفت خدمة barq-engine وأُزيلت"
    fi
    if [[ -f "$STORE_UNIT" ]]; then
        [[ -z "$ROOT" ]] && systemctl disable --now barq-store >/dev/null 2>&1 9>&- || true
        rm -f -- "$STORE_UNIT"
        [[ -z "$ROOT" ]] && systemctl daemon-reload >/dev/null 2>&1 9>&- || true
        log_info "✔ أُوقف مخزن برق barq-store وأُزيل"
    fi
    rm -rf -- "${ROOT}/run/barq-front"
    rm -f -- "$BARQ_BIN"

    if [[ -f "${ROOT}/etc/chkserv.d/barq-engine" ]]; then
        rm -f -- "${ROOT}/etc/chkserv.d/barq-engine"
        [[ -f "${ROOT}/etc/chkserv.d/chkservd.conf" ]] && sed -i '/^barq-engine:/d' "${ROOT}/etc/chkserv.d/chkservd.conf"
        [[ -z "$ROOT" && -x /scripts/restartsrv_chkservd ]] && /scripts/restartsrv_chkservd >/dev/null 2>&1 9>&- || true
    fi
    if [[ -f "${ROOT}/etc/csf/csf.pignore" ]]; then
        sed -i -e '\#^exe:/usr/local/bin/barq-engine$#d' -e '\#^user:barq$#d' "${ROOT}/etc/csf/csf.pignore"
    fi

    rm -f -- "${ROOT}/etc/logrotate.d/barq"
    rm -rf -- "$MOD" "$MOD.new" "$MOD.old"
    log_info "✔ أُزيلت إضافة برق من رعد"

    if [[ $PURGE -eq 1 ]]; then
        rm -rf -- "${ROOT}/etc/barq" "${ROOT}/var/cache/barq" "${ROOT}/var/log/barq" "${ROOT}/run/barq" "${ROOT}/var/lib/barq-store"
        if [[ -z "$ROOT" ]] && id -u barq >/dev/null 2>&1; then userdel barq >/dev/null 2>&1 || true; fi
        log_info "✔ حُذفت إعدادات برق وكاشه وسجلاته (--purge)"
    else
        log_info "الإعداد والسرّ في /etc/barq باقيان لإعادة التثبيت؛ احذفهما بـ --purge."
    fi
}

# ── status ───────────────────────────────────────────────────────────────────
do_status() {
    local v inuse engine="غير مثبَّت"
    if ! v=$(installed_version); then
        echo "برق: غير مثبَّت (إضافة اختيارية — raad barq install)"
        return 0
    fi
    if [[ -x "$BARQ_BIN" ]]; then
        engine="مثبَّت"
        [[ -z "$ROOT" ]] && engine="$engine، الخدمة: $(systemctl is-active barq-engine 2>/dev/null || echo غير معروفة)"
    fi
    inuse=$(barq_domains_in_use)
    echo "برق: الإضافة ${v}"
    echo "المحرك: ${engine}"
    echo "الدومينات: ${inuse:-لا شيء}"
    if [[ -r "${ROOT}/etc/barq/barq.yaml" ]]; then
        if grep -qE '^\s*serve_listen:\s*"?unix:' "${ROOT}/etc/barq/barq.yaml"; then
            echo "عزل المواقع: مفعَّل"
        else
            echo "عزل المواقع: غير مفعَّل — شغّل: raad barq install"
        fi
    fi
    # صفحات يرفض المحرك تخزينها لأن Vary يذكر هيدرًا لا يميّزه الكاش (تحذير مرة كل ساعة لكل موقع)
    local vary
    vary=$(tail -n 5000 "${ROOT}/var/log/barq/engine.log" 2>/dev/null | grep '"msg":"page not stored: its Vary' \
        | sed -n 's/.*"host":"\([^"]*\)".*"vary":"\([^"]*\)".*/  \1 (Vary: \2)/p' | sort -u | head -20)
    [[ -z "$vary" ]] || printf 'صفحات لا تُخزَّن بسبب Vary:\n%s\n' "$vary"
}

case "$MODE" in
    install) do_install ;;
    remove)  do_remove ;;
    status)  do_status ;;
    *) log_error "الاستخدام: $0 install [--url <base>|--file <pkg> [--sha256 <hex>]] | remove [--purge] | status | token <domain> | rotate-token"; exit 2 ;;
esac
