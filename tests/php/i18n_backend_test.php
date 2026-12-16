<?php
/**
 * tests/php/i18n_backend_test.php — نصوص عربية وُلِّدت خارج الطلب (توصيات engine/ بـ Python،
 * فحص مخزَّن بالعربية) تصل الواجهة الإنجليزية مترجمة: Router::sendResponse يمرّرها على
 * Lang::trDeep. يطبع «PASS <الاسم>» أو «FAIL <الاسم>» — يقرؤه tests/test_modules.sh.
 */
declare(strict_types=1);

$repo = dirname(__DIR__, 2);
$src  = $repo . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\Lang;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }

$tmp = sys_get_temp_dir() . '/raad-i18n-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/config', 0700, true);
symlink($repo . '/lang', $tmp . '/lang');
register_shutdown_function(static function () use ($tmp): void {
    @unlink($tmp . '/lang');
    @unlink($tmp . '/config/ui.json');
    @rmdir($tmp . '/config');
    @rmdir($tmp);
});
putenv('RAAD_INSTALL_DIR=' . $tmp);

// توصية كما يكتبها engine/tuning_recommender.py (f-string بقيمة فعلية)
$rec = [
    'title'  => 'رفع مستوى الكاش',
    'reason' => 'Cache Hit Rate منخفضة (0%) خلال آخر 7 أيام — كاش أقوى سيُقلل الضغط على قاعدة البيانات',
    'confidence' => 80,
];

file_put_contents($tmp . '/config/ui.json', '{"lang":"en"}');
Lang::reset();
$out = Lang::trDeep(['recommendations' => [$rec]]);
ok($out['recommendations'][0]['title'] === 'Raise the cache level', 'توصية المحرك: العنوان بالإنجليزية في الوضع الإنجليزي');
ok($out['recommendations'][0]['reason'] === 'Low cache hit rate (0%) over the last 7 days — a stronger cache will reduce database load',
    'توصية المحرك: السبب بقيمته الفعلية يطابق قالبه ويُترجم');
ok($out['recommendations'][0]['confidence'] === 80, 'trDeep لا يمس القيم غير النصية');
ok(Lang::tr('Already English') === 'Already English', 'نص بلا حروف عربية لا يُمس');

file_put_contents($tmp . '/config/ui.json', '{"lang":"ar"}');
Lang::reset();
ok(Lang::trDeep($rec) === $rec, 'الوضع العربي: لا تغيير إطلاقًا');

ok(in_array('cloaking_scan.json', Lang::LANG_BOUND_CACHES, true), 'تغيير اللغة يمسح كاش فحص الإخفاء أيضًا (نصوصه مترجمة وقت الفحص)');

$router = file_get_contents($src . '/Router.php');
ok(str_contains($router, 'Lang::trDeep($data)'), 'Router::sendResponse يترجم كل رد API في غير العربية');
