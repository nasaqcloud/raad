<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\Lang;

/**
 * CacheController — manage cache levels and flush operations.
 */
class CacheController
{
    private CommandRunner $runner;
    private DB $db;

    public function __construct()
    {
        $this->db     = DB::getInstance();
        $this->runner = new CommandRunner($this->db);
    }

    /**
     * GET /api/cache/level
     */
    public function getLevel(array $request): array
    {
        $level = $this->db->getConfig('cache_level') ?? 'medium';

        return [
            'level' => $level,
            'stats' => $this->getCacheStats(),
        ];
    }

    /**
     * POST /api/cache/level
     * Body: {"level": "high"}
     */
    public function setLevel(array $request): array
    {
        $body    = $request['_body'] ?? [];
        $level   = $body['level'] ?? '';
        $allowed = ['off', 'light', 'medium', 'high', 'maxturbo'];

        if (!in_array($level, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid cache level: {$level}. Allowed: " . implode(', ', $allowed));
        }

        if (\Raad\Services\JobRunner::isAsyncRequest($request)) {
            $jobRunner = new \Raad\Services\JobRunner($this->runner, $this->db);
            $job       = $jobRunner->startSequence(
                label:      Lang::t('تفعيل مستوى الكاش ({0})', $level),
                steps:      [[
                    'script_key'   => 'set_cache_level',
                    'allowed_args' => $allowed,
                    'args'         => [$level],
                    'label'        => Lang::t('تطبيق مستوى الكاش: {0}', $level),
                ]],
                postConfig: ['cache_level' => $level]
            );
            return [
                'async'   => true,
                'success' => true,
                'job'     => $job,
            ];
        }

        $result = $this->runner->run(
            scriptKey:   'set_cache_level',
            allowedArgs: $allowed,
            userArgs:    [$level]
        );

        if ($result['success']) {
            $this->db->setConfig('cache_level', $level);
        }

        return $result;
    }

    /**
     * POST /api/cache/flush
     * Flushes all cache layers (FastCGI, Redis, OPcache).
     * Body: {"warm": true}  — AUDIT §5.1: تسخين اختياري بعد التفريغ لتجنّب
     * thundering herd (زوار كُثر يضربون PHP مباشرة بعد فراغ الكاش بالكامل).
     */
    public function flush(array $request): array
    {
        $body = $request['_body'] ?? [];
        $warm = !empty($body['warm']) ? 'warm' : 'nowarm';

        // B9 FIX: تسجيل Flush عبر CommandRunner + change_log
        // exec() المباشر كان يتجاوز مبدأ "كل تغيير يُسجَّل"
        $result = $this->runner->run(
            scriptKey:   'flush_cache',
            allowedArgs: ['all', 'fastcgi', 'redis', 'opcache', 'warm', 'nowarm'],
            userArgs:    ['all', $warm]
        );

        // تحليل output السكربت للعرض في الواجهة
        $flushed = [];
        foreach (explode("\n", $result['output']) as $line) {
            if (preg_match('/^(fastcgi|barq|redis|opcache[^:]*|warm): (.+)$/', trim($line), $m)) {
                $flushed[$m[1]] = $m[2];
            }
        }

        // success يُمرَّر كما هو — Router يحوّل success=false إلى خطأ ظاهر في الواجهة
        return [
            'success'       => $result['success'],
            'output'        => $result['output'],
            'exit_code'     => $result['exit_code'],
            'change_log_id' => $result['change_log_id'],
            'flushed'       => $flushed ?: ['status' => $result['success'] ? 'ok' : 'failed'],
        ];
    }

    /**
     * GET /api/cache/advanced
     * Returns state of Brotli / APCu / HTTP3 advanced toggles.
     */
    public function getAdvanced(array $request): array
    {
        return [
            'brotli_enabled' => $this->db->getConfig('brotli_enabled') === '1',
            'apcu_shm_size'  => $this->db->getConfig('apcu_shm_size'),
            'http3_enabled'  => $this->db->getConfig('http3_enabled') === '1',
        ];
    }

    /**
     * POST /api/cache/brotli
     * Body: {"enabled": true}
     * AUDIT §5.1: ngx_brotli مذكور في الوصف التسويقي فقط دون سكربت ضبط فعلي.
     */
    public function setBrotli(array $request): array
    {
        $body    = $request['_body'] ?? [];
        $enabled = !empty($body['enabled']);
        $mode    = $enabled ? 'on' : 'off';

        $result = $this->runner->run(
            scriptKey:   'configure_brotli',
            allowedArgs: ['on', 'off'],
            userArgs:    [$mode]
        );

        if ($result['success']) {
            $this->db->setConfig('brotli_enabled', $enabled ? '1' : '0');
        }

        return $result;
    }

    /**
     * POST /api/cache/apcu
     * Body: {} — يضبط APCu تلقائياً على كل إصدارات PHP المثبَّتة.
     * AUDIT §5.1: APCu مذكورة في "الكاش الخماسي" دون سكربت ضبط فعلي.
     */
    public function setApcu(array $request): array
    {
        return $this->runner->run(
            scriptKey:   'configure_apcu',
            allowedArgs: ['auto'],
            userArgs:    ['auto']
        );
    }

    // ── Private Helpers ─────────────────────────────────────────────────────

    private function getCacheStats(): array
    {
        $stats = [];

        // Cache Hit Ratio from recent metrics
        $stmt = DB::getInstance()->getPdo()->query(
            "SELECT AVG(cache_hit_ratio) as avg FROM metric_sample
             WHERE ts >= datetime('now', '-24 hours')"
        );
        $row = $stmt->fetch();
        $stats['hit_ratio'] = $row ? round((float) ($row['avg'] ?? 0), 4) : null;

        // Redis memory usage
        $output = [];
        exec("redis-cli INFO memory 2>/dev/null | grep used_memory_human", $output);
        if (!empty($output)) {
            preg_match('/(\d+(?:\.\d+)?[KMG]?)/', $output[0], $m);
            $stats['redis_mem'] = $m[1] ?? null;
        }

        // FastCGI cache size
        $fcacheDir = '/var/cache/nginx/raad';
        if (is_dir($fcacheDir)) {
            $output = [];
            exec("du -sh " . escapeshellarg($fcacheDir) . " 2>/dev/null | awk '{print $1}'", $output);
            $stats['fastcgi_size'] = $output[0] ?? null;
        }

        return $stats;
    }
}
