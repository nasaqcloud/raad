<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;
use Raad\ApiException;
use RuntimeException;

/**
 * JobRunner — يُدير تنفيذ العمليات الطويلة في الخلفية مع بث السجل تدريجيًا للواجهة.
 *
 * العقد الأمني:
 * - كل خطوة تمر أولًا عبر CommandRunner::buildCommandForJob() (نفس القائمة البيضاء والـ escaping)
 * - معرّف المهمة 24 محرفًا ست عشريًا [a-f0-9] فقط (لا traversal ولا إدخال مستخدم في المسارات)
 * - يتم تسجيل الصف في change_log قبل البدء، وتُلتقط علامات @@RAAD_BACKUP@@ وتُطبَّق
 *   تحديثات current_config المصرّح بها مرة واحدة بالضبط تحت flock عند الانتهاء
 */
class JobRunner
{
    private const ID_PATTERN = '/^[a-f0-9]{16,32}$/';
    private const MAX_CHUNK_BYTES = 131072; // 128 KiB per poll
    private const JOB_TTL_SECONDS = 86400;  // 24 hours
    private const MAX_RETAINED_JOBS = 20;

    /** @var string[] مفاتيح current_config المسموح بتحديثها تلقائيًا عند نجاح مهمة */
    private const ALLOWED_POST_CONFIG_KEYS = ['webserver_pattern', 'cache_level', 'security_baseline_level', 'security_baseline_items'];

    /** @var string[] الحالات النهائية للمهمة */
    public const TERMINAL_STATUSES = ['completed', 'failed'];

    private CommandRunner $runner;
    private DB $db;
    private string $jobsDir;

    /**
     * @param CommandRunner|null $runner  منفّذ الأوامر الموثوق (اختياري للحقن في الاختبارات)
     * @param DB|null            $db      خدمة قاعدة البيانات (اختياري للحقن في الاختبارات)
     * @param string|null        $jobsDir مجلد حفظ ملفات المهام (الافتراضي <installDir>/data/jobs)
     */
    public function __construct(
        ?CommandRunner $runner = null,
        ?DB $db = null,
        ?string $jobsDir = null
    ) {
        $this->db      = $db ?? DB::getInstance();
        $this->runner  = $runner ?? new CommandRunner($this->db);
        $this->jobsDir = rtrim($jobsDir ?? (Paths::installDir() . '/data/jobs'), '/');
    }

