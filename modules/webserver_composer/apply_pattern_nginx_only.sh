#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/apply_pattern_nginx_only.sh — TICKET-008
#  Nginx مباشرة مع PHP-FPM — أعلى أداء، بدون .htaccess
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root
require_no_proxy_conflict

# نمط تجريبي: يلغي أولًا مزامنة نمط nginx_apache كي لا يتعارض default_server الخاص به
"$(dirname "$0")/nginx_sync.sh" disable >/dev/null 2>&1 || true
ensure_nginx_installed

log_section "تطبيق نمط: Nginx Only"

NGINX_CONF_D="/etc/nginx/conf.d"
TPL_DIR="${RAAD_INSTALL_DIR}/templates/nginx"
NGINX_CONF="/etc/nginx/nginx.conf"
APACHE_STOPPED=0

rollback_all() {
    log_warn "جارٍ التراجع الكامل..."
    restore_tracked_files
    if nginx -t 2>/dev/null; then
        systemctl reload nginx 2>/dev/null || true
    fi
    if [[ $APACHE_STOPPED -eq 1 ]]; then
        # Nginx يُوقَف أولاً لتحرير 80/443 ثم يعود Apache للعمل ولمراقبة cPanel
        systemctl stop nginx 2>/dev/null || true
        apache_service_enable
        apache_restart || log_error "فشل إعادة تشغيل Apache بعد التراجع — تدخل يدوي مطلوب"
    fi
}

# ── 1. اكتشاف socket PHP-FPM لكل دومين قبل لمس أي شيء ──────────────────
# EA4 يُنشئ pool مستقلاً لكل دومين (/opt/cpanel/ea-phpXX/root/usr/var/run/php-fpm/<hash>.sock)
# ولا يوجد socket عام — دومين بلا pool FPM سيتعطّل كلياً بدون Apache، لذا نرفض مسبقاً
DOMAINS=$(cpanel_list_active_domains)
declare -A FPM_SOCKETS=()
MISSING_FPM=()
while IFS= read -r domain; do
    [[ -z "$domain" ]] && continue
    if sock=$(cpanel_get_fpm_socket_for_domain "$domain"); then
        FPM_SOCKETS[$domain]="$sock"
    else
        MISSING_FPM+=("$domain")
    fi
done <<< "$DOMAINS"

if [[ ${#MISSING_FPM[@]} -gt 0 ]]; then
    log_error "الدومينات التالية لا تملك PHP-FPM pool (فعّل PHP-FPM لها من MultiPHP Manager أولاً):"
    log_error "  ${MISSING_FPM[*]}"
    log_error "لا تغيير طُبِّق — نمط Nginx Only يتطلب PHP-FPM لكل الدومينات (لا Apache خلفه)"
    exit 1
fi

# ── 2. كتابة الإعداد (Apache لا يزال يعمل) ───────────────────────────────
# B3 FIX: التقاط ناتج backup_file في متغير محلي
track_file "$NGINX_CONF" || { log_error "فشل النسخ الاحتياطي"; exit 1; }
track_file "$RAAD_NGINX_ZONES_CONF" || { rollback_all; exit 1; }
nginx_ensure_sf_zones        # zone=wp_login مُستخدَمة في القالب — تعريفها إلزامي
nginx_ensure_sf_snippets     # include fastcgi_cache.conf في القالب يتطلب وجود الملف
nginx_ensure_bot_maps        # $raad_ua مُستخدَم في bot_protection.conf المُدرَج في القالب
nginx_ensure_cpanel_access   # nginx في مجموعة nobody: قراءة public_html وsockets FPM

# إنشاء vhost لكل دومين يستخدم PHP-FPM مباشرة (socket الـ pool الخاص به)
while IFS= read -r domain; do
    [[ -z "$domain" ]] && continue
    export DOMAIN="$domain"
    export DOCROOT; DOCROOT=$(cpanel_get_docroot "$domain")
    export PHP_FPM_SOCKET="${FPM_SOCKETS[$domain]}"

    vhost_file="${NGINX_CONF_D}/${domain}.conf"
    track_file "$vhost_file" || { rollback_all; exit 1; }
    render_template "${TPL_DIR}/vhost-nginx-only.conf.tpl" "$vhost_file"
    log_info "  vhost (nginx-only): $domain → ${PHP_FPM_SOCKET}"
done <<< "$DOMAINS"

# ── 3. التحقق من إعداد Nginx قبل إيقاف Apache ────────────────────────────
if ! nginx -t; then
    log_error "إعداد Nginx غير صالح — لم يُوقَف Apache، جارٍ التراجع"
    rollback_all
    exit 1
fi

# ── 4. إيقاف Apache (مع إيقاف مراقبة cPanel) وتشغيل Nginx على 80/443 ────
log_info "إيقاف Apache (لن يُستخدم في هذا النمط)..."
APACHE_STOPPED=1
apache_service_disable

systemctl enable nginx 2>/dev/null || true
if ! systemctl reload-or-restart nginx; then
    log_error "فشل تشغيل Nginx — جارٍ إعادة Apache"
    rollback_all
    exit 1
fi

verify_all_domains || { rollback_all; exit 1; }

echo "nginx_only" > "${RAAD_INSTALL_DIR}/data/current_pattern"
log_info "✔ نمط Nginx Only طُبِّق بنجاح"
