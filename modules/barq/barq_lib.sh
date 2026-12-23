#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/barq/barq_lib.sh — عزل المواقع في برق (ADR-011 في مستودع برق). دوال فقط.
#
#  يُضمَّن (source) من install_barq.sh وbarq_ctl.sh بعد common.sh. ثلاثة أبواب كانت
#  مشتركة بين كل مواقع السيرفر:
#    منفذ المحرك 7080 يفتحه أي حساب       ← unix socket لا يفتحه إلا Nginx
#    سرّ Apache واحد يقرؤه أي موقع مفعَّل  ← قيمة مشتقة لكل اسم
#    Redis بلا كلمة مرور على 6379          ← مخزن مستقل (barq-store) لا يفتحه إلا barq
# ══════════════════════════════════════════════════════════════════════════════

set -uo pipefail

BARQ_LIB_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BARQ_ETC="${RAAD_BARQ_ETC:-/etc/barq}"
BARQ_YAML="${RAAD_BARQ_YAML:-$BARQ_ETC/barq.yaml}"
BARQ_BIN="${RAAD_BARQ_BIN:-/usr/local/bin/barq-engine}"
BARQ_PREV="${RAAD_BARQ_SECRET_PREV:-$BARQ_ETC/secret.previous}"
BARQ_FRONT="${RAAD_BARQ_FRONT:-/run/barq-front}"
BARQ_SOCKET="$BARQ_FRONT/serve.sock"
BARQ_STORE_RUN="${RAAD_BARQ_STORE_RUN:-/run/barq-store}"
BARQ_STORE_SOCKET="$BARQ_STORE_RUN/store.sock"
BARQ_STORE_DATA="${RAAD_BARQ_STORE_DATA:-/var/lib/barq-store}"
BARQ_STORE_CONF="${RAAD_BARQ_STORE_CONF:-$BARQ_ETC/store.conf}"
BARQ_STORE_UNIT="${RAAD_BARQ_STORE_UNIT:-/etc/systemd/system/barq-store.service}"
APACHE_UD="${RAAD_APACHE_USERDATA:-/etc/apache2/conf.d/userdata}"
SYNC="${RAAD_BARQ_SYNC:-${BARQ_LIB_DIR}/../webserver_composer/nginx_sync.sh}"
GENERATOR="${RAAD_BARQ_GENERATOR:-${BARQ_LIB_DIR}/../webserver_composer/nginx_sync.php}"

# ── barq.yaml ─────────────────────────────────────────────────────────────────
# <key> — أول ظهور للمفتاح، بلا اقتباس ولا تعليق
yaml_get() {
    sed -n "s/^[[:space:]]*$1:[[:space:]]*\"\{0,1\}\([^\"#[:space:]]*\)\"\{0,1\}[[:space:]]*\(#.*\)\{0,1\}\$/\1/p" "$BARQ_YAML" 2>/dev/null | head -1
}
# yaml_set <key> <value> [after-key] — يستبدل القيمة أو يضيف السطر بعد after-key.
# القيم من ثوابت هذا الملف ومن أسرار [A-Za-z0-9_-]: لا | ولا & ولا \ تكسر sed.
yaml_set() {
    if grep -qE "^[[:space:]]*$1:" "$BARQ_YAML"; then
        sed -i "s|^\([[:space:]]*\)$1:.*|\1$1: \"$2\"|" "$BARQ_YAML"
    else
        sed -i "s|^\([[:space:]]*\)${3:-serve_listen}:.*|&\n\1$1: \"$2\"|" "$BARQ_YAML"
    fi
}

