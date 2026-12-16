#!/usr/bin/env python3
"""
engine/learning_loop.py — Raad Decision Engine Loop
يُشغَّل كل ساعة من Cron لقراءة بيانات المراقبة وكتابة التوصيات التلقائية.

C7 FIX: هذا الملف كان مُجدوَلاً في Cron من install.sh لكنه لم يكن موجوداً.
"""

from __future__ import annotations

import json
import logging
import os
import sqlite3
import sys
from datetime import datetime, timezone
from pathlib import Path

# ── الثوابت ─────────────────────────────────────────────────────────────────
INSTALL_DIR   = Path(os.environ.get("RAAD_INSTALL_DIR", "/opt/raad"))
DB_PATH       = INSTALL_DIR / "data" / "metrics.db"
ENGINE_DIR    = INSTALL_DIR / "engine"
LOG_FILE      = Path("/var/log/raad-tuner.log")
LEARNING_WINDOW_HOURS = int(os.environ.get("RAAD_LEARNING_WINDOW", "48"))

# مدة تجاهل إعادة اقتراح توصية سبق تطبيقها/تجاهلها (أيام)
RECOMMENDATION_COOLDOWN_DAYS = int(os.environ.get("RAAD_RECOMMENDATION_COOLDOWN_DAYS", "7"))

# أعمدة أُضيفت بعد v1.0 — تُضاف تلقائياً إن كانت DB قديمة (مثل DB::runMigrations في PHP)
CHANGE_LOG_MIGRATIONS = {
    "original_path":   "TEXT",
    "snapshot_reason": "TEXT",
    "confidence":      "INTEGER",
    "impact":          "TEXT",
    "target_domain":   "TEXT",
    "status":          "TEXT",
}

# إضافة مسار engine إلى sys.path لاستيراد الموديولات الموجودة
# (+ مجلد هذا الملف نفسه — يسمح بالتشغيل من المستودع/الاختبارات)
sys.path.insert(0, str(ENGINE_DIR))
sys.path.insert(1, str(Path(__file__).resolve().parent))

_handlers: list[logging.Handler] = [logging.StreamHandler(sys.stdout)]
try:
    # قد يفشل عند التشغيل كمستخدم غير root (اختبارات) — لا نُسقط السكربت بسبب السجل
    if LOG_FILE.parent.exists():
        _handlers.append(logging.FileHandler(LOG_FILE, encoding="utf-8"))
except OSError:
    pass

logging.basicConfig(
    level=logging.INFO,
    format="[%(asctime)s] %(levelname)s %(message)s",
    handlers=_handlers,
)
log = logging.getLogger("learning_loop")


# ── قراءة بيانات المراقبة ───────────────────────────────────────────────────
def fetch_recent_metrics(conn: sqlite3.Connection, hours: int) -> list[dict]:
    """يقرأ metric_sample من آخر N ساعة بترتيب زمني تصاعدي."""
    cursor = conn.execute(
        """
        SELECT * FROM metric_sample
        WHERE ts >= datetime('now', :offset)
        ORDER BY ts ASC
        """,
        {"offset": f"-{hours} hours"},
    )
    cols = [d[0] for d in cursor.description]
    return [dict(zip(cols, row)) for row in cursor.fetchall()]


# ── تهيئة المخطط (إن لم يُهيَّأ عند التثبيت) ───────────────────────────────
def _find_schema_file() -> Path | None:
    candidates = [
        INSTALL_DIR / "data" / "schema.sql",
        Path(__file__).resolve().parent.parent / "data" / "schema.sql",
    ]
    for path in candidates:
        if path.is_file():
            return path
    return None


def ensure_schema(conn: sqlite3.Connection) -> None:
    """ينشئ الجداول من schema.sql إن كانت مفقودة، ثم يضيف الأعمدة الناقصة لـ change_log."""
    has_table = conn.execute(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'change_log'"
    ).fetchone()
    if not has_table:
        schema = _find_schema_file()
        if schema is None:
            raise RuntimeError("جداول DB غير موجودة و schema.sql غير متوفر لتهيئتها")
        log.info("تهيئة مخطط قاعدة البيانات من %s", schema)
        conn.executescript(schema.read_text(encoding="utf-8"))

    existing = {row[1] for row in conn.execute("PRAGMA table_info(change_log)")}
    for column, col_type in CHANGE_LOG_MIGRATIONS.items():
        if column not in existing:
            conn.execute(f"ALTER TABLE change_log ADD COLUMN {column} {col_type}")
            log.info("ترحيل: أُضيف العمود change_log.%s", column)
    conn.commit()


# ── ملف تعريف العتاد: بدونه يُعيد TuningRecommender قائمة فارغة دائماً ─────────
def ensure_server_profile(conn: sqlite3.Connection, db_path: Path) -> bool:
    """يشغّل hardware_profiler إن كان server_profile فارغاً. يُعيد True إن وُجد ملف تعريف."""
    if conn.execute("SELECT 1 FROM server_profile LIMIT 1").fetchone():
        return True

    try:
        import hardware_profiler  # type: ignore

        profile = hardware_profiler.profile_server()
        row_id = hardware_profiler.save_to_db(profile, db_path)
        log.info(
            "hardware_profiler: ملف تعريف جديد #%s (CPU=%s, RAM=%sMB, disk=%s)",
            row_id, profile["cpu_cores"], profile["ram_mb"], profile["disk_type"],
        )
        return True
    except Exception as exc:  # noqa: BLE001
        log.warning("تعذّر تشغيل hardware_profiler: %s — ستُستخدم القواعد المحلية فقط", exc)
        return False


