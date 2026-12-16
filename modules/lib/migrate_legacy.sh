#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/lib/migrate_legacy.sh — ترحيل تثبيت Server Forge القديم إلى رعد (Raad)
#
#  يُستدعى من install.sh قبل التثبيت. لا يوقف أي خدمة: يعيد تسمية الملفات في مكانها ويحدّث
#  المسارات داخلها، ثم nginx -t وreload. أي فشل يعيد /etc/nginx كما كان ويوقف التثبيت.
#  المجلد القديم لا يُحذف: يُنقل إلى /opt/serverforge.migrated-<وقت>.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail

OLD="${RAAD_LEGACY_DIR:-/opt/serverforge}"
NEW="${RAAD_INSTALL_DIR:-/opt/raad}"
NGINX_DIR="${RAAD_NGINX_DIR:-/etc/nginx}"
TS=$(date +%Y%m%d-%H%M%S)

say()  { echo -e "\033[0;32m[✔]\033[0m $*"; }
warn() { echo -e "\033[1;33m[⚠]\033[0m $*"; }
die()  { echo -e "\033[0;31m[✘]\033[0m $*" >&2; exit 1; }

[[ -d "$OLD" ]] || exit 0
say "وُجد تثبيت Server Forge قديم في ${OLD} — ترحيل إلى رعد..."

# ── 1) البيانات: قاعدة القياسات والإعدادات والنسخ الاحتياطية ─────────────────
mkdir -p "$NEW/data" "$NEW/config" "$NEW/snapshots"
cp -a "$OLD/data/." "$NEW/data/" 2>/dev/null || true
cp -a "$OLD/snapshots/." "$NEW/snapshots/" 2>/dev/null || true
[[ -f "$OLD/config/webserver.json" ]] && cp -a "$OLD/config/webserver.json" "$NEW/config/"
# chmod بعد النسخ لا قبله: cp -a "$OLD/data/." ينقل صلاحيات المجلد المصدر إلى
# الوجهة فيمحو 700، وكان يترك metrics.db مقروءاً لكل مستخدمي السيرفر حتى يصل
# install.sh إلى chmod الخاص به (وتماماً لو شُغّل الترحيل وحده).
chmod 700 "$NEW/data" "$NEW/config" "$NEW/snapshots"
# مسارات النسخ في سجل التغييرات تشير للمجلد القديم — بدون تحديثها يرفض زر «تراجع» النسخ
PHP=/usr/local/cpanel/3rdparty/bin/php
[[ -x "$PHP" ]] || PHP=$(command -v php || true)
if [[ -n "$PHP" && -f "$NEW/data/metrics.db" ]]; then
    "$PHP" -r '
        $db = new PDO("sqlite:" . $argv[1]);
        foreach (["snapshot_path", "original_path"] as $c) {
            $db->exec("UPDATE change_log SET $c = REPLACE($c, \"/opt/serverforge/\", \"/opt/raad/\") WHERE $c LIKE \"%/opt/serverforge/%\"");
        }' "$NEW/data/metrics.db" 2>/dev/null || warn "تعذّر تحديث مسارات النسخ في سجل التغييرات"
fi
say "البيانات والإعدادات والنسخ الاحتياطية نُقلت إلى ${NEW}"

# ── 2) Nginx: إعادة تسمية في مكانها مع reload، وتراجع كامل عند الفشل ───────────
if [[ -d "$NGINX_DIR" ]]; then
    NGINX_BAK="/root/raad-migration-nginx-${TS}.tgz"
    tar czf "$NGINX_BAK" -C "$(dirname "$NGINX_DIR")" "$(basename "$NGINX_DIR")"
    restore_nginx() {
        rm -rf "$NGINX_DIR"
        tar xzf "$NGINX_BAK" -C "$(dirname "$NGINX_DIR")"
    }

    [[ -d "$NGINX_DIR/serverforge" && ! -e "$NGINX_DIR/raad" ]] && mv "$NGINX_DIR/serverforge" "$NGINX_DIR/raad"
    [[ -d "$NGINX_DIR/conf.d.sf-disabled" ]] && mv "$NGINX_DIR/conf.d.sf-disabled" "$NGINX_DIR/conf.d.raad-disabled"
    for f in "$NGINX_DIR"/conf.d/serverforge*.conf; do
        [[ -e "$f" ]] || continue
        mv "$f" "$(dirname "$f")/$(basename "$f" | sed 's/^serverforge/raad/')"
    done
    # المسارات داخل الملفات (includes، مسارات الكاش، مسار قوالب الحماية)
    # grep لا يجد شيئاً على سيرفر لم يُفعّل نمط Nginx يوماً، ورمزه 1 مع pipefail
    # كان يُسقط السكربت كله هنا بصمت (set -e) فيتوقف install.sh قبل بقية الترحيل.
    while read -r f; do
        [[ -n "$f" ]] || continue
        sed -i -e 's#/etc/nginx/serverforge#/etc/nginx/raad#g' \
               -e 's#/opt/serverforge/#/opt/raad/#g' \
               -e 's#serverforge_\(dynamic\|static\|temp\)#raad_\1#g' \
               -e 's#conf\.d\.sf-disabled#conf.d.raad-disabled#g' "$f"
    done < <(grep -rlE 'serverforge|sf-disabled' "$NGINX_DIR" 2>/dev/null || true)
    # قوالب الحماية يجب أن توجد في المسار الجديد قبل nginx -t (install.sh ينسخ الجديد لاحقًا فوقها)
    if [[ -f "$OLD/templates/nginx/bot_protection.conf" ]]; then
        mkdir -p "$NEW/templates/nginx"
        cp -a "$OLD/templates/nginx/bot_protection.conf" "$NEW/templates/nginx/"
    fi

    if command -v nginx &>/dev/null; then
        if ! out=$(nginx -t 2>&1); then
            restore_nginx
            die "إعداد Nginx بعد الترحيل غير صالح — أُعيد كما كان، والتثبيت توقف:\n$(echo "$out" | tail -3)\nالنسخة: $NGINX_BAK"
        fi
        systemctl is-active --quiet nginx && systemctl reload nginx
    fi
    rm -rf /var/cache/nginx/serverforge_* 2>/dev/null || true
    say "إعداد Nginx رُحّل دون انقطاع (نسخة احتياطية: ${NGINX_BAK})"