# ── السرّ وApache ─────────────────────────────────────────────────────────────
secret_scope() { [[ "$(yaml_get serve_origin_secret_scope)" == site ]] && echo site || echo shared; }
read_secret() { yaml_get serve_origin_secret | grep -xE '[A-Za-z0-9_-]{32,128}' || true; }
# <قيمة> — إثبات إضافي يقبله Apache مؤقتًا (الصيغ في barq_prev_key بالمولّد)
write_prev() {
    ( umask 027; printf '%s\n' "$1" > "$BARQ_PREV" ) || return 1
    chown root:barq "$BARQ_PREV" 2>/dev/null || true
    chmod 0640 "$BARQ_PREV"
}
# هل تحمل كل ملفات Apache لبرق هذا المفتاح؟ nginx_sync apply ينجح ولو رفض Apache ملفات برق
# (barq_apache.sh يتراجع ولا يُسقط apply)، فرمز خروجه لا يكفي قبل تبديل ما يرسله المحرك.
# المقارنة ببصمة يكتبها المولّد (barq-key) لا بالسرّ: ملف الوضع المعزول لا يحمل السرّ أصلًا.
# <shared|site> <secret>
apache_has_key() {
    local f key
    key="$(printf 'barq-key:v1:%s:%s' "$1" "$2" | sha256sum | cut -c1-16)"
    for f in "$APACHE_UD"/std/2_4/*/*/barq.conf "$APACHE_UD"/ssl/2_4/*/*/barq.conf; do
        [[ -f "$f" ]] || continue
        grep -qx "# barq-key: $key" "$f" || return 1
    done
}

# ── المحرك ────────────────────────────────────────────────────────────────────
engine_supports_isolation() { "$BARQ_BIN" -h 2>&1 | grep -- '-site-token' >/dev/null; }
raad_supports_isolation() { grep -q '^function barq_site_secret' "$GENERATOR" 2>/dev/null; }

# reset-failed أولًا: محرك فشل 5 مرات خلال 10 ثوانٍ يرفض systemd تشغيله بعدها ولو عاد إعداده سليمًا
engine_restart() {
    systemctl reset-failed barq-engine 2>/dev/null 9>&- || true
    systemctl restart barq-engine 9>&- || true
}

# ينتظر حتى 6 ثوانٍ؛ رد /health في HEALTH_BODY للتشخيص
engine_healthy() {
    local addr _i
    addr="$(yaml_get admin_listen)"; addr="${addr:-127.0.0.1:7070}"
    HEALTH_BODY=""
    for _i in $(seq 1 12); do
        if systemctl is-active --quiet barq-engine 2>/dev/null 9>&-; then
            command -v curl >/dev/null 2>&1 || return 0
            # /health يعيد 200 حتى مع {"status":"degraded","store":"down"}: الحكم على الجسم لا على رمز HTTP
            HEALTH_BODY="$(curl -fsS --max-time 2 "http://${addr}/health" 2>/dev/null || true)"
            grep -q '"status":"ok"' <<< "$HEALTH_BODY" && return 0
        fi
        sleep 0.5
    done
    return 1
}

# user|group — ما يعمل به عمّال Nginx فعلًا
nginx_worker() {
    local user group
    read -r user group < <(awk '$1=="user"{gsub(/;/,""); print $2, $3; exit}' "${RAAD_NGINX_CONF:-/etc/nginx/nginx.conf}" 2>/dev/null)
    user="${user:-nginx}"
    [[ "$1" == user ]] && { echo "$user"; return; }
    [[ -n "${group:-}" ]] || group="$(id -gn "$user" 2>/dev/null)"
    echo "${group:-nginx}"
}

# ── المخزن المستقل (barq-store) ───────────────────────────────────────────────
kv_server_bin() { command -v valkey-server 2>/dev/null || command -v redis-server 2>/dev/null; }
kv_cli() {
    local cli; cli="$(command -v valkey-cli 2>/dev/null || command -v redis-cli 2>/dev/null)" || return 1
    "$cli" -s "$BARQ_STORE_SOCKET" "$@" 2>/dev/null 9>&-
}

# حد الذاكرة: 1/16 من ذاكرة السيرفر بين 64 و512 ميجابايت (فهرس الصفحات فقط؛ أجسامها على القرص).
# قيمة غيّرها المدير في store.conf تبقى.
store_maxmemory_mb() {
    local cur mem
    cur="$(sed -n 's/^maxmemory \([0-9]\+\)mb$/\1/p' "$BARQ_STORE_CONF" 2>/dev/null | head -1)"
    [[ -n "$cur" ]] && { echo "$cur"; return; }
    mem="$(awk '/^MemTotal:/{print int($2/1024/16)}' "${RAAD_MEMINFO:-/proc/meminfo}" 2>/dev/null)"
    mem="${mem:-64}"
    (( mem < 64 )) && mem=64
    (( mem > 512 )) && mem=512
    echo "$mem"
}

