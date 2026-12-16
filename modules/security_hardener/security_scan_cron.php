<?php

/**
 * Raad — فحص الأمان المُجدوَل (ملفات فقط).
 *
 * يُستدعى من security_scan_cron.sh (cron) ليحدِّث <installDir>/data/security_scan.json
 * ويسجّل وقت آخر تشغيل في current_config، فتعرض الواجهة نتيجة جاهزة بلا فحص عند التحميل.
 *
 * **لا يُجري فحص التمويه إطلاقاً**: ذاك يحتاج طلبات HTTP حيّة بأربع هويات لكل عنوان،
 * فيُطلب صراحةً من الواجهة. الجدولة هنا لفحص الملفات وحده — كما يقتضي التصميم.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "security_scan_cron: CLI only\n");
    exit(2);
}

$installDir = rtrim((string) (getenv('RAAD_INSTALL_DIR') ?: '/opt/raad'), '/');
$src        = $installDir . '/dashboard/backend/src/';
spl_autoload_register(static function (string $c) use ($src): void {
    if (str_starts_with($c, 'Raad\\')) {
        $f = $src . str_replace('\\', '/', substr($c, 5)) . '.php';
        if (is_file($f)) {
            require_once $f;
        }
    }
});

$scan = new Raad\Services\SecurityScan([
    'cache_file'   => $installDir . '/data/security_scan.json',
    'checksum_dir' => $installDir . '/data',
    'install_dir'  => $installDir,
    // الفحص المُجدوَل لا يستعجل: المهلة أطول من مهلة الواجهة
    'budget_ms'    => (int) (getenv('RAAD_SCAN_BUDGET_MS') ?: 240000),
]);

$data = $scan->get(true);
$sum  = $data['summary']['by_severity'] ?? [];
printf(
    "security_scan: %d موقعاً · حرج %d · تحذير %d · %d ms\n",
    (int) ($data['stats']['sites_scanned'] ?? 0),
    (int) ($sum['critical'] ?? 0),
    (int) ($sum['warning'] ?? 0),
    (int) ($data['duration_ms'] ?? 0)
);
foreach ((array) ($data['notes'] ?? []) as $n) {
    echo "  - $n\n";
}

// وقت آخر تشغيل — الواجهة تعرضه بجانب «آخر فحص». فشل قاعدة البيانات لا يُفشل الفحص.
try {
    Raad\Services\DB::getInstance($installDir . '/data/metrics.db')
        ->setConfig('security_scan_cron_at', date('c'));
} catch (Throwable $e) {
    fwrite(STDERR, 'security_scan: تعذّر تسجيل وقت التشغيل — ' . $e->getMessage() . "\n");
}
exit(0);
