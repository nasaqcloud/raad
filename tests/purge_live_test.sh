#!/bin/bash
# اختبار حي: nginx حقيقي + ملفات الكاش المولَّدة + أداة المسح الحقيقية.
# الخطأ الذي يمنعه (ظهر على سيرفر حقيقي): المسح يحذف ملف الكاش لكن nginx يواصل تقديمه
# من open_file_cache حتى 30 ثانية. المعيار: أول طلب بعد المسح يحمل محتوى جديدًا.
# الاستخدام: purge_live_test.sh <مجلد مولَّد> — يطبع أسطر PASS/FAIL/SKIP ثم DONE
set -u
GEN="${1:?generated dir}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
for bin in nginx python3 php curl; do
    command -v "$bin" >/dev/null 2>&1 || { echo "SKIP ${bin} غير مثبّت — اختبار المسح الحي"; echo DONE; exit 0; }
done
T=$(mktemp -d)
NPID=""; BPID=""
cleanup() {
    [[ -n "$NPID" ]] && kill "$NPID" 2>/dev/null
    [[ -n "$BPID" ]] && kill "$BPID" 2>/dev/null
    rm -rf "$T"
}
trap cleanup EXIT
mkdir -p "$T/cache/raad_dynamic" "$T/cache/raad_static" "$T/logs"
read -r BPORT NPORT < <(python3 -c 'import socket
s=[socket.socket() for _ in range(2)]
[x.bind(("127.0.0.1",0)) for x in s]
print(*[x.getsockname()[1] for x in s])')

cat > "$T/backend.py" <<'PY'
import http.server, sys, time
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        b = ("%.6f\n" % time.time()).encode()
        self.send_response(200)
        self.send_header("Content-Type", "text/html")
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)
    def log_message(self, *a):
        pass
http.server.ThreadingHTTPServer(("127.0.0.1", int(sys.argv[1])), H).serve_forever()
PY
python3 "$T/backend.py" "$BPORT" & BPID=$!
for _ in $(seq 1 50); do curl -s --max-time 1 -o /dev/null "http://127.0.0.1:${BPORT}/" && break; sleep 0.1; done

# إعدادات open_file_cache كما يولّدها رعد في nginx.conf، وقواعد الكاش كما يولّدها حرفيًا
OFC=$(grep -E '^\s*open_file_cache' "$GEN/nginx.conf")
[[ -n "$OFC" ]] || { echo "FAIL nginx.conf المولَّد بلا open_file_cache — حدّث الاختبار"; echo DONE; exit 0; }
USER_LINE=""; [[ $(id -u) -eq 0 ]] && USER_LINE="user root;"
cat > "$T/nginx.conf" <<CONF
${USER_LINE}
daemon on; pid $T/nginx.pid; error_log $T/logs/error.log; worker_processes 1;
events { worker_connections 128; }
http {
    access_log off;
    client_body_temp_path $T/tmp_body; proxy_temp_path $T/tmp_proxy; fastcgi_temp_path $T/tmp_f;
    uwsgi_temp_path $T/tmp_u; scgi_temp_path $T/tmp_s;
${OFC}
    proxy_cache_path $T/cache/raad_dynamic levels=1:2 keys_zone=raad_dynamic:8m inactive=12h use_temp_path=off;
    proxy_cache_path $T/cache/raad_static  levels=1:2 keys_zone=raad_static:8m  inactive=12h use_temp_path=off;
    map \$host \$raad_mobile         { default ""; }
    map \$host \$raad_bypass_dynamic { default ""; }
    map \$host \$raad_bypass_static  { default ""; }
    map \$host \$raad_bypass_uri     { default ""; }
    map \$host \$raad_resp_private   { default ""; }
    server {
        listen 127.0.0.1:${NPORT};
        add_header X-C \$upstream_cache_status always;
        location /dyn/ { proxy_pass http://127.0.0.1:${BPORT}; proxy_set_header Host \$host; include $GEN/raad/proxy_dynamic.conf; }
        location /st/  { proxy_pass http://127.0.0.1:${BPORT}; proxy_set_header Host \$host; include $GEN/raad/proxy_static.conf; }
    }
}
CONF
if ! nginx -t -c "$T/nginx.conf" >"$T/t.out" 2>&1; then
    echo "FAIL إعداد الاختبار الحي مرفوض: $(tail -1 "$T/t.out")"; echo DONE; exit 0
fi
nginx -c "$T/nginx.conf" 2>/dev/null
for _ in $(seq 1 30); do [[ -s "$T/nginx.pid" ]] && break; sleep 0.1; done
NPID=$(cat "$T/nginx.pid" 2>/dev/null || true)
[[ -n "$NPID" ]] || { echo "SKIP تعذّر تشغيل nginx في هذه البيئة — اختبار المسح الحي"; echo DONE; exit 0; }

get() { curl -s --max-time 5 -H "Host: live.test" "http://127.0.0.1:${NPORT}$1"; }
purge() { RAAD_NGINX_CACHE_DIR="$T/cache" php "$HERE/modules/cache_manager/cache_purge.php" "$@" >/dev/null 2>&1; }
files() { find "$T/cache" -type f | wc -l; }

# الكاش الثابت (مدته طويلة): ثلاث إصابات كي يدخل الملف open_file_cache (min_uses 2)
a=$(get /st/a.css); b=$(get /st/a.css); c=$(get /st/a.css); d=$(get /st/a.css)
if [[ "$a" =~ ^[0-9.]+$ && "$a" == "$b" && "$b" == "$c" && "$c" == "$d" && $(files) -ge 1 ]]; then
    echo "PASS الكاش الثابت يعمل في الاختبار الحي (أربع إجابات متطابقة وملف على القرص)"
    purge url "http://live.test/st/a.css"
    e=$(get /st/a.css)
    if [[ -n "$e" && "$e" != "$a" ]]; then echo "PASS مسح رابط ثابت يسري فورًا (أول طلب بعده محتوى جديد)"
    else echo "FAIL مسح رابط ثابت لم يسرِ فورًا — nginx قدّم الملف المحذوف (open_file_cache؟)"; fi
    f=$(get /st/a.css); g=$(get /st/a.css); h=$(get /st/a.css)
    purge domain live.test
    i=$(get /st/a.css)
    if [[ "$f" == "$g" && "$g" == "$h" && -n "$i" && "$i" != "$h" ]]; then echo "PASS مسح دومين كامل يسري فورًا"
    else echo "FAIL مسح الدومين لم يسرِ فورًا"; fi
else
    echo "FAIL الكاش الثابت لا يعمل في الاختبار الحي (a=${a:0:40} b=${b:0:40} ملفات=$(files))"
fi

# الكاش الديناميكي (لحظي): الطلبات متتابعة بلا انتظار؛ المعيار محتوى جديد بعد المسح
a=$(get /dyn/p); b=$(get /dyn/p); c=$(get /dyn/p)
purge url "http://live.test/dyn/p"
e=$(get /dyn/p)
if [[ "$a" =~ ^[0-9.]+$ && "$a" == "$b" && "$e" =~ ^[0-9.]+$ && "$e" != "$a" && "$e" != "$c" ]]; then echo "PASS مسح رابط ديناميكي يسري فورًا"
else echo "FAIL مسح رابط ديناميكي لم يسرِ فورًا (قبل=$c بعد=$e)"; fi
echo DONE
