<?php
/**
 * tests/php/maintenance_test.php — تبويب «الصيانة» على جذر وهمي: سجلات الوصول، SSL، طابور
 * Exim، تقدير تنظيف القرص، sysctl، قواعد Nginx الخاصة، والمتحكم.
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
 * الوسيط الأول (اختياري): جذر وهمي جاهز لتقدير القرص يبنيه test_modules.sh (لمقارنة التطابق).
 */
declare(strict_types=1);

$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Controllers\MaintenanceController as MC;
use Raad\Services\AccessLogAnalyzer as AL;
use Raad\Services\DiskReport;
use Raad\Services\MailQueue;
use Raad\Services\NginxCustom;
use Raad\Services\SslInventory;
use Raad\Services\SysctlProfile;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }
function throws(callable $f, string $cls, int $status = 0): bool
{
    try { $f(); } catch (Throwable $e) {
        return $e instanceof $cls && ($status === 0 || ($e instanceof Raad\ApiException && $e->status() === $status));
    }
    return false;
}

// مسار القرص فقط: يُستدعى من test_modules.sh بجذر جاهز ويطبع files bytes لكل هدف
if (($argv[1] ?? '') === '--disk') {
    $d = new DiskReport($argv[2], (int) $argv[3], $argv[4], static fn () => null);
    foreach (['rotated_logs', 'tmp', 'core_dumps', 'raad_snapshots'] as $t) {
        $e = $d->estimate($t);
        echo "{$t} {$e['files']}\n";
    }
    exit(0);
}

$T = sys_get_temp_dir() . '/raad-maint-' . getmypid();
@mkdir($T, 0777, true);
$NOW = strtotime('2026-12-10 12:00:00 UTC');

// ══ سجلات الوصول ══
@mkdir("$T/var/log/nginx", 0777, true);
@mkdir("$T/etc/apache2/logs/domlogs", 0777, true);
$ng = [];
for ($i = 0; $i < 30; $i++) {
    $ng[] = '1.1.1.1 - [10/Dec/2026:10:00:0' . ($i % 10) . ' +0000] "POST https://shop.com/wp-login.php HTTP/1.1" 200 512 "-" "Mozilla/5.0" cache=- rt=0.300';
}
for ($i = 0; $i < 6; $i++) {
    $ng[] = '2.2.2.2 - [10/Dec/2026:10:01:00 +0000] "GET https://blog.com/.env HTTP/1.1" 404 0 "-" "curl/8.0" cache=- rt=0.001';
}
for ($i = 0; $i < 10; $i++) {
    $ng[] = '3.3.3.3 - [10/Dec/2026:10:02:00 +0000] "GET https://shop.com/?p=' . $i . ' HTTP/2.0" 200 9000 "-" "Mozilla/5.0 (compatible; GPTBot/1.0)" cache=HIT rt=0.002';
}
$ng[] = '4.4.4.4 - [10/Dec/2026:10:03:00 +0000] "GET https://shop.com/checkout HTTP/2.0" 502 0 "-" "Mozilla/5.0 (compatible; Googlebot/2.1)" cache=MISS rt=5.000';
$ng[] = 'garbage line';
file_put_contents("$T/var/log/nginx/access.log", implode("\n", $ng) . "\n");
file_put_contents("$T/etc/apache2/logs/domlogs/shop.com-ssl_log",
    '5.5.5.5 - - [10/Dec/2026:10:00:00 +0000] "GET /index.php HTTP/1.1" 200 100 "-" "Mozilla/5.0"' . "\n");
touch("$T/etc/apache2/logs/domlogs/shop.com-bytes_log");
touch("$T/etc/apache2/logs/domlogs/ftp.shop.com-ftp_log");

