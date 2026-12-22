#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/apply_pattern_apache_only.sh
#  Apache فقط — الإعداد الكلاسيكي لـ cPanel
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root
require_command httpd

log_section "تطبيق نمط: Apache Only"

# منافذ Apache الحالية (للتراجع) — تُقرأ من cpanel.config وليس من httpd.conf
read -r OLD_APACHE_PORT OLD_APACHE_SSL_PORT < <(cpanel_get_apache_ports)
NGINX_WAS_ACTIVE=0
service_running nginx && NGINX_WAS_ACTIVE=1
APACHE_WAS_ACTIVE=0
service_running httpd && APACHE_WAS_ACTIVE=1
SYNC="$(cd "$(dirname "$0")" && pwd)/nginx_sync.sh"
PATTERN_FILE="${RAAD_INSTALL_DIR}/data/current_pattern"
OLD_PATTERN=$(cat "$PATTERN_FILE" 2>/dev/null || true)

rollback_all() {
    log_warn "جارٍ التراجع..."
    cpanel_set_apache_ports "$OLD_APACHE_PORT" "$OLD_APACHE_SSL_PORT" || log_error "فشل استعادة منافذ Apache — تدخل يدوي مطلوب"
    if [[ $APACHE_WAS_ACTIVE -eq 1 ]]; then
        apache_restart || true
    else
        # كان Apache متوقفاً (نمط nginx_only) — نُعيده كما كان كي لا يخطف 80/443 من Nginx
        apache_service_disable
    fi
    # disable أعلاه حذف raad.conf والـ cron: بدون إعادتهما يعمل Nginx على 80/443 بلا أي موقع.
    # enable يولّد من httpd.conf، فمكانه بعد عودة منافذ Apache وقبل تشغيل Nginx.
    if [[ "$OLD_PATTERN" == "nginx_apache" ]] && ! "$SYNC" enable; then
        log_error "تعذّرت إعادة إعداد Nginx — يبقى Apache على 80/443 كي لا تتوقف المواقع"
        if cpanel_set_apache_ports "0.0.0.0:80" "0.0.0.0:443" && apache_restart; then
            "$SYNC" disable || true
            echo "apache_only" > "$PATTERN_FILE"
        else
            log_error "فشل إرجاع Apache إلى 80/443 — تدخل يدوي مطلوب فورًا"
        fi
        return 0
    fi
    if [[ $NGINX_WAS_ACTIVE -eq 1 ]]; then
        systemctl enable nginx 2>/dev/null || true
        systemctl start nginx 2>/dev/null || log_error "فشل إعادة تشغيل Nginx بعد التراجع"
    fi
}

# إيقاف مزامنة نمط nginx_apache (cron، إعداد raad.conf، مراقبة chkservd، CSF)
"$SYNC" disable || log_warn "تعذّر تعطيل مزامنة Nginx بالكامل"

# وقف Nginx إن كان يعمل (يحرّر 80/443 قبل أن يعود إليها Apache)
systemctl stop nginx 2>/dev/null || true
systemctl disable nginx 2>/dev/null || true

# إعادة Apache للمنفذ 80 و443 بطريقة cPanel (apache_port + rebuildhttpdconf)
# — تعديل Listen في httpd.conf مباشرة يضيع عند أول إعادة توليد من cPanel
if ! cpanel_set_apache_ports "0.0.0.0:80" "0.0.0.0:443"; then
    rollback_all
    exit 1
fi

# لو عُطِّل Apache سابقاً (نمط nginx_only) — إعادة تفعيله ومراقبته من cPanel
apache_service_enable
apache_restart || { log_error "فشل restart Apache"; rollback_all; exit 1; }

verify_all_domains || { rollback_all; exit 1; }

echo "apache_only" > "$PATTERN_FILE"
log_info "✔ نمط Apache Only طُبِّق بنجاح"
