<?php
/**
 * modules/db_tuner/db_first_setup.php — يعرض خطة الإعداد الأول لقاعدة البيانات (قراءة فقط).
 *
 *   php db_first_setup.php [--args-file <ملف>]
 *
 * يكتب «key=value» لكل سطر في --args-file ليطبّق db_first_setup.sh ما رآه المستخدم حرفياً.
 * رموز الخروج: 0 توجد قيم مقترحة · 3 لا شيء يحتاج تغييراً · 4 قاعدة البيانات لا تستجيب · 1 خطأ
 * المنطق في DbFirstSetup.php (نفسه الذي تعرضه الواجهة). متغيّرات RAAD_DB_* للاختبارات.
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
use Raad\Services\DbFirstSetup;
use Raad\Services\DbTuning;
use Raad\Services\Lang;

// بقية مخرجات سطر الأوامر عربية: لا تختلط بأسباب إنجليزية حين تكون الواجهة بالإنجليزية
Lang::useOnly('ar');

$argsFile = ($argv[1] ?? '') === '--args-file' ? ($argv[2] ?? '') : '';

try {
    $opts = ['php_cache_file' => (getenv('RAAD_INSTALL_DIR') ?: dirname(__DIR__, 2)) . '/data/php_diag.json'];
    if (($bin = getenv('RAAD_MYSQL_BIN')) !== false && $bin !== '') {
        $opts['mysql_bin'] = $bin;
    }
    $diag = new DbDiagnostics($opts);
    $plan = DbFirstSetup::plan($diag->collect(), $diag->canRotateLogs());
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

if ($plan['status'] === DbFirstSetup::UNAVAILABLE) {
    echo "قاعدة البيانات لا تستجيب، فلا اقتراح بلا أرقام حيّة\n";
    exit(4);
}
foreach ($plan['items'] as $i) {
    printf("  %s: %s ← %s%s\n      %s\n", $i['key'], $i['current_h'], $i['value_h'],
        $i['dynamic'] ? '' : '  (يسري بعد إعادة تشغيل قاعدة البيانات)', $i['reason']);
}
foreach ($plan['kept'] as $k) {
    printf("  %s: يبقى كما هو. %s\n", $k['key'], $k['reason']);
}
if ($plan['status'] === DbFirstSetup::NOTHING) {
    echo "  لا شيء يحتاج تغييراً الآن\n";
    exit(3);
}
if ($argsFile !== '' && file_put_contents($argsFile, implode("\n", DbTuning::args($plan['settings'])) . "\n") === false) {
    fwrite(STDERR, "تعذّرت كتابة {$argsFile}\n");
    exit(1);
}
exit(0);
