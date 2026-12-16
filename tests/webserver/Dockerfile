# ══════════════════════════════════════════════════════════════════════════════
#  tests/webserver/Dockerfile — حاوية Nginx للاختبار
#
#  تبدأ من صورة nginx الرسمية (نفس البناء الذي يستخدمه العميل)، وتضيف فقط ما
#  يحتاجه سكربتات رعد للعمل: php-cli للمولّد، flock للقفل، curl للفحوص،
#  وكعب systemctl (لا systemd داخل حاوية) يترجم الأوامر إلى إشارات nginx.
#
#  السجلات: صورة nginx الرسمية تربط access.log/error.log بـ stdout/stderr،
#  وإعداد رعد يكتب access_log بمخزن مؤقت (buffer=64k) — وهذا لا يعمل على أنبوب،
#  فنستبدلها بملفات حقيقية.
# ══════════════════════════════════════════════════════════════════════════════
FROM nginx:1.27

RUN set -eux; \
    apt-get update -qq; \
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends \
        php-cli php-sqlite3 util-linux curl ca-certificates openssl procps; \
    rm -rf /var/lib/apt/lists/*; \
    rm -f /var/log/nginx/access.log /var/log/nginx/error.log; \
    mkdir -p /var/log/nginx /var/cache/nginx /var/lib/raad/empty /run; \
    touch /var/log/nginx/access.log /var/log/nginx/error.log

# كعب systemctl: is-active/reload/restart/start/stop على nginx فقط، وبقية الوحدات
# تُسجَّل وتعود بنجاح (chkservd وCSF غير موجودين فلا يُستدعيان أصلاً).
RUN set -eux; \
    printf '%s\n' \
      '#!/bin/bash' \
      '# كعب systemctl للاختبار — يترجم إلى إشارات nginx' \
      'echo "systemctl $*" >> /var/log/raad-systemctl.log' \
      'cmd=""; unit=""' \
      'for a in "$@"; do' \
      '  case "$a" in -*|--*) continue ;; esac' \
      '  if [[ -z "$cmd" ]]; then cmd="$a"; elif [[ -z "$unit" ]]; then unit="$a"; fi' \
      'done' \
      'nginx_running() { [[ -s /run/nginx.pid ]] && kill -0 "$(cat /run/nginx.pid)" 2>/dev/null; }' \
      'case "$cmd" in' \
      '  is-active)  [[ "$unit" == nginx ]] || exit 1; nginx_running; exit $? ;;' \
      '  is-enabled) exit 1 ;;' \
      '  reload)     [[ "$unit" == nginx ]] || exit 0; nginx -s reload; exit $? ;;' \
      '  start)      [[ "$unit" == nginx ]] || exit 0; nginx_running && exit 0; nginx; exit $? ;;' \
      '  stop)       [[ "$unit" == nginx ]] || exit 0; nginx_running && nginx -s quit; exit 0 ;;' \
      '  restart)    [[ "$unit" == nginx ]] || exit 0; nginx_running && { nginx -s quit; sleep 1; }; nginx; exit $? ;;' \
      'esac' \
      'exit 0' \
      > /usr/local/sbin/systemctl; \
    chmod 755 /usr/local/sbin/systemctl; \
    touch /var/log/raad-systemctl.log

# الحاوية تبقى حيّة؛ الاختبار هو من يشغّل nginx ويوقفه عبر سكربتات رعد نفسها.
ENTRYPOINT []
CMD ["sleep", "infinity"]
