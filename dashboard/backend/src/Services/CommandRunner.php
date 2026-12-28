<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;
use RuntimeException;
use Raad\Services\DB;
use Raad\Services\Paths;

/**
 * CommandRunner — executes whitelisted Bash modules securely.
 *
 * SECURITY CONTRACT:
 * - Script keys must exist in ALLOWED_SCRIPTS (whitelist)
 * - Every argument must be in caller-supplied allowedArgs list
 * - Arguments are escaped with escapeshellarg() before shell execution
 * - No user input is ever concatenated directly into shell strings
 * - Every execution is logged in change_log before AND after running
 *   (except runReadOnly() — diagnostics only, restricted to READ_ONLY_SCRIPTS)
 */
class CommandRunner
{
    /**
     * Immutable whitelist mapping script keys → absolute paths.
     * Paths are hardcoded; never built from user input.
     */
    private const ALLOWED_SCRIPTS = [
        // Stack Installer
        'install_apache'    => '/opt/raad/modules/stack_installer/install_apache.sh',
        'install_mysql'     => '/opt/raad/modules/stack_installer/install_mysql.sh',
        'install_nginx'                 => '/opt/raad/modules/stack_installer/install_nginx.sh',
        // B4 FIX: install_litespeed.sh موجود في webserver_composer وليس stack_installer
        'install_litespeed'             => '/opt/raad/modules/webserver_composer/install_litespeed.sh',
        'install_php'                   => '/opt/raad/modules/stack_installer/install_php.sh',

        // WebServer Composer
        'apply_pattern_apache_only'     => '/opt/raad/modules/webserver_composer/apply_pattern_apache_only.sh',
        'apply_pattern_nginx_only'      => '/opt/raad/modules/webserver_composer/apply_pattern_nginx_only.sh',
        'apply_pattern_nginx_apache'    => '/opt/raad/modules/webserver_composer/apply_pattern_nginx_apache.sh',
        'apply_pattern_nginx_litespeed' => '/opt/raad/modules/webserver_composer/apply_pattern_nginx_litespeed.sh',
        'apply_pattern_full_hybrid'     => '/opt/raad/modules/webserver_composer/apply_pattern_full_hybrid.sh',
        'apply_pattern_adaptive_mesh'   => '/opt/raad/modules/webserver_composer/apply_pattern_adaptive_mesh.sh',
        // AUDIT §5.2: خيار متقدم فوق أي نمط Nginx حالي — ليس نمطاً مستقلاً
        'enable_http3'                  => '/opt/raad/modules/webserver_composer/enable_http3.sh',
        // مولّد إعدادات Nginx (نمط nginx_apache) من httpd.conf + webserver.json
        // الوسائط المسموحة ثابتة في WebServerController::SYNC_ARGS (apply | purge | status)
        'nginx_sync'                    => '/opt/raad/modules/webserver_composer/nginx_sync.sh',
        // الانتقال من Engintron/ea-nginx إلى رعد: run <engintron|ea-nginx> (MigrateController)
        'raad_migrate'                  => '/opt/raad/modules/migrate/migrate.sh',

        // PHP Manager
        'apply_php_profile'             => '/opt/raad/modules/php_manager/apply_php_profile.sh',
        // إضافات Apache وPHP الأساسية — الوسائط من EaEssentials::PROFILES و phpCatalog() (StackController)
        'ea_essentials'                 => '/opt/raad/modules/php_manager/ea_essentials.sh',
        // تشخيص PHP: تفعيل/إيقاف سجل البطء لدومين — الوسائط في PhpDiagnosticsController (دومين من القائمة الفعلية + on|off + 3|5|10)
        'php_slowlog'                   => '/opt/raad/modules/php_manager/php_slowlog.sh',
        // ضبط pool دومين واحد — الوسائط key=value بعد تحقق صارم في PhpPoolTuning::validate
        'php_pool_tune'                 => '/opt/raad/modules/php_manager/php_pool_tune.sh',

        // Database Tuner — الضبط بحسب القياس (key=value بعد تحقق DbTuning::validate)
        // ملاحظة: tune_mysql.sh (بروفايل من حجم الذاكرة) أُزيل من القائمة عمداً في v2.5.0
        // لأنه كان يضرّ سيرفرات حقيقية — لا تُعِده.
        'db_tune'                       => '/opt/raad/modules/db_tuner/db_tune.sh',
        // صيانة بضغطة من «الفحص الشامل»: OPTIMIZE / MyISAM→InnoDB / حذف المجهولين / test الفارغة.
        // الوسائط = جداول ظهرت في الفحص نفسه فقط (DbDiagnosticsController::maintain)
        'db_maintain'                   => '/opt/raad/modules/db_tuner/db_maintain.sh',
        // المتابعة التلقائية: وضعها (off|alert|safe) أو التراجع عن آخر تغيير لها
        'db_watch'                      => '/opt/raad/modules/db_tuner/db_watch.sh',
        // عيّنة قصيرة من كل الاستعلامات (ثوانٍ من قائمة ثابتة) تُحذف بعد تلخيصها
        'db_sample'                     => '/opt/raad/modules/db_tuner/db_sample.sh',
        // cron حقيقي بدل wp-cron — الدومين من فحص جديد (DbDiagnosticsController::itemArgs)
        'wp_cron'                       => '/opt/raad/modules/cache_manager/wp_cron.sh',

        // الصيانة (MaintenanceController): كل الوسائط من قوائم ثابتة أو من نتيجة فحص جديد
        'nginx_custom'                  => '/opt/raad/modules/maintenance/nginx_custom.sh',
        'autossl_run'                   => '/opt/raad/modules/maintenance/autossl_run.sh',
        'mail_queue'                    => '/opt/raad/modules/maintenance/mail_queue.sh',
        'disk_cleanup'                  => '/opt/raad/modules/maintenance/disk_cleanup.sh',
        'sysctl_tune'                   => '/opt/raad/modules/maintenance/sysctl_tune.sh',

        // تحديث رعد وإعادة تثبيته والعودة عنه — الوسائط ثابتة في SystemController::UPDATE_ARGS
        'raad_self_update'              => '/opt/raad/modules/maintenance/self_update.sh',

        // Cache Manager
        'set_cache_level'               => '/opt/raad/modules/cache_manager/set_cache_level.sh',
        'configure_redis'               => '/opt/raad/modules/cache_manager/configure_redis.sh',
        'configure_fastcgi_cache'       => '/opt/raad/modules/cache_manager/configure_fastcgi_cache.sh',
        // B9 FIX: flush_cache يُعوِّض exec() المباشر في CacheController::flush()
        'flush_cache'                   => '/opt/raad/modules/cache_manager/flush_cache.sh',
        // AUDIT §5.1: Brotli + APCu — كانتا موصى بهما دون سكربتات ضبط فعلية
        'configure_brotli'              => '/opt/raad/modules/cache_manager/configure_brotli.sh',
        'configure_apcu'                => '/opt/raad/modules/cache_manager/configure_apcu.sh',
        // الكاش لكل دومين: مسح دومين/رابط (الوسائط دومين أو روابط تحقق منها DomainCacheController)
        'cache_purge'                   => '/opt/raad/modules/cache_manager/cache_purge.sh',
        // إضافة «Raad Cache Helper» لووردبريس: install|remove <دومين من cPanel> — تُنسخ بصلاحية صاحب الموقع
        'wp_helper'                     => '/opt/raad/modules/cache_manager/wp_helper.sh',

        // Security Hardener
        'apply_disable_functions'       => '/opt/raad/modules/security_hardener/apply_disable_functions.sh',
        'configure_modsecurity'         => '/opt/raad/modules/security_hardener/configure_modsecurity.sh',
        // «الحماية الأساسية»: report لا يكتب شيئاً، وapply يأخذ نسخة احتياطية لكل ملف
        // ويتراجع عند الفشل. الوسائط المسموحة تُبنى في SecurityBaseline::args() من قوائم ثابتة.
        'apply_baseline'                => '/opt/raad/modules/security_hardener/apply_baseline.sh',
        'configure_fail2ban'            => '/opt/raad/modules/security_hardener/configure_fail2ban.sh',

        // Monitoring Agent
        'collect_metrics'               => '/opt/raad/modules/monitoring_agent/collect_metrics.sh',
        'health_check'                  => '/opt/raad/modules/monitoring_agent/health_check.sh',
        // صفحة «الحالة»: إعادة تشغيل/تحميل الخدمات — الوسائط الثابتة في StatusController::SERVICE_ACTIONS
        'service_ctl'                   => '/opt/raad/modules/monitoring_agent/service_ctl.sh',
        // أدوات تشخيص للقراءة فقط — تُشغَّل عبر runReadOnly() (بلا سجل change_log)
        'server_tools'                  => '/opt/raad/modules/monitoring_agent/server_tools.sh',

        // Bot Protection
        'apply_bot_protection'          => '/opt/raad/modules/security_hardener/apply_bot_protection.sh',

        // برق (Barq) — كاش الصفحات بالوسوم. الوسائط المسموحة ثابتة في
        // BarqController::CTL_ARGS، والدومين يُبنى من قائمة دومينات cPanel الفعلية.
        // التفعيل/التعطيل لكل دومين ليس هنا: صف barq_host_<domain> ثم nginx_sync apply،
        // كي يبقى مولّد Nginx المصدر الوحيد لكل ملف تحت /etc/nginx.
        'barq_ctl'                      => '/opt/raad/modules/barq/barq_ctl.sh',
        // تثبيت إضافة برق الاختيارية وإزالتها — مشحون مع رعد (برق نفسه لا يُشحن).
        // الوسائط ثابتة في BarqController::ADDON_ARGS: لا رابط ولا مسار من الواجهة.
        'barq_addon'                    => '/opt/raad/modules/cache_manager/barq_addon.sh',
    ];

