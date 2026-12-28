#!/usr/bin/env python3
"""
engine/alert_sender.py
نظام التنبيهات — يُرسل تنبيهات عبر Telegram و/أو Email
عند تجاوز عتبات الـ CPU أو RAM أو PHP-FPM Queue.

الاستخدام:
  python3 alert_sender.py --cpu 2.5 --ram 7800 --queue 5
  python3 alert_sender.py --test            (إرسال تنبيه اختباري)
  python3 alert_sender.py --notice "العنوان" "النص"   (رسالة جاهزة، من متابعة قاعدة البيانات)

C3 FIX: هذا الملف كان مذكوراً في defaults.yaml (telegram_bot_token, telegram_chat_id)
         لكنه لم يكن موجوداً أبداً.
"""

from __future__ import annotations

import argparse
import html
import json
import os
import smtplib
import sqlite3
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from email.mime.text import MIMEText
from pathlib import Path

DB_PATH   = Path(os.environ.get("RAAD_INSTALL_DIR", "/opt/raad")) / "data" / "metrics.db"
LOCK_FILE = Path("/tmp/raad_alert_lock")


# ── حدود التنبيه الافتراضية ─────────────────────────────────────────────
DEFAULT_THRESHOLDS = {
    "cpu_load":   3.0,    # load average × عدد الأنوية
    "ram_pct":    85,     # نسبة مئوية
    "fpm_queue":  3,      # عدد الطلبات المنتظرة في queue
    "slow_query": 100,    # عدد slow queries المتراكمة
}

# مدة Cooldown بين تنبيهين متتاليين لنفس المشكلة (دقائق)
COOLDOWN_MINUTES = 30


def _get_config(key: str, default: str = "") -> str:
    """يقرأ إعداداً من current_config في SQLite."""
    try:
        conn = sqlite3.connect(str(DB_PATH))
        row = conn.execute(
            "SELECT value FROM current_config WHERE key = ?", (key,)
        ).fetchone()
        conn.close()
        return row[0] if row else default
    except Exception:
        return default


def _set_config(key: str, value: str) -> None:
    try:
        conn = sqlite3.connect(str(DB_PATH))
        conn.execute(
            "INSERT OR REPLACE INTO current_config (key, value) VALUES (?, ?)",
            (key, value),
        )
        conn.commit()
        conn.close()
    except Exception:
        pass


def _check_cooldown(alert_key: str) -> bool:
    """يُعيد True إن كان مسموحاً بإرسال التنبيه (انتهى Cooldown)."""
    last_str = _get_config(f"alert_last_{alert_key}")
    if not last_str:
        return True
    try:
        last_ts = datetime.fromisoformat(last_str)
        return datetime.now(timezone.utc) - last_ts > timedelta(minutes=COOLDOWN_MINUTES)
    except ValueError:
        return True


def _mark_sent(alert_key: str) -> None:
    _set_config(f"alert_last_{alert_key}", datetime.now(timezone.utc).isoformat())


# ── إرسال Telegram ───────────────────────────────────────────────────────
def send_telegram(message: str, bot_token: str, chat_id: str) -> bool:
    if not bot_token or not chat_id:
        return False
    url = f"https://api.telegram.org/bot{bot_token}/sendMessage"
    payload = json.dumps({
        "chat_id":    chat_id,
        "text":       message,
        "parse_mode": "HTML",
    }).encode("utf-8")
    req = urllib.request.Request(
        url,
        data=payload,
        headers={"Content-Type": "application/json"},
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=10) as resp:
            result = json.loads(resp.read())
            return bool(result.get("ok"))
    except (urllib.error.URLError, json.JSONDecodeError, Exception):
        return False


