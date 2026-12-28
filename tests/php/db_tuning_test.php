<?php
/**
 * tests/php/db_tuning_test.php — أساس ضبط قاعدة البيانات: من يسود من ملفات my.cnf، وميزانية الذاكرة مع
 * mod_fcgid، وقاعدة الـ buffer pool، وما يُطبَّق حيّاً بحسب الإصدار، والأدوار في فحص كلمات السر.
 * خادم وهمي (منفّذ SQL محقون) وجذر fixture. يطبع «PASS/FAIL <الاسم>» — يقرؤه tests/test_modules.sh.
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
use Raad\Services\DbTuning;

function ok(bool $cond, string $name): void
{
    echo ($cond ? 'PASS ' : 'FAIL ') . $name . "\n";
}

$root = sys_get_temp_dir() . '/raad-dbtune-' . getmypid();
function put(string $path, string $text): void
{
    global $root;
    @mkdir(dirname($root . $path), 0777, true);
    file_put_contents($root . $path, $text);
}
function proc(int $pid, string $cmd, int $rssKb, ?int $anonKb = null): void
{
    put("/proc/{$pid}/cmdline", str_replace(' ', "\0", $cmd) . "\0");
    put("/proc/{$pid}/status", "Name:\tx\nVmRSS:\t{$rssKb} kB\n" . ($anonKb === null ? '' : "RssAnon:\t{$anonKb} kB\n"));
}

/** @param array<string, mixed> $o */
function run(array $o = []): array
{
    global $root;
    $vars = ($o['vars'] ?? []) + ['innodb_buffer_pool_size' => '114294784', 'key_buffer_size' => '134217728',
        'max_connections' => '151', 'sort_buffer_size' => '2097152', 'innodb_page_size' => '16384', 'hostname' => 'srv'];
    $status = ($o['status'] ?? []) + ['uptime' => '421200', 'innodb_buffer_pool_read_requests' => '9169446144',
        'innodb_buffer_pool_reads' => '5241428', 'innodb_buffer_pool_pages_total' => '6906',
        'innodb_buffer_pool_pages_data' => '6121', 'innodb_buffer_pool_pages_free' => '785', 'max_used_connections' => '119'];
    $sql = static function (string $q) use ($vars, $status, $o): ?array {
        $pairs = static fn (array $a) => array_map(static fn ($k, $v) => [$k, $v], array_keys($a), array_values($a));
        return match (true) {
            $q === 'SELECT VERSION()' => [[$o['version'] ?? '10.11.20-MariaDB']],
            str_starts_with($q, 'SHOW GLOBAL VARIABLES') => $pairs($vars),
            str_starts_with($q, 'SHOW GLOBAL STATUS') => $pairs($status),
            str_contains($q, 'is_role FROM mysql.user') => ($o['mysql8'] ?? false) ? null : ($o['users'] ?? []),
            str_contains($q, 'account_locked FROM mysql.user') => $o['users'] ?? [],
            str_starts_with($q, 'SELECT COUNT(*) FROM information_schema.TABLES') => [['100']],
            str_contains($q, 'GROUP BY ENGINE') => [['InnoDB', '100', (string) ($o['data'] ?? 3124232192)]],
            default => [],
        };
    };
    return (new DbDiagnostics(['sql' => $sql, 'root' => $root, 'php_cache_file' => null,
                               'service_active' => static fn () => false]))->collect();
}
function rec(array $r, string $id): ?array
{
    foreach ($r['recommendations'] as $x) {
        if ($x['id'] === $id) {
            return $x;
        }
    }
    return null;
}

// ── 1) من يسود: ترتيب cPanel (!includedir ثم [mysqld]) ──
$cpanel = "[client-server]\n!includedir /etc/my.cnf.d\n\n[mysqld]\ninnodb_buffer_pool_size=114294784\n";
put('/etc/my.cnf', $cpanel);
put('/etc/my.cnf.d/zz-raad-mysql.cnf', "[mysqld]\ninnodb_buffer_pool_size = 1073741824\nkey_buffer_size = 8388608\n");
$s = run()['settings'];
ok($s['innodb_buffer_pool_size']['file'] === '/etc/my.cnf' && $s['innodb_buffer_pool_size']['source'] === 'file',
    'ترتيب cPanel: قيمة my.cnf بعد !includedir تسود، فلا يُنسب المفتاح إلى رعد');
ok($s['key_buffer_size']['source'] === 'raad', 'ترتيب cPanel: مفتاح لا يكرره my.cnf يبقى من رعد');
put('/etc/my.cnf', $cpanel . "\n!include /etc/my.cnf.d/zz-raad-mysql.cnf\n");
$r = run();
ok($r['settings']['innodb_buffer_pool_size']['source'] === 'raad' && $r['settings']['innodb_buffer_pool_size']['file_value'] === '1073741824',
    '!include في آخر my.cnf: ملف رعد يُقرأ ثانية ويسود');