    /**
     * سكربتات لا تغيّر النظام إطلاقاً — الوحيدة المسموح تشغيلها عبر runReadOnly().
     * لا تُضف هنا أي سكربت يكتب ملفاً أو يعيد تشغيل خدمة: هذا المسار لا يُسجَّل في change_log.
     */
    private const READ_ONLY_SCRIPTS = ['server_tools'];

    /** أقصى زمن لسكربت قراءة فقط (ثوانٍ) — السكربت نفسه يحدّ كل أمر بـ 10 ثوانٍ */
    private const READ_ONLY_TIMEOUT = 40;

    /** أقصى حجم لمخرجات سكربت قراءة فقط (بايت) */
    private const READ_ONLY_MAX_OUTPUT = 262144;

    /** البادئة الثابتة في ALLOWED_SCRIPTS — تُستبدل بـ Paths::installDir() (الإنتاج: نفس القيمة) */
    private const DEFAULT_PREFIX = '/opt/raad/';

    // الاتصال بقاعدة البيانات عند أول حاجة فقط (runReadOnly لا يحتاجها)
    private ?DB $db;

    public function __construct(?DB $db = null)
    {
        $this->db = $db;
    }

    private function db(): DB
    {
        return $this->db ??= DB::getInstance();
    }

    /**
     * Execute a whitelisted script with validated arguments.
     *
     * @param string   $scriptKey   Key from ALLOWED_SCRIPTS
     * @param string[] $allowedArgs Caller-defined allowed argument values
     * @param string[] $userArgs    Actual arguments to pass (validated against allowedArgs)
     *
     * @throws InvalidArgumentException if scriptKey or any argument is not whitelisted
     * @throws RuntimeException         if the script file is not executable
     *
     * @return array{success: bool, output: string, exit_code: int, change_log_id: int}
     */
    public function run(string $scriptKey, array $allowedArgs, array $userArgs): array
    {
        return $this->runAs('user', 'user_triggered', $scriptKey, $allowedArgs, $userArgs);
    }

