#!/usr/bin/env bash
# ══════════════════════════════════════════════════════════════════════════════
#  modules/stack_installer/install_mysql.sh
#  تثبيت MariaDB (بديل MySQL) وتأمينه وإعداده كخدمة نظام
# ══════════════════════════════════════════════════════════════════════════════
set -euo pipefail
source "$(dirname "$0")/../lib/common.sh"

require_root

log_section "تثبيت MariaDB (MySQL)"

# ── التحقق من التثبيت المسبق ──────────────────────────────────────────────
if rpm -q MariaDB-server &>/dev/null; then
    log_warn "MariaDB مثبت مسبقاً — لا حاجة لإعادة التثبيت"
    # سجّل الحالة في قاعدة البيانات على أي حال
    sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
        "INSERT OR REPLACE INTO current_config (key, value) VALUES ('mysql_installed', '1')"
    exit 0
fi

# ── التثبيت عبر yum ──────────────────────────────────────────────────────
log_info "تثبيت MariaDB-server و MariaDB-client عبر yum..."

yum install -y MariaDB-server MariaDB-client 2>&1 | tee -a "$RAAD_LOG"

# ── تفعيل الخدمة وتشغيلها ──────────────────────────────────────────────
log_info "تفعيل وتشغيل خدمة mariadb..."

systemctl enable mariadb
systemctl start mariadb || { log_error "فشل تشغيل MariaDB"; exit 1; }

# ── التحقق من أن الخدمة تعمل فعلاً ────────────────────────────────────
if ! systemctl is-active --quiet mariadb; then
    log_error "خدمة mariadb غير نشطة بعد التشغيل — تحقق من journalctl -xe"
    exit 1
fi

log_info "✔ MariaDB يعمل بنجاح"

# ── تأمين قاعدة البيانات (بديل mysql_secure_installation غير التفاعلي) ──
log_info "تطبيق إعدادات الأمان الأساسية..."

mysql -u root -e "DELETE FROM mysql.user WHERE User=''; \
DROP DATABASE IF EXISTS test; \
FLUSH PRIVILEGES;" 2>&1 | tee -a "$RAAD_LOG" \
    || { log_warn "تحذير: فشل تطبيق بعض إعدادات الأمان — تحقق يدوياً"; }

log_info "✔ إعدادات الأمان الأساسية طُبِّقت"

# ── حفظ الحالة في قاعدة البيانات ─────────────────────────────────────
sqlite3 "${RAAD_DATA_DIR}/metrics.db" \
    "INSERT OR REPLACE INTO current_config (key, value) VALUES ('mysql_installed', '1')"

log_info "✔ تثبيت MariaDB اكتمل وتم تسجيل الحالة في metrics.db"

exit 0
