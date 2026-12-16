<?php

declare(strict_types=1);

namespace Raad\Services;

use PDO;
use PDOException;

/**
 * SQLite database service — singleton pattern.
 * Manages all database operations for Raad.
 */
class DB
{
    private static ?self $instance = null;
    private PDO $pdo;

    /** @var string Default database path on production servers */
    private const DEFAULT_DB_PATH = '/opt/raad/data/metrics.db';

    private function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $this->pdo = new PDO("sqlite:{$dbPath}", null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        // Enable WAL mode for better concurrent read performance
        $this->pdo->exec('PRAGMA journal_mode=WAL');
        $this->pdo->exec('PRAGMA foreign_keys=ON');
    }

    /**
     * Get singleton instance.
     *
     * @param string|null $dbPath Override path (useful for testing)
     */
    public static function getInstance(?string $dbPath = null): self
    {
        if (self::$instance === null) {
            self::$instance = new self($dbPath ?? self::DEFAULT_DB_PATH);
            // تهيئة المخطط تلقائياً إن لم يُهيَّأ عند التثبيت (مثلاً sqlite3 CLI غير مثبت)
            self::$instance->ensureSchema();
            // Auto-migration: إضافة الأعمدة الجديدة للتثبيتات الموجودة (آمن للتشغيل مرات متعددة)
            self::$instance->runMigrations();
        }
        return self::$instance;
    }

    /**
     * Reset singleton (for testing purposes only).
     */
    public static function resetInstance(): void
    {
        self::$instance = null;
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Initialize database schema from schema.sql file.
     */
    public function initSchema(string $schemaPath): void
    {
        $sql = file_get_contents($schemaPath);
        if ($sql === false) {
            throw new \RuntimeException("Cannot read schema file: {$schemaPath}");
        }
        $this->pdo->exec($sql);
    }

    /**
     * مسار schema.sql نسبةً لمجلد التثبيت (dashboard/backend/src/Services → الجذر)
     * يعمل في /opt/raad وفي نسخة المستودع أثناء الاختبار.
     */
    public static function defaultSchemaPath(): string
    {
        return dirname(__DIR__, 4) . '/data/schema.sql';
    }

    /**
     * إن كان جدول change_log غير موجود → تهيئة المخطط كاملاً من schema.sql.
     * install.sh كان يعتمد على sqlite3 CLI فقط، و initSchema() لم تُستدعَ أبداً.
     */
    private function ensureSchema(): void
    {
        $exists = $this->pdo->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'change_log'"
        )->fetchColumn();

        if ($exists === false) {
            $this->initSchema(self::defaultSchemaPath());
        }
    }

    /**
     * تشغيل ترحيلات قاعدة البيانات (آمنة للتشغيل مرات متعددة — تتجاهل الخطأ إن كان العمود موجوداً بالفعل)
     */
    private function runMigrations(): void
    {
        $migrations = [
            // v1.1: إضافة original_path لـ change_log (إصلاح C1)
            "ALTER TABLE change_log ADD COLUMN original_path TEXT",
            // v1.1: إضافة snapshot_reason لتمييز سبب الـ rollback (تحسين L4)
            "ALTER TABLE change_log ADD COLUMN snapshot_reason TEXT",
            // v1.1: INDEX على ts لتسريع الاستعلامات (إصلاح M5)
            "CREATE INDEX IF NOT EXISTS idx_metric_sample_ts ON metric_sample(ts)",
            // v1.2: أعمدة confidence و impact — يستخدمها tuning_recommender.py (TICKET-018)
            "ALTER TABLE change_log ADD COLUMN confidence INTEGER",
            "ALTER TABLE change_log ADD COLUMN impact TEXT",
            // v1.2: target_domain — مُعَد للمرحلة 3 (Per-Site)
            "ALTER TABLE change_log ADD COLUMN target_domain TEXT",
            // v1.3: حالة التوصية (pending|applied|dismissed) بدل إساءة استخدام rolled_back=1
            "ALTER TABLE change_log ADD COLUMN status TEXT",
        ];

        foreach ($migrations as $sql) {
            try {
                $this->pdo->exec($sql);
            } catch (\PDOException $e) {
                // خطأ "duplicate column name" يعني أن الترحيل سبق تشغيله — تجاهل
                // خطأ "index already exists" تتجاهل بفضل IF NOT EXISTS
                // أي خطأ آخر يُسجَّل بدل ابتلاعه بصمت
                if (!str_contains($e->getMessage(), 'duplicate column')) {
                    error_log('[Raad] Migration failed: ' . $sql . ' — ' . $e->getMessage());
                }
            }
        }
    }

