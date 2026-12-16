<?php
/**
 * tests/php/db_audit_test.php — الفحص الشامل لقاعدة البيانات (DbAudit + DbDiagnostics::audit) على
 * خادم وهمي: منفّذ SQL محقون يرد على كل استعلام بصفوف ثابتة، وجذر fixture لسجل الأخطاء.
 * يطبع سطراً لكل تأكيد: «PASS <الاسم>» أو «FAIL <الاسم>» — يقرؤه tests/test_modules.sh.
 */
declare(strict_types=1);

$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\DbAudit;
use Raad\Services\DbDiagnostics;

$NOW = strtotime('2026-12-10 12:00:00 UTC');

function ok(bool $cond, string $name): void
{
    echo ($cond ? 'PASS ' : 'FAIL ') . $name . "\n";
}

/** @param array<string, mixed> $o */
function fakeServer(array $o = []): array
{
    $vars = ($o['vars'] ?? []) + [
        'version_comment' => 'MariaDB Server', 'innodb_buffer_pool_size' => '134217728', 'key_buffer_size' => '8388608',
        'max_connections' => '151', 'thread_cache_size' => '0', 'innodb_file_per_table' => 'ON', 'log_bin' => 'OFF',
        'expire_logs_days' => '0', 'binlog_expire_logs_seconds' => '0', 'hostname' => 'srv.example.com',
        'datadir' => '/var/lib/mysql/', 'log_error' => '/var/lib/mysql/srv.err', 'sort_buffer_size' => '2097152',
    ];
    $status = ($o['status'] ?? []) + [
        'uptime' => '864000', 'connections' => '50000', 'threads_created' => '20000', 'max_used_connections' => '20',
        'aborted_connects' => '10', 'select_full_join' => '5000', 'sort_merge_passes' => '3000', 'sort_scan' => '10000',
        'sort_range' => '5000', 'table_locks_waited' => '900', 'table_locks_immediate' => '20000',
    ];
    $version = $o['version'] ?? '10.5.27-MariaDB';
    $users = $o['users'] ?? [
        ['root', 'localhost', 'mysql_native_password', 'invalid', ''],
        ['root', '%', 'mysql_native_password', '*ABC', ''],
        ['', 'localhost', 'mysql_native_password', '', ''],
        ['wp_user', 'localhost', 'mysql_native_password', '', ''],
        ['sock', 'localhost', 'unix_socket', '', ''],
        ['mariadb.sys', 'localhost', 'mysql_native_password', '', ''],
    ];
    $tables = $o['tables'] ?? 120;
    return [
        'sql' => static function (string $q) use ($vars, $status, $version, $users, $tables, $o): ?array {
            $pairs = static fn (array $a) => array_map(static fn ($k, $v) => [$k, $v], array_keys($a), array_values($a));
            return match (true) {
                $q === 'SELECT VERSION()' => [[$version]],
                str_starts_with($q, 'SHOW GLOBAL VARIABLES') => $pairs($vars),
                str_starts_with($q, 'SHOW GLOBAL STATUS') => $pairs($status),
                str_contains($q, 'Password FROM mysql.user') => ($o['no_password_col'] ?? false) ? null : $users,
                str_contains($q, 'FROM mysql.user') => array_map(static fn ($u) => array_slice($u, 0, 4), $users),
                str_contains($q, "SCHEMATA WHERE SCHEMA_NAME = 'test'") => [[($o['test'] ?? true) ? '1' : '0']],
                str_contains($q, "TABLE_SCHEMA = 'test'") => [[(string) ($o['test_tables'] ?? 0)]],
                str_starts_with($q, 'SELECT COUNT(*) FROM information_schema.TABLES') => [[(string) $tables]],
                str_contains($q, 'GROUP BY ENGINE') => [['InnoDB', '100', '900000000'], ['MyISAM', '2', '30000000']],
                str_contains($q, "ENGINE = 'MyISAM'") => [['shop', 'old_log', '1000', '20000000'], ['blog', 'wp_ünï', '5', '10']],
                str_contains($q, 'DATA_FREE >=') => [
                    ['shop', 'wp_options', 'InnoDB', '50000000', '40000000'],
                    ['shop', 'wp_posts', 'InnoDB', '500000000', '11000000'],     // 2% — دون نسبة التجزئة
                    ['a', 't1', 'InnoDB', '1000', '79691776'],                   // tablespace مشترك (قيمة مكررة)
                    ['b', 't2', 'InnoDB', '1000', '79691776'],
                    ['shop', 'old_log', 'MyISAM', '20000000', '15000000'],
                ],
                str_contains($q, 'TABLE_CONSTRAINTS') => [['shop', 'nopk', '500']],
                str_contains($q, 'auto_increment') => [
                    ['shop', 'orders', 'id', 'int(11)', '2000000000'],
                    ['shop', 'tiny', 'id', 'tinyint(3) unsigned', '100'],
                    ['shop', 'big', 'id', 'bigint(20) unsigned', '5000'],
                ],
                default => [],
            };
        },
    ];
}

