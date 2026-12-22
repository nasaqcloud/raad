#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/barq/install_barq.sh — تثبيت محرك برق على سيرفر cPanel (ADR-010)
#
#  يُستدعى **عند تفعيل أول دومين فقط** (نمط ensure_nginx_installed في common.sh).
#  لا OpenResty ولا Lua ولا njs: Nginx يبقى بناء nginx.org الذي يثبّته رعد كما هو،
#  والمحرك خدمة محلية يستمع على 127.0.0.1:7080 ويمرر MISS إلى Apache.
#
#  ما يفعله (كله idempotent — تشغيله مرتين لا يغيّر شيئًا في المرة الثانية):
#    مستخدم barq، /etc/barq و/var/cache/barq و/var/log/barq و/run/barq،
#    الثنائي في /usr/local/bin/barq-engine، barq.yaml بإعداد serve، السرّ المشترك،
#    وحدة systemd، Redis، مراقبة chkservd، واستثناء CSF.
#
#  السرّ: يُولَّد **مرة واحدة** هنا ولا يُمَس بعدها. تدويره: barq_ctl.sh rotate-secret.
# ══════════════════════════════════════════════════════════════════════════════
set -uo pipefail
source "$(dirname "$0")/../lib/common.sh"

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BARQ_ETC="${RAAD_BARQ_ETC:-/etc/barq}"
BARQ_YAML="${RAAD_BARQ_YAML:-$BARQ_ETC/barq.yaml}"
BARQ_BIN="${RAAD_BARQ_BIN:-/usr/local/bin/barq-engine}"
BARQ_CACHE="${RAAD_BARQ_CACHE:-/var/cache/barq}"
BARQ_LOGS="${RAAD_BARQ_LOGS:-/var/log/barq}"
BARQ_RUN="${RAAD_BARQ_RUN:-/run/barq}"
BARQ_UNIT="${RAAD_BARQ_UNIT:-/etc/systemd/system/barq-engine.service}"
BARQ_LISTEN="${RAAD_BARQ_LISTEN:-127.0.0.1:7080}"
SRC_BINARY="${RAAD_BARQ_BINARY:-}"
SRC_URL="${RAAD_BARQ_BINARY_URL:-}"
BUNDLED_BINARY="${HERE}/bin/barq-engine"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --binary) SRC_BINARY="${2:?}"; shift 2 ;;
        --url)    SRC_URL="${2:?}"; shift 2 ;;
        *) log_error "خيار غير معروف: $1"; exit 2 ;;
    esac
done

require_root
# الإضافة تحتاج دوال common.sh من رعد 3.1.1: بدونها يُكتب عنوان Redis فارغًا ولا يقلع المحرك
declare -F barq_redis_url barq_sync_redis_url >/dev/null \
    || { log_error "هذا الإصدار من برق يحتاج رعد 3.1.1 أو أحدث — حدّث رعد أولًا: raad update"; exit 1; }

apache_http_port() {
    local p
    p=$(sed -n 's/^apache_port=.*:\([0-9]\+\)$/\1/p' "${RAAD_CPANEL_CONFIG:-/var/cpanel/cpanel.config}" 2>/dev/null | tail -1)
    echo "${p:-8080}"
}

# عنوان Apache للمحرك: على cPanel تُربط حسابات الدومينات بـ mainip (لا 127.0.0.1
# المحجوز لـ /var/www/html وصفحة defaultwebpage.cgi)؛ يتراجع إلى 127.0.0.1 في الحاويات.
apache_origin_url() {
    printf 'http://%s:%s' "$(cpanel_get_main_ip)" "$(apache_http_port)"
}

ORIGIN_URL="$(apache_origin_url)"

# ── 1) المستخدم والمجلدات ──────────────────────────────────────────────────
id -u barq >/dev/null 2>&1 || useradd --system --no-create-home --shell /sbin/nologin barq
mkdir -p "$BARQ_ETC" "$BARQ_CACHE" "$BARQ_LOGS" "$BARQ_RUN"
chown root:barq "$BARQ_ETC"; chmod 0750 "$BARQ_ETC"
chown barq:barq "$BARQ_CACHE" "$BARQ_LOGS" "$BARQ_RUN"
chmod 0750 "$BARQ_CACHE" "$BARQ_LOGS"; chmod 2770 "$BARQ_RUN"

CHANGED=0