    // ─── metric_sample ────────────────────────────────────────────────

    /**
     * Insert a metric sample.
     *
     * @param array{
     *     cpu_load_1m?: float,
     *     ram_used_mb?: int,
     *     disk_io_read_kb?: int,
     *     disk_io_write_kb?: int,
     *     mysql_connections?: int,
     *     php_fpm_active_workers?: int,
     *     php_fpm_queue_len?: int,
     *     cache_hit_ratio?: float
     * } $data
     */
    public function insertMetricSample(array $data): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO metric_sample
                (cpu_load_1m, ram_used_mb, disk_io_read_kb, disk_io_write_kb,
                 mysql_connections, php_fpm_active_workers, php_fpm_queue_len, cache_hit_ratio)
             VALUES (:cpu, :ram, :dior, :diow, :mysql, :fpm_active, :fpm_queue, :cache)'
        );

        return $stmt->execute([
            ':cpu'        => $data['cpu_load_1m'] ?? null,
            ':ram'        => $data['ram_used_mb'] ?? null,
            ':dior'       => $data['disk_io_read_kb'] ?? null,
            ':diow'       => $data['disk_io_write_kb'] ?? null,
            ':mysql'      => $data['mysql_connections'] ?? null,
            ':fpm_active' => $data['php_fpm_active_workers'] ?? null,
            ':fpm_queue'  => $data['php_fpm_queue_len'] ?? null,
            ':cache'      => $data['cache_hit_ratio'] ?? null,
        ]);
    }

    /**
     * Get metric history for the last N hours.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMetricHistory(int $hours = 24): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM metric_sample
             WHERE ts >= datetime("now", :offset)
             ORDER BY ts ASC'
        );
        $stmt->execute([':offset' => "-{$hours} hours"]);
        return $stmt->fetchAll();
    }

    // ─── change_log ───────────────────────────────────────────────────

    /**
     * Insert a change log entry. Returns the new row ID.
     */
    public function insertChangeLog(
        string $module,
        string $action,
        ?string $oldValue,
        ?string $newValue,
        ?string $reason,
        string $appliedBy,
        ?string $snapshotPath = null,
        // C1 FIX: تخزين المسار الكامل للملف الأصلي وقت إنشاء النسخة لاستخدامه في rollback
        ?string $originalPath = null,
        // L4 FIX: تمييز سبب الـ rollback في واجهة السجلات
        ?string $snapshotReason = null
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO change_log
                (module, action, old_value, new_value, reason, applied_by, snapshot_path, original_path, snapshot_reason)
             VALUES (:module, :action, :old, :new, :reason, :by, :snap, :orig, :sreason)'
        );
        $stmt->execute([
            ':module'   => $module,
            ':action'   => $action,
            ':old'      => $oldValue,
            ':new'      => $newValue,
            ':reason'   => $reason,
            ':by'       => $appliedBy,
            ':snap'     => $snapshotPath,
            ':orig'     => $originalPath,
            ':sreason'  => $snapshotReason,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Get pending auto-tuner recommendations (not yet rolled back).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPendingRecommendations(): array
    {
        $stmt = $this->pdo->query(
            "SELECT * FROM change_log
             WHERE applied_by = 'auto_tuner' AND rolled_back = 0
               AND (status IS NULL OR status = 'pending')
             ORDER BY ts DESC"
        );
        return $stmt->fetchAll();
    }

    /**
     * Get full change log (recent first).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getChangeLog(int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM change_log ORDER BY ts DESC LIMIT :limit'
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Mark a change as rolled back.
     *
     * @param string|null $reason 'exec_failed' | 'verify_failed' | 'user_request' (L4)
     */
    public function rollbackChange(int $changeLogId, ?string $reason = null): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE change_log SET rolled_back = 1, snapshot_reason = COALESCE(:reason, snapshot_reason)
             WHERE id = :id'
        );
        return $stmt->execute([':id' => $changeLogId, ':reason' => $reason]);
    }

    /**
     * تخزين مسارات النسخ الاحتياطية التي أعلنها السكربت (@@RAAD_BACKUP@@) على سجل التغيير.
     */
    public function setChangeSnapshot(int $changeLogId, ?string $snapshotPath, ?string $originalPath): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE change_log SET snapshot_path = :snap, original_path = :orig WHERE id = :id'
        );
        return $stmt->execute([
            ':id'   => $changeLogId,
            ':snap' => $snapshotPath,
            ':orig' => $originalPath,
        ]);
    }

    /**
     * تحديث حالة توصية auto_tuner: pending | applied | dismissed.
     */
    public function setRecommendationStatus(int $changeLogId, string $status): bool
    {
        if (!in_array($status, ['pending', 'applied', 'dismissed'], true)) {
            throw new \InvalidArgumentException("Invalid recommendation status: {$status}");
        }
        $stmt = $this->pdo->prepare(
            "UPDATE change_log SET status = :status WHERE id = :id AND applied_by = 'auto_tuner'"
        );
        return $stmt->execute([':id' => $changeLogId, ':status' => $status]);
    }

    // ─── server_profile ───────────────────────────────────────────────

    /**
     * Insert a server profile.
     */
    public function insertServerProfile(int $cpuCores, int $ramMb, string $diskType, string $osName): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO server_profile (cpu_cores, ram_mb, disk_type, os_name)
             VALUES (:cpu, :ram, :disk, :os)'
        );
        $stmt->execute([
            ':cpu'  => $cpuCores,
            ':ram'  => $ramMb,
            ':disk' => $diskType,
            ':os'   => $osName,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Get the latest server profile.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestProfile(): ?array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM server_profile ORDER BY detected_at DESC LIMIT 1'
        );
        $row = $stmt->fetch();
        return $row ?: null;
    }

    // ─── current_config ───────────────────────────────────────────────

    /**
     * Get a config value by key.
     */
    public function getConfig(string $key): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT value FROM current_config WHERE key = :key'
        );
        $stmt->execute([':key' => $key]);
        $row = $stmt->fetch();
        return $row ? $row['value'] : null;
    }

    /**
     * Delete a config key (يُستخدم لاسترجاع الحالة "غير مضبوط" عند فشل عملية).
     */
    public function deleteConfig(string $key): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM current_config WHERE key = :key');
        return $stmt->execute([':key' => $key]);
    }

    /**
     * كل صفوف current_config التي تبدأ ببادئة معيّنة (برق: barq_host_<domain>،
     * وحماية البوتات: bot_<slug>). البادئة من ثوابت الكود لا من مدخلات المستخدم،
     * ومع ذلك تُمرَّر كمعامل مُقيَّد ويُهرَّب فيها محارف LIKE الخاصة.
     *
     * @return array<string, string> key → value
     */
    public function listConfigByPrefix(string $prefix): array
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);
        $stmt = $this->pdo->prepare(
            "SELECT key, value FROM current_config WHERE key LIKE :p ESCAPE '\\' ORDER BY key"
        );
        $stmt->execute([':p' => $escaped . '%']);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['key']] = (string) $row['value'];
        }
        return $out;
    }

    /**
     * Set a config value (upsert).
     */
    public function setConfig(string $key, string $value): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO current_config (key, value, updated_at)
             VALUES (:key, :value, CURRENT_TIMESTAMP)
             ON CONFLICT(key) DO UPDATE SET value = :value2, updated_at = CURRENT_TIMESTAMP'
        );
        return $stmt->execute([
            ':key'    => $key,
            ':value'  => $value,
            ':value2' => $value,
        ]);
    }
}
