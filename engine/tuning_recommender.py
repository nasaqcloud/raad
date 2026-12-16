#!/usr/bin/env python3
"""
engine/tuning_recommender.py — TICKET-012
يحلل بيانات المراقبة من SQLite ويُنتج توصيات JSON للضبط الذكي.
لا يُطبَّق أي تغيير تلقائياً — التوصيات تُخزَّن كـ "pending" وتنتظر موافقة المستخدم.
"""

from __future__ import annotations

import json
import os
import sqlite3
from datetime import datetime, timedelta, timezone
from pathlib import Path

DB_PATH = Path(os.environ.get("RAAD_INSTALL_DIR", "/opt/raad")) / "data" / "metrics.db"

# cPanel EA4: لكل دومين pool مستقل — توصيات max_children/Elastic FPM على مستوى السيرفر كله
# تكتب system_pool_defaults.yaml لكل المواقع دفعة واحدة؛ الضبط لكل موقع من «تشخيص PHP» بدلًا منها.
CPANEL_USERDATA = Path(os.environ.get("RAAD_CPANEL_USERDATA", "/var/cpanel/userdata"))
CPANEL_FPM_CONFIG = Path(os.environ.get("RAAD_PHP_FPM_CONFIG_BIN", "/usr/local/cpanel/scripts/php_fpm_config"))


def cpanel_per_domain_pools() -> bool:
    return CPANEL_USERDATA.is_dir() and CPANEL_FPM_CONFIG.exists()