    /**
     * التحقق مما إذا كان طلب الـ API يطلب التنفيذ غير المتزامن (?async=1 أو body.async=true).
     *
     * @param array<string, mixed> $request
     */
    public static function isAsyncRequest(array $request): bool
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        if (!empty($body['async'])) {
            return true;
        }
        $q = $request['async'] ?? '';
        return $q === '1' || $q === 'true' || $q === true;
    }

    /**
     * بدء مهمة متسلسلة من خطوة واحدة أو أكثر في الخلفية وإرجاع بيانات المهمة فورًا.
     *
     * @param string $label عنوان وصفي للمهمة للعرض في الواجهة
     * @param array<int, array{
     *     script_key: string,
     *     allowed_args?: string[],
     *     args?: string[],
     *     label?: string
     * }> $steps خطوات التنفيذ بالترتيب
     * @param array<string, string> $postConfig أزواج key => value لتحديث current_config عند النجاح فقط
     *
     * @throws InvalidArgumentException إذا كانت الخطوات فارغة أو أي خطوة/إعداد غير مسموح به
     * @throws RuntimeException         إذا تعذّر إنشاء ملفات المهمة أو إطلاق العملية في الخلفية
     *
     * @return array<string, mixed> بيانات المهمة الأولية (id, label, status, change_log_id, started_at)
     */
    public function startSequence(string $label, array $steps, array $postConfig = []): array
    {
        if ($steps === []) {
            throw new InvalidArgumentException('Job steps list cannot be empty.');
        }

        $cleanPostConfig = $this->validatePostConfig($postConfig);
        $compiledSteps   = [];

        // التحقق الصارم من كل خطوة قبل إنشاء أي ملف أو سجل قاعدة بيانات
        foreach ($steps as $idx => $step) {
            $scriptKey   = (string) ($step['script_key'] ?? '');
            $allowedArgs = is_array($step['allowed_args'] ?? null) ? array_values($step['allowed_args']) : [];
            $userArgs    = is_array($step['args'] ?? null) ? array_values($step['args']) : [];
            $stepLabel   = trim((string) ($step['label'] ?? ''));

            $cmd = $this->runner->buildCommandForJob($scriptKey, $allowedArgs, $userArgs);
            $compiledSteps[] = [
                'index'      => $idx + 1,
                'script_key' => $scriptKey,
                'args'       => $userArgs,
                'label'      => $stepLabel !== '' ? $stepLabel : $scriptKey,
                'cmd'        => $cmd,
            ];
        }

        $this->ensureJobsDir();
        $this->pruneExpiredJobs();

        $jobId = bin2hex(random_bytes(12));
        $now   = time();

        $moduleName = count($compiledSteps) === 1
            ? $compiledSteps[0]['script_key']
            : implode('+', array_unique(array_column($compiledSteps, 'script_key')));

        $summaryParts = [];
        foreach ($compiledSteps as $s) {
            $argStr = $s['args'] !== [] ? ' ' . implode(' ', $s['args']) : '';
            $summaryParts[] = $s['script_key'] . $argStr;
        }

        $changeLogId = $this->db->insertChangeLog(
            module:       $moduleName,
            action:       'execute',
            oldValue:     null,
            newValue:     implode(' && ', $summaryParts),
            reason:       'user_triggered',
            appliedBy:    'user',
            snapshotPath: null
        );

        $meta = [
            'id'            => $jobId,
            'label'         => trim($label) !== '' ? trim($label) : $moduleName,
            'status'        => 'running',
            'steps'         => array_map(static fn (array $s): array => [
                'script_key' => $s['script_key'],
                'args'       => $s['args'],
                'label'      => $s['label'],
            ], $compiledSteps),
            'post_config'   => $cleanPostConfig,
            'change_log_id' => $changeLogId,
            'pid'           => null,
            'exit_code'     => null,
            'started_at'    => $now,
            'updated_at'    => $now,
            'finished_at'   => null,
            'finalized'     => false,
        ];

        $this->writeJsonAtomic($this->metaPath($jobId), $meta);
        $logFile = $this->logPath($jobId);
        if (file_put_contents($logFile, '') === false) {
            throw new RuntimeException("Failed to initialize job log file: {$logFile}");
        }
        @chmod($logFile, 0600);

        $runnerScript = $this->runnerPath($jobId);
        $scriptBody   = $this->buildRunnerScript($jobId, $compiledSteps);
        if (file_put_contents($runnerScript, $scriptBody) === false) {
            throw new RuntimeException("Failed to write job runner script: {$runnerScript}");
        }
        @chmod($runnerScript, 0700);

        // إغلاق stdin/stdout/stderr إلزامي كي لا ينتظر PHP exec() انتهاء العملية الخلفية
        $spawnCmd = 'nohup ' . escapeshellarg($runnerScript) . ' </dev/null >/dev/null 2>&1 & echo $!';
        $pidOut   = [];
        $spawnRc  = 0;
        exec($spawnCmd, $pidOut, $spawnRc);

        $pidRaw = trim((string) ($pidOut[0] ?? ''));
        $pid    = ctype_digit($pidRaw) ? (int) $pidRaw : null;

        if ($spawnRc !== 0 || $pid === null || $pid <= 0) {
            @unlink($runnerScript);
            $meta['status']      = 'failed';
            $meta['exit_code']   = $spawnRc !== 0 ? $spawnRc : 1;
            $meta['finished_at'] = time();
            $meta['updated_at']  = time();
            $meta['finalized']   = true;
            $this->writeJsonAtomic($this->metaPath($jobId), $meta);
            $this->db->rollbackChange($changeLogId, 'exec_failed');
            throw new RuntimeException('Failed to spawn background job process.');
        }

        $meta['pid']        = $pid;
        $meta['updated_at'] = time();
        $this->writeJsonAtomic($this->metaPath($jobId), $meta);

        return [
            'id'            => $jobId,
            'label'         => $meta['label'],
            'status'        => 'running',
            'change_log_id' => $changeLogId,
            'started_at'    => $now,
        ];
    }

    /**
     * قراءة حالة المهمة والمخرجات الجديدة بدءًا من الإزاحة المطلوبة (بالبايت).
     *
     * @param string $jobId  معرّف المهمة (hex)
     * @param int    $offset موضع البداية بالبايت لقراءة المخرجات التدريجية
     *
     * @throws ApiException إذا كان معرّف المهمة غير صالح أو المهمة غير موجودة
     *
     * @return array<string, mixed> حالة المهمة والجزء الجديد من السجل والإزاحة المحدّثة
     */
    public function getStatus(string $jobId, int $offset = 0): array
    {
        $this->assertValidJobId($jobId);
        $metaPath = $this->metaPath($jobId);
        $meta     = $this->readJson($metaPath);
        if ($meta === null) {
            throw new ApiException("Job not found: {$jobId}", 404);
        }

        $meta   = $this->reconcileJob($jobId, $meta);
        $offset = max(0, $offset);

        $logFile = $this->logPath($jobId);
        clearstatcache(true, $logFile);
        $size = is_file($logFile) ? (int) filesize($logFile) : 0;
        if ($offset > $size) {
            $offset = $size;
        }

        $isTerminal = in_array((string) $meta['status'], self::TERMINAL_STATUSES, true);
        [$cleanChunk, $nextOffset] = $this->readLogChunk($logFile, $offset, $size, $isTerminal);

        $startedAt  = (int) ($meta['started_at'] ?? time());
        $finishedAt = isset($meta['finished_at']) && $meta['finished_at'] !== null ? (int) $meta['finished_at'] : null;

        return [
            'job' => [
                'id'            => (string) $meta['id'],
                'label'         => (string) ($meta['label'] ?? ''),
                'status'        => (string) $meta['status'],
                'exit_code'     => $meta['exit_code'],
                'change_log_id' => (int) ($meta['change_log_id'] ?? 0),
                'started_at'    => $startedAt,
                'finished_at'   => $finishedAt,
                'duration_s'    => max(0, ($finishedAt ?? time()) - $startedAt),
                'steps'         => $meta['steps'] ?? [],
            ],
            'output'      => $cleanChunk,
            'offset'      => $nextOffset,
            'size'        => $size,
            'has_more'    => ($nextOffset < $size) || !$isTerminal,
            'finished'    => $isTerminal,
            'job_success' => ($meta['status'] === 'completed'),
        ];
    }

    /**
     * إنهاء المهمة وتحديث قاعدة البيانات بالاعتماد على رمز الخروج (آمن للاستدعاء المتكرر تحت flock).
     *
     * @param string   $jobId    معرّف المهمة
     * @param int|null $exitCode رمز الخروج إن عُرف مسبقًا (وإلا يُقرأ من ملف .rc)
     *
     * @throws ApiException إذا كان المعرّف غير صالح أو المهمة غير موجودة
     *
     * @return array<string, mixed> بيانات المهمة المحدّثة
     */
    public function finalizeJob(string $jobId, ?int $exitCode = null): array
    {
        $this->assertValidJobId($jobId);
        $metaPath = $this->metaPath($jobId);
        $meta     = $this->readJson($metaPath);
        if ($meta === null) {
            throw new ApiException("Job not found: {$jobId}", 404);
        }
        return $this->reconcileJob($jobId, $meta, $exitCode);
    }

    /**
     * سرد أحدث المهام (بحد أقصى $limit) مرتبة تنازليًا حسب وقت البدء.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(int $limit = 10): array
    {
        if (!is_dir($this->jobsDir)) {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $files = glob($this->jobsDir . '/*.json') ?: [];
        $jobs  = [];

        foreach ($files as $file) {
            $id = basename($file, '.json');
            if (!preg_match(self::ID_PATTERN, $id)) {
                continue;
            }
            $meta = $this->readJson($file);
            if ($meta === null) {
                continue;
            }
            $meta = $this->reconcileJob($id, $meta);
            $startedAt  = (int) ($meta['started_at'] ?? 0);
            $finishedAt = isset($meta['finished_at']) && $meta['finished_at'] !== null ? (int) $meta['finished_at'] : null;
            $jobs[] = [
                'id'            => (string) $meta['id'],
                'label'         => (string) ($meta['label'] ?? ''),
                'status'        => (string) ($meta['status'] ?? 'unknown'),
                'exit_code'     => $meta['exit_code'] ?? null,
                'change_log_id' => (int) ($meta['change_log_id'] ?? 0),
                'started_at'    => $startedAt,
                'finished_at'   => $finishedAt,
                'duration_s'    => max(0, ($finishedAt ?? time()) - $startedAt),
            ];
        }

        usort($jobs, static fn (array $a, array $b): int => $b['started_at'] <=> $a['started_at']);
        return array_slice($jobs, 0, $limit);
    }

    /**
     * التحقق من صلاحية معرف المهمة لمنع أي حقن أو اجتياز مسارات.
     *
     * @throws ApiException
     */
    private function assertValidJobId(string $jobId): void
    {
        if (!preg_match(self::ID_PATTERN, $jobId)) {
            throw new ApiException('Invalid job id format.', 400);
        }
    }

    /**
     * @param array<string, mixed> $postConfig
     * @return array<string, string>
     */
    private function validatePostConfig(array $postConfig): array
    {
        $clean = [];
        foreach ($postConfig as $key => $value) {
            if (!is_string($key) || !in_array($key, self::ALLOWED_POST_CONFIG_KEYS, true)) {
                throw new InvalidArgumentException("Unsupported post_config key: '{$key}'");
            }
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException("Invalid post_config value for '{$key}'");
            }
            $clean[$key] = $value;
        }
        return $clean;
    }

    private function ensureJobsDir(): void
    {
        if (!is_dir($this->jobsDir) && !mkdir($this->jobsDir, 0700, true) && !is_dir($this->jobsDir)) {
            throw new RuntimeException("Cannot create jobs directory: {$this->jobsDir}");
        }
        @chmod($this->jobsDir, 0700);
    }

    /**
     * حذف المهام المنتهية الأقدم من TTL أو ما يتجاوز MAX_RETAINED_JOBS حتى لا يمتلئ القرص.
     */
    private function pruneExpiredJobs(): void
    {
        $files = glob($this->jobsDir . '/*.json') ?: [];
        $items = [];
        $cutoff = time() - self::JOB_TTL_SECONDS;

        foreach ($files as $file) {
            $id = basename($file, '.json');
            if (!preg_match(self::ID_PATTERN, $id)) {
                continue;
            }
            $meta = $this->readJson($file);
            if ($meta === null) {
                continue;
            }
            $status     = (string) ($meta['status'] ?? '');
            $startedAt  = (int) ($meta['started_at'] ?? 0);
            if ($status === 'running') {
                continue;
            }
            $items[] = ['id' => $id, 'started_at' => $startedAt];
        }

        usort($items, static fn (array $a, array $b): int => $b['started_at'] <=> $a['started_at']);

        foreach ($items as $idx => $item) {
            if ($idx >= self::MAX_RETAINED_JOBS || $item['started_at'] < $cutoff) {
                $id = $item['id'];
                @unlink($this->metaPath($id));
                @unlink($this->logPath($id));
                @unlink($this->rcPath($id));
                @unlink($this->lockPath($id));
                @unlink($this->runnerPath($id));
            }
        }
    }

    /**
     * توفيق الحالة بين ملف .rc / حالة العملية / بيانات JSON وتحديث DB مرة واحدة بالضبط.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function reconcileJob(string $jobId, array $meta, ?int $forcedExitCode = null): array
    {
        if (!empty($meta['finalized'])) {
            return $meta;
        }

        $rcFile   = $this->rcPath($jobId);
        $exitCode = $forcedExitCode;

        if ($exitCode === null && is_file($rcFile)) {
            $rawRc = trim((string) file_get_contents($rcFile));
            if ($rawRc !== '' && preg_match('/^-?\d+$/', $rawRc)) {
                $exitCode = (int) $rawRc;
            }
        }

        if ($exitCode === null && ($meta['status'] ?? '') === 'running') {
            $pid       = (int) ($meta['pid'] ?? 0);
            $startedAt = (int) ($meta['started_at'] ?? time());
            if ($pid > 0 && (time() - $startedAt) >= 1 && !$this->isProcessRunning($pid)) {
                // تحقق إضافي من .rc بعد التأكد من موت العملية لتجنب سباق لحظي عند الإنهاء
                clearstatcache(true, $rcFile);
                if (is_file($rcFile)) {
                    $rawRc = trim((string) file_get_contents($rcFile));
                    $exitCode = ($rawRc !== '' && preg_match('/^-?\d+$/', $rawRc)) ? (int) $rawRc : 1;
                } else {
                    $exitCode = 1;
                }
            }
        }

        if ($exitCode === null) {
            return $meta;
        }

        $lockPath = $this->lockPath($jobId);
        $lockFp   = fopen($lockPath, 'c');
        if ($lockFp === false) {
            return $meta;
        }

        try {
            if (!flock($lockFp, LOCK_EX)) {
                return $meta;
            }

            // إعادة القراءة داخل القفل كي لا تتكرر تحديثات DB إن سبقتنا عملية أخرى
            $current = $this->readJson($this->metaPath($jobId)) ?? $meta;
            if (!empty($current['finalized'])) {
                return $current;
            }

            $logFile = $this->logPath($jobId);
            if (is_file($logFile)) {
                $lines  = file($logFile, FILE_IGNORE_NEW_LINES) ?: [];
                $parsed = CommandRunner::parseBackupMarkers($lines);
                $backups = CommandRunner::finalizeBackups($parsed['backups']);
                if ($backups !== []) {
                    [$snapshotPath, $originalPath] = CommandRunner::encodeSnapshots($backups);
                    $changeLogId = (int) ($current['change_log_id'] ?? 0);
                    if ($changeLogId > 0) {
                        $this->db->setChangeSnapshot($changeLogId, $snapshotPath, $originalPath);
                    }
                }
            }

            $changeLogId = (int) ($current['change_log_id'] ?? 0);
            if ($exitCode !== 0) {
                if ($changeLogId > 0) {
                    $this->db->rollbackChange($changeLogId, 'exec_failed');
                }
            } elseif (is_array($current['post_config'] ?? null)) {
                foreach ($current['post_config'] as $k => $v) {
                    if (is_string($k) && in_array($k, self::ALLOWED_POST_CONFIG_KEYS, true) && is_string($v) && $v !== '') {
                        $this->db->setConfig($k, $v);
                    }
                }
            }

            $now = time();
            $current['status']      = $exitCode === 0 ? 'completed' : 'failed';
            $current['exit_code']   = $exitCode;
            $current['finished_at'] = $now;
            $current['updated_at']  = $now;
            $current['finalized']   = true;

            $this->writeJsonAtomic($this->metaPath($jobId), $current);
            return $current;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * قراءة دفعة من سجل المهمة من $offset مع انتظار اكتمال السطر أثناء التنفيذ
     * وتنقية علامات @@RAAD_BACKUP@@ الداخلية.
     *
     * @return array{0: string, 1: int} [cleanOutput, nextOffset]
     */
    private function readLogChunk(string $logFile, int $offset, int $size, bool $isTerminal): array
    {
        if ($size <= $offset || !is_file($logFile)) {
            return ['', $offset];
        }

        $fp = fopen($logFile, 'rb');
        if ($fp === false) {
            return ['', $offset];
        }

        try {
            if (fseek($fp, $offset) !== 0) {
                return ['', $offset];
            }
            $toRead = min($size - $offset, self::MAX_CHUNK_BYTES);
            $raw    = $toRead > 0 ? fread($fp, $toRead) : '';
            if ($raw === false || $raw === '') {
                return ['', $offset];
            }

            $consumed = strlen($raw);
            if (!$isTerminal) {
                $lastNl = strrpos($raw, "\n");
                if ($lastNl !== false) {
                    $consumed = $lastNl + 1;
                    $raw      = substr($raw, 0, $consumed);
                } elseif ($consumed < self::MAX_CHUNK_BYTES) {
                    // السطر لم يكتمل بعد — ننتظر السطر الكامل كي لا نقسم علامات أو UTF-8
                    return ['', $offset];
                }
            }

            $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
            $endsWithNl = str_ends_with($normalized, "\n");
            $lines      = explode("\n", $endsWithNl ? substr($normalized, 0, -1) : $normalized);
            $parsed     = CommandRunner::parseBackupMarkers($lines);

            $clean = implode("\n", $parsed['lines']);
            if ($clean !== '' && $endsWithNl) {
                $clean .= "\n";
            }

            return [$clean, $offset + $consumed];
        } finally {
            fclose($fp);
        }
    }

    /**
     * بناء سكربت Bash المستقل للمهمة داخل مجلد jobs.
     * كل الأوامر مولّدة سلفًا من CommandRunner::buildCommandForJob().
     *
     * @param array<int, array{index: int, script_key: string, args: string[], label: string, cmd: string}> $steps
     */
    private function buildRunnerScript(string $jobId, array $steps): string
    {
        $logFile     = $this->logPath($jobId);
        $rcFile      = $this->rcPath($jobId);
        $installDir  = Paths::installDir();
        $finalizePhp = $this->resolvePhpCliBinary();
        $finalizeBin = dirname(__DIR__, 2) . '/bin/finalize-job.php';

        $lines = [
            '#!/usr/bin/env bash',
            'set -uo pipefail',
            'export PYTHONUNBUFFERED=1',
            'export RAAD_STREAM=1',
            'export RAAD_INSTALL_DIR=' . escapeshellarg($installDir),
            'export RAAD_JOB_ID=' . escapeshellarg($jobId),
            'LOG_FILE=' . escapeshellarg($logFile),
            'RC_FILE=' . escapeshellarg($rcFile),
            'exec >> "$LOG_FILE" 2>&1',
            'STDBUF=""',
            'if [[ -x /usr/bin/stdbuf ]]; then STDBUF="/usr/bin/stdbuf -oL -eL"; fi',
            'rc=0',
        ];

        $total = count($steps);
        foreach ($steps as $step) {
            $header = $total > 1
                ? sprintf('[%d/%d] %s', $step['index'], $total, $step['label'])
                : $step['label'];

            $lines[] = 'if [[ $rc -eq 0 ]]; then';
            $lines[] = '    printf "\n==> %s\n" ' . escapeshellarg($header);
            // $STDBUF غير مقتبسة عمدًا لأنها إما فارغة وإما "/usr/bin/stdbuf -oL -eL"
            $lines[] = '    $STDBUF ' . $step['cmd'] . ' || rc=$?';
            $lines[] = 'fi';
        }

        $lines[] = 'printf "%s\n" "$rc" > "${RC_FILE}.tmp" && mv -f "${RC_FILE}.tmp" "$RC_FILE"';

        if ($finalizePhp !== null && is_file($finalizeBin)) {
            $lines[] = escapeshellarg($finalizePhp) . ' ' . escapeshellarg($finalizeBin)
                . ' ' . escapeshellarg($jobId)
                . ' ' . escapeshellarg($this->jobsDir)
                . ' "$rc" >/dev/null 2>&1 || true';
        }

        $lines[] = 'rm -f "$0"';
        $lines[] = 'exit "$rc"';

        return implode("\n", $lines) . "\n";
    }

    private function resolvePhpCliBinary(): ?string
    {
        if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
            return PHP_BINARY;
        }
        foreach (['/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function isProcessRunning(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        $procStat = "/proc/{$pid}/stat";
        if (is_readable($procStat)) {
            $stat = (string) file_get_contents($procStat);
            // الحقل الثالث بعد اسم العملية المحصور بـ (...) يمثل الحالة: Z = zombie
            $rparen = strrpos($stat, ')');
            if ($rparen !== false) {
                $after = ltrim(substr($stat, $rparen + 1));
                if (isset($after[0]) && $after[0] === 'Z') {
                    return false;
                }
            }
            return true;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }
        return is_dir("/proc/{$pid}");
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJsonAtomic(string $path, array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp  = $path . '.tmp.' . getmypid();
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Failed to write job metadata: {$path}");
        }
        @chmod($path, 0600);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $path): ?array
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (\JsonException) {
            return null;
        }
    }

    private function metaPath(string $jobId): string
    {
        return "{$this->jobsDir}/{$jobId}.json";
    }

    private function logPath(string $jobId): string
    {
        return "{$this->jobsDir}/{$jobId}.log";
    }

    private function rcPath(string $jobId): string
    {
        return "{$this->jobsDir}/{$jobId}.rc";
    }

    private function lockPath(string $jobId): string
    {
        return "{$this->jobsDir}/{$jobId}.lock";
    }

    private function runnerPath(string $jobId): string
    {
        return "{$this->jobsDir}/{$jobId}.run.sh";
    }
}