# ── إرسال Email (عبر sendmail/postfix محلي) ──────────────────────────────
def send_email(subject: str, body: str, to_addr: str) -> bool:
    if not to_addr:
        return False
    msg = MIMEText(body, "plain", "utf-8")
    msg["Subject"] = subject
    msg["From"]    = "raad@localhost"
    msg["To"]      = to_addr
    try:
        # يستخدم SMTP المحلي (Postfix/Sendmail)
        with smtplib.SMTP("localhost", 25, timeout=5) as smtp:
            smtp.sendmail("raad@localhost", [to_addr], msg.as_string())
        return True
    except Exception:
        # Fallback: استخدام sendmail binary
        try:
            proc = subprocess.run(
                ["sendmail", "-t"],
                input=msg.as_string().encode("utf-8"),
                capture_output=True,
                timeout=5,
            )
            return proc.returncode == 0
        except Exception:
            return False


# ── قراءة الذاكرة الكلية ──────────────────────────────────────────────────
def read_mem_total_mb(meminfo_path: Path = Path("/proc/meminfo")) -> int:
    """يقرأ MemTotal بالمفتاح (split()[4] كان يلتقط قيمة MemFree وليس MemTotal)."""
    for line in meminfo_path.read_text(encoding="utf-8").splitlines():
        key, _, rest = line.partition(":")
        if key.strip() == "MemTotal":
            return int(rest.split()[0]) // 1024  # kB → MB
    raise ValueError("MemTotal غير موجود في /proc/meminfo")


# ── بناء رسالة التنبيه ────────────────────────────────────────────────────
def build_message(alerts: list[dict], hostname: str) -> tuple[str, str]:
    """يُعيد (نص Telegram HTML, نص Email plain)."""
    ts = datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M UTC")
    # parse_mode=HTML: أي نص ديناميكي يُهرَّب — hostname يحوي '<' أو '&' كان يُفشل الإرسال كلياً
    safe_host = html.escape(hostname)
    header = f"🚨 <b>Raad — تنبيه: {safe_host}</b>\n⏰ {ts}\n\n"
    items_html = ""
    items_plain = f"Raad — تنبيه: {hostname}\n{ts}\n\n"

    for alert in alerts:
        emoji = {"cpu": "⚡", "ram": "🧠", "queue": "🔄", "slow": "🐢"}.get(alert["type"], "⚠️")
        items_html  += (
            f"{emoji} <b>{html.escape(str(alert['title']))}</b>: "
            f"{html.escape(str(alert['value']))}\n"
        )
        items_plain += f"[{alert['type'].upper()}] {alert['title']}: {alert['value']}\n"

    footer_html  = "\n<i>Raad • Auto Alert System</i>"
    footer_plain = "\n-- Raad Auto Alert"

    return header + items_html + footer_html, items_plain + footer_plain