    /**
     * run() باسم من طبّق التغيير وسببه في سجل التغييرات. ‏auto_tuner = طبّقه رعد وحده،
     * ويُعلَّم «مطبَّقاً» كي لا يظهر توصيةً معلّقة.
     *
     * @param string[] $allowedArgs
     * @param string[] $userArgs
     * @return array{success: bool, output: string, exit_code: int, change_log_id: int}
     */
    public function runAs(string $appliedBy, string $reason, string $scriptKey, array $allowedArgs, array $userArgs): array
    {
        $cmd = $this->buildCommand($scriptKey, $allowedArgs, $userArgs);

        // ── Log BEFORE execution ──────────────────────────────────────────
        $changeLogId = $this->db()->insertChangeLog(
            module: $scriptKey,
            action: 'execute',
            oldValue: null,
            newValue: implode(' ', $userArgs),
            reason: $reason,
            appliedBy: $appliedBy,
            snapshotPath: null
        );
        if ($appliedBy === 'auto_tuner') {
            $this->db()->setRecommendationStatus($changeLogId, 'applied');
        }

        // ── Execute ───────────────────────────────────────────────────────
        $output   = [];
        $exitCode = -1;
        exec($cmd, $output, $exitCode);

        // ── التقاط النسخ الاحتياطية المُعلَنة من backup_file (عقد @@RAAD_BACKUP@@) ──
        // تُزال هذه الأسطر من المخرجات المعروضة وتُخزَّن على سجل change_log
        // ليستطيع TuningController::rollback() الاستعادة الفعلية لاحقاً.
        $parsed    = self::parseBackupMarkers($output);
        $outputStr = implode("\n", $parsed['lines']);
        $success   = ($exitCode === 0);

        $backups = self::finalizeBackups($parsed['backups']);
        if ($backups !== []) {
            [$snapshotPath, $originalPath] = self::encodeSnapshots($backups);
            $this->db()->setChangeSnapshot($changeLogId, $snapshotPath, $originalPath);
        }

        // ── Update log with result ────────────────────────────────────────
        // Mark as rolled_back=1 if failed (so UI knows it didn't apply)
        if (!$success) {
            $this->db()->rollbackChange($changeLogId, 'exec_failed');
        }

        return [
            'success'       => $success,
            'output'        => $outputStr,
            'exit_code'     => $exitCode,
            'change_log_id' => $changeLogId,
        ];
    }

