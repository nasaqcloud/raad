<?php
/**
 * tests/php/db_first_setup_test.php — الإعداد الأول لقاعدة البيانات: ماذا يُقترح ومتى يُترك المفتاح كما هو.
 * يطبع «PASS/FAIL <الاسم>» — يقرؤه tests/test_modules.sh. الخوادم الحقيقية في tests/db_tune/run.sh.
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

const MB = 1048576;

function ok(bool $cond, string $name): void
{
    echo ($cond ? 'PASS ' : 'FAIL ') . $name . "\n";
}

/** تشخيص مصغّر بشكل ناتج DbDiagnostics::collect(): سيرفر cPanel جديد عليه بيانات 3GB */
function diag(array $o = []): array
{
    $set = static fn (string $v, string $src = 'default', ?string $file = null): array => [
        'value' => $v, 'bytes' => DbDiagnostics::parseBytes($v), 'source' => $src,
        'file' => $src === 'default' ? null : ($src === 'raad' ? DbDiagnostics::RAAD_CNF : '/etc/my.cnf'),
        'file_value' => $file ?? ($src === 'default' ? null : $v), 'pending' => false,
    ];
    $pool = $o['pool'] ?? ['114294784', 'file'];
    $free = $o['free'] ?? 3000;
    $global = 109 + 128;
    return [
        'server'   => ['running' => $o['running'] ?? true, 'fork' => $o['fork'] ?? 'mariadb', 'version_major' => $o['ver'][0] ?? 10, 'version_minor' => $o['ver'][1] ?? 11],
        'settings' => [
            'innodb_buffer_pool_size' => $set(...$pool),
            'key_buffer_size'         => $set(...($o['key'] ?? ['134217728'])),
            'slow_query_log'          => $set(...($o['slow'] ?? ['OFF'])),
            'long_query_time'         => $set(...($o['lqt'] ?? ['10.000000'])),
        ],
        'health'   => ['buffer_pool' => ['size_bytes' => (int) $pool[0]], 'connections' => ['max_connections' => 151]],
        'storage'  => ['engines' => $o['engines'] ?? [['engine' => 'InnoDB', 'bytes' => $o['data'] ?? 3000 * MB]]],
        'slowlog'  => ['enabled' => ($o['slow'][0] ?? 'OFF') === 'ON', 'long_query_time' => (float) ($o['lqt'][0] ?? 10), 'output' => $o['output'] ?? 'FILE'],
        'budget'   => ['mem_total_mb' => 7489, 'mem_available_mb' => $o['avail'] ?? 5600, 'free_mb' => $free, 'os_reserve_mb' => 512,
                       'php_worst_mb' => 7489 - 512 - $free - $global - 151 * 2, 'mysql_global_mb' => $global, 'mysql_per_conn_mb' => 2,
                       'mysql_global_parts' => ['innodb_buffer_pool_size' => (int) $pool[0], 'key_buffer_size' => 134217728]],
        'recommendations' => [],
    ];
}
function s(array $o = [], bool $rotate = true): array
{
    return DbFirstSetup::plan(diag($o), $rotate)['settings'];
}
function kept(array $o, string $key, bool $rotate = true): bool
{
    $p = DbFirstSetup::plan(diag($o), $rotate);
    return !isset($p['settings'][$key]) && in_array($key, array_column($p['kept'], 'key'), true);
}

$p = DbFirstSetup::plan(diag());
ok($p['status'] === 'ready' && array_keys($p['settings']) === ['innodb_buffer_pool_size', 'key_buffer_size', 'slow_query_log', 'long_query_time'],
    'سيرفر جديد: أربعة مفاتيح فقط، بلا max_connections وquery_cache وflush_log');
