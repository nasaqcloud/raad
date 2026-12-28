<?php
/**
 * modules/php_manager/ea_essentials.php — القراءة والحساب لـ ea_essentials.sh (لا يغيّر الحزم).
 *
 *   plan <packages-file> <profile> [ext...]   يطبع ما ينقص، ويكتب أسماء الحزم الناقصة في الملف
 *   profile <file>                            يكتب بروفايل EasyApache 4 من المثبَّت الآن
 *
 * رموز الخروج: 0 ينقصه شيء (أو كُتب البروفايل) · 3 لا شيء ناقص · 4 لا يمكن الفحص · 2 وسائط
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi') {
    exit(1);
}
$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\EaEssentials;
use Raad\Services\Lang;

Lang::useOnly('ar');    // سطر الأوامر عربي مهما كانت لغة الواجهة

$args = array_slice($argv, 1);
$mode = array_shift($args);
$file = array_shift($args);
if (!is_string($file) || $file === '') {
    exit(2);
}
$ea = new EaEssentials();

if ($mode === 'profile') {
    $json = json_encode($ea->ea4Profile(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit($json !== false && file_put_contents($file, $json . "\n") !== false ? 0 : 1);
}
if ($mode !== 'plan') {
    exit(2);
}

$profile = array_shift($args) ?? EaEssentials::DEFAULT_PROFILE;
try {
    $r = $ea->scan($profile, $args);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
if (!$r['available']) {
    echo $r['reason'], "\n";
    exit(4);
}
$mark = ['installed' => '✔', 'missing' => '+', 'unavailable' => '–'];
$line = static function (string $title, array $items) use ($mark): void {
    $have = count(array_filter($items, static fn (array $i): bool => $i['state'] === 'installed'));
    echo "\n{$title}: {$have} من " . count($items) . " مثبّتة\n";
    foreach ($items as $i) {
        if ($i['state'] !== 'installed') {
            echo '  ', $mark[$i['state']], ' ', str_pad($i['id'], 16), $i['why'],
                $i['state'] === 'unavailable' ? ' (غير متاحة في مستودع cPanel لهذا الإصدار)' : '', "\n";
        }
    }
};
$line('Apache', $r['apache']);
foreach ($r['php'] as $v) {
    $line('PHP ' . $v['version'], $v['items']);
}
$pkgs = array_values(array_filter($r['missing'], static fn (string $p): bool => preg_match(EaEssentials::PKG_RE, $p) === 1));
file_put_contents($file, $pkgs === [] ? '' : implode("\n", $pkgs) . "\n");
exit($pkgs === [] ? 3 : 0);