    /**
     * تشغيل سكربت تشخيص للقراءة فقط — نفس القائمة البيضاء والتحقق وescapeshellarg،
     * لكن بلا صفوف change_log (التشخيص لا يغيّر شيئاً ولا يجب أن يُغرق سجل التدقيق)،
     * وبمهلة وحدّ لحجم المخرجات.
     *
     * @param string[] $allowedArgs
     * @param string[] $userArgs
     *
     * @throws InvalidArgumentException مفتاح غير مسموح / ليس للقراءة فقط / وسيط غير مسموح
     * @throws RuntimeException         السكربت غير موجود أو غير قابل للتنفيذ
     *
     * @return array{ok: bool, output: string, exit_code: int, duration_ms: int, truncated: bool}
     */
    public function runReadOnly(string $scriptKey, array $allowedArgs, array $userArgs): array
    {
        if (!in_array($scriptKey, self::READ_ONLY_SCRIPTS, true)) {
            throw new InvalidArgumentException("Script '{$scriptKey}' is not a read-only script");
        }

        $cmd = $this->buildCommand($scriptKey, $allowedArgs, $userArgs);
        if (is_executable('/usr/bin/timeout')) {
            $cmd = '/usr/bin/timeout -k 5 ' . self::READ_ONLY_TIMEOUT . ' ' . $cmd;
        }

        $started  = microtime(true);
        $output   = [];
        $exitCode = -1;
        exec($cmd, $output, $exitCode);

        $outputStr = implode("\n", $output);
        $truncated = strlen($outputStr) > self::READ_ONLY_MAX_OUTPUT;
        if ($truncated) {
            // قصّ بالبايت آمن: sendResponse يستبدل أي UTF-8 مكسور (JSON_INVALID_UTF8_SUBSTITUTE)
            $outputStr = Lang::t("{0}\n… (اقتُطعت المخرجات)", substr($outputStr, 0, self::READ_ONLY_MAX_OUTPUT));
        }

        return [
            'ok'          => $exitCode === 0,
            'output'      => $outputStr,
            'exit_code'   => $exitCode,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'truncated'   => $truncated,
        ];
    }

