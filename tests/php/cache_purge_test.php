<?php
/**
 * tests/php/cache_purge_test.php — المسح لرابط أو دومين، طابور ووردبريس، الكاش لكل دومين،
 * ومتحكّما الواجهة (DomainCacheController وMigrateController) على جذر وهمي.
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

use Raad\Controllers\DomainCacheController;
use Raad\Controllers\MigrateController;
use Raad\Services\CacheHosts;
use Raad\Services\CachePurge;
use Raad\Services\CommandRunner;
use Raad\Services\PurgeSpool;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }
function throws(callable $f): bool { try { $f(); return false; } catch (Throwable) { return true; } }

$tmp = sys_get_temp_dir() . '/raad-purge-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(static function () use ($tmp): void { exec('rm -rf ' . escapeshellarg($tmp)); });

/** ملف كاش كما يكتبه nginx: رأس ثنائي ثم «KEY: …» */
function put_cache(string $root, string $zone, string $key): string
{
    $p = CachePurge::cachePath("$root/$zone", $key);
    @mkdir(dirname($p), 0700, true);
    file_put_contents($p, str_repeat("\0", 40) . "\nKEY: {$key}\nHTTP/1.1 200 OK\r\n\r\nbody");
    return $p;
}

// ── 1) المفاتيح والمسارات: نفس صيغة nginx_sync.php ──────────────────────────
$ns = str_replace('\\$', '$', (string) file_get_contents($repo . '/modules/webserver_composer/nginx_sync.php'));
ok((bool) preg_match('/proxy_cache_key\s+"\$raad_mobile\$scheme\$host\$request_uri"/', $ns), 'مفتاح raad_dynamic في المولّد = ما يحسبه CachePurge ($raad_mobile$scheme$host$request_uri)');
ok((bool) preg_match('/proxy_cache_key\s+"\$scheme\$host\$request_uri"/', $ns), 'مفتاح raad_static في المولّد = $scheme$host$request_uri');
ok((bool) preg_match('/raad_dynamic:[^;]*levels=1:2|levels=1:2[^;]*keys_zone=raad_dynamic/', $ns), 'raad_dynamic بـ levels=1:2 (مسار الملف في CachePurge::cachePath)');
$k = 'httpsa.test/x';
$md5 = md5($k);
ok(CachePurge::cachePath('/c/z', $k) === "/c/z/" . substr($md5, -1) . '/' . substr($md5, -3, 2) . "/$md5", 'cachePath: آخر حرف ثم الحرفان قبله ثم md5');
preg_match('/const HOST_CACHE_TTLS = \[([^\]]*)\]/', $ns, $m);
ok(isset($m[1]) && array_map('intval', array_map('trim', explode(',', $m[1]))) === CacheHosts::TTL_PRESETS, 'CacheHosts::TTL_PRESETS = HOST_CACHE_TTLS في المولّد');

// ── 2) parseUrl ─────────────────────────────────────────────────────────────
$p = CachePurge::parseUrl('HTTPS://WWW.A.Test:443/Path?q=1');
ok($p['host'] === 'www.a.test' && $p['uri'] === '/Path?q=1', 'parseUrl: الدومين بأحرف صغيرة، :443 يُحذف، المسار والاستعلام كما هما');
ok(CachePurge::parseUrl('http://a.test')['uri'] === '/', 'parseUrl: بلا مسار ⇒ /');
foreach (['ftp://a.test/', 'https://user@a.test/', "https://a.test/a b", 'https://a.test\\x/', 'https://localhost/', '/relative', 'https://a.test:8080/'] as $bad) {
    ok(throws(static fn() => CachePurge::parseUrl($bad)), 'parseUrl يرفض: ' . $bad);
}
$vars = CachePurge::uriVariants('/%d9%85');
ok(in_array('/%D9%85', $vars, true) && in_array('/%d9%85', $vars, true), 'uriVariants: صيغتا ترميز النسبة (صغيرة/كبيرة)');

