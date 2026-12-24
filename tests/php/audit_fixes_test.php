<?php
/**
 * tests/php/audit_fixes_test.php — إصلاحات تدقيق v2.9.0 (بنود P0/P1) في كود PHP:
 * رسالة الخطأ في Router، سرّ برق خارج ملف الحالة، /home2، وتقليل عينات المراقبة.
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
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

use Raad\Controllers\MonitorController;
use Raad\Router;
use Raad\Services\DB;
use Raad\Services\OpcacheProbe;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }

$tmp = sys_get_temp_dir() . '/raad-audit-' . getmypid();
@mkdir($tmp, 0700, true);

// ── 1) Router::failureMessage بلا مخرجات: كان يستدعي \Raad\__t() غير المعرّفة ⇒ Error قاتل ──
try {
    $m   = new ReflectionMethod(Router::class, 'failureMessage');
    $msg = $m->invoke(null, ['success' => false, 'output' => '', 'exit_code' => 3]);
    ok(is_string($msg) && str_contains($msg, 'exit code 3'), 'Router::failureMessage بلا output يعيد رسالة مع رمز الخروج (لا Error قاتل)');
} catch (Throwable $e) {
    ok(false, 'Router::failureMessage بلا output: ' . get_class($e) . ': ' . $e->getMessage());
}

// ── 2) سرّ برق المشترك لا يصل ملف الحالة (webserver_state.json) ──────────────────
$ns  = $repo . '/modules/webserver_composer/nginx_sync.php';
$sec = str_repeat('S', 40);
$inst = "$tmp/inst";
@mkdir("$inst/data", 0700, true);
$summary = "$tmp/summary.json";
file_put_contents($summary, json_encode([
    'effective' => ['x' => 1], 'http_hosts' => 1, 'https_vhosts' => 0, 'cert_fingerprint' => 'fp',
    'barq' => ['enabled' => true, 'active' => ['a.test'], 'apache_secrets' => [$sec]],
    'warnings' => [],
]));
$run = static function (string $args) use ($ns, $inst): void {
    exec('RAAD_INSTALL_DIR=' . escapeshellarg($inst) . ' php ' . escapeshellarg($ns) . ' ' . $args . ' 2>&1', $o, $rc);
};
$run('state ' . escapeshellarg($summary) . " ok '' 1.24.0 1");
$state = (string) @file_get_contents("$inst/data/webserver_state.json");
ok($state !== '' && !str_contains($state, $sec) && !str_contains($state, 'apache_secrets'),
    'write_state: apache_secrets لا يُكتب في webserver_state.json');
ok(str_contains($state, '"a.test"'), 'write_state: باقي قرار برق (active) محفوظ للواجهة');

// ملف حالة قديم يحمل السرّ + توليد فاشل (يأخذ barq من الحالة السابقة) ⇒ يُنظَّف كذلك
$old = json_decode($state, true);
$old['barq']['apache_secrets'] = [$sec];
file_put_contents("$inst/data/webserver_state.json", json_encode($old));
$run("state - error 'nginx -t failed' 1.24.0 1");
$state2 = (string) @file_get_contents("$inst/data/webserver_state.json");
ok($state2 !== '' && !str_contains($state2, $sec), 'write_state: سرّ من ملف حالة أقدم يُحذف عند إعادة الكتابة');

// ── 3) /home2 و/home3: cPanel يوزّع الحسابات على أكثر من قرص ─────────────────────
require_once $ns;
ok(safe_docroot('/home2/u/public_html')[0] === '/home2/u/public_html', 'safe_docroot يقبل /home2/<user>/public_html');
ok(safe_docroot('/home/u/public_html')[0] === '/home/u/public_html', 'safe_docroot ما زال يقبل /home');
ok(safe_docroot('/homex/u')[0] === null && safe_docroot('/etc/passwd')[0] === null && safe_docroot('/home2/../etc')[0] === null,
    'safe_docroot ما زال يرفض /homex و/etc و..');
ok(barq_public(['enabled' => true, 'apache_secrets' => ['x']]) === ['enabled' => true], 'barq_public يحذف apache_secrets');

$root = "$tmp/root";
@mkdir("$root/home2/u/public_html", 0755, true);
@mkdir("$root/home/v/public_html", 0755, true);
@mkdir("$root/etc", 0755, true);
@symlink("$root/etc", "$root/home2/u/evil");
$probe = new OpcacheProbe(['root' => $root]);
ok($probe->safeDocroot('/home2/u/public_html')[0] === '/home2/u/public_html', 'OpcacheProbe::safeDocroot يقبل /home2');
ok($probe->safeDocroot('/home/v/public_html')[0] === '/home/v/public_html', 'OpcacheProbe::safeDocroot ما زال يقبل /home');
ok($probe->safeDocroot('/home2/u/evil')[0] === null, 'OpcacheProbe::safeDocroot يرفض وصلة رمزية من /home2 إلى خارج /home*');

// ── 3ب) ملف قياس OPcache يُكتب ويُحذف بهوية صاحب الموقع، لا بـ root ─────────────────
$calls = [];
$mk = static function (array $opts = []) use ($root, &$calls): OpcacheProbe {
    return new OpcacheProbe($opts + [
        'root'       => $root,
        'timeout'    => 0.3,
        'fpm_socket' => static fn (string $l): string => "$root/fpm.sock",
        'as_user'    => static function (string $user, string $script, string $path, string $stdin) use (&$calls): int {
            $calls[] = [$user, $script, $path];
            $p = proc_open(['/bin/sh', '-c', $script, 'sh', $path], [['pipe', 'r']], $pipes);
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            return proc_close($p);
        },
    ]);
};
$srv  = stream_socket_server("unix://$root/fpm.sock");
$diag = static fn (string $user): array => ['domains' => [[
    'domain' => 'v.test', 'user' => $user, 'php_version' => 'ea-php83', 'docroot' => '/home/v/public_html',
    'pool' => ['name' => 'v_test', 'listen' => '/run/v.sock', 'conf' => ''], 'live' => ['procs' => 1],
]]];
$r = $mk()->measure($diag('vuser'), 'ea-php83');
ok(count($calls) === 2 && $calls[0][0] === 'vuser' && $calls[1][0] === 'vuser', 'قياس OPcache: الإنشاء والحذف كلاهما بهوية صاحب الموقع');
ok($r['probe_mode'] === 0600, 'قياس OPcache: الملف 0600 من لحظة إنشائه');
ok($r['probe_file_removed'] === true && glob("$root/home/v/public_html/.raad-opcache-*") === [], 'قياس OPcache: لا ملف يبقى بعد مهلة FastCGI');
foreach (['root', 'nobody', '', 'a b', "x\n"] as $bad) {
    $calls = [];
    $r = $mk()->measure($diag($bad), 'ea-php83');
    ok($calls === [] && $r['ok'] === false && $r['error'] !== null, 'قياس OPcache: لا كتابة بمستخدم غير صالح: ' . json_encode($bad));
}
$name = '.raad-opcache-' . str_repeat('a', 32) . '.php';
symlink("$root/home/v/absent", "$root/home/v/public_html/$name");
$calls = [];
$r = $mk(['probe_name' => $name])->measure($diag('vuser'), 'ea-php83');
ok($calls === [] && !file_exists("$root/home/v/absent"), 'قياس OPcache: اسم محجوز برابط يُلغي الفحص ولا يُكتب عبره');
unlink("$root/home/v/public_html/$name");
fclose($srv);
$src = (string) file_get_contents($repo . '/dashboard/backend/src/Services/OpcacheProbe.php');
ok(preg_match('/@?(chown|chmod|unlink|fopen)\s*\(\s*\$abs/', $src) === 0, 'OpcacheProbe: لا عملية ملفات من root على مسار داخل الموقع');

// ── 4) MonitorController::history: النافذة كلها لا أقدم N عينة ────────────────────
$dbFile = "$tmp/metrics.db";
$db  = DB::getInstance($dbFile);
$pdo = $db->getPdo();
$pdo->beginTransaction();
$ins = $pdo->prepare("INSERT INTO metric_sample (ts, cpu_load_1m) VALUES (datetime('now', :off), :c)");
for ($i = 1439; $i >= 0; $i--) {          // عينة كل دقيقة لآخر 24 ساعة
    $ins->execute([':off' => "-{$i} minutes", ':c' => $i]);
}
$pdo->commit();
$h = (new MonitorController())->history(['range' => '24h']);
$samples = $h['samples'] ?? [];
$n = count($samples);
$first = $n ? strtotime((string) ($samples[0]['ts'] ?? '')) : 0;
$last  = $n ? strtotime((string) ($samples[$n - 1]['ts'] ?? '')) : 0;
ok($n >= 140 && $n <= 145, "history 24h: ~144 عينة (وصل $n)");
ok($last >= time() - 15 * 60, 'history 24h: آخر عينة من آخر ربع ساعة (لا تقف عند أول ساعتين)');
ok($first <= time() - 23 * 3600, 'history 24h: أول عينة من بداية النافذة');
DB::resetInstance();

exec('rm -rf ' . escapeshellarg($tmp));
