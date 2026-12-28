<?php
/**
 * modules/db_tuner/db_wp_report.php — تقرير ووردبريس في سطر الأوامر، وتلخيص عيّنة الاستعلامات.
 *
 *   php db_wp_report.php                                        يعرض التقرير (قراءة فقط)
 *   php db_wp_report.php --sample <ملف السجل> <ثوانٍ> <0|1 قُطعت> <ملف الناتج>
 *
 * المنطق في DbWpReport وDbWpRules وDbQuerySample (نفسه الذي تعرضه الواجهة).
 */
declare(strict_types=1);

$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\DbDiagnostics;
use Raad\Services\DbQuerySample;
use Raad\Services\DbWpRules;
use Raad\Services\Lang;

Lang::useOnly('ar');

/** اسم جدول أو خيار يختاره صاحب الموقع: محارف تحكم تعبث بالطرفية */
$clean = static fn (mixed $v): string => preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '?', is_bool($v) ? ($v ? 'نعم' : 'لا') : (string) $v) ?? '?';

if (($argv[1] ?? '') === '--sample') {
    $fh = @fopen((string) ($argv[2] ?? ''), 'rb');
    if ($fh === false || !isset($argv[5])) {
        fwrite(STDERR, "تعذّرت قراءة ملف العيّنة\n");
        exit(1);
    }
    $r   = DbQuerySample::parse($fh);
    $out = ['at' => time(), 'seconds' => (int) $argv[3], 'cut' => $argv[4] === '1'] + $r;
    $tmp = $argv[5] . '.' . getmypid();
    umask(077);
    $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json) || @file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $argv[5])) {
        @unlink($tmp);
        fwrite(STDERR, "تعذّر حفظ ملخص العيّنة\n");
        exit(1);
    }
    printf("%d استعلام في %d ثانية\n", $r['queries'], $out['seconds']);
    foreach ($r['databases'] as $d) {
        printf("\n%s: %d طلب · في الطلب الواحد: الوسيط %d، و95%% من الطلبات ≤ %d، والأقصى %d\n",
            $clean($d['database']), $d['requests'], $d['median'], $d['p95'], $d['max']);
        foreach (array_slice($d['repeated'], 0, 5) as $p) {
            printf("  يتكرر %s مرة في الطلب%s: %s\n", $p['per_request'], $p['hint'] !== null ? " ({$p['hint']})" : '',
                DbDiagnostics::cut($clean($p['pattern']), 160));
        }
    }
    if ($r['databases'] === []) {
        echo "لم يبدأ طلب وينتهِ داخل العيّنة: جرّب 60 ثانية أو وقتاً أنشط\n";
    }
    exit(0);
}

try {
    $opts = [];
    if (($bin = getenv('RAAD_MYSQL_BIN')) !== false && $bin !== '') {
        $opts['mysql_bin'] = $bin;
    }
    $d = (new DbDiagnostics($opts))->collect();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
if (($d['server']['running'] ?? false) !== true) {
    fwrite(STDERR, "قاعدة البيانات لا تستجيب\n");
    exit(1);
}
if (($d['wp_report']['available'] ?? false) !== true) {
    fwrite(STDERR, "تعذّر بناء التقرير: " . implode(' · ', $d['notes']) . "\n");
    exit(1);
}
$recs = [];
DbWpRules::evaluate($d, $recs);
printf("مواقع ووردبريس: %d\n", count($d['wp_report']['sites']));
foreach ($d['slowlog']['parsed']['by_site'] ?? [] as $s) {
    printf("\nسجل البطء · %s: %d استعلام، %s ث\n", $clean(implode(', ', $d['wp_report']['domains'][$s['database']] ?? [$s['database']])), $s['count'], $s['total_time_s']);
    foreach ($s['top'] as $p) {
        printf("  %d× · %s ث%s: %s\n", $p['count'], $p['total_time_s'], $p['hint'] !== null ? " ({$p['hint']})" : '',
            DbDiagnostics::cut($clean($p['pattern']), 160));
    }
}
foreach ($recs as $r) {
    printf("\n[%s] %s\n  %s\n", ['warning' => 'تحذير', 'info' => 'اقتراح', 'ok' => 'سليم'][$r['severity']] ?? $r['severity'], $r['title'], $r['detail']);
    foreach ($r['items'] as $i) {
        unset($i['action']);
        echo '  - ' . implode(' · ', array_map($clean, array_filter($i, static fn (mixed $v): bool => $v !== null))) . "\n";
    }
}
if ($recs === []) {
    echo "لا ملاحظات.\n";
}
if (($d['wp_report']['sample'] ?? null) === null) {
    echo "\nلعدّ الاستعلامات في كل طلب: raad db sample\n";
}
echo "\nلم يتغير شيء. التنظيف الاختياري من الواجهة: قواعد البيانات.\n";