    /**
     * التحقق المشترك لـ run() وrunReadOnly() وJobRunner: المفتاح في القائمة البيضاء،
     * كل وسيط ضمن القائمة المسموحة، السكربت قابل للتنفيذ — ثم بناء الأمر بـ escapeshellarg فقط
     * (بدون إعادة توجيه المخرجات).
     *
     * @param string[] $allowedArgs
     * @param string[] $userArgs
     *
     * @throws InvalidArgumentException إذا لم يكن المفتاح أو أي وسيط ضمن القائمة البيضاء
     * @throws RuntimeException         إذا لم يكن السكربت موجودًا أو قابلًا للتنفيذ
     */
    public function buildCommandForJob(string $scriptKey, array $allowedArgs, array $userArgs): string
    {
        // ── Validate script key ────────────────────────────────────────────
        if (!isset(self::ALLOWED_SCRIPTS[$scriptKey])) {
            throw new InvalidArgumentException(
                "Unknown script key: '{$scriptKey}'. Must be one of: "
                . implode(', ', array_keys(self::ALLOWED_SCRIPTS))
            );
        }

        $scriptPath = self::resolvePath(self::ALLOWED_SCRIPTS[$scriptKey]);

        // ── Validate every argument ────────────────────────────────────────
        foreach ($userArgs as $arg) {
            if (!in_array($arg, $allowedArgs, true)) {
                throw new InvalidArgumentException(
                    "Argument '{$arg}' is not in the allowed list for '{$scriptKey}'. "
                    . "Allowed: " . implode(', ', $allowedArgs)
                );
            }
        }

        // ── Check script is executable ────────────────────────────────────
        if (!is_file($scriptPath) || !is_executable($scriptPath)) {
            throw new RuntimeException(
                "Script not found or not executable: {$scriptPath}"
            );
        }

        // ── Build command safely — no raw concatenation ───────────────────
        $cmd = escapeshellcmd($scriptPath);
        foreach ($userArgs as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }
        return $cmd;
    }

    /**
     * يبني الأمر الموثوق مع دمج stderr إلى stdout للاستخدام المتزامن في run()/runReadOnly().
     *
     * @param string[] $allowedArgs
     * @param string[] $userArgs
     */
    private function buildCommand(string $scriptKey, array $allowedArgs, array $userArgs): string
    {
        return $this->buildCommandForJob($scriptKey, $allowedArgs, $userArgs) . ' 2>&1';
    }

    /**
     * /opt/raad/... → <Paths::installDir()>/... (في الإنتاج هما نفس المسار؛
     * RAAD_INSTALL_DIR للاختبارات فقط). الجزء بعد البادئة ثابت من ALLOWED_SCRIPTS.
     */
    private static function resolvePath(string $path): string
    {
        if (str_starts_with($path, self::DEFAULT_PREFIX)) {
            return Paths::installDir() . '/' . substr($path, strlen(self::DEFAULT_PREFIX));
        }
        return $path;
    }

    /** بادئة أسطر النسخ الاحتياطية التي يطبعها backup_file() في common.sh إلى stderr */
    public const BACKUP_MARKER = '@@RAAD_BACKUP@@';

    /** ملف لم يكن موجوداً وسينشئه السكربت: التراجع عنه حذف لا استعادة */
    public const CREATED_MARKER = '@@RAAD_CREATED@@';

    /**
     * يفصل أسطر "@@RAAD_BACKUP@@ <backup_path> <original_file_path>" عن باقي المخرجات.
     *
     * @param string[] $lines
     * وسطر "@@RAAD_CREATED@@ <file>" ⇒ عنصر بلا نسخة وcreated=true.
     *
     * @return array{lines: string[], backups: array<int, array{backup: string, target: string, created?: bool}>}
     */
    public static function parseBackupMarkers(array $lines): array
    {
        $kept    = [];
        $backups = [];
        $prefix  = preg_quote(self::BACKUP_MARKER, '/');

        foreach ($lines as $line) {
            if (preg_match('/^\s*' . $prefix . '\s+(\S+)\s+(.+?)\s*$/', $line, $m)) {
                $backups[] = ['backup' => $m[1], 'target' => $m[2]];
                continue;
            }
            if (preg_match('/^\s*' . preg_quote(self::CREATED_MARKER, '/') . '\s+(.+?)\s*$/', $line, $m)) {
                $backups[] = ['backup' => '', 'target' => $m[1], 'created' => true];
                continue;
            }
            $kept[] = $line;
        }

        return ['lines' => $kept, 'backups' => $backups];
    }