$al = new AL($T);
$ids = array_column($al->sources(), 'id');
ok($ids === ['nginx', 'dom:shop.com-ssl_log'], 'مصادر السجل: nginx + domlog، بلا bytes_log ولا ftp');
ok($al->pathFor('dom:../../etc/shadow') === null && $al->pathFor('/etc/passwd') === null, 'لا مسار من المستخدم: معرّف مجهول ⇒ null');
ok(throws(fn () => $al->analyze('dom:x/../y'), InvalidArgumentException::class), 'تحليل مصدر غير معروف ⇒ رفض');
$r = $al->analyze('nginx');
ok($r['requests'] === 47 && $r['unparsed'] === 1, 'nginx: 47 طلباً وسطر تالف واحد');
ok($r['top_ips'][0] === ['name' => '1.1.1.1', 'count' => 30] && $r['top_hosts'][0]['name'] === 'shop.com', 'أكثر IP وأكثر دومين');
ok($r['top_404'][0]['name'] === 'blog.com/.env' && $r['top_5xx'][0]['name'] === 'shop.com/checkout [502]', 'أكثر 404 و5xx مع الدومين');
ok($r['bots']['ai'] === 10 && $r['bots']['script'] === 6 && $r['bots']['search'] === 1, 'أصناف البوتات: ذكاء اصطناعي، سكربت، محرك بحث');
$sus = array_column($r['suspicious'], null, 'ip');
ok(($sus['1.1.1.1']['wp_login'] ?? 0) === 30 && ($sus['2.2.2.2']['probe'] ?? 0) === 6 && !isset($sus['3.3.3.3']), 'IPs مشبوهة: تخمين wp-login ومسح .env، والزاحف العادي ليس مشبوهاً');
ok($r['cache_hit_pct'] === 90.9 && $r['slowest'][0]['name'] === 'shop.com/wp-login.php', 'نسبة الكاش (10 من 11) وأبطأ رابط (3+ طلبات)');
$a = $al->analyze('dom:shop.com-ssl_log');
ok($a['requests'] === 1 && $a['top_paths'][0]['name'] === '/index.php' && $a['cache_hit_pct'] === null, 'Apache combined: بلا دومين وبلا كاش');
ok(AL::parseLine('1.2.3.4 - - [x] "GET /a?b=1 HTTP/1.1" 304 - "r" "ua \"q\""')['bytes'] === 0, 'parseLine: bytes «-» وعلامات اقتباس مهرّبة');