# ── 2) الثنائي ─────────────────────────────────────────────────────────────
if [[ -n "$SRC_BINARY" ]]; then
    [[ -x "$SRC_BINARY" ]] || { log_error "الثنائي غير قابل للتنفيذ: $SRC_BINARY"; exit 1; }
    head -c 4 "$SRC_BINARY" | grep -q $'\x7fELF' || { log_error "$SRC_BINARY ليس ثنائي ELF"; exit 1; }
    install -m 0755 "$SRC_BINARY" "$BARQ_BIN"
    CHANGED=1
elif [[ -n "$SRC_URL" ]]; then
    tmp=$(mktemp "${TMPDIR:-/tmp}/barq-engine.XXXXXX")
    if ! curl -fsSL --max-time 300 -o "$tmp" "$SRC_URL"; then
        rm -f "$tmp"; log_error "تعذّر تنزيل ثنائي المحرك من $SRC_URL"; exit 1
    fi
    head -c 4 "$tmp" | grep -q $'\x7fELF' || { rm -f "$tmp"; log_error "الملف المنزَّل ليس ثنائي ELF"; exit 1; }
    install -m 0755 "$tmp" "$BARQ_BIN"; rm -f "$tmp"
    CHANGED=1
elif [[ ! -x "$BARQ_BIN" && -x "$BUNDLED_BINARY" ]]; then
    head -c 4 "$BUNDLED_BINARY" | grep -q $'\x7fELF' || { log_error "$BUNDLED_BINARY ليس ثنائي ELF"; exit 1; }
    install -m 0755 "$BUNDLED_BINARY" "$BARQ_BIN"
    CHANGED=1
elif [[ ! -x "$BARQ_BIN" ]]; then
    log_error "ثنائي محرك برق غير موجود. مرّره بـ --binary <path> أو --url <url>، أو ضعه في $BARQ_BIN"
    exit 1
fi

# ── 3) Redis / Valkey (مخزن البيانات الوصفية للكاش — بروتوكول RESP على 6379) ──
install_kv_store() {
    local pm=""
    command -v dnf >/dev/null 2>&1 && pm="dnf"
    [[ -z "$pm" ]] && command -v yum >/dev/null 2>&1 && pm="yum"
    [[ -z "$pm" ]] && return 1

    log_info "تثبيت Redis / Valkey عبر ${pm}..."
    if "$pm" install -y redis 2>&1 | tee -a "${RAAD_LOG:-/dev/null}"; then
        return 0
    fi
    log_warn "حزمة redis غير متوفرة أو تعذّر تثبيتها — محاولة تثبيت Valkey (بديل EL10+ المتوافق)..."
    if "$pm" install -y valkey 2>&1 | tee -a "${RAAD_LOG:-/dev/null}"; then
        log_info "✔ تم تثبيت Valkey بنجاح (بديل Redis المتوافق)"
        return 0
    fi
    log_warn "تعذّر تثبيت Redis أو Valkey تلقائيًا — ثبّت أحدهما يدويًا"
    return 1
}

if ! command -v redis-server >/dev/null 2>&1 && ! command -v valkey-server >/dev/null 2>&1; then
    install_kv_store || true
fi

KV_SERVICE=""
for svc in redis redis-server valkey; do
    if systemctl enable --now "$svc" >/dev/null 2>&1 9>&- || systemctl is-active --quiet "$svc" 2>/dev/null 9>&-; then
        KV_SERVICE="$svc"
        break
    fi
done
if [[ -n "$KV_SERVICE" ]]; then
    log_info "✔ مخزن البيانات الوصفية نشط (${KV_SERVICE})"
else
    log_warn "لم يتم تشغيل خدمة Redis/Valkey — تأكد من توفر 127.0.0.1:6379"
fi