fi
[[ -d /etc/ssl/serverforge && ! -e /etc/ssl/raad ]] && mv /etc/ssl/serverforge /etc/ssl/raad
rm -f /etc/cron.d/serverforge-nginx   # install.sh يضع raad-nginx إن كان النمط مفعّلًا

# ── 3) ملفات الخدمات الأخرى بأسماء العلامة القديمة ─────────────────────────────
mv_if() { [[ -e "$1" && ! -e "$2" ]] && mv "$1" "$2" && echo "    $1 → $2"; return 0; }
mv_if /etc/apache2/conf.d/serverforge-remoteip.conf /etc/apache2/conf.d/raad-remoteip.conf
mv_if /etc/my.cnf.d/zz-serverforge-mysql.cnf /etc/my.cnf.d/zz-raad-mysql.cnf
for f in /opt/cpanel/ea-php*/root/etc/php.d/zz-serverforge-*.ini; do
    [[ -e "$f" ]] && mv_if "$f" "${f/zz-serverforge-/zz-raad-}"
done
if [[ -e /etc/systemd/system/varnish.service.d/serverforge-port.conf ]]; then
    mv_if /etc/systemd/system/varnish.service.d/serverforge-port.conf /etc/systemd/system/varnish.service.d/raad-port.conf
    systemctl daemon-reload
fi
# fail2ban: أسماء الـ jails والفلاتر داخل الملفات أيضًا
if [[ -f /etc/fail2ban/jail.d/serverforge.conf ]]; then
    for n in cpanel wp-login xmlrpc; do
        mv_if "/etc/fail2ban/filter.d/sf-${n}.conf" "/etc/fail2ban/filter.d/raad-${n}.conf"
    done
    mv_if /etc/fail2ban/jail.d/serverforge.conf /etc/fail2ban/jail.d/raad.conf
    sed -i -e 's/\bsf-\(cpanel\|wp-login\|xmlrpc\)\b/raad-\1/g' -e 's/Server Forge/Raad/g' /etc/fail2ban/jail.d/raad.conf
    if command -v fail2ban-client &>/dev/null; then
        fail2ban-client -t >/dev/null 2>&1 && systemctl reload fail2ban 2>/dev/null \
            || warn "fail2ban: راجع /etc/fail2ban/jail.d/raad.conf"
    fi
fi
# علامات الكتل التي تضيفها السكربتات داخل ملفات مشتركة (ModSecurity) — كي لا تتكرر الكتلة عند إعادة التطبيق
MODSEC_USER=/etc/apache2/conf.d/modsec/modsec2.user.conf
if [[ -f "$MODSEC_USER" ]] && grep -q 'Server Forge' "$MODSEC_USER"; then
    sed -i 's/Server Forge/Raad/g' "$MODSEC_USER"
fi
[[ -f /var/log/serverforge.log && ! -e /var/log/raad.log ]] && mv /var/log/serverforge.log /var/log/raad.log

# ── 4) الخدمات وإضافة WHM والـ crontab القديمة (install.sh يضع الجديدة) ─────────
for unit in /etc/systemd/system/serverforge-*.service; do
    [[ -e "$unit" ]] || continue
    name=$(basename "$unit")
    systemctl stop "$name" 2>/dev/null || true
    systemctl disable "$name" 2>/dev/null || true
    rm -f "$unit"
done
systemctl daemon-reload 2>/dev/null || true
/usr/local/cpanel/bin/unregister_appconfig serverforge >/dev/null 2>&1 || true
rm -rf /usr/local/cpanel/whostmgr/docroot/cgi/serverforge
rm -f /usr/local/cpanel/whostmgr/docroot/addon_plugins/serverforge.png /var/cpanel/apps/serverforge.conf
if crontab -l 2>/dev/null | grep '/opt/serverforge/' >/dev/null; then
    crontab -l 2>/dev/null | grep -v '/opt/serverforge/' | crontab -
fi

# ── 5) المجلد القديم جانبًا (لا حذف) ─────────────────────────────────────────
mv "$OLD" "${OLD}.migrated-${TS}"
touch "$NEW/data/.migrated-from-serverforge"
say "✔ اكتمل الترحيل. المجلد القديم: ${OLD}.migrated-${TS} (يمكن حذفه بعد التأكد)"
