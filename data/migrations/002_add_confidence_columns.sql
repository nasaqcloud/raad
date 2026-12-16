-- Raad — Migration 002
-- يُضيف أعمدة confidence/impact/target_domain إلى change_log
-- آمن للتشغيل مرات متعددة (ALTER يُتجاهل إن كان العمود موجوداً)
--
-- التشغيل: sqlite3 /opt/raad/data/metrics.db < migrations/002_add_confidence_columns.sql

-- TICKET-018 FIX: confidence و impact كانا يُفقدان عند الحفظ
-- (tuning_recommender.py كان يولّدهما لكن لا يُخزّنهما)
ALTER TABLE change_log ADD COLUMN confidence INTEGER;
ALTER TABLE change_log ADD COLUMN impact TEXT;

-- مُعَد للمرحلة 3 (Per-Site) — NULL يعني تغيير على مستوى السيرفر العام
ALTER TABLE change_log ADD COLUMN target_domain TEXT;

-- توسعة applied_by لدعم alert_sender
-- (SQLite لا يدعم ALTER CHECK — القيد يُفرض في PHP/Python فقط)