# ── 4) إعداد المحرك والسرّ المشترك وتوكن الإدارة — مرة واحدة ولا يُمَس بعدها ──
# 32 بايت عشوائيًا بترميز base64url = 43 محرفًا من [A-Za-z0-9_-]، والمحرك يرفض
# الإقلاع بسرّ خارج هذه المجموعة لأنه يُكتب حرفيًا داخل تعبير SetEnvIf في Apache.
gen_secret() { head -c 32 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n'; }

read_admin_token() {
    sed -n 's/^\s*admin_token:\s*"\?\([^"#[:space:]]*\)"\?.*$/\1/p' "$BARQ_YAML" 2>/dev/null | head -1
}

# كوكيز تتخطى الكاش (مطابقة بادئة، حساسة لحالة الأحرف). ووردبريس وWooCommerce أولًا، ثم جلسات
# التطبيقات الأخرى على الاستضافة المشتركة (نفس قائمة كاش Nginx في رعد — nginx_sync.php): برق
# يُفعَّل لدومين كامل، والدومين قد يحمل متجرًا أو عضويات أو تطبيقًا غير ووردبريس لا يرسل
# Set-Cookie في كل صفحة. الخطأ هنا في اتجاه «لا كاش» أسلم من صفحة شخصية تُخدَم لغير صاحبها.
BYPASS_COOKIES=(wordpress_logged_in_ wordpress_sec_ wp-postpass_ comment_author_ woocommerce_
    wp_woocommerce_session_ wp_edd_session_ edd_items_in_cart PHPSESSID SESS SSESS laravel_session
    joomla_ PrestaShop- sid_customer_ sid_admin_ adminhtml private_content_version NO_CACHE external_no_cache)
BYPASS_COOKIES_YAML="[$(IFS=,; echo "${BYPASS_COOKIES[*]}" | sed 's/,/, /g')]"

if [[ ! -f "$BARQ_YAML" ]]; then
    SECRET="$(gen_secret)"
    ADMIN_TOKEN="$(gen_secret)"
    cat > "$BARQ_YAML" <<YAML
# barq.yaml — يكتبه رعد عند تفعيل أول دومين لبرق (ADR-010، مسار cPanel).
# لا OpenResty ولا Lua: المحرك يواجه الزائر بحالة serve خلف Nginx الذي يثبّته رعد.
engine:
  admin_listen: 127.0.0.1:7070
  admin_token: "$ADMIN_TOKEN"
  edge_socket: ""                  # لا OpenResty هنا: التجديد الخلفي وESI يمران بمسار serve نفسه
  serve_listen: $BARQ_LISTEN
  serve_origin: $ORIGIN_URL
  serve_disabled_file: $BARQ_ETC/disabled
  # السرّ المشترك: به وحده يترجم Apache هيدرَي المحرك إلى BARQ_EDGE/BARQ_INTERNAL.
  # بدونه الكاش يعمل بالـ TTL وحده ولا يعمل الإبطال بالوسوم.
  serve_origin_secret: "$SECRET"

store:
  backend: redisfs
  redis: "$(barq_redis_url)"
  body_dir: $BARQ_CACHE
  max_body_mb: 5
  max_total_gb: 20
  precompress: [gzip, br]

key:
  ignore_query: [utm_source, utm_medium, utm_campaign, utm_term, utm_content, fbclid, gclid, ref]
  # device يطابق wp_is_mobile(): قوالب كثيرة تولّد صفحة مختلفة للجوال، فلكلٍّ نسخته
  vary_by: [device]
  bypass_cookies: $BYPASS_COOKIES_YAML
  max_new_per_minute: 100000

defaults:
  ttl: 3600
  stale: 86400
  stale_if_error: 172800

rules:
  - match: { header: { Authorization: "." } }
    action: bypass
  - match: { path: "^/wp-admin" }
    action: bypass
  - match: { path: '^/(wp-login\.php|xmlrpc\.php)' }
    action: bypass
  - match: { path: "^/wp-json/" }
    action: bypass
  - match: { path: "^/search/|[?&](s|preview)=" }
    action: bypass
  - match: { path: "^/(cart|checkout|my-account)(/|$)" }
    action: bypass
  - match: { method: [POST, PUT, DELETE, PATCH] }
    action: bypass
  - match: { path: '\.(css|js|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf)(\?|$)' }
    action: static
  - match: { path: '^/(\?|$)' }
    ttl: 60
    stale: 3600
    warm_after_purge: true
  - match: { path: "^/(category|tag|author)/" }
    ttl: 120
    stale: 3600
  - match: { path: '^/feed|sitemap.*\.xml' }
    ttl: 300
  - match: { path: ".*" }
    ttl: 21600
    stale: 86400

fragments:
  timeout_ms: 300
  max_per_page: 20

logging:
  level: info
  access_log: $BARQ_LOGS/access.log
  json: true
YAML
    CHANGED=1
    log_info "برق: وُلِّد السرّ المشترك في $BARQ_YAML"
    # لا يُطبع التوكن: log_info يكتب في raad.log وفي سجل المهمة المعروض في WHM
    log_info "برق: وُلِّد توكن الإدارة في $BARQ_YAML (لإضافة كاش نسق اقرأه بـ: grep admin_token $BARQ_YAML)"
else
    if grep -qE '^\s*serve_origin_secret:\s*"?[A-Za-z0-9_-]{32,128}"?\s*$' "$BARQ_YAML"; then
        log_info "برق: السرّ المشترك موجود — لم يُمَس"
    else
        SECRET="$(gen_secret)"
        backup_file "$BARQ_YAML" >/dev/null
        if grep -qE '^\s*serve_origin_secret:' "$BARQ_YAML"; then
            sed -i "s|^\( *\)serve_origin_secret:.*|\1serve_origin_secret: \"$SECRET\"|" "$BARQ_YAML"
        else
            sed -i "s|^\( *\)serve_listen:.*|&\n\1serve_origin_secret: \"$SECRET\"|" "$BARQ_YAML"
        fi
        CHANGED=1
        log_info "برق: وُلِّد السرّ المشترك في $BARQ_YAML"
    fi

    if ! grep -qE '^\s*edge_socket:' "$BARQ_YAML"; then
        backup_file "$BARQ_YAML" >/dev/null
        sed -i "s|^\( *\)serve_listen:.*|\1edge_socket: \"\"                  # لا OpenResty على cPanel\n&|" "$BARQ_YAML"
        CHANGED=1
        log_info "برق: ضُبط edge_socket فارغًا لمسار cPanel في $BARQ_YAML"
    fi

    CUR_TOKEN="$(read_admin_token)"
    if [[ -z "$CUR_TOKEN" || "$CUR_TOKEN" == "CHANGE_ME" || ${#CUR_TOKEN} -lt 32 ]]; then
        ADMIN_TOKEN="$(gen_secret)"
        backup_file "$BARQ_YAML" >/dev/null
        if grep -qE '^\s*admin_token:' "$BARQ_YAML"; then
            sed -i "s|^\( *\)admin_token:.*|\1admin_token: \"$ADMIN_TOKEN\"|" "$BARQ_YAML"
        else
            sed -i "s|^\( *\)admin_listen:.*|&\n\1admin_token: \"$ADMIN_TOKEN\"|" "$BARQ_YAML"
        fi
        CHANGED=1
        log_info "برق: وُلِّد توكن الإدارة في $BARQ_YAML (لإضافة كاش نسق اقرأه بـ: grep admin_token $BARQ_YAML)"
    fi

    # ترقية bypass_cookies المضمَّنة القديمة: كل كوكي ناقص من BYPASS_COOKIES يُضاف ولا يُحذف شيء
    # أضافه المدير. (حتى 3.1.0 كانت جلسة WooCommerce وجلسات التطبيقات الأخرى تمر إلى الكاش.)
    if grep -qE '^\s*bypass_cookies:\s*\[.*\]\s*$' "$BARQ_YAML"; then
        cur_line="$(grep -m1 -E '^\s*bypass_cookies:' "$BARQ_YAML")"
        missing=()
        for c in "${BYPASS_COOKIES[@]}"; do
            grep -qE "[[,[:space:]]${c}[],[:space:]]" <<< "$cur_line" || missing+=("$c")
        done
        if [[ ${#missing[@]} -gt 0 ]]; then
            add="$(IFS=,; echo "${missing[*]}" | sed 's/,/, /g')"
            backup_file "$BARQ_YAML" >/dev/null
            if grep -qE '^\s*bypass_cookies:\s*\[\s*\]\s*$' "$BARQ_YAML"; then
                sed -i -E "s/^([[:space:]]*bypass_cookies:[[:space:]]*)\[[[:space:]]*\][[:space:]]*$/\1[${add}]/" "$BARQ_YAML"
            else
                sed -i -E "s/^([[:space:]]*bypass_cookies:[[:space:]]*\[.*[^[:space:]])[[:space:]]*\][[:space:]]*$/\1, ${add}]/" "$BARQ_YAML"
            fi
            CHANGED=1
            log_info "برق: أُضيفت كوكيز تتخطى الكاش إلى $BARQ_YAML: ${add}"
        fi
    fi

    # نسخة الجوال: vary_by: [] هو ما كتبه رعد حتى 3.1.0 — نرقّيه إلى [device]. قيمة غيّرها
    # المدير بنفسه (فيها أي بُعد) لا تُمَس.
    # المسافتان بالضبط = key.vary_by؛ vary_by داخل قاعدة (أعمق) قرار آخر لا يُمَس
    if grep -qE '^  vary_by:[[:space:]]*\[[[:space:]]*\][[:space:]]*$' "$BARQ_YAML"; then
        backup_file "$BARQ_YAML" >/dev/null
        sed -i -E 's/^  vary_by:[[:space:]]*\[[[:space:]]*\][[:space:]]*$/  vary_by: [device]/' "$BARQ_YAML"
        CHANGED=1
        log_info "برق: نسخة مستقلة للجوال (vary_by: [device]) في $BARQ_YAML — قوالب كثيرة تولّد صفحة مختلفة له"
    fi

    # إصلاح هروب Regex غير الصالح داخل علامات التنصيص المزدوجة في barq.yaml (عيب <=v2.9.0: \. أو \?)
    if grep -qE '^\s*-\s*match:\s*\{\s*path:\s*"[^"'\'']*\\[.?!][^"'\'']*"\s*\}' "$BARQ_YAML"; then
        backup_file "$BARQ_YAML" >/dev/null
        sed -i -E 's|^([[:space:]]*-[[:space:]]*match:[[:space:]]*\{[[:space:]]*path:[[:space:]]*)"([^"'\'']*\\[.?!][^"'\'']*)"([[:space:]]*\}.*)$|\1'\''\2'\''\3|' "$BARQ_YAML"
        CHANGED=1
        log_info "برق: أُصلح اقتباس تعابير Regex النمطية (YAML single-quotes) في $BARQ_YAML"
    fi
fi
# Redis: قاعدة برق المستقلة وكلمة المرور الحالية (الترقية من /0 تبدأ بفهرس فارغ — الكاش يُبنى من جديد)
if barq_sync_redis_url "$BARQ_YAML"; then
    CHANGED=1
    log_info "برق: حُدِّث عنوان Redis في $BARQ_YAML (قاعدة ${BARQ_REDIS_DB} مستقلة عن كاش ووردبريس)"
fi
if [[ -z "$(raad_redis_password 2>/dev/null || true)" ]]; then
    log_warn "برق: Redis بلا كلمة مرور (requirepass) — أي حساب على السيرفر يستطيع الوصول إلى 127.0.0.1:6379. فعّل Redis من رعد (configure_redis.sh) ليُضبط ويتحدث barq.yaml تلقائيًا"
fi
chown root:barq "$BARQ_YAML"; chmod 0640 "$BARQ_YAML"

# المصدر: Apache على mainip ومنفذه الفعلي من cpanel.config (على cPanel يرتبط VirtualHost بـ mainip لا 127.0.0.1)
if ! grep -qE "^\s*serve_origin:\s*${ORIGIN_URL//./\\.}\s*$" "$BARQ_YAML"; then
    backup_file "$BARQ_YAML" >/dev/null
    sed -i "s|^\( *\)serve_origin:.*|\1serve_origin: ${ORIGIN_URL}|" "$BARQ_YAML"
    CHANGED=1
    log_info "برق: حُدِّث serve_origin إلى ${ORIGIN_URL} في $BARQ_YAML"
fi

# ── 5) وحدة systemd ────────────────────────────────────────────────────────
# /run يُمسح عند كل إقلاع، وmkdir في الخطوة 1 لا يعيش بعده. وProtectSystem=strict
# يرفض بدء الخدمة إن غاب مسار في ReadWritePaths (226/NAMESPACE) — فتوقف برق أسبوعين على
# سيرفر التجربة بعد أول إعادة تشغيل بصمت، والمواقع تُخدَم من Apache الاحتياطي.
# الحل: systemd ينشئ المجلد بنفسه قبل كل بدء (RuntimeDirectory)، والشرطة في ReadWritePaths
# تجعل غيابه غير قاتل احتياطًا. RuntimeDirectory يقبل اسمًا تحت /run فقط؛ المسار البديل
# (RAAD_BARQ_RUN في الاختبارات) يبقى على الشرطة وحدها.
BARQ_RUNTIME_LINES=""
if [[ "$BARQ_RUN" == /run/?* ]]; then
    BARQ_RUNTIME_LINES="RuntimeDirectory=${BARQ_RUN#/run/}
RuntimeDirectoryMode=0770"
fi

cat > "$BARQ_UNIT" <<UNIT
# barq-engine — يكتبها موديول barq في رعد. لا تعدّلها يدويًا.
[Unit]
Description=Barq cache engine (Raad)
After=network.target redis.service redis-server.service valkey.service
Wants=redis.service valkey.service

[Service]
Type=simple
User=barq
Group=barq
ExecStart=$BARQ_BIN -config $BARQ_YAML
ExecReload=/bin/kill -HUP \$MAINPID
Restart=always
RestartSec=1
LimitNOFILE=65536
UMask=0007
StandardOutput=append:$BARQ_LOGS/engine.log
StandardError=append:$BARQ_LOGS/engine.log
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
RestrictNamespaces=yes
LockPersonality=yes
${BARQ_RUNTIME_LINES}
ReadWritePaths=$BARQ_ETC $BARQ_CACHE $BARQ_LOGS -$BARQ_RUN

[Install]
WantedBy=multi-user.target
UNIT
chmod 0644 "$BARQ_UNIT"
systemctl daemon-reload 9>&- || true
if systemctl is-active --quiet barq-engine 2>/dev/null 9>&-; then
    if [[ $CHANGED -eq 1 ]]; then
        systemctl restart barq-engine 2>&1 9>&- || log_warn "برق: تعذّرت إعادة تشغيل barq-engine"
    fi
else
    systemctl enable --now barq-engine 2>&1 9>&- || log_warn "برق: تعذّر تشغيل barq-engine — جارٍ الفحص..."
fi

ADMIN_ADDR="$(sed -n 's/^\s*admin_listen:\s*"\?\([^"#[:space:]]*\)"\?.*$/\1/p' "$BARQ_YAML" 2>/dev/null | head -1)"
ADMIN_ADDR="${ADMIN_ADDR:-127.0.0.1:7070}"

if command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]; then
    HEALTH_OK=0
    for _attempt in $(seq 1 12); do
        if systemctl is-active --quiet barq-engine 2>/dev/null 9>&-; then
            if command -v curl >/dev/null 2>&1; then
                # /health يعيد 200 حتى مع {"status":"degraded","store":"down"} (Redis مرفوض
                # بـ NOAUTH مثلًا): الحكم على الجسم لا على رمز HTTP
                HEALTH_BODY="$(curl -fsS --max-time 2 "http://${ADMIN_ADDR}/health" 2>/dev/null || true)"
                if grep -q '"status":"ok"' <<< "$HEALTH_BODY"; then
                    HEALTH_OK=1
                    break
                fi
            else
                HEALTH_OK=1
                break
            fi
        fi
        sleep 0.5
    done

    if [[ $HEALTH_OK -ne 1 ]]; then
        log_error "❌ فشل التحقق من صحة محرك برق (barq-engine غير نشط أو /health على ${ADMIN_ADDR} لا يعيد \"status\":\"ok\")"
        [[ -n "${HEALTH_BODY:-}" ]] && log_error "رد /health: ${HEALTH_BODY} — store:down يعني أن Redis غير متاح أو يرفض كلمة المرور"
        systemctl status barq-engine --no-pager -l 2>&1 | tail -n 15 || true
        if [[ -s "$BARQ_LOGS/engine.log" ]]; then
            echo "--- $BARQ_LOGS/engine.log (آخر 15 سطراً) ---"
            tail -n 15 "$BARQ_LOGS/engine.log" || true
        fi
        exit 1
    fi
fi

# ── 6) تدوير السجلات: access.log يأخذ سطرًا لكل طلب فيكبر بلا حد ──────────────
# copytruncate: المحرك وsystemd يكتبان بـ append بلا إعادة فتح للملف.
if [[ -d /etc/logrotate.d ]]; then
    cat > /etc/logrotate.d/barq <<ROT
# يكتبه رعد (modules/barq/install_barq.sh)
$BARQ_LOGS/*.log {
    daily
    rotate 14
    maxsize 200M
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
    su barq barq
}
ROT
    chmod 0644 /etc/logrotate.d/barq
fi

# ── 7) مراقبة cPanel واستثناء CSF (كما يفعل رعد مع nginx) ──────────────────
if [[ -f /etc/chkserv.d/chkservd.conf ]]; then
    echo 'service[barq-engine]=x,x,x,systemctl restart barq-engine,barq-engine,barq' > /etc/chkserv.d/barq-engine
    grep -q '^barq-engine:1' /etc/chkserv.d/chkservd.conf 2>/dev/null || echo 'barq-engine:1' >> /etc/chkserv.d/chkservd.conf
    /scripts/restartsrv_chkservd >/dev/null 2>&1 9>&- || true
fi
if [[ -f /etc/csf/csf.pignore ]] && ! grep -qx "exe:$BARQ_BIN" /etc/csf/csf.pignore; then
    echo "exe:$BARQ_BIN" >> /etc/csf/csf.pignore
    systemctl restart lfd >/dev/null 2>&1 9>&- || true
fi

log_info "✔ برق: المحرك نشط ويستمع على $BARQ_LISTEN (فحص الصحة ${ADMIN_ADDR}/health ناجح)"
