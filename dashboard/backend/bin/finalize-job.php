<?php

declare(strict_types=1);

/**
 * finalize-job.php — مُكمِّل فوري لحالة المهام الخلفية عند انتهاء السكربت.
 * يستدعى فقط من سكربت المهمة المُنشأ عبر JobRunner مع وسائط مصادَق عليها.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $prefix  = 'Raad\\';
    $baseDir = dirname(__DIR__) . '/src/';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $baseDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$jobId    = (string) ($argv[1] ?? '');
$jobsDir  = (string) ($argv[2] ?? '');
$exitCode = isset($argv[3]) && preg_match('/^-?\d+$/', (string) $argv[3]) ? (int) $argv[3] : null;

if ($jobId === '' || $jobsDir === '') {
    exit(0);
}

try {
    $dbPath = \Raad\Services\Paths::installDir() . '/data/metrics.db';
    $db     = \Raad\Services\DB::getInstance($dbPath);
    $runner = new \Raad\Services\JobRunner(null, $db, $jobsDir);
    $runner->finalizeJob($jobId, $exitCode);
} catch (\Throwable) {
    // JobRunner::getStatus() يُتمّم المهمة بنفسه عند أول استطلاع في كل الأحوال
}
