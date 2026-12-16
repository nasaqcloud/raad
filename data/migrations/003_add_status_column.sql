-- Raad — Migration 003
-- يُضيف عمود status إلى change_log لتمييز حالة توصيات auto_tuner:
--   'pending' | 'applied' | 'dismissed'  (NULL = pending للسجلات القديمة)
-- سابقاً كانت التوصية المُطبَّقة تُعلَّم rolled_back=1 — وهذا يخلطها بالتراجع الفعلي.
--
-- يُدار تلقائياً من DB::runMigrations() في PHP و ensure_schema() في learning_loop.py
-- التشغيل اليدوي: sqlite3 /opt/raad/data/metrics.db < migrations/003_add_status_column.sql

ALTER TABLE change_log ADD COLUMN status TEXT;