# ── كتابة التوصية في change_log ─────────────────────────────────────────────
def write_recommendation(
    conn: sqlite3.Connection,
    module: str,
    action: str,
    old_value: str | None,
    new_value: str,
    reason_meta: dict,
) -> int:
    """يكتب توصية جديدة بحقل applied_by='auto_tuner' و status='pending'."""
    reason_json = json.dumps(reason_meta, ensure_ascii=False)
    cursor = conn.execute(
        """
        INSERT INTO change_log
            (module, action, old_value, new_value, reason, applied_by, rolled_back,
             confidence, impact, status)
        VALUES (?, ?, ?, ?, ?, 'auto_tuner', 0, ?, ?, 'pending')
        """,
        (
            module, action, old_value, new_value, reason_json,
            reason_meta.get("confidence"), reason_meta.get("impact", "medium"),
        ),
    )
    conn.commit()
    return cursor.lastrowid  # type: ignore[return-value]


# ── فحص: هل التوصية موجودة بالفعل (تجنّب التكرار) ─────────────────────────
def recommendation_exists(conn: sqlite3.Connection, module: str, action: str) -> bool:
    """
    True إن وُجدت توصية معلّقة لنفس الـ module/action، أو توصية طُبِّقت/تُجوهلت
    خلال آخر RECOMMENDATION_COOLDOWN_DAYS يوماً (rolled_back=1 = سجلات قديمة قبل عمود status).
    """
    cursor = conn.execute(
        """
        SELECT COUNT(*) FROM change_log
        WHERE module = ? AND action = ?
          AND applied_by = 'auto_tuner'
          AND (
                (rolled_back = 0 AND COALESCE(status, 'pending') = 'pending')
             OR ((status IN ('applied', 'dismissed') OR rolled_back = 1)
                 AND ts >= datetime('now', ?))
          )
        """,
        (module, action, f"-{RECOMMENDATION_COOLDOWN_DAYS} days"),
    )
    return bool(cursor.fetchone()[0])


def _normalize_confidence(value) -> int | None:
    """الثقة كنسبة مئوية صحيحة (0.80 → 80)."""
    if value is None:
        return None
    try:
        num = float(value)
    except (TypeError, ValueError):
        return None
    return int(round(num * 100 if num <= 1 else num))


def normalize_recommender_output(recs: list[dict]) -> list[dict]:
    """
    TuningRecommender يُعيد {id, module, title, current_value, recommended_value, reason(str), ...}
    بينما الحلقة تكتب {module, action, old_value, new_value, reason(dict)} — توحيد الصيغة.
    """
    normalized = []
    for rec in recs:
        normalized.append({
            "module":    rec["module"],
            "action":    rec.get("action") or rec["id"],
            "old_value": rec.get("old_value", rec.get("current_value")),
            "new_value": str(rec.get("new_value", rec.get("recommended_value", ""))),
            "reason": {
                "title":      rec.get("title", ""),
                "reason":     rec.get("reason", ""),
                "confidence": _normalize_confidence(rec.get("confidence")),
                "impact":     rec.get("impact", "medium"),
            },
        })
    return normalized