    /**
     * بعد انتهاء السكربت: ما الذي تغيّر فعلاً؟
     * - لكل ملف أول إعلان فقط (حالته قبل التنفيذ)؛ نسخ لاحقة تحمل ما كتبه السكربت نفسه.
     * - ملف لم يتغيّر، أو أُعلن إنشاؤه ولم يُنشأ، يُحذف من القائمة.
     * - after = بصمة ما تركه السكربت: التراجع يرفض إن تغيّر الملف بعدها (تعديل أحدث يضيع).
     *
     * @param array<int, array{backup: string, target: string, created?: bool}> $backups
     * @return array<int, array{backup: string, target: string, created?: bool, after?: string}>
     */
    public static function finalizeBackups(array $backups): array
    {
        $out = [];
        foreach ($backups as $b) {
            if (array_key_exists($b['target'], $out)) {
                continue;
            }
            $after = is_file($b['target']) ? @hash_file('sha256', $b['target']) : false;
            if (!empty($b['created'])) {
                $out[$b['target']] = $after === false ? null : $b + ['after' => $after];
                continue;
            }
            $before = is_file($b['backup']) ? @hash_file('sha256', $b['backup']) : false;
            $same   = $before !== false && $before === $after;
            // نسخة غير مقروءة: لا نعرف ما تغيّر، تُحفظ كما أُعلنت
            $out[$b['target']] = $same ? null
                : ($before === false ? $b : $b + ['after' => $after === false ? ChangeUndo::MISSING : $after]);
        }
        return array_values(array_filter($out));
    }

    /**
     * ترميز النسخ للتخزين في change_log:
     * - ملف واحد بلا بصمة → snapshot_path = مسار النسخة (صيغة السجلات القديمة)
     * - غير ذلك → snapshot_path = JSON array من {backup, target, created?, after?}
     * original_path = أول ملف أصلي في الحالتين.
     *
     * @param array<int, array{backup: string, target: string}> $backups
     * @return array{0: string, 1: string}
     */
    public static function encodeSnapshots(array $backups): array
    {
        if (count($backups) === 1 && !isset($backups[0]['after'])) {
            return [$backups[0]['backup'], $backups[0]['target']];
        }
        return [
            json_encode(array_values($backups), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $backups[0]['target'],
        ];
    }

    /**
     * العكس: يقرأ snapshot_path/original_path من سجل change_log (قديم أو جديد).
     *
     * @return array<int, array{backup: string, target: string|null, created: bool, after: string|null}>
     */
    public static function decodeSnapshots(?string $snapshotPath, ?string $originalPath): array
    {
        $snapshotPath = trim((string) $snapshotPath);
        if ($snapshotPath === '') {
            return [];
        }

        if (str_starts_with($snapshotPath, '[')) {
            try {
                $items = json_decode($snapshotPath, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }
            $out = [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (is_array($item) && is_string($item['backup'] ?? null)) {
                    $out[] = [
                        'backup' => $item['backup'],
                        'target' => is_string($item['target'] ?? null) ? $item['target'] : null,
                        'created' => ($item['created'] ?? false) === true,
                        'after'   => is_string($item['after'] ?? null) ? $item['after'] : null,
                    ];
                }
            }
            return $out;
        }

        $originalPath = trim((string) $originalPath);
        return [['backup' => $snapshotPath, 'target' => $originalPath !== '' ? $originalPath : null,
            'created' => false, 'after' => null]];
    }

    /**
     * Get the absolute path for a script key, or null if not found.
     */
    public function getScriptPath(string $key): ?string
    {
        return isset(self::ALLOWED_SCRIPTS[$key]) ? self::resolvePath(self::ALLOWED_SCRIPTS[$key]) : null;
    }

    /**
     * List all available script keys.
     *
     * @return string[]
     */
    public function listAvailableScripts(): array
    {
        return array_keys(self::ALLOWED_SCRIPTS);
    }
}