class TuningRecommender:
    def __init__(self, db_path: Path = DB_PATH) -> None:
        self.db_path = db_path
        self.conn = sqlite3.connect(str(db_path))
        self.conn.row_factory = sqlite3.Row

    def close(self) -> None:
        self.conn.close()

    def _query(self, sql: str, params: tuple = ()) -> list:
        return self.conn.execute(sql, params).fetchall()

    def _get_config(self, key: str) -> str | None:
        row = self.conn.execute(
            "SELECT value FROM current_config WHERE key = ?", (key,)
        ).fetchone()
        return row["value"] if row else None

    def _get_profile(self) -> dict | None:
        row = self.conn.execute(
            "SELECT * FROM server_profile ORDER BY detected_at DESC LIMIT 1"
        ).fetchone()
        return dict(row) if row else None

    def _avg_metric(self, column: str, hours: int = 48) -> float:
        row = self.conn.execute(
            f"SELECT AVG({column}) as avg FROM metric_sample "
            f"WHERE ts >= datetime('now', '-{hours} hours')"
        ).fetchone()
        return float(row["avg"] or 0)

    def _peak_metric(self, column: str, peak_start: int = 18, peak_end: int = 23) -> float:
        """متوسط المقياس في ساعات الذروة (مساءً افتراضياً)."""
        row = self.conn.execute(
            f"SELECT AVG({column}) as avg FROM metric_sample "
            f"WHERE CAST(strftime('%H', ts) AS INTEGER) BETWEEN ? AND ?",
            (peak_start, peak_end),
        ).fetchone()
        return float(row["avg"] or 0)

    def generate_recommendations(self) -> list[dict]:
        """يُنتج قائمة توصيات بصيغة JSON."""
        recommendations = []
        profile = self._get_profile()

        if not profile:
            return []

        cpu_cores = profile["cpu_cores"]

        per_domain = cpanel_per_domain_pools()

        # ── توصية 1: رفع pm.max_children إن كانت Queue مرتفعة ──────────────
        avg_queue = self._avg_metric("php_fpm_queue_len", hours=48)
        avg_active = self._avg_metric("php_fpm_active_workers", hours=48)
        peak_active = self._peak_metric("php_fpm_active_workers")
        current_max_str = self._get_config("fpm_max_children") or "10"
        try:
            current_max = int(current_max_str)
        except ValueError:
            current_max = 10

        saturation_ratio = peak_active / max(current_max, 1)
        if saturation_ratio > 0.85 and not per_domain:
            recommended_max = int(current_max * 1.30)
            recommendations.append({
                "id": "fpm_max_children",
                "module": "php_manager",
                "title": "رفع الحد الأقصى لـ PHP-FPM Workers",
                "current_value": str(current_max),
                "recommended_value": str(recommended_max),
                "reason": f"تشبّع مُرصَد: {saturation_ratio:.0%} من Workers مُستخدَمون في ساعات الذروة",
                "confidence": min(int(saturation_ratio * 100), 95),
                "impact": "high",
            })

        # ── توصية 2: ترقية مستوى الكاش إن كانت Cache Hit Rate منخفضة ───────
        avg_cache_hit = self._avg_metric("cache_hit_ratio", hours=168)  # 7 أيام
        current_cache = self._get_config("cache_level") or "medium"
        if avg_cache_hit < 0.50 and current_cache not in ("high", "maxturbo"):
            recommendations.append({
                "id": "cache_level_upgrade",
                "module": "cache_manager",
                "title": "رفع مستوى الكاش",
                "current_value": current_cache,
                "recommended_value": "high",
                "reason": f"Cache Hit Rate منخفضة ({avg_cache_hit:.0%}) خلال آخر 7 أيام — كاش أقوى سيُقلل الضغط على قاعدة البيانات",
                "confidence": 80,
                "impact": "high",
            })

        # ── توصية 3 (أُزيلت في v2.5.0): innodb_buffer_pool من نسبة من الذاكرة ──────
        # كانت تقترح 60% من RAM بمجرّد تجاوز متوسط الاتصالات 50، دون أي نظر إلى نسبة
        # إصابة الـ buffer pool. على سيرفر حقيقي (نسبة إصابة 99.99997% و128 MB تكفي)
        # كان ذلك يسحب 1.3 GB من PHP-FPM مقابل صفر مكسب — ولا مسار تطبيق لها بعد اليوم
        # (tune_mysql.sh مُعطَّل وTuningController يرفض action = mysql_buffer_pool).
        # البديل: تبويب «قواعد البيانات» (DbDiagnostics + DbRecommendations) الذي يقيس أولاً.

        # ── توصية 4: تفعيل Elastic FPM ──────────────────────────────────────
        # TuningController::toggleElasticFpm يكتب '1'/'0' — نقبل الصيغتين (وأي قيمة falsy)
        elastic_enabled = (self._get_config("elastic_fpm_enabled") or "0").strip().lower()
        if not per_domain and avg_queue > 2 and elastic_enabled in ("0", "false", "off", "no", ""):
            recommendations.append({
                "id": "enable_elastic_fpm",
                "module": "monitoring_agent",
                "title": "تفعيل Elastic FPM",
                "current_value": "disabled",
                "recommended_value": "enabled",
                "reason": f"متوسط Queue {avg_queue:.1f} عامل منتظر — Elastic FPM سيُوازن Workers تلقائياً",
                "confidence": 85,
                "impact": "high",
            })

        # أضف timestamp لكل توصية
        ts = datetime.now(timezone.utc).isoformat()
        for rec in recommendations:
            rec["generated_at"] = ts

        return recommendations

    def save_recommendations(self, recommendations: list[dict]) -> None:
        """يُخزّن التوصيات كـ pending في change_log."""
        for rec in recommendations:
            # تحقق أن نفس التوصية ليست معلّقة، ولم تُطبَّق/تُتجاهَل خلال آخر 7 أيام
            existing = self.conn.execute(
                "SELECT id FROM change_log WHERE module = ? AND action = ? "
                "AND applied_by = 'auto_tuner' AND ("
                "  (rolled_back = 0 AND COALESCE(status, 'pending') = 'pending')"
                "  OR ((status IN ('applied', 'dismissed') OR rolled_back = 1)"
                "      AND ts >= datetime('now', '-7 days'))"
                ")",
                (rec["module"], rec["id"]),
            ).fetchone()
            if existing:
                continue

            # TICKET-018 FIX: حفظ confidence و impact في الأعمدة الجديدة
            # بدل إهمالهما (كانا يُولَّدان في generate_recommendations لكن يُفقدان هنا)
            self.conn.execute(
                "INSERT INTO change_log "
                "(module, action, old_value, new_value, reason, applied_by, confidence, impact, status) "
                "VALUES (?, ?, ?, ?, ?, 'auto_tuner', ?, ?, 'pending')",
                (
                    rec["module"],
                    rec["id"],
                    rec["current_value"],
                    rec["recommended_value"],
                    rec["reason"],
                    rec.get("confidence"),
                    rec.get("impact", "medium"),
                ),
            )
        self.conn.commit()


def main() -> None:
    recommender = TuningRecommender()
    try:
        recs = recommender.generate_recommendations()
        recommender.save_recommendations(recs)
        print(json.dumps(recs, ensure_ascii=False, indent=2))
    finally:
        recommender.close()


if __name__ == "__main__":
    main()