// ══ SSL ══
$caKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$caCrt = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test CA', 'organizationName' => 'Raad Test CA'], $caKey), null, $caKey, 365);
$mk = static function (array $sans, string $cn, int $days, bool $self = false) use ($T, $caKey, $caCrt): string {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $cfg = "$T/ossl.cnf";
    file_put_contents($cfg, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=" . implode(',', array_map(fn ($s) => "DNS:$s", $sans)) . "\n");
    $csr = openssl_csr_new(['commonName' => $cn], $key, ['config' => $cfg, 'req_extensions' => 'ext', 'digest_alg' => 'sha256']);
    $crt = openssl_csr_sign($csr, $self ? null : $caCrt, $self ? $key : $caKey, $days, ['config' => $cfg, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256']);
    openssl_x509_export($crt, $pem);
    openssl_pkey_export($key, $kp);
    return $pem . $kp;   // combined: الشهادة + المفتاح
};
$tls = "$T/var/cpanel/ssl/apache_tls";
foreach (['ok.com' => [['ok.com', 'www.ok.com'], 90, true], 'soon.com' => [['soon.com'], 5, false], 'warn.com' => [['warn.com'], 15, false],
          'wild.example.com' => [['*.example.com'], 60, false], 'wrong.com' => [['other.com'], 60, false],
          'good.com' => [['good.com'], 80, false]] as $d => [$sans, $days, $self]) {
    @mkdir("$tls/$d", 0777, true);
    file_put_contents("$tls/$d/combined", $mk($sans, $sans[0], $days, $self));
}
@mkdir("$T/etc", 0777, true);
file_put_contents("$T/etc/userdatadomains", implode("\n", [
    'ok.com: okuser==root==main==ok.com==/home/ok/public_html==1.2.3.4:80====',
    'nossl.com: nouser==root==addon==ok.com==/home/ok/nossl==1.2.3.4:80====',
    'sub.example.com: nouser==root==sub==ok.com==/home/ok/sub==1.2.3.4:80====',
    'parked.com: okuser==root==parked==ok.com==/home/ok/public_html==1.2.3.4:80====',
]) . "\n");
$inv = (new SslInventory($T, time()))->inventory();
$by = array_column($inv['certificates'], null, 'domain');
ok($by['ok.com']['status'] === 'self_signed' && $by['ok.com']['names_count'] === 2, 'شهادة موقّعة ذاتياً تُكشف، وأسماء SAN تُقرأ');
ok($by['soon.com']['status'] === 'critical' && $by['warn.com']['status'] === 'warning', 'أقل من 7 أيام ⇒ حرج، أقل من 20 ⇒ تحذير');
ok($by['good.com']['status'] === 'ok' && $by['good.com']['issuer'] === 'Raad Test CA' && $inv['counts']['ok'] === 2, 'شهادة سليمة من جهة إصدار: ok مع اسم الجهة');
ok($by['wrong.com']['status'] === 'mismatch' && $by['wild.example.com']['covers'] === true, 'شهادة لا تغطي الدومين ⇒ mismatch، والنجمة تغطي');
ok(array_column($inv['unsecured'], 'domain') === ['nossl.com'], 'بلا SSL: الإضافي فقط (sub مغطى بالنجمة، parked يُتجاهل)');
ok($inv['certificates'][0]['domain'] === 'soon.com', 'الترتيب: الحرج أولاً');
$later = (new SslInventory($T, time() + 100 * 86400))->inventory();
ok(array_column($later['certificates'], null, 'domain')['ok.com']['status'] === 'expired', 'بعد 100 يوم ⇒ منتهية');
ok(!str_contains(json_encode($inv), 'PRIVATE KEY'), 'المفتاح الخاص لا يظهر في النتيجة أبداً');

// ══ Exim ══
$bp = [
    ' 25m  2.9K 1rABCD-000123-AB <spam@hacked.com>', '          a@gmail.com', '          b@yahoo.com', '',
    ' 26m  2.9K 1rABCD-000124-AB <spam@hacked.com>', '          c@gmail.com', '',
    '  4d  1.2K 1rABCE-000125-CD <> *** frozen ***', '          bounce@nowhere.net', '',
    '  2h  800 1rABCF-000126-EF <info@shop.com>', '        D d@hotmail.com', '          e@gmail.com', '',
];
$mq = new MailQueue(static fn (array $argv) => $argv[1] === '-bpc' ? [0, ['4']] : [0, $bp]);
$s = $mq->summary();
ok($s['total'] === 4 && $s['parsed'] === 4 && $s['frozen'] === 1 && $s['bounces'] === 1, 'Exim: العدد والمجمّد والارتداد');
ok($s['top_senders'][0] === ['name' => 'spam@hacked.com', 'count' => 2, 'removable' => true], 'أكثر مرسل (سبام) أولاً وقابل للحذف');
ok($s['rcpt_domains'][0]['name'] === 'gmail.com' && $s['oldest_s'] === 4 * 86400 && $s['oldest'][0]['sender'] === '<>', 'نطاقات المستلمين وأقدم رسالة');
ok((new MailQueue(static fn () => null))->summary()['available'] === false, 'بلا Exim ⇒ غير متاح بلا استثناء');
ok(MC::mailSender('SPAM@hacked.com', $s) === 'spam@hacked.com', 'rm_sender: مرسل من القائمة يُقبل (بأحرف صغيرة)');
ok(throws(fn () => MC::mailSender('other@x.com', $s), Raad\ApiException::class, 409), 'rm_sender: مرسل ليس في القائمة ⇒ 409');
ok(throws(fn () => MC::mailSender("a@b.com'; rm -rf /", $s), InvalidArgumentException::class), 'rm_sender: حقن ⇒ رفض');

// ══ sysctl ══
$p = "$T/proc/sys";
$w = static function (string $k, string $v) use ($p): void {
    $f = $p . '/' . str_replace('.', '/', $k);
    @mkdir(dirname($f), 0777, true);
    file_put_contents($f, $v . "\n");
};
foreach (['net.core.somaxconn' => '128', 'net.ipv4.tcp_max_syn_backlog' => '16384', 'net.core.netdev_max_backlog' => '1000',
          'net.ipv4.tcp_fin_timeout' => '60', 'net.ipv4.tcp_tw_reuse' => '2', 'net.ipv4.ip_local_port_range' => "32768\t60999",
          'net.ipv4.tcp_slow_start_after_idle' => '1', 'net.ipv4.tcp_syncookies' => '1', 'net.ipv4.tcp_mtu_probing' => '0',
          'net.core.default_qdisc' => 'fq_codel', 'net.ipv4.tcp_congestion_control' => 'cubic',
          'net.ipv4.tcp_available_congestion_control' => 'reno cubic', 'vm.swappiness' => '5', 'fs.file-max' => '9223372036854775807',
          'fs.inotify.max_user_watches' => '8192'] as $k => $v) {
    $w($k, $v);
}
$st = (new SysctlProfile($T))->status();
$ch = $st['changes'];
ok(($ch['net.core.somaxconn'] ?? null) === '4096' && !isset($ch['net.ipv4.tcp_max_syn_backlog']), 'min: يرفع 128 ⇒ 4096، ولا يخفض 16384');
ok(!isset($ch['vm.swappiness']) && ($ch['net.ipv4.tcp_fin_timeout'] ?? null) === '15', 'max: لا يرفع swappiness 5، ويخفض fin_timeout 60 ⇒ 15');
ok(($ch['net.ipv4.ip_local_port_range'] ?? null) === '10240 65535', 'range: يوسّع نطاق المنافذ');
ok(!isset($ch['net.ipv4.tcp_congestion_control']) && !isset($ch['net.core.default_qdisc']) && $st['bbr'] === false, 'BBR غير متاح في النواة ⇒ لا يُقترح');
ok(!isset($ch['fs.file-max']) && !isset($ch['net.ipv4.tcp_syncookies']), 'قيم مضبوطة أصلاً لا تُلمس');
$w('net.ipv4.tcp_available_congestion_control', 'reno cubic bbr');
ok((new SysctlProfile($T))->status()['changes']['net.ipv4.tcp_congestion_control'] === 'bbr', 'BBR متاح ⇒ يُقترح مع fq');
ok(SysctlProfile::args(['vm.swappiness' => '10']) === ['apply', 'vm.swappiness=10'] && throws(fn () => SysctlProfile::args(['kernel.panic' => '1']), InvalidArgumentException::class), 'args: من القائمة فقط');

// ══ قواعد Nginx الخاصة ══
@mkdir("$T/etc/nginx/raad", 0777, true);
file_put_contents("$T/etc/nginx/raad/custom_rules.conf", "# rules\n");
$nc = new NginxCustom($T, "$T/staging");
ok($nc->get('custom_rules')['content'] === "# rules\n" && $nc->get('custom_http')['exists'] === false, 'قراءة الملفين المسموحين');
ok(throws(fn () => NginxCustom::validKey('../../etc/passwd'), InvalidArgumentException::class) && throws(fn () => $nc->get('nginx.conf'), InvalidArgumentException::class), 'أي ملف آخر ⇒ رفض');
$f = $nc->stage('custom_http', "map \$a \$b {}\r\n");
ok(file_get_contents($f) === "map \$a \$b {}\n" && (fileperms($f) & 0777) === 0600 && (fileperms("$T/staging") & 0777) === 0700, 'الملف المرحلي: CRLF ⇒ LF، سطر أخير، 0600 داخل مجلد 0700');
ok(throws(fn () => $nc->stage('custom_rules', str_repeat('x', 262145)), InvalidArgumentException::class) && throws(fn () => $nc->stage('custom_rules', "a\0b"), InvalidArgumentException::class), 'حجم أكبر من 256 KB أو NUL ⇒ رفض');

// ══ مصادر السجلات: ملفات cPanel ليست سجلات دومين (ظهرت على سيرفر حقيقي) ══
ok(!AL::validDomlog('ftpxferlog.offsetftpsep') && !AL::validDomlog('proxy-subdomains-vhost.localhost') && !AL::validDomlog('example.com-bytes_log')
    && AL::validDomlog('example.com') && AL::validDomlog('example.com-ssl_log') && AL::validDomlog('offsets-shop.com'), 'domlogs: يُستبعد ftpxferlog وproxy-subdomains-vhost وbytes_log، وتبقى الدومينات');

// ══ القرص: التقدير الأساسي بلا جذر خارجي ══
$e = (new DiskReport($T, $NOW, "$T/snap", static fn (array $a) => $a[0] === '/usr/bin/journalctl' ? "Archived and active journals take up 1.2G in the file system.\n" : null))->estimate('journal');
ok($e['bytes'] === (int) (1.2 * 1073741824) - DiskReport::JOURNAL_KEEP, 'journal: الاستهلاك ناقص 200 MB المحفوظة');
ok(throws(fn () => (new DiskReport($T))->estimate('home'), InvalidArgumentException::class), 'هدف تنظيف غير معروف ⇒ رفض');

exec('rm -rf ' . escapeshellarg($T));
