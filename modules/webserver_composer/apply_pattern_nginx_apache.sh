#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/webserver_composer/apply_pattern_nginx_apache.sh
#  النمط الموصى به: Nginx (80/443) أمام Apache (8080/8443) — مبدأ Engintron مع تحسيناته.
#
#  الإعداد نفسه يولّده nginx_sync.sh من httpd.conf الذي يديره cPanel، ويُعاد توليده كل دقيقة
#  (دومينات جديدة، تجديد AutoSSL). هذا السكربت يفعّل النمط فقط:
#    mod_remoteip ← إعداد Nginx واختباره ← نقل Apache لـ 8080/8443 ← تشغيل Nginx ← فحص الدومينات
#  وأي فشل في أي خطوة يعيد كل شيء كما كان.
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root
require_no_proxy_conflict
ensure_nginx_installed
require_command httpd

SYNC="$(cd "$(dirname "$0")" && pwd)/nginx_sync.sh"
PATTERN_FILE="${RAAD_INSTALL_DIR}/data/current_pattern"
OLD_PATTERN=$(cat "$PATTERN_FILE" 2>/dev/null || echo apache_only)

log_section "تطبيق نمط الويب سيرفر: Nginx + Apache"

read -r OLD_APACHE_PORT OLD_APACHE_SSL_PORT < <(cpanel_get_apache_ports)
PORTS_CHANGED=0
SYNC_ENABLED=0

rollback_all() {
    log_warn "جارٍ التراجع الكامل..."
    echo "$OLD_PATTERN" > "$PATTERN_FILE"
    # النمط كان مفعّلًا أصلًا وApache على منفذيه: «كما كان» تعني المزامنة عاملة وNginx يخدم.
    # تعطيلها هنا كان يحذف raad.conf والـ cron، فتسقط كل المواقع عند أول reload أو إقلاع.
    if [[ "$OLD_PATTERN" == "nginx_apache" && $PORTS_CHANGED -eq 0 ]]; then
        restore_tracked_files
        systemctl start nginx 2>/dev/null || log_error "فشل تشغيل Nginx بعد التراجع — تدخل يدوي مطلوب"
        return 0
    fi
    if [[ $SYNC_ENABLED -eq 1 ]]; then
        "$SYNC" disable || log_error "فشل تعطيل مزامنة Nginx"
    fi
    if [[ $PORTS_CHANGED -eq 1 ]]; then
        # Nginx أولًا لتحرير 80/443 قبل أن يعود إليها Apache
        systemctl stop nginx 2>/dev/null || true
        cpanel_set_apache_ports "$OLD_APACHE_PORT" "$OLD_APACHE_SSL_PORT" || log_error "فشل استعادة منافذ Apache — تدخل يدوي مطلوب"
        apache_restart || log_error "فشل إعادة تشغيل Apache بعد التراجع"
    fi
    restore_tracked_files
}

# ── 1) mod_remoteip: IP الزائر الحقيقي في Apache وسجلاته ────────────────────
apache_ensure_remoteip || { rollback_all; exit 1; }

# ── 2) نقل Apache إلى 8080/8443 بطريقة cPanel (Tweak Settings + rebuildhttpdconf) ──
# قبل توليد Nginx: المولّد يقرأ vhosts Apache على 8080/8443 من httpd.conf الجديد
if [[ "$OLD_APACHE_PORT" != *":8080" || "$OLD_APACHE_SSL_PORT" != *":8443" ]]; then
    log_info "نقل Apache إلى 0.0.0.0:8080 / 0.0.0.0:8443..."
    PORTS_CHANGED=1
    cpanel_set_apache_ports "0.0.0.0:8080" "0.0.0.0:8443" || { rollback_all; exit 1; }
fi

# ── 3) توليد إعداد Nginx واختباره (nginx -t) قبل أن يستقبل أي زائر ───────────
echo "nginx_apache" > "$PATTERN_FILE"
SYNC_ENABLED=1
# Nginx يجب ألا يعمل الآن على 80 وApache ما زال عليه؛ enable يولّد ويختبر دون تشغيل
systemctl stop nginx 2>/dev/null || true
if ! "$SYNC" enable; then
    log_error "فشل توليد إعداد Nginx — جارٍ التراجع"
    rollback_all
    exit 1
fi

# ── 4) Apache على منفذيه الجديدين، ثم Nginx على 80/443 ───────────────────────
if [[ $PORTS_CHANGED -eq 1 ]]; then
    apache_restart || { log_error "فشل restart Apache"; rollback_all; exit 1; }
fi
systemctl enable nginx 2>/dev/null || true
if ! systemctl restart nginx; then
    log_error "فشل تشغيل Nginx — جارٍ التراجع"
    rollback_all
    exit 1
fi

# ── 5) فحص كل دومين عبر Nginx (تراجع كامل عند الفشل) ─────────────────────────
log_info "التحقق من صحة الدومينات..."
if ! verify_all_domains; then
    log_error "فشل التحقق من الدومينات — جارٍ التراجع الكامل..."
    rollback_all
    exit 1
fi

log_info "✔ نمط Nginx + Apache مفعّل — المزامنة التلقائية كل 15 ثانية عبر /etc/cron.d/raad-nginx"
log_info "  الإعدادات: WHM ← Raad ← الويب سيرفر ← إعدادات الويب سيرفر"
exit 0
