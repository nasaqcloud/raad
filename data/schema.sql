-- Raad — SQLite Schema v1.3
-- يُنفَّذ مرة واحدة عند التثبيت: sqlite3 /opt/raad/data/metrics.db < schema.sql
-- v1.1: أُضيف original_path في change_log (إصلاح C1)، snapshot_reason (تحسين L4)، INDEX على metric_sample(ts) (إصلاح M5)

CREATE TABLE IF NOT EXISTS server_profile (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cpu_cores INTEGER NOT NULL,
    ram_mb INTEGER NOT NULL,
    disk_type TEXT NOT NULL CHECK(disk_type IN ('hdd','ssd','nvme')),
    os_name TEXT NOT NULL,
    detected_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS metric_sample (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ts DATETIME DEFAULT CURRENT_TIMESTAMP,
    cpu_load_1m REAL,
    ram_used_mb INTEGER,
    disk_io_read_kb INTEGER,
    disk_io_write_kb INTEGER,
    mysql_connections INTEGER,
    php_fpm_active_workers INTEGER,
    php_fpm_queue_len INTEGER,
    cache_hit_ratio REAL
);

-- فهرس ضروري لتسريع استعلامات getMetricHistory() الزمنية
CREATE INDEX IF NOT EXISTS idx_metric_sample_ts ON metric_sample(ts);

CREATE TABLE IF NOT EXISTS change_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ts DATETIME DEFAULT CURRENT_TIMESTAMP,
    module TEXT NOT NULL,
    action TEXT NOT NULL,
    old_value TEXT,
    new_value TEXT,
    reason TEXT,
    applied_by TEXT NOT NULL CHECK(applied_by IN ('user','auto_tuner','alert_sender')),
    snapshot_path TEXT,
    -- المسار الكامل (absolute path) للملف الأصلي — يُستخدَم في rollback بدل إعادة بناء المسار من basename
    original_path TEXT,
    -- سبب الـ rollback: 'exec_failed' | 'verify_failed' | 'user_request' — للتمييز في واجهة السجلات
    snapshot_reason TEXT,
    rolled_back INTEGER DEFAULT 0,
    -- v1.2 (TICKET-018): metadata التوصيات + مُعَد للمرحلة 3 (Per-Site)
    confidence INTEGER,
    impact TEXT,
    target_domain TEXT,
    -- v1.3: حالة توصية auto_tuner: 'pending' | 'applied' | 'dismissed' (NULL = pending للسجلات القديمة)
    status TEXT
);

-- ملاحظة: snapshot_path قد يحوي مساراً واحداً (سجلات قديمة) أو JSON array
-- بصيغة [{"backup": "...", "target": "..."}] عند نسخ أكثر من ملف في نفس التنفيذ.

-- ملاحظة: ترحيل الأعمدة الجديدة (original_path, snapshot_reason, confidence, impact, target_domain, status)
-- يُدار تلقائياً من DB::getInstance()->runMigrations() في PHP و ensure_schema() في learning_loop.py
-- ولا يحتاج ALTER هنا لأن الأعمدة مُعرَّفة بالفعل في CREATE TABLE أعلاه

CREATE TABLE IF NOT EXISTS current_config (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
