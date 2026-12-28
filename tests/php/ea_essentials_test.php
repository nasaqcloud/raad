<?php
/**
 * tests/php/ea_essentials_test.php — الإضافات الأساسية: ما الناقص، وما الذي لا يُطلب من dnf أبدًا.
 * يطبع «PASS/FAIL <الاسم>» — يقرؤه tests/test_modules.sh. التثبيت الحقيقي في tests/ea_essentials/run.sh.
 */
declare(strict_types=1);

$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\EaEssentials;
use Raad\Services\StackStatus;

function ok(bool $cond, string $name): void
{
    echo ($cond ? 'PASS ' : 'FAIL ') . $name . "\n";
}
function throws(callable $f): bool
{
    try {
        $f();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
}

$tmp = sys_get_temp_dir() . '/ea-ess-' . getmypid();
mkdir($tmp . '/data', 0700, true);

$exts = array_keys(EaEssentials::phpCatalog());
$mods = array_keys(EaEssentials::apacheCatalog());
$repo = [];
foreach (['83', '84'] as $v) {
    foreach ($exts as $e) {
        $repo[] = "ea-php{$v}-php-{$e}";
    }
}
$repo = array_diff($repo, ['ea-php84-php-imap']);
foreach ($mods as $m) {
    $repo[] = 'ea-apache24-' . $m;
}
$have = ['ea-apache24', 'ea-apache24-mod_ssl', 'ea-profiles-cpanel', 'ea-php83', 'ea-php83-php-common', 'ea-php84', 'ea-php84-php-common',
         'ea-php84-php-mysqlnd', ...array_map(static fn (string $e): string => 'ea-php83-php-' . $e, $exts)];
$calls = [];
$exec = static function (array $argv) use (&$calls, &$have, &$repo): ?string {
    $calls[] = implode(' ', $argv);
    return $argv[0] === 'rpm' ? implode("\n", $have) : (in_array('-C', $argv, true) ? '' : implode("\n", $repo) . "\n\n");
};
$ea = new EaEssentials($exec, $tmp);

$r = $ea->scan('wordpress');
ok($r['available'] && array_column($r['php'], 'version') === ['8.3', '8.4'], 'يفحص كل إصدار PHP مثبَّت');
ok(!array_filter($r['missing'], static fn (string $p): bool => str_contains($p, 'php83')), 'إصدار مكتمل لا يُطلب له شيء');
ok(in_array('ea-php84-php-opcache', $r['missing'], true) && !in_array('ea-php84-php-mysqlnd', $r['missing'], true), 'الناقص فقط يُطلب');
ok(!in_array('ea-php84-php-soap', $r['missing'], true) && in_array('ea-php84-php-soap', $ea->scan('store')['missing'], true), 'soap في بروفايل المتجر لا ووردبريس');
ok(in_array('ea-apache24-mod_headers', $r['missing'], true) && !in_array('ea-apache24-mod_ssl', $r['missing'], true), 'وحدات Apache الناقصة تُطلب والموجودة لا');
ok(count(preg_grep('/repoquery/', $calls)) >= 2 && str_contains(implode("\n", $calls), '-C'), 'كاش dnf المحلي أولًا ثم الشبكة إن كان فارغًا');

$c = $ea->scan('custom', ['imap', 'tidy']);
ok($c['unavailable'] === ['ea-php84-php-imap'] && !in_array('ea-php84-php-imap', $c['missing'], true), 'غير المتاح في المستودع لا يدخل طلب dnf (كان يُسقط الطلب كله)');
ok(throws(static fn () => EaEssentials::extensions('custom', ['imap; rm -rf /'])) && throws(static fn () => EaEssentials::extensions('custom', ['--allowerasing']))
    && throws(static fn () => EaEssentials::extensions('nope')), 'بروفايل أو إضافة خارج القائمة مرفوضان');
ok(EaEssentials::extensions('custom', []) === [], 'مخصص بلا اختيار = لا شيء');
ok(array_diff(EaEssentials::extensions('wordpress'), EaEssentials::extensions('store')) === [], 'بروفايل المتجر يشمل ووردبريس');
$all = array_merge($ea->scan('custom', $exts)['missing'], $ea->scan('custom', $exts)['unavailable']);
ok($all !== [] && count(preg_grep(EaEssentials::PKG_RE, $all)) === count($all), 'كل اسم حزمة يطابق الصيغة المسموحة');
ok(!preg_match('/mpm_|ruid2|php-fpm|litespeed|imagick|redis/', implode(' ', $all)), 'لا MPM ولا PHP-FPM ولا حزم PECL في القائمة');

$p = $ea->ea4Profile();
ok(!array_diff(array_diff($have, ['ea-profiles-cpanel']), $p['pkgs']) && !in_array('ea-profiles-cpanel', $p['pkgs'], true) && in_array('PHP 8.4', $p['tags'], true),
    'بروفايل WHM يحمل كل المثبَّت (بروفايل ناقص يزيل حزمًا عند تطبيقه)');

ok($ea->state() === null, 'بلا تثبيت سابق لا زر تراجع');
file_put_contents($tmp . '/data/ea_essentials.json', '{"added":["ea-php84-php-intl"],"at":"x","profile":"wordpress"}');
ok(($ea->state()['added'] ?? null) === ['ea-php84-php-intl'], 'ما أضافه رعد يُقرأ من السجل');

$have = ['ea-php83-php-common'];
ok($ea->scan()['available'] === false, 'بلا EasyApache 4 يعتذر الفحص بسبب واضح');
$have = ['ea-apache24'];
$repo = [];
ok($ea->scan()['available'] === false && $ea->scan()['missing'] === [], 'مستودع لا يُقرأ ⇒ سبب واضح، لا «كل شيء غير متاح»');

$s = (new StackStatus(static fn (): string => "package nginx is not installed\nea-apache24 2.4.66\nMariaDB-server 10.11.19\nvalkey 8.0.1"))->get();
ok($s['components']['apache'] === ['installed' => true, 'version' => '2.4.66'] && $s['components']['nginx']['installed'] === false
    && $s['components']['mysql']['installed'] && $s['components']['redis']['version'] === '8.0.1', 'حالة المكوّنات: المثبَّت وإصداره، وسطر «not installed» لا يُحسب');
ok((new StackStatus(static fn (): ?string => null))->get()['available'] === false, 'rpm لا يجيب ⇒ «تعذّر الفحص» لا «غير مثبّت»');

array_map('unlink', glob($tmp . '/data/*') ?: []);
rmdir($tmp . '/data');
rmdir($tmp);