$h = array_column($p['items'], 'current_h', 'key');
ok($h['long_query_time'] === '10' && $h['slow_query_log'] === 'OFF', 'المدة الحالية تُعرض 10 لا 10.000000');
$pool = DbDiagnostics::parseBytes($p['settings']['innodb_buffer_pool_size'] ?? '0');
ok($pool > 114294784 && $pool <= 114294784 + 1500 * MB && $pool % (64 * MB) === 0, 'الـ pool: نصف المتبقي على الأكثر، بمضاعف 64MB');
ok($p['settings']['key_buffer_size'] === '8M' && $p['settings']['slow_query_log'] === 'ON' && $p['settings']['long_query_time'] === '2', 'بقية القيم كما في الخطة');
ok(DbDiagnostics::parseBytes(s(['data' => 500 * MB])['innodb_buffer_pool_size']) === 512 * MB, 'بيانات صغيرة: حجمها + 10% لا ما تسمح به الذاكرة');
ok(kept(['data' => 60 * MB], 'innodb_buffer_pool_size'), 'بيانات يسعها الحجم الحالي: لا رفع');
ok(kept(['engines' => []], 'innodb_buffer_pool_size') && kept(['engines' => []], 'key_buffer_size'), 'حجم البيانات غير معروف: لا تخمين');
ok(kept(['free' => 100], 'innodb_buffer_pool_size') && kept(['avail' => 80], 'innodb_buffer_pool_size'), 'لا ذاكرة: لا رفع');
ok(kept(['pool' => ['536870912', 'file']], 'innodb_buffer_pool_size'), 'pool ضبطه صاحب السيرفر فوق الافتراضي: لا يُمَس');
ok(kept(['pool' => ['134217728', 'file', '4G']], 'innodb_buffer_pool_size'), 'قيمة أكبر في الملف تنتظر إعادة تشغيل: هي اختيار صاحب السيرفر');
ok(kept(['pool' => ['134217728', 'raad']], 'innodb_buffer_pool_size'), 'pool ضبطه رعد من قبل: لا يُعاد اقتراحه');
ok(isset(s(['pool' => ['134217728']])['innodb_buffer_pool_size']), 'pool على الافتراضي بلا ملف: يُرفع');
ok(s(['fork' => 'mysql', 'ver' => [8, 0]])['innodb_buffer_pool_size'] === '1G', 'MySQL: تقريب إلى جيجابايت كاملة، فلا يرفعه الخادم فوق الميزانية بعد الإقلاع');
ok(s(['ver' => [10, 3]])['innodb_buffer_pool_size'] === '1G', 'MariaDB قبل 10.5: التقريب نفسه');
ok(kept(['key' => ['134217728', 'file']], 'key_buffer_size'), 'key_buffer من صاحب السيرفر: لا يُمَس');
ok(kept(['engines' => [['engine' => 'InnoDB', 'bytes' => 3000 * MB], ['engine' => 'MyISAM', 'bytes' => 1]]], 'key_buffer_size'), 'توجد جداول MyISAM: key_buffer يبقى');
ok(!isset(s(['key' => ['8388608']])['key_buffer_size']), 'key_buffer صغير أصلاً: لا اقتراح');
ok(kept(['slow' => ['OFF', 'file']], 'slow_query_log'), 'سجل أطفأه صاحب السيرفر: يبقى مطفأ');
ok(!isset(s(['slow' => ['ON', 'file']])['slow_query_log']) && !isset(s(['slow' => ['ON', 'file']])['long_query_time']), 'سجل يعمل: لا تغيير فيه ولا في مدته');
$q = s(['lqt' => ['1', 'file']]);
ok(($q['slow_query_log'] ?? '') === 'ON' && !isset($q['long_query_time']), 'long_query_time من صاحب السيرفر يبقى مع تشغيل السجل');
ok(kept([], 'slow_query_log', false) && !isset(s([], false)['long_query_time']), 'بلا logrotate: لا نشغّل سجلاً يكبر بلا حد');
ok(kept(['output' => 'TABLE'], 'slow_query_log'), 'log_output=TABLE: لا نشغّل سجلاً لا يُدوَّر');
ok(DbFirstSetup::plan(diag(['running' => false]))['status'] === 'unavailable', 'قاعدة البيانات متوقفة: لا اقتراح');
$done = ['pool' => ['1073741824', 'raad'], 'key' => ['8388608', 'raad'], 'slow' => ['ON', 'raad'], 'lqt' => ['2', 'raad']];
ok(DbFirstSetup::plan(diag($done))['status'] === 'nothing', 'بعد التطبيق: لا شيء يُقترح ثانية');

// السجل باسم نسبي (الافتراضي في MariaDB) يُقرأ من datadir
$root = sys_get_temp_dir() . '/raad-dbfirst-' . getmypid();
mkdir($root . '/var/lib/mysql', 0777, true);
file_put_contents($root . '/var/lib/mysql/srv-slow.log', "# Time: 261223  1:00:00\n");
$pairs = static fn (array $a) => array_map(static fn ($k, $v) => [$k, $v], array_keys($a), array_values($a));
$sql = static fn (string $q): ?array => match (true) {
    $q === 'SELECT VERSION()' => [['10.11.20-MariaDB']],
    str_starts_with($q, 'SHOW GLOBAL VARIABLES') => $pairs(['slow_query_log' => 'ON', 'long_query_time' => '2', 'datadir' => '/var/lib/mysql/', 'slow_query_log_file' => 'srv-slow.log']),
    str_starts_with($q, 'SHOW GLOBAL STATUS') => $pairs(['uptime' => '100']),
    default => [],
};
$x = (new DbDiagnostics(['sql' => $sql, 'root' => $root, 'php_cache_file' => null, 'service_active' => static fn () => false]))->collect()['slowlog'];
ok($x['readable'] === true && $x['file'] === '/var/lib/mysql/srv-slow.log', 'سجل باسم نسبي: يُقرأ من datadir');
unlink($root . '/var/lib/mysql/srv-slow.log');
foreach (['/var/lib/mysql', '/var/lib', '/var', ''] as $d) {
    rmdir($root . $d);
}