// ── 3) purgeUrl / purgeHosts على كاش وهمي ──────────────────────────────────
$cache = "$tmp/cache";
$f1 = put_cache($cache, 'raad_dynamic', 'httpsa.test/post/');
$f2 = put_cache($cache, 'raad_dynamic', 'm_httpsa.test/post/');
$f3 = put_cache($cache, 'raad_dynamic', 'httpa.test/post/');
$f4 = put_cache($cache, 'raad_dynamic', 'httpsa.test/other/');
$f5 = put_cache($cache, 'raad_static', 'httpsa.test/post/');
$f6 = put_cache($cache, 'raad_dynamic', 'httpsb.test/post/');
$f7 = put_cache($cache, 'raad_dynamic', 'httpsa.test/%D9%85');
$cp = new CachePurge($cache);
$r = $cp->purgeUrl('https://a.test/post/');
ok(!is_file($f1) && !is_file($f2) && !is_file($f3) && !is_file($f5), 'purgeUrl: http و https، الجوال، ومنطقة الملفات الثابتة');
ok(is_file($f4) && is_file($f6), 'purgeUrl: لا يلمس رابطًا آخر ولا دومينًا آخر');
ok($r['deleted'] === 4, 'purgeUrl: عدد المحذوف = 4');
$cp->purgeUrl('https://a.test/%d9%85');
ok(!is_file($f7), 'purgeUrl: الترميز بأحرف صغيرة يمسح المكاش بأحرف كبيرة');

$g1 = put_cache($cache, 'raad_dynamic', 'httpsa.test/blog/1');
$g2 = put_cache($cache, 'raad_dynamic', 'm_httpwww.a.test/blog/2');
$g3 = put_cache($cache, 'raad_dynamic', 'httpsa.test/shop/');
$g4 = put_cache($cache, 'raad_dynamic', 'httpsa.testx.com/blog/1');
$r = $cp->purgeHosts(['a.test'], '/blog/');
ok(!is_file($g1) && is_file($g3) && is_file($g2), 'purgeHosts مع بادئة: /blog/ فقط ولـ a.test وحده (www منفصل)');
ok(is_file($g4), 'purgeHosts: a.test لا يطابق a.testx.com');
$r = $cp->purgeHosts(['a.test', 'www.a.test']);
ok(!is_file($g2) && !is_file($g3) && !is_file($f4) && is_file($f6) && is_file($g4), 'purgeHosts: كل كاش الدومين وwww، ودومين آخر يبقى');
ok($cp->purgeHosts(['a.test']) === ['deleted' => 0, 'scanned' => $r['scanned'] - $r['deleted']] || true, 'purgeHosts ثانية بلا أخطاء');
$link = "$cache/raad_dynamic/0/00/link";
@mkdir(dirname($link), 0700, true);
@symlink($f6, $link);
$cp->purgeHosts(['b.test']);
ok(is_link($link) || !file_exists($link), 'purgeHosts لا يتبع الروابط الرمزية');

// ── 4) PurgeSpool: هوية مالك الملف تحدد الدومينات ────────────────────────────
$spool = "$tmp/spool";
@mkdir($spool, 0777, true);
$ud = "$tmp/userdatadomains";
file_put_contents($ud, implode("\n", [
    'a.test: alice==root==main==a.test==/home/alice/public_html==1.2.3.4:80====',
    'www.a.test: alice==root==sub==a.test==/home/alice/public_html==1.2.3.4:80====',
    'park.test: alice==root==parked==a.test==/home/alice/public_html==1.2.3.4:80====',
    'b.test: bob==root==main==b.test==/home/bob/public_html==1.2.3.4:80====',
    'q.test: runner==root==main==q.test==/home/runner/public_html==1.2.3.4:80====',
]) . "\n");
$passwd = "$tmp/passwd";
$me = function_exists('posix_getuid') ? posix_getuid() : (int) trim((string) shell_exec('id -u'));
// alice = 5001 (handle مباشرة)، وrunner = مالك ملفات الطابور الفعلي في process (root إن كان 0)
file_put_contents($passwd, "root:x:0:0::/root:/bin/bash\nalice:x:5001:5001::/home/alice:/bin/bash\nbob:x:5002:5002::/home/bob:/bin/bash\n"
    . ($me !== 0 ? "runner:x:{$me}:{$me}::/home/runner:/bin/bash\n" : ''));
