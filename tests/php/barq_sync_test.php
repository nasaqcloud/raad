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

// ── عزل المواقع (ADR-011 في برق): socket، وإثبات مشتق لكل اسم ─────────────────────────────────────────
$sec = str_repeat('A', 43);
$old = str_repeat('B', 43);
$engine = static fn(string $extra): string => "engine:\n  serve_origin_secret: \"$sec\"\n$extra";
$decide = static function (string $yaml, ?string $prev = null) use ($s, $v, $main, $db, $tmp): array {
    file_put_contents($tmp . '/barq.yaml', $yaml);
    @unlink($tmp . '/prev');
    if ($prev !== null) {
        file_put_contents($tmp . '/prev', $prev . "\n");
    }
    return barq_decision($s, [$v(8080, ['nossl.test', 'www.nossl.test'])], 8080, 8443, $main, $db, $tmp . '/barq.yaml', $tmp . '/prev', $tmp . '/ud');
};
$apache = static fn(array $d): string => barq_apache_conf($d['apache_secrets'], $d['apache_files'][0]['names']);
$has = static fn(string $conf, string $value): bool => str_contains($conf, "SetEnvIf Barq-Proof    \"^$value\$\" BARQ_EDGE=1")
    && str_contains($conf, "SetEnvIf Barq-Internal \"^$value\$\" BARQ_INTERNAL=1")
    && str_contains($conf, "req_novary('Barq-Proof') == '$value'");

// القيمة المرجعية محسوبة خارج PHP: printf 'barq-origin:v1:nossl.test' | openssl dgst -sha256 -hmac AAAA…(43)
ok(barq_site_secret($sec, 'NoSSL.test') === 'e83bd5b3f3157e1e973c1937184eec8527620d6b3c9bdf936a9595b8a3aa0846', 'المعادلة تطابق serve.SiteSecret في المحرك');

$d = $decide($engine("  serve_listen: 127.0.0.1:7080\n"));
ok($d['engine_addr'] === '127.0.0.1:7080' && $d['secret_scope'] === 'shared' && !$d['rotating'], 'إعداد قديم: منفذ وسرّ مشترك كما كان');
ok($has($apache($d), $sec), 'إعداد قديم: Apache يقبل السرّ المشترك');

$iso = $engine("  serve_listen: \"unix:/run/barq-front/serve.sock\"\n  serve_origin_secret_scope: site\n");
$d = $decide($iso);
$conf = $apache($d);
ok($d['engine_addr'] === 'unix:/run/barq-front/serve.sock'
    && str_contains(barq_servers_conf($d, '', false), 'server unix:/run/barq-front/serve.sock max_fails=2'), 'معزول: Nginx يتصل بـ socket المحرك من barq.yaml');
ok($has($conf, barq_site_secret($sec, 'nossl.test')) && $has($conf, barq_site_secret($sec, 'www.nossl.test')), 'معزول: قيمة لكل اسم من أسماء الموقع');
ok(!str_contains($conf, $sec), 'معزول: السرّ الأصلي لا يظهر في ملف Apache');
ok(!str_contains($conf, "req('"), 'لا req() في الشرط: كانت تضيف Vary: Barq-Proof إلى رد الزائر');

$conf = $apache($d = $decide($engine("  serve_listen: 127.0.0.1:7080\n"), "site:$sec"));
ok($d['rotating'] && $has($conf, $sec) && $has($conf, barq_site_secret($sec, 'nossl.test')), 'انتقال (١): القديم سارٍ والمشتق مقبول قبل تبديل المحرك');
$conf = $apache($decide($iso, "shared:$sec"));
ok($has($conf, $sec) && $has($conf, barq_site_secret($sec, 'nossl.test')), 'انتقال (٢): المشتق سارٍ والمشترك ما زال مقبولًا');
$conf = $apache($decide($iso, $old));
ok($has($conf, barq_site_secret($old, 'nossl.test')) && !str_contains($conf, $old), 'تدوير في الوضع المعزول: القديم مقبول بقيمته المشتقة لا كما هو');
ok(!$decide($iso, "site:$sec")['rotating'], 'إضافي مطابق للحالي لا يُعد تدويرًا');
ok(barq_engine_socket($tmp . '/none') === null && $decide($engine("  serve_listen: \"unix:/run/x;evil\"\n"))['engine_addr'] === '127.0.0.1:7080',
    'مسار socket بمحارف تكسر إعداد Nginx يُتجاهل');
ok(!str_contains((string) json_encode(barq_public($d)), $sec), 'قرار برق العام لا يحمل السرّ');
