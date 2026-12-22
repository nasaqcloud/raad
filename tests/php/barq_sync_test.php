<?php
/**
 * tests/php/barq_sync_test.php — قرار برق في المولّد (nginx_sync.php) — دروس 3.1.1:
 *   Int-2: X-Barq-Host هو الاسم المطلوب نفسه إن كان من أسماء دومين مفعَّل (www مفتاح مستقل)
 *   R-H2:  دومين على IP مخصص لا تُصدَر له كتلة (المحرك يصل Apache على mainip وحده)
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
 */
declare(strict_types=1);

$repo = dirname(__DIR__, 2);
require $repo . '/modules/webserver_composer/nginx_sync.php';

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }

$tmp = sys_get_temp_dir() . '/raad-barq-sync-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(static function () use ($tmp): void { exec('rm -rf ' . escapeshellarg($tmp)); });

$db = $tmp . '/metrics.db';
$pdo = new PDO('sqlite:' . $db);
$pdo->exec('CREATE TABLE current_config (key TEXT PRIMARY KEY, value TEXT)');
$pdo->exec("INSERT INTO current_config VALUES ('barq_host_alpha.test','1'), ('barq_host_beta.test','1')");

$main = '10.77.0.10';
$vhosts = [
    ['ip' => $main,        'port' => 8080, 'names' => ['alpha.test', 'www.alpha.test'], 'docroot' => null, 'cert' => null, 'key' => null, 'ca' => null],
    ['ip' => '10.77.1.10', 'port' => 8080, 'names' => ['beta.test', 'www.beta.test'],   'docroot' => null, 'cert' => null, 'key' => null, 'ca' => null],
];
$s = ['barq' => true, 'barq_engine_addr' => '127.0.0.1:7080', 'proxy_timeout_s' => 60];

$d = barq_decision($s, $vhosts, 8080, 8443, $main, $db, $tmp . '/none.yaml', $tmp . '/none.prev', $tmp . '/none.ud');

ok($d['active'] === ['alpha.test'], 'R-H2: الدومين على mainip وحده نشط لبرق');
ok($d['dedicated_ip'] === ['beta.test'], 'R-H2: الدومين على IP مخصص يُتخطّى ويُسجَّل');
ok((bool) array_filter($d['warnings'], fn($w) => str_contains($w, 'IP مخصص') && str_contains($w, 'beta.test')),
    'R-H2: تحذير صريح باسم الدومين ذي الـ IP المخصص');

$conf = barq_servers_conf($d, '', false);
ok(!str_contains($conf, 'beta.test'), 'R-H2: لا كتلة server ولا اسم في الخريطة لدومين الـ IP المخصص');
ok(preg_match('/map \$host \$raad_barq_host \{\n    default \$server_name;\n    alpha\.test alpha\.test;\n    www\.alpha\.test www\.alpha\.test;\n\}/', $conf) === 1,
    'Int-2: خريطة $raad_barq_host تضم كل أسماء الدومين المفعَّل وافتراضيها $server_name');

$proxy = proxy_common($s, true);
ok(str_contains($proxy, "X-Barq-Host       \$raad_barq_host;"), 'Int-2: proxy_barq.conf يمرر $raad_barq_host');
ok(!preg_match('/^proxy_set_header\s+X-Barq-Host\s+\$server_name;/m', $proxy), 'Int-2: لا X-Barq-Host من $server_name وحده');

// برق معطَّل: لا خريطة (proxy_barq.conf لا يُدرَج حينها فلا متغيّر مفقود)
$off = barq_servers_conf(barq_decision(['barq' => false] + $s, $vhosts, 8080, 8443, $main, $db, '', '', ''), '', false);
ok(!str_contains($off, 'map '), 'برق مطفأ: لا خريطة في raad-barq.conf');

// دومين إضافي: cPanel يسمّي الـ vhost ومجلد userdata addon.main.com لا addon.com، ولا ملف ssl بلا vhost HTTPS
$pdo->exec("DELETE FROM current_config");
$pdo->exec("INSERT INTO current_config VALUES ('barq_host_addon.test','1'), ('barq_host_nossl.test','1')");
file_put_contents($tmp . '/ud', "addon.test: bob==root==addon==addon.main.test==/home/bob/addon==$main:80\nnossl.test: eve==root==main==nossl.test==/home/eve==$main:80\n");
$v = static fn(int $port, array $names): array => ['ip' => $main, 'port' => $port, 'names' => $names, 'docroot' => null, 'cert' => null, 'key' => null, 'ca' => null];
$d = barq_decision($s, [
    $v(8080, ['addon.main.test', 'addon.test', 'www.addon.test']), $v(8443, ['addon.main.test', 'addon.test', 'www.addon.test']),
    $v(8080, ['nossl.test', 'www.nossl.test']),
], 8080, 8443, $main, $db, $tmp . '/none.yaml', $tmp . '/none.prev', $tmp . '/ud');
ok(array_column($d['apache_files'], 'rel') === [
    'std/2_4/bob/addon.main.test/barq.conf', 'ssl/2_4/bob/addon.main.test/barq.conf', 'std/2_4/eve/nossl.test/barq.conf',
], 'دومين إضافي ⇒ مجلد الـ vhost الفعلي، وبلا SSL ⇒ ملف std وحده');