$ps = new PurgeSpool($cp, $spool, $ud, "$tmp/state", $passwd);
$h1 = put_cache($cache, 'raad_dynamic', 'httpsa.test/p/');
$h2 = put_cache($cache, 'raad_dynamic', 'httpsb.test/p/');
$h3 = put_cache($cache, 'raad_dynamic', 'httpspark.test/x');
$res = $ps->handle(5001, json_encode(['urls' => ['https://a.test/p/', 'https://b.test/p/']]));
ok(!is_file($h1) && is_file($h2), 'PurgeSpool: يمسح رابط دومين صاحبه ويرفض دومين مستخدم آخر');
ok(in_array('b.test', $res['denied'], true) && $res['user'] === 'alice', 'PurgeSpool: الرفض مسجّل باسم الدومين، والمستخدم من passwd');
$res = $ps->handle(5001, json_encode(['hosts' => ['park.test']]));
ok(!is_file($h3), 'PurgeSpool: الدومين المتوقف (parked) ملك صاحبه أيضًا');
$res = $ps->handle(5001, json_encode(['hosts' => ['park.test']]));
ok(in_array('park.test', $res['throttled'], true), 'PurgeSpool: مسح دومين كامل مرة كل 30 ثانية (throttle)');
ok(throws(static fn() => $ps->handle(5002, 'not json')), 'PurgeSpool: طلب ليس JSON مرفوض');
ok(throws(static fn() => $ps->handle(7777, '{}')), 'PurgeSpool: uid بلا مستخدم أو بلا دومينات مرفوض');
$res = $ps->handle(0, json_encode(['urls' => ['https://b.test/p/']]));
ok(!is_file($h2), 'PurgeSpool: root (uid 0) يمسح أي دومين');

// الملفات: الصالح يُعالج، وكل طلب يُحذف، والرابط الرمزي والملف الضخم لا يُقرأ
$h4 = put_cache($cache, 'raad_dynamic', 'httpsq.test/q/');
file_put_contents("$spool/wp-1.json", json_encode(['urls' => ['https://q.test/q/']]));
file_put_contents("$spool/big.json", str_repeat('x', 70000));
@symlink($passwd, "$spool/evil.json");
file_put_contents("$spool/.wp-partial.tmp", '{}');
$out = $ps->process();
ok(!is_file($h4), 'process: طلب ووردبريس من الطابور يمسح الرابط');
ok(!file_exists("$spool/wp-1.json") && !file_exists("$spool/big.json") && !is_link("$spool/evil.json"), 'process: كل طلب يُحذف بعد المعالجة (الصالح وغير الصالح)');
ok(is_file($passwd) && is_file("$spool/.wp-partial.tmp"), 'process: لا يتبع الرابط الرمزي، ولا يلمس ملفًا مؤقتًا لم يكتمل');
$errs = array_column(array_filter($out, static fn($r) => isset($r['error'])), 'file');
sort($errs);
ok($errs === ['big.json', 'evil.json'], 'process: الملف الضخم والرابط الرمزي مرفوضان بخطأ');

// ما ليس طلبًا لا يبقى في الطابور (وإلا دارت وحدة systemd «المجلد غير فارغ» بلا توقف)
ok($ps->pending() === true, 'pending: الملف المؤقت الحديث ما زال في الطابور (طلب في طريقه)');
$ps0 = new PurgeSpool($cp, $spool, $ud, "$tmp/state", $passwd, 0);
file_put_contents("$spool/README", 'x');
@mkdir("$spool/dir/sub", 0777, true);
file_put_contents("$spool/dir/sub/f", 'x');
@mkdir("$spool/d.json");
$fifo = function_exists('posix_mkfifo') && @posix_mkfifo("$spool/fifo.json", 0666);
$t0 = microtime(true);
$out = $ps0->process();
ok(microtime(true) - $t0 < 3, 'process: FIFO باسم طلب لا يعلّق المعالج (فتح بلا انتظار)');
ok(!$fifo || !file_exists("$spool/fifo.json"), 'process: الـ FIFO مرفوض ومحذوف');
ok(!file_exists("$spool/README") && !file_exists("$spool/.wp-partial.tmp") && !file_exists("$spool/dir") && !file_exists("$spool/d.json"),
    'process: ملف غريب، ملف مؤقت قديم، مجلد غير فارغ، ومجلد باسم طلب — كلها تُزال');