ok(count(array_filter($r['config_files'], static fn ($f) => $f['is_raad'])) === 1, 'ملف قُرئ مرتين يظهر مرة واحدة في القائمة');
put('/etc/my.cnf.d/loop.cnf', "!include /etc/my.cnf\n[mysqld]\nmax_connections=99\n");
ok(is_array(run()['settings']), 'ملفات تُضمّن بعضها لا تُدخل الفحص في حلقة');
unlink($root . '/etc/my.cnf.d/loop.cnf');

// ── 2) الميزانية: mod_fcgid وبقية الخدمات ──
put('/proc/meminfo', "MemTotal: 7668736 kB\nMemAvailable: 5819392 kB\n");
put('/etc/cpanel/ea4/php.conf', "---\ndefault: ea-php83\nea-php83: fcgi\n");
put('/etc/userdatadomains', "a.test: usera==root==main==a.test==/home/usera/public_html==192.0.2.1:80====0==ea-php83\n"
    . "b.test: userb==root==main==b.test==/home/userb/public_html==192.0.2.1:80====0==\n");
put('/etc/apache2/conf/httpd.conf', "ServerLimit 256\nMaxRequestWorkers 120\n");
put('/etc/apache2/conf.d/includes/pre_main_global.conf', "<IfModule fcgid_module>\n    FcgidMaxProcesses 32\n    FcgidMaxProcessesPerClass 20\n</IfModule>\n");
proc(100, '/opt/cpanel/ea-php83/root/usr/bin/php-cgi', 51200, 13000);
proc(101, '/usr/local/cpanel/3rdparty/bin/php-cgi', 40960, 10240);
proc(102, '/usr/bin/valkey-server 127.0.0.1:6379', 61440, 51200);
$b = run()['budget'];
ok($b['php_fcgid_max'] === 32 && $b['php_worst_mb'] === 2048.0 && $b['php_source'] === 'fcgid_limit',
    'fcgid: أسوأ حالة = 32 عملية × 64MB، لا صفر');
ok($b['other_rss_mb'] === 60.0, 'بقية الخدمات تُحسب بذاكرتها الخاصة (Valkey وphp-cgi الداخلي لـ cPanel)');
ok(abs($b['committed_mb'] - ($b['php_worst_mb'] + $b['mysql_total_mb'] + $b['other_rss_mb'] + $b['os_reserve_mb'])) < 0.2,
    'الملتزَم يجمع PHP وMariaDB وبقية الخدمات والنظام');
put('/etc/apache2/conf.d/includes/pre_main_global.conf', "    FcgidMaxProcessesPerClass 5\n");
ok(run()['budget']['php_fcgid_max'] === 10, 'fcgid: حد الموقع الواحد × عدد المواقع إن كان أصغر');
unlink($root . '/etc/apache2/conf.d/includes/pre_main_global.conf');
$b = run()['budget'];
ok($b['php_fcgid_max'] === 20 && $b['php_source'] === 'fcgid_estimate', 'fcgid بلا أي حد: تقدير بعدد المواقع لا 1000 عملية');
unlink($root . '/proc/100/cmdline');
foreach (['a.test', 'b.test'] as $d) {
    put("/opt/cpanel/ea-php83/root/etc/php-fpm.d/{$d}.conf", "[x]\npm.max_children = 5\n");
}
$b = run()['budget'];
ok($b['php_fcgid_mb'] === 0.0 && $b['php_worst_mb'] === 640.0 && $b['php_source'] === 'pool_scan', 'كل المواقع على PHP-FPM: لا شيء يُحسب لـ fcgid');
foreach (['a.test', 'b.test'] as $d) {
    unlink("{$root}/opt/cpanel/ea-php83/root/etc/php-fpm.d/{$d}.conf");
}
put('/etc/apache2/conf.d/includes/pre_main_global.conf', "    FcgidMaxProcesses 32\n    FcgidMaxProcessesPerClass 20\n");

// ── 3) قاعدة الـ pool ──
$r = run();
$bp = rec($r, 'buffer_pool');
ok($bp['severity'] === 'warning' && isset($bp['suggest']['innodb_buffer_pool_size']),
    'إصابة 99.94% مع 45 ألف قراءة قرص/ساعة وpool يُعاد تدويره: ارفع');
