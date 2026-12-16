#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/stack_installer/install_apache.sh
#  تثبيت Apache (ea-apache24) عبر EasyApache 4 وإعداده كخدمة نظام
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

log_section "تثبيت Apache (EA4)"

# ── التحقق من التثبيت المسبق ──────────────────────────────────────────────
if rpm -q ea-apache24 &>/dev/null || which httpd &>/dev/null 2>&1; then
    log_warn "Apache مثبت مسبقاً — لا حاجة لإعادة التثبيت"
    # سجّل الحالة في قاعدة البيانات على أي حال
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('apache_installed', '1')"
    exit 0
fi

# ── التثبيت عبر cPanel EasyApache 4 ─────────────────────────────────────
log_info "تثبيت حزمة ea-apache24 عبر yum..."

yum install -y ea-apache24 2>&1 | tee -a "$RAAD_LOG"

# ── تفعيل الخدمة وتشغيلها ──────────────────────────────────────────────
log_info "تفعيل وتشغيل خدمة httpd..."

systemctl enable httpd
systemctl start httpd || { log_error "فشل تشغيل Apache (httpd)"; exit 1; }

# ── التحقق من أن الخدمة تعمل فعلاً ────────────────────────────────────
if ! systemctl is-active --quiet httpd; then
    log_error "خدمة httpd غير نشطة بعد التشغيل — تحقق من journalctl -xe"
    exit 1
fi

log_info "✔ Apache يعمل بنجاح"

# ── حفظ الحالة في قاعدة البيانات ─────────────────────────────────────
sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('apache_installed', '1')"

log_info "✔ تثبيت Apache اكتمل وتم تسجيل الحالة في metrics.db"

exit 0