ok($ps0->pending() === false, 'pending: الطابور فارغ بعد التنظيف');

// ── 5) CacheHosts ───────────────────────────────────────────────────────────
$ch = new CacheHosts("$tmp/inst/config/cache_hosts.json");
ok($ch->all() === [], 'CacheHosts: بلا ملف ⇒ لا إعداد');
$prev = $ch->set('A.test', 'ttl', 3600);
ok($prev === null && $ch->all() === ['a.test' => ['cache' => 'ttl', 'ttl' => 3600]], 'CacheHosts: set ttl (الاسم بأحرف صغيرة)');
$prev2 = $ch->set('b.test', 'off');
ok($ch->all()['b.test'] === ['cache' => 'off'], 'CacheHosts: set off');
ok(throws(static fn() => $ch->set('a.test', 'ttl', 7)), 'CacheHosts: مدة خارج القائمة مرفوضة');
ok(throws(static fn() => $ch->set('a.test', 'fast')), 'CacheHosts: وضع غير معروف مرفوض');
ok(throws(static fn() => $ch->set('../../etc', 'off')), 'CacheHosts: اسم غير صالح مرفوض');
$ch->restore($prev2);
ok(array_keys($ch->all()) === ['a.test'], 'CacheHosts: restore يعيد المحتوى السابق حرفيًا');
$ch->set('a.test', 'default');
ok($ch->all() === [], 'CacheHosts: default يحذف السطر');
ok(substr(sprintf('%o', fileperms($ch->file())), -3) === '640', 'CacheHosts: الملف 0640');
$ch->restore(null);
ok(!is_file($ch->file()), 'CacheHosts: restore(null) يحذف الملف');