write_store_conf() {
    cat > "$1" <<CONF
# مخزن فهرس برق — يكتبه رعد (modules/barq/barq_lib.sh). maxmemory وحده يُعدَّل هنا ويبقى.
# بلا منفذ: لا يصل إليه إلا المستخدم barq عبر الـ socket.
port 0
unixsocket $BARQ_STORE_SOCKET
unixsocketperm 600
daemonize no
databases 1
dir $BARQ_STORE_DATA
maxmemory $(store_maxmemory_mb)mb
# لا طرد تلقائي: طرد عداد وسم يُعيد صفحات مُسحت. المحرك يُخرج الأقدم بنفسه (ADR-011)
maxmemory-policy noeviction
# AOF لا RDB: لقطة قديمة بعد انقطاع مفاجئ تُسقط ما مُسح بعدها، فتعود صفحات قديمة
save ""
appendonly yes
appendfsync everysec
no-appendfsync-on-rewrite yes
CONF
}

write_store_unit() {
    cat > "$1" <<UNIT
# barq-store — يكتبها موديول barq في رعد. لا تعدّلها يدويًا.
[Unit]
Description=Barq metadata store (Raad)
After=network.target

[Service]
Type=simple
User=barq
Group=barq
ExecStart=$(kv_server_bin) $BARQ_STORE_CONF
Restart=always
RestartSec=1
LimitNOFILE=10240
UMask=0077
RuntimeDirectory=${BARQ_STORE_RUN#/run/}
RuntimeDirectoryMode=0700
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
RestrictAddressFamilies=AF_UNIX
RestrictSUIDSGID=yes
ReadWritePaths=$BARQ_STORE_DATA

[Install]
WantedBy=multi-user.target
UNIT
}

# store_setup — يكتب الإعداد والوحدة ويشغّل المخزن وينتظر PONG. idempotent.
store_setup() {
    local tmp changed=0 _i
    [[ -n "$(kv_server_bin)" ]] || { log_error "برق: لا redis-server ولا valkey-server — ثبّت أحدهما: dnf install valkey"; return 1; }
    mkdir -p "$BARQ_STORE_DATA" || return 1
    chown barq:barq "$BARQ_STORE_DATA"; chmod 0700 "$BARQ_STORE_DATA"
    tmp="$(mktemp -d "${TMPDIR:-/tmp}/raad-barq-store.XXXXXX")" || return 1
    write_store_conf "$tmp/conf"; write_store_unit "$tmp/unit"
    cmp -s "$tmp/conf" "$BARQ_STORE_CONF" || { install -m 0640 "$tmp/conf" "$BARQ_STORE_CONF" && changed=1; }
    chown root:barq "$BARQ_STORE_CONF"
    cmp -s "$tmp/unit" "$BARQ_STORE_UNIT" || { install -m 0644 "$tmp/unit" "$BARQ_STORE_UNIT" && changed=1; }
    rm -rf "$tmp"
    systemctl daemon-reload 9>&- || true
    systemctl enable barq-store >/dev/null 2>&1 9>&- || true
    if [[ $changed -eq 1 ]]; then systemctl restart barq-store 9>&-; else systemctl start barq-store 9>&-; fi
    for _i in $(seq 1 20); do
        [[ "$(kv_cli ping)" == PONG ]] && return 0
        sleep 0.5
    done
    log_error "برق: المخزن المستقل barq-store لم يبدأ — journalctl -u barq-store"
    return 1
}

# ── العزل ─────────────────────────────────────────────────────────────────────
barq_isolated() {
    [[ "$(yaml_get serve_listen)" == "unix:$BARQ_SOCKET" && "$(secret_scope)" == site ]]
}

# يكتب إعداد العزل في barq.yaml. عنوان Redis وضعه المدير بنفسه (خادم آخر، منفذ، socket) لا يُمَس.
write_isolated_yaml() {
    yaml_set serve_listen "unix:$BARQ_SOCKET"
    yaml_set serve_origin_secret_scope site serve_origin_secret
    redis_is_shared && yaml_set redis "unix://$BARQ_STORE_SOCKET"
    return 0
}
redis_is_shared() { [[ "$(yaml_get redis)" =~ ^redis://(:[^@]*@)?(127\.0\.0\.1|localhost):6379(/[0-9]*)?$ ]]; }

# هل يفتح عمّال Nginx الـ socket، ولا يفتحه مستخدم عادي؟
socket_access_ok() {
    local user; user="$(nginx_worker user)"
    [[ -S "$BARQ_SOCKET" ]] || { log_error "برق: $BARQ_SOCKET غير موجود بعد تشغيل المحرك"; return 1; }
    command -v runuser >/dev/null 2>&1 && id "$user" >/dev/null 2>&1 || return 0
    runuser -u "$user" -- test -w "$BARQ_SOCKET" || { log_error "برق: Nginx (المستخدم $user) لا يستطيع فتح $BARQ_SOCKET"; return 1; }
    if [[ "$user" != nobody ]] && runuser -u nobody -- test -w "$BARQ_SOCKET"; then
        log_error "برق: $BARQ_SOCKET مفتوح لغير Nginx — تحقق من مجموعة $BARQ_FRONT"; return 1
    fi
}

# الانتقال من منفذ وسرّ مشترك إلى الوضع المعزول بلا انقطاع. الترتيب هو الأمان: في كل لحظة
# يقبل Apache ما يرسله المحرك، وإلا فقد الموقع HTTPS=on ودخل حلقة 301.
#   1) Apache يقبل المشترك والمشتق ← 2) barq.yaml ثم إعادة تشغيل المحرك: يرسل المشتق ويفتح الـ socket
#   3) apply: Nginx إلى الـ socket (بينهما يخدم Apache مباشرة عبر @raad_barq_fallback)
#   4) Apache يقبل المشتق وحده
# أي فشل يعيد barq.yaml كما كان.
barq_isolate() {
    local secret saved
    secret="$(read_secret)"
    [[ -n "$secret" ]] || { log_error "برق: لا سرّ في $BARQ_YAML"; return 1; }
    log_info "برق: عزل المواقع — socket بدل المنفذ، وإثبات لكل موقع، ومخزن مستقل"
    if redis_is_shared; then
        store_setup || return 1
    else
        log_warn "برق: عنوان Redis في $BARQ_YAML وضعه المدير — لم يُنقل إلى barq-store"
    fi

    write_prev "site:$secret" || { log_error "تعذّرت كتابة $BARQ_PREV"; return 1; }
    if ! "$SYNC" apply >/dev/null || ! apache_has_key site "$secret"; then
        rm -f "$BARQ_PREV"
        "$SYNC" apply >/dev/null || true
        log_error "برق: Apache لم يأخذ الإثبات الجديد — أُلغي العزل، وبرق يعمل كما كان"; return 1
    fi

    saved="$BARQ_YAML.before-isolation"
    cp -p "$BARQ_YAML" "$saved" || { rm -f "$BARQ_PREV"; log_error "تعذّر نسخ $BARQ_YAML"; return 1; }
    write_prev "shared:$secret"
    write_isolated_yaml
    engine_restart
    if ! engine_healthy || ! socket_access_ok || ! "$SYNC" apply >/dev/null; then
        log_error "برق: فشل العزل${HEALTH_BODY:+ (رد /health: $HEALTH_BODY)} — يعود الإعداد السابق"
        cp -p "$saved" "$BARQ_YAML"
        write_prev "site:$secret"          # المحرك ما زال يرسل المشتق حتى يُعاد تشغيله
        "$SYNC" apply >/dev/null || true
        engine_restart
        engine_healthy || log_error "برق: المحرك متوقف بعد التراجع — المواقع تُخدَم من Apache مباشرة؛ راجع journalctl -u barq-engine"
        rm -f "$BARQ_PREV"
        "$SYNC" apply >/dev/null || true
        return 1
    fi
    finish_isolation || return 1
    log_info "✔ برق: المواقع معزولة. كاش برق يبدأ فارغًا ويمتلئ مع الزيارات (الإعداد السابق: $saved)"
    log_info "برق: مفاتيح برق القديمة باقية في Redis المشترك (بادئة barq:) — لا تُستعمل"
}

# آخر خطوة: Apache يقبل المشتق وحده. مستقلة لأن تثبيتًا انقطع قبلها يكملها في المرة التالية.
finish_isolation() {
    [[ -f "$BARQ_PREV" ]] && grep -q '^shared:' "$BARQ_PREV" || return 0
    rm -f "$BARQ_PREV"
    "$SYNC" apply >/dev/null || { log_error "برق: فشل التطبيق النهائي — السرّ المشترك القديم ما زال مقبولًا عند Apache"; return 1; }
}