# ── نقطة الدخول الرئيسية ─────────────────────────────────────────────────
def main() -> None:
    parser = argparse.ArgumentParser(description="Raad Alert Sender")
    parser.add_argument("--cpu",   type=float, default=0.0, help="CPU load average")
    parser.add_argument("--ram",   type=int,   default=0,   help="RAM used MB")
    parser.add_argument("--queue", type=int,   default=0,   help="PHP-FPM queue length")
    parser.add_argument("--test",  action="store_true",     help="إرسال تنبيه اختباري")
    parser.add_argument("--notice", nargs=2, metavar=("TITLE", "TEXT"), help="إرسال رسالة جاهزة")
    args = parser.parse_args()

    # إعدادات التنبيه من DB (يُكتَب فيها عند install.sh أو من الـ dashboard)
    bot_token  = _get_config("telegram_bot_token")
    chat_id    = _get_config("telegram_chat_id")
    email_addr = _get_config("email_alerts")
    hostname   = _get_config("server_hostname") or subprocess.getoutput("hostname -f 2>/dev/null || hostname")

    # وضع اختباري
    if args.test:
        test_msg_html, test_msg_plain = build_message([
            {"type": "test", "title": "اختبار التنبيهات", "value": "يعمل بشكل صحيح ✔"}
        ], hostname)
        tg_ok = send_telegram(test_msg_html, bot_token, chat_id)
        em_ok = send_email(f"[Raad] تنبيه اختباري — {hostname}", test_msg_plain, email_addr)
        print(json.dumps({"telegram": tg_ok, "email": em_ok}, ensure_ascii=False))
        sys.exit(0)

    # لا قناة إرسال مُعدّة → لا فائدة من التحليل ولا تسجيل
    if not ((bot_token and chat_id) or email_addr):
        sys.exit(0)

    if args.notice:
        title, text = args.notice
        tg_ok = send_telegram(f"<b>{html.escape(title)}</b>\n{html.escape(hostname)}\n\n{html.escape(text)}", bot_token, chat_id)
        em_ok = send_email(f"[Raad] {title} — {hostname}", f"{hostname}\n\n{text}\n", email_addr)
        print(json.dumps({"telegram": tg_ok, "email": em_ok}, ensure_ascii=False))
        sys.exit(0 if tg_ok or em_ok else 1)

    # قراءة معلومات النظام لاستكمال التحليل
    try:
        total_ram = read_mem_total_mb()
        ram_pct   = int(args.ram * 100 / total_ram) if total_ram > 0 else 0
    except Exception:
        total_ram = 0
        ram_pct   = 0

    try:
        cpu_cores = int(subprocess.getoutput("nproc 2>/dev/null || echo 1"))
    except ValueError:
        cpu_cores = os.cpu_count() or 1
    thresholds = DEFAULT_THRESHOLDS

    # ── تجميع التنبيهات ─────────────────────────────────────────────────
    alerts = []

    if args.cpu > thresholds["cpu_load"] * cpu_cores and _check_cooldown("cpu"):
        alerts.append({
            "type":  "cpu",
            "title": "CPU Load مرتفع",
            "value": f"{args.cpu:.1f} (العتبة: {thresholds['cpu_load'] * cpu_cores:.0f})",
        })

    if ram_pct > thresholds["ram_pct"] and _check_cooldown("ram"):
        alerts.append({
            "type":  "ram",
            "title": "RAM عالية",
            "value": f"{ram_pct}% ({args.ram}MB / {total_ram}MB)",
        })

    if args.queue > thresholds["fpm_queue"] and _check_cooldown("queue"):
        alerts.append({
            "type":  "queue",
            "title": "PHP-FPM Queue مرتفعة",
            "value": f"{args.queue} طلب منتظر",
        })

    if not alerts:
        sys.exit(0)

    # ── إرسال ────────────────────────────────────────────────────────────
    msg_html, msg_plain = build_message(alerts, hostname)
    subject = f"[Raad] {len(alerts)} تنبيه على {hostname}"

    results = {
        "alerts_count": len(alerts),
        "telegram": send_telegram(msg_html, bot_token, chat_id),
        "email":    send_email(subject, msg_plain, email_addr),
    }

    print(json.dumps(results, ensure_ascii=False))

    # Cooldown يُسجَّل فقط بعد إرسال ناجح عبر قناة واحدة على الأقل —
    # تسجيله قبل الإرسال كان يُسكت التنبيه 30 دقيقة حتى لو فشل الإرسال
    if results["telegram"] or results["email"]:
        for alert in alerts:
            _mark_sent(alert["type"])

    # تسجيل إرسال التنبيه في DB
    try:
        conn = sqlite3.connect(str(DB_PATH))
        conn.execute(
            "INSERT INTO change_log (module, action, old_value, new_value, reason, applied_by) "
            "VALUES ('monitoring', 'alert_sent', '', ?, ?, 'alert_sender')",
            (json.dumps([a["type"] for a in alerts]), f"tg={results['telegram']} email={results['email']}"),
        )
        conn.commit()
        conn.close()
    except Exception:
        pass


if __name__ == "__main__":
    main()