/** @param array<string, mixed> $o */
function run(array $o = [], ?string $root = null): array
{
    global $NOW;
    $f = fakeServer($o);
    $d = new DbDiagnostics(['sql' => $f['sql'], 'root' => $root ?? sys_get_temp_dir() . '/raad-none', 'now' => $NOW,
                            'php_cache_file' => null, 'service_active' => static fn () => false]);
    return $d->collect();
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

// fixture سجل الأخطاء
$root = sys_get_temp_dir() . '/raad-audit-' . getmypid();
@mkdir($root . '/var/lib/mysql', 0777, true);
file_put_contents($root . '/var/lib/mysql/srv.err', implode("\n", [
    '2026-11-01 10:00:00 0 [ERROR] old error outside the window',
    '2026-12-09 08:00:00 0 [ERROR] mysqld: Table \'./shop/wp_options\' is marked as crashed',
    '2026-12-09 08:00:01 0 [Warning] Aborted connection 12 to db',
    '2026-12-09T09:00:00.123456Z 0 [ERROR] [MY-010000] InnoDB: something',
    '261209 10:00:00 [ERROR] old-format line',
    'no timestamp [ERROR] ignored',
]) . "\n");

$r = run([], $root);
$a = $r['audit'];

// ── الجمع ──
ok($a['users']['available'] === true && $a['users']['total'] === 6, 'mysql.user يُقرأ (6 حسابات)');
ok($a['users']['anonymous'] === ['localhost'], 'المستخدم المجهول يُكشف');
ok($a['users']['empty_password'] === ['wp_user@localhost'], 'بلا كلمة سر: wp_user فقط (لا unix_socket ولا mariadb.sys ولا root «invalid»)');
ok($a['users']['remote_root'] === ['%'], 'root@% يُكشف كدخول من الخارج');
ok($a['test_db'] === ['exists' => true, 'tables' => 0], 'قاعدة test الفارغة تُكشف');
ok($a['myisam']['count'] === 2 && $a['myisam']['tables'][0]['table'] === 'old_log', 'MyISAM: العدد والقائمة');
$frag = array_map(static fn ($t) => $t['database'] . '.' . $t['table'], $a['fragmented']);
ok($frag === ['shop.wp_options', 'shop.old_log'], 'التجزئة: تُستبعد نسبة 2% وقيم tablespace المشترك المكررة');
ok($a['no_pk']['tables'][0]['table'] === 'nopk', 'جداول بلا مفتاح أساسي');
ok(count($a['autoinc']) === 1 && $a['autoinc'][0]['table'] === 'orders' && $a['autoinc'][0]['pct'] === 93.1, 'AUTO_INCREMENT: int عند 93.1% يُدرج، وtinyint عند 39% وbigint يُستبعدان');
ok($a['error_log']['readable'] && $a['error_log']['recent_errors'] === 3 && $a['error_log']['recent_warnings'] === 1, 'سجل الأخطاء: 3 أخطاء حديثة (ثلاث صيغ وقت) وتحذير واحد، والقديم مستبعد');
ok(!str_contains(json_encode($r), '*ABC'), 'لا تُعاد أي بصمة كلمة سر في النتيجة');

// ── القواعد ──
ok(rec($r, 'anonymous_users')['severity'] === 'critical' && rec($r, 'anonymous_users')['actions'][0]['action'] === 'remove_anonymous', 'قاعدة المجهولين حرجة ولها زر');
ok(rec($r, 'empty_password')['severity'] === 'critical' && rec($r, 'empty_password')['actions'] === [], 'بلا كلمة سر: حرجة وإرشادية فقط (بلا زر)');
ok(rec($r, 'remote_root')['severity'] === 'warning', 'root من الخارج: تحذير');
ok(rec($r, 'test_database')['actions'][0]['action'] === 'drop_test_db', 'test فارغة ⇒ زر حذف');
ok(rec($r, 'eol_version')['severity'] === 'critical' && rec($r, 'eol_version')['evidence']['eol'] === '2025-06-24', 'MariaDB 10.5 منتهٍ دعمه (2025-06-24) ⇒ حرج');
ok(rec($r, 'thread_cache')['suggest'] === ['thread_cache_size' => 24], 'thread cache: نسبة 60% ⇒ اقتراح 24 (قيمة يقبلها DbTuning)');
ok(rec($r, 'full_joins') !== null && rec($r, 'sort_merge_passes') !== null && rec($r, 'table_locks') !== null, 'الربط بلا فهارس، الفرز على القرص، انتظار الأقفال');
$fr = rec($r, 'fragmentation');
ok($fr['severity'] === 'info' && $fr['items'][0]['action'] === ['action' => 'optimize', 'database' => 'shop', 'table' => 'wp_options'], 'التجزئة (52 MB) ⇒ اقتراح مع زر OPTIMIZE لكل جدول');
$my = rec($r, 'myisam_tables');
ok(isset($my['items'][0]['action']) && !isset($my['items'][1]['action']), 'MyISAM: زر تحويل للاسم ASCII فقط، لا زر لاسم غير ASCII');
ok(rec($r, 'autoinc_capacity')['severity'] === 'critical', 'AUTO_INCREMENT 93% ⇒ حرج');
ok(rec($r, 'error_log_errors')['severity'] === 'warning' && count(rec($r, 'error_log_errors')['items']) === 3, 'سجل الأخطاء ⇒ تحذير مع آخر الأسطر');
ok(rec($r, 'no_primary_key')['severity'] === 'info', 'بلا مفتاح أساسي ⇒ اقتراح');
ok(rec($r, 'binlog_no_expiry') === null, 'log_bin مطفأ ⇒ لا قاعدة binlog');
$cats = array_unique(array_column($r['recommendations'], 'category'));
ok(!in_array(null, array_column($r['recommendations'], 'category'), true) && count(array_diff($cats, DbAudit::CATEGORIES)) === 0, 'كل توصية لها فئة صالحة (القديمة أيضاً)');

// ── الدرجة ──
$s = $r['score'];
$avg = (int) round(array_sum(array_column($s['categories'], 'score')) / 3);
ok($s['score'] === min(59, $avg) && $s['grade'] === DbAudit::grade($s['score']), 'الإجمالي = متوسط المحاور بسقف 59 مع وجود مشكلة حرجة');
ok(DbAudit::score([['severity' => 'warning', 'category' => 'performance']])['score'] === 97, 'تحذير أداء واحد ⇒ 97 (متوسط 92 و100 و100)');
ok(DbAudit::score([['severity' => 'critical', 'category' => 'security']])['score'] === 59, 'مشكلة حرجة واحدة ⇒ الإجمالي لا يتجاوز 59');
ok($s['categories']['security']['score'] === 24 && $s['categories']['security']['issues'] === 5, 'محور الأمان: 3 حرجة + 2 تحذير ⇒ 100 − 60 − 16 = 24');
ok(DbAudit::score([['severity' => 'ok', 'category' => 'security']])['score'] === 100 && DbAudit::score([])['grade'] === 'A', 'لا مشاكل ⇒ 100/A');
ok(DbAudit::score([], false)['score'] === null, 'الخادم متوقف ⇒ لا درجة');

// ── سيرفر سليم ──
$clean = run([
    'version' => '10.11.10-MariaDB', 'test' => false,
    'users' => [['root', 'localhost', 'mysql_native_password', 'invalid', ''], ['root', 'srv.example.com', 'mysql_native_password', '*X', '']],
    'vars' => ['thread_cache_size' => '64', 'log_bin' => 'ON', 'expire_logs_days' => '7'],
    'status' => ['threads_created' => '100', 'select_full_join' => '0', 'sort_merge_passes' => '0', 'table_locks_waited' => '0'],
]);
ok(rec($clean, 'security_accounts')['severity'] === 'ok', 'سيرفر سليم: «حسابات MySQL سليمة» (root@hostname محلي)');
ok(rec($clean, 'eol_version')['severity'] === 'ok', 'MariaDB 10.11 مدعوم حتى 2028');
ok(rec($clean, 'thread_cache') === null && rec($clean, 'binlog_no_expiry') === null, 'thread cache جيد وbinlog له انتهاء ⇒ لا قواعد');

$bl = run(['vars' => ['log_bin' => 'ON', 'expire_logs_days' => '0', 'binlog_expire_logs_seconds' => '0', 'innodb_file_per_table' => 'OFF']]);
ok(rec($bl, 'binlog_no_expiry')['severity'] === 'warning' && rec($bl, 'file_per_table_off') !== null, 'binlog بلا انتهاء وfile_per_table مطفأ ⇒ تحذيران');
ok(rec($bl, 'fragmentation')['items'][0]['table'] === 'old_log', 'file_per_table مطفأ ⇒ تُستبعد كل InnoDB من التجزئة');

$my8 = run(['version' => '8.0.40', 'vars' => ['version_comment' => 'MySQL Community Server'], 'no_password_col' => true]);
ok($my8['audit']['users']['available'] === true && rec($my8, 'eol_version')['evidence']['eol'] === '2026-04-30', 'MySQL 8.0: لا عمود Password ⇒ الاستعلام البديل، والإصدار منتهٍ (2026-04-30)');
ok(!in_array('تعذّرت قراءة mysql.user — فحص أمان الحسابات غير متاح (يحتاج صلاحية root)', $my8['notes'], true), 'فشل الاستعلام الأول متوقّع ولا يظهر كملاحظة');

$soon = DbAudit::eolInfo('mariadb', 13, 0, $NOW);
ok($soon['status'] === 'soon' && DbAudit::eolInfo('mariadb', 99, 1, $NOW)['status'] === 'unknown', 'EOL: 13.0 قريب الانتهاء، والإصدار المجهول لا يُحكم عليه');
ok(DbAudit::intTypeMax('int(10) unsigned') === 4294967295 && DbAudit::intTypeMax('varchar(20)') === null, 'intTypeMax');

$guard = run(['tables' => 999999]);
ok($guard['audit']['tables_skipped'] === true && $guard['audit']['users']['available'] === true, 'حدّ الجداول: تُتخطّى فحوص الجداول، ويبقى فحص الحسابات');

$off = (new DbDiagnostics(['sql' => static fn () => null, 'root' => $root, 'now' => $NOW, 'php_cache_file' => null]))->collect();
ok($off['score']['score'] === null && $off['audit']['users']['available'] === false, 'الخادم غير متاح ⇒ لا درجة ولا استثناء');

// ── المتحكم: لا يُقبل إلا جدول ظهر في الفحص الحالي ──
use Raad\Controllers\DbDiagnosticsController as C;
$throws = static function (callable $f, string $cls, int $code = 0): bool {
    try { $f(); } catch (Throwable $e) {
        return $e instanceof $cls && ($code === 0 || ($e instanceof Raad\ApiException && $e->status() === $code));
    }
    return false;
};
ok(C::maintainArgs('optimize', ['database' => 'shop', 'table' => 'wp_options'], $a) === ['optimize', 'shop', 'wp_options'], 'maintain: OPTIMIZE لجدول من قائمة التجزئة');
ok(C::maintainArgs('convert', ['database' => 'shop', 'table' => 'old_log'], $a) === ['convert', 'shop', 'old_log'], 'maintain: تحويل جدول من قائمة MyISAM');
ok($throws(fn () => C::maintainArgs('optimize', ['database' => 'shop', 'table' => 'wp_users'], $a), Raad\ApiException::class, 409), 'maintain: جدول صالح الاسم لكنه ليس في الفحص ⇒ 409');
ok($throws(fn () => C::maintainArgs('convert', ['database' => 'shop', 'table' => 'wp_options'], $a), Raad\ApiException::class, 409), 'maintain: تحويل جدول InnoDB (ليس في قائمة MyISAM) ⇒ 409');
ok($throws(fn () => C::maintainArgs('optimize', ['database' => "shop`; DROP", 'table' => 'x'], $a), InvalidArgumentException::class), 'maintain: اسم بحروف خاصة ⇒ رفض قبل أي شيء');
ok($throws(fn () => C::maintainArgs('convert', ['database' => 'blog', 'table' => 'wp_ünï'], $a), InvalidArgumentException::class), 'maintain: اسم غير ASCII ⇒ رفض');
ok(C::maintainArgs('remove_anonymous', [], $a) === ['remove_anonymous'] && C::maintainArgs('drop_test_db', [], $a) === ['drop_test_db'], 'maintain: المجهولون وtest الفارغة');
ok($throws(fn () => C::maintainArgs('remove_anonymous', [], $clean['audit']), Raad\ApiException::class, 409), 'maintain: لا مجهولين ⇒ 409');
$withData = $a; $withData['test_db'] = ['exists' => true, 'tables' => 3];
ok($throws(fn () => C::maintainArgs('drop_test_db', [], $withData), Raad\ApiException::class, 409), 'maintain: test فيها جداول ⇒ 409 (لا حذف)');

array_map('unlink', glob($root . '/var/lib/mysql/*'));
@rmdir($root . '/var/lib/mysql'); @rmdir($root . '/var/lib'); @rmdir($root . '/var'); @rmdir($root);
