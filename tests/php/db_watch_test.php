<?php
/** DbWatch: متى يُنبّه، ومتى يطبّق، ومتى يتراجع (الخوادم الحقيقية: tests/db_tune/run.sh، جزء watch). */
declare(strict_types=1);

spl_autoload_register(static function (string $c): void {
    $f = dirname(__DIR__, 2) . '/dashboard/backend/src/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});
use Raad\Controllers\DbDiagnosticsController;
use Raad\Services\CommandRunner;
use Raad\Services\DbDiagnostics;
use Raad\Services\DbWatch;
use Raad\Controllers\MonitorController;
use Raad\Controllers\TuningController;
use Raad\Services\DB;

function ok(bool $c, string $m): void
{
    echo $c ? 'PASS ' : 'FAIL ', $m, "\n";
}

const DAY = 86400;
const MB  = 1048576;
$T0  = 1800000000;
$mem = ['available_mb' => 6000.0, 'total_mb' => 8000.0, 'swap_mb' => 70.0];

/** تشخيص مختصر: نافذة يوم وتوصية pool @param array<string, mixed> $o */
function diag(array $o = []): array
{
    $cur = $o['pool'] ?? 512 * MB;
    return [
        'server'   => ['running' => true, 'fork' => $o['fork'] ?? 'mariadb', 'version_major' => $o['major'] ?? 10, 'version_minor' => $o['minor'] ?? 11],
        'settings' => [
            'innodb_buffer_pool_size' => ['value' => (string) $cur, 'bytes' => $cur, 'source' => $o['source'] ?? 'raad', 'pending' => false],
            'key_buffer_size'  => ['value' => '134217728', 'bytes' => 134217728, 'source' => $o['key_source'] ?? 'default', 'pending' => false],
            'table_open_cache' => ['value' => '2000', 'bytes' => 2000, 'source' => 'default', 'pending' => false],
        ],
        'health' => ['buffer_pool' => ['size_bytes' => $cur, 'disk_reads' => $o['reads'] ?? 2400000, 'reads_per_hour' => 100000.0, 'used_pct' => 99.0],
            'key_buffer' => ['disk_reads' => 0], 'table_cache' => ['misses' => 5, 'open_files_limit' => $o['files'] ?? 40000],
            'connections' => ['max_connections' => 151, 'max_used' => 40],
            'rates' => ['uptime_s' => DAY, 'questions' => $o['questions'] ?? 10000000]],
        'budget' => ['mem_total_mb' => 8000.0, 'mem_available_mb' => 6000.0, 'free_mb' => 3000.0, 'committed_mb' => 4000.0],
        'recommendations' => $o['recs'] ?? [['id' => 'buffer_pool', 'verdict' => 'raise', 'suggest' => ['innodb_buffer_pool_size' => $o['want'] ?? '4096M']]],
        'window_hours' => array_key_exists('window', $o) ? $o['window'] : 24.0,
    ];
}
function sample(int $at, int $uptime): array
{
    return ['at' => $at, 'counters' => ['uptime' => $uptime]];
}
/** أيام متتالية بالتشخيص نفسه @return array{0: array<string, mixed>, 1: list<string[]>} */
function days(array $st, int $n, int $from, array $d, array $mem): array
{
    $new = [];
    for ($i = 0; $i < $n; $i++) {
        $now = $from + $i * DAY;
        [$st, $new[]] = DbWatch::observe($st, $d, sample($now, 10 * DAY + $i * DAY), $mem, $now);
    }
    return [$st, $new];
}
$dir = sys_get_temp_dir() . '/raad-watch-' . getmypid();
mkdir($dir . '/data', 0700, true);
putenv("RAAD_INSTALL_DIR={$dir}");
$zero = DbWatch::load($dir . '/data');

// ── الحالة ──
ok($zero['mode'] === 'alert' && $zero['samples'] === [] && $zero['change'] === null, 'بلا ملف حالة: تنبيه فقط');
file_put_contents($dir . '/data/' . DbWatch::FILE, '{"mode":"rm -rf","samples":"x","change":7}');
$bad = DbWatch::load($dir . '/data');
ok($bad['mode'] === 'alert' && $bad['samples'] === [] && $bad['change'] === null, 'ملف حالة تالف: يعود إلى تنبيه فقط');
ok(DbWatch::save($dir . '/data', ['mode' => 'safe'] + $zero) && DbWatch::load($dir . '/data')['mode'] === 'safe'
    && (fileperms($dir . '/data/' . DbWatch::FILE) & 0777) === 0600 && glob($dir . '/data/.db_watch*') === [], 'الحفظ ذرّي وبصلاحية 0600');

// ── الموعد ──
$h = array_fill(0, 24, 1.0);
ok(DbWatch::quietHour([5 => 0.2] + $h) === 5 && DbWatch::quietHour([5 => 0.2]) === DbWatch::DEFAULT_HOUR, 'أهدأ ساعة من الحمل، وبلا قياس كافٍ الساعة الافتراضية');
$at  = gmmktime(4, 23, 0, 3, 10, 2027);
$one = ['samples' => [sample($at, 1)]] + $zero;
ok(DbWatch::due($zero, $at, 4) && !DbWatch::due($one, $at + 3600, 5) && !DbWatch::due($one, $at + 23 * 3600, 4) && DbWatch::due($one, $at + DAY, 4),
    'مرة يومياً في أهدأ ساعة');
ok(!DbWatch::due($one, $at + 29 * 3600, 4) && DbWatch::due($one, $at + 31 * 3600, 4) && DbWatch::due($one, $at - 9999, 4), 'فات الموعد أو رجعت الساعة: يُفحص الآن');

// ── التكرار قبل التنبيه ──
[$st, $new] = days($zero, 2, $T0, diag(), $mem);
ok($new === [[], []] && $st['alerts'] === [], 'يومان: لا تنبيه');
[$st, $new] = days($zero, 4, $T0, diag(), $mem);
ok($new === [[], [], ['buffer_pool'], []], 'اليوم الثالث ينبّه مرة واحدة');
[$x] = days($st, 1, $T0 + 4 * DAY, diag(['recs' => []]), $mem);
ok($x['alerts'] === [] && $x['streak'] === [] && end($x['events'])['type'] === 'cleared', 'زالت النتيجة: ينتهي التنبيه والعدّ');
[$x] = days($zero, 2, $T0, diag(), $mem);
[$x] = days($x, 1, $T0 + 2 * DAY, diag(['recs' => []]), $mem);
[$x, $new] = days($x, 2, $T0 + 3 * DAY, diag(), $mem);
ok($new === [[], []], 'نتيجة انقطعت يوماً تبدأ العدّ من جديد');
[$x, $n] = DbWatch::observe($zero, diag(['window' => null]), sample($T0, 9 * DAY), $mem, $T0);
ok($n === [] && $x['last']['ready'] === false && $x['streak'] === [] && count($x['samples']) === 1, 'أول فحص بلا نافذة: قياس فقط');
[$x] = DbWatch::observe($zero, diag(), sample($T0, 3600), $mem, $T0);
ok($x['last']['ready'] === false, 'عمر الخادم أقل من 24 ساعة: لا حكم');
[$x] = days($zero, 2, $T0, diag(), $mem);
[$x] = DbWatch::observe($x, diag(['window' => null]), sample($T0 + 2 * DAY, 7200), $mem, $T0 + 2 * DAY);
ok($x['streak'] === [] && count($x['samples']) === 1, 'إعادة تشغيل الخادم تصفّر العدّ');
[$x] = days($zero, 1, $T0, diag(['recs' => [['id' => 'max_connections_oversized', 'verdict' => 'raise', 'suggest' => ['max_connections' => 60]],
    ['id' => 'buffer_pool', 'verdict' => 'no_change', 'suggest' => []]]]), $mem);
ok($x['streak'] === [], 'max_connections و«لا تغيير» خارج المتابعة');
ok(!in_array('max_connections', DbWatch::RULES, true), 'max_connections ليس في القائمة الآمنة');

// ── التغيير الآمن ──
$now3 = $T0 + 2 * DAY;
[$three] = days($zero, 3, $T0, diag(), $mem);
$pick = static fn (array $o = [], array $m = [], array $s = []) => (static function () use ($o, $m, $s, $zero, $mem, $T0, $now3): array {
    [$st] = days($zero, 3, $T0, diag($o), $mem);
    [$st, $c] = DbWatch::pick(array_replace($st, $s), diag($o), $m + $mem, $now3);
    return [$c, $st['held']];
})();
[$c] = $pick();
ok($c !== null && $c['key'] === 'innodb_buffer_pool_size' && $c['old'] === '512M' && $c['new'] === '1G', 'الـ pool يرتفع إلى الضعف على الأكثر ولو كان المقترح أكبر');
ok($pick(['want' => '768M'])[0]['new'] === '768M', 'مقترح أقل من الضعف يُؤخذ كما هو');
[$c, $held] = $pick(['source' => 'file']);
ok($c === null && $held === ['buffer_pool' => 'owner'], 'قيمة في ملف صاحب السيرفر لا تُغيَّر');
ok($pick(['source' => 'file', 'pool' => 128 * MB])[0]['new'] === '256M', 'قيمة cPanel الافتراضية (128M) في my.cnf ليست قراراً من صاحبه');
ok($pick(['minor' => 1])[1] === ['buffer_pool' => 'restart'], 'إصدار يحتاج إعادة تشغيل: تنبيه فقط');
ok($pick([], ['available_mb' => 1200.0])[1] === ['buffer_pool' => 'no_memory'], 'الذاكرة المتاحة بعد الزيادة تحت الحد: لا تغيير');
ok($pick([], ['swap_mb' => 200.0])[1] === ['buffer_pool' => 'swap'], 'swap يزيد منذ الأمس: لا تغيير');
ok($pick([], [], ['cool' => ['innodb_buffer_pool_size' => $now3 + 5]])[1] === ['buffer_pool' => 'cooldown'], 'تغيير تُراجع عنه لا يُعاد في مهلته');
ok($pick([], [], ['change' => ['state' => 'watching']])[1] === ['buffer_pool' => 'one_at_a_time'], 'تغيير تحت المراقبة يمنع غيره');
$both = [['id' => 'key_buffer_waste', 'verdict' => 'raise', 'suggest' => ['key_buffer_size' => '8M']], ['id' => 'tmp_disk_tables', 'verdict' => 'raise', 'suggest' => ['tmp_table_size' => '64M']],
    ['id' => 'buffer_pool', 'verdict' => 'raise', 'suggest' => ['innodb_buffer_pool_size' => '1G']]];
[$c, $held] = $pick(['recs' => $both]);
ok($c['id'] === 'buffer_pool' && $held === ['key_buffer_waste' => 'one_at_a_time', 'tmp_disk_tables' => 'manual'], 'تغيير واحد كل مرة، والباقي ينتظر بسببه');
ok($pick(['recs' => [$both[0]]])[0]['new'] === '8M', 'خفض key_buffer_size بلا MyISAM آمن');
$toc = [['id' => 'table_open_cache', 'verdict' => 'raise', 'suggest' => ['table_open_cache' => 4000]]];
ok($pick(['recs' => $toc])[0]['new'] === '4000' && $pick(['recs' => $toc, 'files' => 5000])[1] === ['table_open_cache' => 'files_limit'], 'table_open_cache ضمن حد الملفات فقط');
ok($pick(['recs' => [['id' => 'buffer_pool', 'verdict' => 'blocked', 'suggest' => []]]])[1] === ['buffer_pool' => 'no_memory'], 'التشخيص نفسه يقول لا ذاكرة: تنبيه فقط');

// ── بعد التطبيق ──
$before = DbWatch::metric('buffer_pool', diag()['health']);
ok($before === ['rate' => 240.0, 'per_hour' => 100000.0], 'المقياس: قراءات القرص لكل ألف استعلام');
$chg = ['before' => $before];
$m   = static fn (int $reads, int $q = 10000000) => DbWatch::metric('buffer_pool', diag(['reads' => $reads, 'questions' => $q])['health']);
ok(DbWatch::isWorse($chg, $m(3100000)) && !DbWatch::isWorse($chg, $m(2900000)) && !DbWatch::isWorse($chg, $m(4800000, 20000000)), 'الحكم بالمعدّل: زيارات ضعف العدد ليست تراجعاً في الأداء');
ok(!DbWatch::isWorse(['before' => ['rate' => 0.0, 'per_hour' => 0.0]], $m(900)) && !DbWatch::isWorse($chg, null), 'أعداد صغيرة أو قياس ناقص: لا حكم');
$low = ['available_mb' => 700.0] + $mem;
$w   = ['change' => ['state' => 'watching', 'at' => $T0, 'swap_mb' => 70.0]] + $zero;
ok(DbWatch::guard($w, [$low, $low, $low], $T0 + 3600) === 'memory_low' && DbWatch::guard($w, [$low, $mem, $low], $T0 + 3600) === null, 'ذاكرة تحت الحد في كل القراءات تعيد القيمة، ولحظة واحدة لا تكفي');
ok(DbWatch::guard($w, [['swap_mb' => 400.0] + $mem], $T0 + 3600) === 'swap_rise' && DbWatch::guard($w, [$low], $T0 + 4 * DAY) === null
    && DbWatch::guard($zero, [$low], $T0) === null, 'swap زاد بعد التغيير يعيده، والحراسة 3 أيام فقط');

// ── النافذة من عدّادات حقيقية ──
$status = ['uptime' => '500000', 'questions' => '9000', 'innodb_buffer_pool_reads' => '5400', 'innodb_buffer_pool_read_requests' => '900000',
           'innodb_buffer_pool_pages_total' => '1000', 'innodb_buffer_pool_pages_free' => '10'];
$run = static function (?array $base, array $s) use ($T0, $dir): array {
    $pairs = static fn (array $a) => array_map(static fn ($k, $v) => [$k, (string) $v], array_keys($a), array_values($a));
    $d = new DbDiagnostics(['root' => $dir, 'now' => $T0, 'baseline' => $base, 'state_dir' => $dir, 'service_active' => static fn () => false,
        'sql' => static fn (string $q): array => match (true) {
            $q === 'SELECT VERSION()' => [['10.11.20-MariaDB']],
            str_starts_with($q, 'SHOW GLOBAL STATUS') => $pairs($s),
            str_starts_with($q, 'SHOW GLOBAL VARIABLES') => $pairs(['innodb_buffer_pool_size' => 16384000]),
            default => [],
        }]);
    return [$d->collect(), $d->sample()];
};
$base = ['at' => $T0 - DAY, 'counters' => ['uptime' => 500000 - DAY, 'questions' => 1000, 'innodb_buffer_pool_reads' => 3000, 'innodb_buffer_pool_read_requests' => 400000]];
[$d, $s] = $run($base, $status);
ok($d['window_hours'] === 24.0 && $d['health']['buffer_pool']['disk_reads'] === 2400 && $d['health']['buffer_pool']['reads_per_hour'] === 100.0, 'النافذة: قراءات آخر يوم وحده');
ok($s['counters']['innodb_buffer_pool_reads'] === 5400 && $s['at'] === $T0, 'القياس المحفوظ هو العدّاد الأصلي لا الفرق');
[$d] = $run(null, $status);
ok($d['window_hours'] === null && $d['health']['buffer_pool']['disk_reads'] === 5400, 'بلا أساس: منذ الإقلاع كما كان');
[$d] = $run($base, ['uptime' => '90000'] + $status);
ok($d['window_hours'] === null, 'أُعيد تشغيل الخادم بين القياسين: لا نافذة');
[$d] = $run($base, ['innodb_buffer_pool_reads' => '10'] + $status);
ok($d['window_hours'] === null, 'صُفّرت العدّادات (FLUSH STATUS): لا نافذة');

// ── العرض والتراجع ──
$st = ['mode' => 'safe', 'change' => ['id' => 'buffer_pool', 'key' => 'innodb_buffer_pool_size', 'old' => '512M', 'new' => '1G', 'at' => $T0, 'state' => 'watching', 'log_id' => 9, 'before' => $before]] + $three;
$p  = DbWatch::present($st, $T0);
ok($p['status'] === 'watching' && $p['change']['can_undo'] && $p['change']['old'] === '512 MB', 'العرض: تغيير تحت المراقبة وزر تراجع');
ok(DbWatch::ownsChange($st, 9) && !DbWatch::ownsChange($st, 8) && !DbWatch::ownsChange($zero, 0)
    && !DbWatch::ownsChange(['change' => ['state' => 'rolled_back'] + $st['change']] + $st, 9), 'زر السجل يخص آخر تغيير قائم وحده');
ok(DbWatch::present($zero, $T0)['status'] === 'collecting' && DbWatch::present(['mode' => 'off'] + $st, $T0)['status'] === 'off'
    && DbWatch::present($three, $now3)['status'] === 'attention' && DbWatch::present(['alerts' => []] + $three, $now3 + 5 * DAY)['status'] === 'stale', 'حالات العرض الأخرى');
$ev = ['key' => 'innodb_buffer_pool_size', 'old' => '512M', 'new' => '1G', 'id' => 'buffer_pool', 'reason' => 'worse', 'mode' => 'safe', 'at' => 1];
ok(array_filter(['alert', 'cleared', 'applied', 'confirmed', 'rolled_back', 'rollback_failed', 'apply_failed', 'replaced', 'mode'],
    static fn (string $t): bool => DbWatch::eventText(['type' => $t] + $ev) === $t) === [], 'لكل حدث نص');

$fake = new class extends CommandRunner {
    /** @var array<int, mixed> */
    public array $calls = [];
    public function __construct()
    {
    }
    public function run(string $scriptKey, array $allowedArgs, array $userArgs): array
    {
        $this->calls[] = [$scriptKey, $userArgs];
        return ['success' => true, 'output' => '', 'exit_code' => 0, 'change_log_id' => 1];
    }
};
$ctl = new DbDiagnosticsController($fake, null, $dir);
$ctl->setWatch(['_body' => ['mode' => 'safe']]);
$ctl->setWatch(['_body' => ['undo' => true]]);
ok($fake->calls === [['db_watch', ['safe']], ['db_watch', ['undo']]], 'الواجهة: الوضع والتراجع عبر السكربت');
$bad = 0;
foreach ([[], ['mode' => 'tick'], ['mode' => 'safe; id'], ['mode' => ['safe']], ['mode' => null], ['undo' => 'true'], ['undo' => true, 'mode' => 'off'], ['undo' => false]] as $b) {
    try {
        $ctl->setWatch(['_body' => $b]);
    } catch (InvalidArgumentException) {
        $bad++;
    }
}
ok($bad === 8 && count($fake->calls) === 2, 'الواجهة: مدخل غير صالح يُرفض قبل السكربت');
// ── زر «تراجع» في سجل التغييرات ──
$db  = DB::getInstance($dir . '/data/metrics.db');
$old = $db->insertChangeLog('db_tune', 'execute', null, 'table_open_cache=4000', 'db_watch: table_open_cache', 'auto_tuner', '/x', '/etc/y');
$cur = $db->insertChangeLog('db_tune', 'execute', null, 'innodb_buffer_pool_size=1G', 'db_watch: buffer_pool', 'auto_tuner', '/x', '/etc/y');
foreach ([$old, $cur] as $id) {
    $db->setRecommendationStatus($id, 'applied');
}
DbWatch::save($dir . '/data', array_replace_recursive($st, ['change' => ['log_id' => $cur]]));
$can = array_column((new MonitorController($db))->changelog([]), 'can_rollback', 'id');
ok($can[$cur] === true && $can[$old] === false, 'الزر يظهر على آخر تغيير للمتابعة وحده');
$tc = new TuningController($db, $fake);
$n  = count($fake->calls);
$r  = $tc->rollback(['change_log_id' => $cur]);
ok($r['success'] === true && array_slice($fake->calls, $n) === [['db_watch', ['undo']]], 'الزر يستعمل تراجع المتابعة: القيمة الحيّة والملف معاً');
try {
    $tc->rollback(['change_log_id' => $old]);
    ok(false, 'تغيير تلقائي أقدم لا يُتراجع عنه من السجل');
} catch (InvalidArgumentException) {
    ok(count($fake->calls) === $n + 1, 'تغيير تلقائي أقدم لا يُتراجع عنه من السجل');
}
ok($db->getPendingRecommendations() === [], 'تغييرات المتابعة لا تظهر توصيات معلّقة');
exec('rm -rf ' . escapeshellarg($dir));