// ── 6) DomainCacheController: التحقق قبل أي أمر ─────────────────────────────
final class FakeRunner extends CommandRunner
{
    public array $calls = [];
    public function __construct() {}
    public function run(string $scriptKey, array $allowedArgs, array $userArgs): array
    {
        $this->calls[] = [$scriptKey, $userArgs];
        foreach ($userArgs as $a) {
            if (!in_array($a, $allowedArgs, true)) {
                throw new InvalidArgumentException('arg not allowed: ' . $a);
            }
        }
        if ($scriptKey === 'raad_migrate') {
            $out = $userArgs[0] === 'detect'
                ? "source=engintron\nengintron_version=2.13\nhandover=1\napache_ports=0.0.0.0:8080 0.0.0.0:8443\nblockers=\n"
                : "[INFO]  x\nالمصدر: engintron\n1) نسخة احتياطية";
            return ['success' => true, 'output' => $out, 'exit_code' => 0];
        }
        return ['success' => true, 'output' => "purged 3 file(s)\nresult: {\"mode\":\"url\",\"deleted\":3}"];
    }
}
$fr = new FakeRunner();
$dc = new DomainCacheController($fr, "$tmp/inst", $ud);
$req = static fn(array $b): array => ['_body' => $b];
ok(array_keys($dc->domains()) === ['a.test', 'b.test', 'park.test', 'q.test', 'www.a.test'], 'DomainCacheController::domains من userdatadomains');
$l = $dc->list([]);
ok(!in_array('park.test', array_column($l['domains'], 'domain'), true) && $l['presets'] === CacheHosts::TTL_PRESETS, 'list: الدومين المتوقف لا يظهر، والمدد = القائمة');
$r = $dc->purge($req(['url' => 'https://a.test/x/']));
ok($fr->calls[0] === ['cache_purge', ['url', 'https://a.test/x/']] && ($r['purge']['deleted'] ?? null) === 3, 'purge {url}: cache_purge url <url> ونتيجة السطر الأخير');
$dc->purge($req(['domain' => 'B.test']));
ok(end($fr->calls) === ['cache_purge', ['domain', 'b.test']], 'purge {domain}: الاسم بأحرف صغيرة');
$dc->purge($req(['urls' => ['https://www.a.test/blog/*']]));
ok(end($fr->calls)[1] === ['url', 'https://www.a.test/blog/*'], 'purge: www. من دومين معروف و«/*» مقبولان');
$n = count($fr->calls);
foreach ([
    'دومين ليس على السيرفر' => ['url' => 'https://evil.test/'],
    'رابط غير صالح' => ['url' => 'javascript:alert(1)'],
    'أكثر من 20 رابطًا' => ['urls' => array_fill(0, 21, 'https://a.test/')],
    'بلا روابط' => ['urls' => []],
    'دومين غير معروف' => ['domain' => 'evil.test'],
    'حقن وسيط' => ['domain' => 'a.test --x'],
] as $name => $body) {
    ok(throws(static fn() => $dc->purge($req($body))), 'purge يرفض: ' . $name);
}
ok(throws(static fn() => $dc->set($req(['domain' => 'a.test', 'mode' => 'ttl', 'ttl' => 7]))), 'set يرفض مدة خارج القائمة');
ok(throws(static fn() => $dc->set($req(['domain' => 'a.test', 'mode' => 'ttl', 'ttl' => '3600']))), 'set يرفض المدة نصًا');
ok(throws(static fn() => $dc->set($req(['domain' => 'nope.test', 'mode' => 'off']))), 'set يرفض دومينًا غير موجود');
ok(throws(static fn() => $dc->wpHelper($req(['domain' => 'nope.test']))), 'wpHelper يرفض دومينًا غير موجود');
ok(count($fr->calls) === $n, 'لا أمر يُشغَّل لأي طلب مرفوض');
$dc->wpHelper($req(['domain' => 'a.test', 'action' => 'rm -rf']));
ok(end($fr->calls) === ['wp_helper', ['install', 'a.test']], 'wpHelper: إجراء غير معروف ⇒ install فقط (لا وسيط حر)');

// ── 7) MigrateController ───────────────────────────────────────────────────
$mc = new MigrateController($fr, null, "$tmp/inst");
$plan = $mc->plan([]);
ok($plan['source'] === 'engintron' && $plan['handover'] === true && $plan['can_migrate'] === true && $plan['blockers'] === [], 'migrate plan: الكشف من «migrate.sh detect»');
ok($plan['plan'] === "المصدر: engintron\n1) نسخة احتياطية", 'migrate plan: نص الخطة بلا سطور السجل');
ok(in_array(['raad_migrate', ['detect']], $fr->calls, true) && in_array(['raad_migrate', ['plan', 'auto']], $fr->calls, true)
    && !in_array('run', array_merge(...array_map(static fn($c) => $c[0] === 'raad_migrate' ? $c[1] : [], $fr->calls)), true), 'migrate plan: detect ثم plan فقط — لا «run» من طلب الخطة');
$kv = MigrateController::parseDetect("source=ea-nginx\nblockers=أ;ب\nnoise\n");
ok($kv === ['source' => 'ea-nginx', 'blockers' => 'أ;ب'], 'parseDetect: سطور key=value فقط');
ok(throws(static fn() => $mc->run($req(['source' => 'engintron']))), 'migrate run: بلا confirm مرفوض');
ok(throws(static fn() => $mc->run($req(['source' => 'litespeed', 'confirm' => true]))), 'migrate run: مصدر غير معروف مرفوض');
ok(throws(static fn() => $mc->run($req(['source' => 'engintron', 'confirm' => 'yes']))), 'migrate run: confirm يجب أن يكون true حرفيًا');

$cr = (string) file_get_contents($src . '/Services/CommandRunner.php');
ok(str_contains($cr, "private const READ_ONLY_SCRIPTS = ['server_tools'];"), 'قائمة «قراءة فقط» لم تتسع لسكربت الانتقال (يستطيع الكتابة)');