$sug = DbDiagnostics::parseBytes($bp['suggest']['innodb_buffer_pool_size'] ?? '0');
$room = $r['budget']['free_mb'] * 1048576 / 2;
ok($sug > 114294784 + 67108864 && $sug <= 114294784 + $room, 'الاقتراح لا يتجاوز نصف المتبقي في الميزانية');
ok(str_contains($bp['detail'], 'فوراً بلا إعادة تشغيل'), 'MariaDB 10.11: النص لا يطلب إعادة تشغيل');
// الأرقام نفسها وثلث الـ pool فارغ: رُفع قبل أيام، والقراءات في العدّاد من حجمه القديم
$bp = rec(run(['vars' => ['innodb_buffer_pool_size' => '1677721600'], 'status' => ['innodb_buffer_pool_pages_total' => '101400', 'innodb_buffer_pool_pages_free' => '71935']]), 'buffer_pool');
ok($bp === null || $bp['suggest'] === [], 'pool فيه مساحة فارغة كبيرة: لا يُقترح رفعه من متوسط قديم');
$bp = rec(run(['status' => ['innodb_buffer_pool_reads' => '6000', 'innodb_buffer_pool_read_requests' => '20000000000']]), 'buffer_pool');
ok($bp['severity'] === 'ok' && $bp['suggest'] === [], 'إصابة 99.99997% وقراءات قليلة: لا ترفع (كما كان)');
ok(rec(run(['data' => 104857600]), 'buffer_pool') === null, 'pool أكبر من البيانات كلها: لا اقتراح ولا «لا ذاكرة متاحة»');
put('/proc/meminfo', "MemTotal: 2621440 kB\nMemAvailable: 1048576 kB\n");
$bp = rec(run(), 'buffer_pool');
ok($bp !== null && $bp['suggest'] === [], 'سيرفر 2.5GB مع 32 عملية fcgid: لا رفع بذاكرة غير موجودة');

// خطر الذاكرة: التخفيض مسموح ولو كان السيرفر مثقلاً، والزيادة لا
$d = run(['vars' => ['max_connections' => '400']]);
ok(DbTuning::risk($d, ['key_buffer_size' => '8388608'])['memory_ok'] === true, 'سيرفر مثقل: خفض key_buffer_size ليس خطراً');
ok(DbTuning::risk($d, ['innodb_buffer_pool_size' => '1073741824'])['memory_ok'] === false, 'سيرفر مثقل: رفع الـ pool يحتاج تأكيداً');
put('/proc/meminfo', "MemTotal: 7668736 kB\nMemAvailable: 5819392 kB\n");

// ── 4) حيّ أو ثابت بحسب الإصدار ──
$srv = static fn (string $f, int $a, int $b) => ['fork' => $f, 'version_major' => $a, 'version_minor' => $b];
ok(DbTuning::isDynamic('innodb_buffer_pool_size', $srv('mariadb', 10, 11)) && DbTuning::isDynamic('innodb_buffer_pool_size', $srv('mysql', 8, 0))
    && !DbTuning::isDynamic('innodb_buffer_pool_size', $srv('mariadb', 10, 1)), 'حجم الـ pool: حيّ من MariaDB 10.2 وMySQL 5.7');
ok(DbTuning::isDynamic('innodb_log_file_size', $srv('mariadb', 11, 4)) && !DbTuning::isDynamic('innodb_log_file_size', $srv('mariadb', 10, 6))
    && !DbTuning::isDynamic('innodb_log_file_size', $srv('mysql', 8, 0)), 'سجل InnoDB: حيّ من MariaDB 10.9 فقط');
ok(!DbTuning::isDynamic('innodb_buffer_pool_size') && !DbTuning::isDynamic('query_cache_type', $srv('mariadb', 11, 4)), 'إصدار مجهول أو مفتاح ثابت: يحتاج إعادة تشغيل');
$s = DbTuning::suggest(run());
ok(in_array('innodb_buffer_pool_size', $s['split']['dynamic'], true) && $s['limits']['innodb_buffer_pool_size']['dynamic'] === true
    && !isset($s['limits']['innodb_buffer_pool_size']['live_since']), 'الواجهة والمعالج يريان الـ pool حيّاً على 10.11');
$s = DbTuning::suggest(run(['version' => '10.1.48-MariaDB']));
ok(in_array('innodb_buffer_pool_size', $s['split']['static'], true), 'وثابتاً على 10.1');

// ── 5) الأدوار ليست حسابات بلا كلمة سر ──
$u = run(['users' => [['PUBLIC', '', '', '', '', 'Y'], ['wp', 'localhost', 'mysql_native_password', '', '', 'N']]])['audit']['users'];
ok($u['empty_password'] === ['wp@localhost'], 'MariaDB: الدور PUBLIC لا يُحسب، والحساب الحقيقي يُكشف');
$u = run(['version' => '8.0.46', 'mysql8' => true, 'users' => [['role1', '%', 'caching_sha2_password', '', '', 'Y'], ['wp', 'localhost', 'caching_sha2_password', '', '', 'N']]])['audit']['users'];
ok($u['empty_password'] === ['wp@localhost'] && $u['wildcard_hosts'] === 0, 'MySQL 8: الدور (حساب مقفل) لا يُحسب، والحساب الحقيقي يُكشف');

exec('rm -rf ' . escapeshellarg($root));