# ── منطق التوصيات ───────────────────────────────────────────────────────────
def generate_recommendations(metrics: list[dict], db_path: Path | None = None) -> list[dict]:
    """
    يُمرّر البيانات لـ tuning_recommender إن كان متوفراً،
    وإلا (أو إن لم يُنتج شيئاً — مثلاً server_profile فارغ) يُطبّق قواعد بسيطة محلياً كـ fallback.
    """
    if not metrics:
        log.info("لا توجد بيانات كافية للتحليل (%d نقطة)", len(metrics))
        return []

    # محاولة استخدام tuning_recommender.py الموجود أصلاً
    try:
        from tuning_recommender import TuningRecommender  # type: ignore

        recommender = TuningRecommender(db_path or DB_PATH)
        try:
            recommendations = recommender.generate_recommendations()
        finally:
            recommender.close()
        log.info("TuningRecommender: %d توصية مُولَّدة", len(recommendations))
        if recommendations:
            return normalize_recommender_output(recommendations)
        log.info("TuningRecommender لم يُنتج توصيات — تشغيل القواعد المحلية أيضاً")
    except ImportError:
        log.warning("tuning_recommender.py غير متوفر — استخدام قواعد fallback المحلية")
    except Exception as exc:  # noqa: BLE001
        log.error("خطأ في TuningRecommender: %s — الرجوع للقواعد المحلية", exc)

    # ── قواعد بسيطة (Fallback) ────────────────────────────────────────────
    recs: list[dict] = []
    if not metrics:
        return recs

    # متوسط CPU في آخر 24 نقطة (= 24 ساعة)
    recent = metrics[-24:] if len(metrics) >= 24 else metrics
    avg_cpu = sum(m.get("cpu_load_1m") or 0 for m in recent) / max(len(recent), 1)
    avg_fpm_queue = sum(m.get("php_fpm_queue_len") or 0 for m in recent) / max(len(recent), 1)
    avg_ram_mb = sum(m.get("ram_used_mb") or 0 for m in recent) / max(len(recent), 1)
    avg_cache_hit = sum(m.get("cache_hit_ratio") or 0 for m in recent) / max(len(recent), 1)

    log.info(
        "متوسطات (آخر %d ساعة): CPU=%.2f | FPM_queue=%.1f | RAM=%d MB | cache_hit=%.2f%%",
        len(recent), avg_cpu, avg_fpm_queue, avg_ram_mb, avg_cache_hit * 100,
    )

    # توصية 1: رفع max_children إذا كان طابور FPM مرتفعاً باستمرار
    if avg_fpm_queue > 3:
        recs.append({
            "module":     "php_manager",
            "action":     "fpm_max_children",
            "old_value":  None,
            "new_value":  "high",
            "reason": {
                "title":      "رفع الحد الأقصى لـ PHP-FPM Workers",
                "reason":     f"متوسط طابور FPM = {avg_fpm_queue:.1f} طلب خلال آخر {len(recent)} ساعة — يشير لضغط مرتفع",
                "confidence": 80,
                "impact":     "high",
            },
        })

    # توصية 2: ترقية مستوى الكاش إذا كانت نسبة cache hit منخفضة
    if 0 < avg_cache_hit < 0.5 and avg_cpu > 1.5:
        recs.append({
            "module":     "cache_manager",
            "action":     "cache_level_upgrade",
            "old_value":  None,
            "new_value":  "high",
            "reason": {
                "title":      "ترقية مستوى الكاش",
                "reason":     f"Cache hit ratio = {avg_cache_hit*100:.1f}% مع CPU = {avg_cpu:.2f} — الكاش الحالي غير كافٍ",
                "confidence": 72,
                "impact":     "high",
            },
        })

    return recs


# ── نقطة الدخول الرئيسية ────────────────────────────────────────────────────
def main() -> None:
    log.info("═══ Learning Loop — %s ═══", datetime.now(timezone.utc).isoformat())

    if not DB_PATH.parent.is_dir():
        log.error("مجلد البيانات غير موجود: %s — تخطّي (هل تم التثبيت؟)", DB_PATH.parent)
        sys.exit(0)

    new_db = not DB_PATH.exists()
    try:
        conn = sqlite3.connect(str(DB_PATH))
        conn.row_factory = sqlite3.Row
        if new_db:
            os.chmod(DB_PATH, 0o600)
    except (sqlite3.Error, OSError) as exc:
        log.error("فشل الاتصال بقاعدة البيانات: %s", exc)
        sys.exit(1)

    try:
        ensure_schema(conn)
        ensure_server_profile(conn, DB_PATH)

        metrics = fetch_recent_metrics(conn, LEARNING_WINDOW_HOURS)
        log.info("تم قراءة %d نقطة قياس من آخر %d ساعة", len(metrics), LEARNING_WINDOW_HOURS)

        recommendations = generate_recommendations(metrics, DB_PATH)

        written = 0
        for rec in recommendations:
            if recommendation_exists(conn, rec["module"], rec["action"]):
                log.info("توصية موجودة بالفعل: %s/%s — تخطّي", rec["module"], rec["action"])
                continue
            rec_id = write_recommendation(
                conn,
                module=rec["module"],
                action=rec["action"],
                old_value=rec.get("old_value"),
                new_value=rec["new_value"],
                reason_meta=rec["reason"],
            )
            log.info("توصية جديدة #%d: %s/%s", rec_id, rec["module"], rec["action"])
            written += 1

        log.info("اكتملت الدورة: %d توصية جديدة من %d مُولَّدة", written, len(recommendations))

        # P1 FIX: حذف البيانات القديمة — يمنع تراكم DB بلا حدود
        try:
            deleted_metrics = conn.execute(
                "DELETE FROM metric_sample WHERE ts < datetime('now', '-30 days')"
            ).rowcount
            deleted_logs = conn.execute(
                "DELETE FROM change_log WHERE ts < datetime('now', '-90 days') "
                "AND (rolled_back = 1 OR status IN ('applied', 'dismissed'))"
            ).rowcount
            conn.commit()
            if deleted_metrics or deleted_logs:
                log.info(
                    "Data retention: حُذف %d metric_sample + %d change_log قديمة",
                    deleted_metrics, deleted_logs,
                )
        except Exception as cleanup_err:  # noqa: BLE001
            log.warning("فشل تنظيف البيانات القديمة: %s", cleanup_err)

    except Exception as exc:  # noqa: BLE001
        log.error("خطأ غير متوقع في learning_loop: %s", exc, exc_info=True)
        sys.exit(1)
    finally:
        conn.close()


if __name__ == "__main__":
    main()
