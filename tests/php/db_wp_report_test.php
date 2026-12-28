<?php
/**
 * tests/php/db_wp_report_test.php — تقرير ووردبريس: إخفاء القيم، وعيّنة الاستعلامات، والتوصيات، وما يُقبل تنفيذه.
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

use Raad\ApiException;
use Raad\Controllers\DbDiagnosticsController as Ctl;
use Raad\Services\DbDiagnostics as D;
use Raad\Services\DbQuerySample;
use Raad\Services\DbRecommendations;
use Raad\Services\DbWpReport;
use Raad\Services\DbWpRules;
use Raad\Services\WpQueryHints as H;

function ok(bool $cond, string $name): void
{
    echo ($cond ? 'PASS ' : 'FAIL ') . $name . "\n";
}

// ── إخفاء القيم ──
$long = "UPDATE wp_posts SET post_content='" . str_repeat("secret text\\n", 90000) . "' WHERE ID=5";
ok(D::normalizeQuery($long) === 'UPDATE wp_posts SET post_content=? WHERE ID=?', 'نص بميغابايت لا يظهر في النمط');
ok(!str_contains(D::normalizeQuery("SELECT * FROM t WHERE a='x' AND email='visitor@exa"), 'visitor'), 'نص مقطوع بلا إغلاق لا يظهر');
ok(D::normalizeQuery("SELECT 'it''s', \"a\\\"b\" FROM t WHERE x IN (1, 2,3)") === 'SELECT ??, ? FROM t WHERE x IN (?)', 'علامات التنصيص المهرَّبة');
$p = D::normalizeQuery('SELECT ' . implode(', ', array_map(static fn (int $i): string => "عمود_{$i}x", range(1, 900))) . ' FROM t');
ok(strlen($p) <= D::PATTERN_MAX + 3 && preg_match('//u', $p) === 1, 'النمط الطويل يُقص بلا كسر حرف');

// ── سجل البطء لكل موقع ──
$e = static fn (string $schema, string $t, string $sql): string => "# User@Host: u[u] @ localhost []\n# Thread_id: 5  Schema: {$schema}  QC_hit: No\n# Query_time: {$t}  Lock_time: 0  Rows_sent: 1  Rows_examined: 9\nSET timestamp=1;\n{$sql};\n";
$log = $e('shop', '3.0', "SELECT * FROM wp_yoast_indexable WHERE id=1") . $e('shop', '2.0', "SELECT * FROM wp_yoast_indexable WHERE id=2")
    . $e('blog', '9.0', "UPDATE `wp_options` SET `option_value` = 'a WHERE b' WHERE `option_name` = 'un_recently_seen_posts'") . $e('', '2.5', 'SELECT SLEEP(2)');
$s = D::parseSlowLog($log);
ok(count($s['by_site']) === 2 && $s['by_site'][0]['database'] === 'blog' && $s['by_site'][1]['count'] === 2 && $s['by_site'][1]['total_time_s'] == 5.0, 'سجل البطء يُجمع لكل قاعدة، الأثقل أولاً');
ok($s['by_site'][1]['top'][0]['hint'] === 'Yoast SEO', 'صاحب الجدول يُذكر');
ok($s['option_writes'] === ['blog' => ['un_recently_seen_posts' => 1]], 'الخيار المكتوب يُعرف');
ok(!str_contains(json_encode($s), 'QC_hit'), 'اتصال بلا قاعدة ليس قاعدة اسمها QC_hit');
$my = "# User@Host: u[u] @ localhost []  Id: 9\n# Query_time: 3  Lock_time: 0 Rows_sent: 1  Rows_examined: 9\nuse shop;\nSET timestamp=1;\nSELECT 1;\n"
    . "# User@Host: u[u] @ localhost []  Id: 9\n# Query_time: 4  Lock_time: 0 Rows_sent: 1  Rows_examined: 9\nSET timestamp=2;\nSELECT 1;\n";
ok((D::parseSlowLog($my)['by_site'][0]['count'] ?? 0) === 2, 'MySQL: use مرة واحدة تسري على ما بعدها');

// ── أسماء الخيارات ──
ok(H::optionWritten("UPDATE `wp_options` SET `option_value` = '" . str_repeat('x', 300000) . "' WHERE `option_name` = 'big_one'") === 'big_one', 'اسم الخيار بعد قيمة كبيرة');
ok(H::optionWritten("INSERT INTO `wp_options` (`option_name`, `option_value`, `autoload`) VALUES ('_transient_timeout_ip_10.1.2.3', '1', 'no')") === 'transient', 'transient يُجمع باسم واحد');
ok(H::cleanOption('hits_10.20.30.40') === 'hits_*' && H::cleanOption('sess_0123456789abcdef') === 'sess_*' && H::cleanOption("a b") === null, 'IP أو بصمة داخل اسم خيار لا يظهران');
ok(H::optionWritten('UPDATE wp_posts SET post_title=1') === null && H::source("SELECT * FROM wp_posts WHERE post_title='elementor'") === null, 'كلمة داخل قيمة ليست دليلاً على إضافة');

// ── العيّنة: الصيغتان ──
$maria = "/usr/sbin/mariadbd, Version: 10.11.20-MariaDB-log. started with:\nTcp port: 3306  Unix socket: /x\nTime\t\t    Id Command\tArgument\n"
    . "261224 12:00:00\t     7 Query\tSELECT 'old connection'\n\t\t    12 Connect\tu@localhost on  using Socket\n\t\t    12 Init DB\tshop\n"
    . "\t\t    12 Query\tSELECT a FROM wp_posts WHERE ID=1\n\t\t    12 Query\tSELECT a\n    FROM wp_posts\n    WHERE ID=2\n\t\t    13 Connect\tu@localhost on shop using TCP/IP\n"
    . "261224 12:00:01\t    12 Query\t/* /private/page user@x */ SELECT a FROM wp_posts WHERE ID=3\n\t\t    12 Quit\t\n\t\t    13 Query\tSELECT 1\n";
$mysql = "2026-12-24T12:00:00.123456Z\t   12 Connect\tu@localhost on shop using Socket\n2026-12-24T12:00:00.2Z\t   12 Query\tSELECT 5\n2026-12-24T12:00:00.3+04:00\t   12 Quit\t\n";
$parse = static function (string $t): array {
    $fh = fopen('php://memory', 'w+');
    fwrite($fh, $t);
    rewind($fh);
    return DbQuerySample::parse($fh);
};
$r = $parse($maria);
ok(count($r['databases']) === 1 && $r['databases'][0]['requests'] === 1 && $r['databases'][0]['median'] === 3, 'MariaDB: اتصال كامل واحد فيه 3 استعلامات، والمقطوع لا يُحسب');
ok(count($r['databases'][0]['top']) === 1 && $r['databases'][0]['top'][0]['per_request'] == 3, 'استعلام على أسطر وآخر بتعليق: نمط واحد بلا التعليق');
ok(!preg_match('/private|user@x/', json_encode($r)), 'التعليق في أول الاستعلام لا يُحفظ');
ok(($parse($mysql)['databases'][0]['median'] ?? 0) === 1, 'MySQL 8: صيغة الوقت الأخرى');

// ── فهارس وخيارات النواة ──
$sh = (string) file_get_contents(dirname(__DIR__, 2) . '/modules/db_tuner/db_maintain.sh');
preg_match('/^CORE_OPTIONS="(.*)"$/m', $sh, $m1);
preg_match('/^CORE_INDEXES="(.*)"$/m', $sh, $m2);
$flat = [];
foreach (DbWpReport::CORE_INDEXES as $t => $names) {
    foreach ($names as $n) {
        $flat[] = "{$t}:{$n}";
    }
}
ok(trim($m1[1]) === implode(' ', DbWpReport::CORE_OPTIONS) && $m2[1] === implode(' ', $flat), 'قائمتا النواة في PHP وdb_maintain.sh متطابقتان');
ok(!DbWpReport::canDisable('wpx_user_roles', 'wpx_') && !DbWpReport::canDisable('widget_text', 'wp_') && !DbWpReport::canDisable("a'b", 'wp_') && DbWpReport::canDisable('my_opt', 'wp_'), 'ما لا يُعرض إيقاف تحميله');
preg_match("/^BEGIN='(.*)'$/m", (string) file_get_contents(dirname(__DIR__, 2) . '/modules/cache_manager/wp_cron.sh'), $m3);
ok(($m3[1] ?? '') === DbWpReport::CRON_BEGIN, 'علامة كتلة cron واحدة في السكربت والتقرير');

// ── تقرير كامل على سيرفر وهمي ──
$root = sys_get_temp_dir() . '/raad-wprep-' . getmypid();
$mk = static function (string $f, string $c) use ($root): void {
    @mkdir(dirname($root . $f), 0755, true);
    file_put_contents($root . $f, $c);
};
$now = strtotime('2026-12-24 12:00:00 UTC');
$sites = ['a.example.com' => ['ua', "define('DB_NAME','ua_wp');\n\$table_prefix='wp_';"],
          'b.example.com' => ['ub', "define('DB_NAME','ub_wp');\ndefine('DISABLE_WP_CRON', true);"],
          'c.example.com' => ['uc', "define('DB_NAME','uc_wp');\ndefine('DISABLE_WP_CRON', true);"],
          'd.example.com' => ['ud', "define('DB_NAME','ud_wp');\ndefine('MULTISITE', true);"]];
$ud = '';
foreach ($sites as $dom => [$u, $cfg]) {
    $ud .= "{$dom}: {$u}==root==main=={$dom}==/home/{$u}/public_html==1.2.3.4:80==1.2.3.4:443====0==\n";
    $mk("/home/{$u}/public_html/wp-config.php", "<?php\n{$cfg}\n");
}
$mk('/etc/userdatadomains', $ud);
$mk('/var/spool/cron/ub', "*/5 * * * * cd /home/ub/public_html2 && php wp-cron.php\n#* * * * * cd /home/ub/public_html && php wp-cron.php\n");
$mk('/var/spool/cron/uc', "*/5 * * * * cd /home/uc/public_html && php -q wp-cron.php >/dev/null\n");
mkdir($root . '/home/ua/public_html/wp-content/plugins/litespeed-cache', 0755, true);
$line = static fn (int $s, string $req): string => sprintf('9.9.9.9 - - [24/Dec/2026:%02d:%02d:00 +0000] "%s HTTP/1.1" 200 9 "-" "x"' . "\n", 10 + intdiv($s, 60), $s % 60, $req);
$al = '';
for ($i = 0; $i < 110; $i++) {
    $al .= $line($i, 'POST /xmlrpc.php') . $line($i, 'GET /wp-content/plugins/litespeed-cache/guest.vary.php');
}
$mk('/usr/local/apache/domlogs/a.example.com-ssl_log', $al);
$mk('/state/db_undo.tsv', "1\tautoload\tua_wp\twp_options\told_opt\tyes\n1\tautoload\tua_wp\twp_options\tx' OR 1=1\tyes\n");
$tab = static fn (string $db, array $names): array => array_map(static fn (string $t): array => [$db, $t, '100', '1000', null, 'InnoDB'], $names);
$wp = ['wp_options', 'wp_posts', 'wp_postmeta', 'wp_term_taxonomy'];
$all = array_merge($tab('ua_wp', $wp), $tab('ub_wp', $wp), $tab('uc_wp', $wp), $tab('ud_wp', $wp), $tab('old_ua_wp', $wp), $tab('app', ['poll_options', 'x']));
$seen = [];
$sql = static function (string $q) use ($all, &$seen): ?array {
    $seen[] = $q;
    return match (true) {
        str_starts_with($q, 'SELECT TABLE_SCHEMA, TABLE_NAME, TABLE_ROWS, DATA_LENGTH') => $all,
        str_contains($q, "option_name = 'home'") => [[str_contains($q, 'ua_wp') ? 'https://a.example.com/' : 'https://other.example.com']],
        str_contains($q, "_timeout\\_%'") => [['900', str_contains($q, '`ua_wp`') ? '800' : '3']],
        str_contains($q, "'oembed_cache'") => [['700', '90000']],
        str_contains($q, 'LENGTH(option_value) >=') => str_contains($q, '`ua_wp`') ? [['<img src=x>', '90000'], ['cron', '80000'], ['good_opt', '70000']] : [],
        str_contains($q, "option_name = 'old_opt'") => [['no', '60000']],
        str_contains($q, 'MAX(`count`)') => [['25000', '10']],
        str_starts_with($q, 'SHOW ENGINE INNODB STATUS') => [['InnoDB', '', "x\n------------------------\nLATEST DETECTED DEADLOCK\n------------------------\n2026-12-24 01:02:03 0x7f\nUPDATE `wp_options` SET `option_value` = 'visitor 9.9.9.9' WHERE `option_name` = 'hot_opt'\nRECORD LOCKS index option_name of table `ua_wp`.`wp_options` trx id 5\n------------\nTRANSACTIONS\n------------\n"]],
        default => null,
    };
};
$wpSites = array_map(static fn (string $db): array => ['database' => $db, 'prefix' => 'wp_'], ['ua_wp', 'ub_wp', 'uc_wp', 'ud_wp', 'old_ua_wp']);
$rep = (new DbWpReport($sql, ['root' => $root, 'now' => $now, 'state_dir' => $root . '/state']))
    ->collect([], ['sites' => array_merge($wpSites, [['database' => 'app', 'prefix' => 'poll_']])], []);
$rep['sample'] = ['at' => $now, 'databases' => [['database' => 'ua_wp', 'requests' => 10, 'median' => 240, 'p95' => 300, 'max' => 400, 'top' => [
    ['pattern' => 'SELECT ID FROM wp_posts ORDER BY wp_postmeta.meta_value+? DESC', 'hint' => null, 'count' => 10, 'requests' => 10, 'per_request' => 1]],
    'repeated' => [['pattern' => 'SELECT x', 'hint' => null, 'count' => 500, 'requests' => 10, 'per_request' => 50]], 'option_writes' => ['views' => 9]]]];
$recs = [];
DbWpRules::evaluate(['wp_report' => $rep], $recs);
$by = array_column($recs, null, 'id');
$siteOf = static fn (string $id): array => array_column($by[$id]['items'] ?? [], 'site');
ok(count($rep['sites']) === 5 && $rep['sites'][0]['domain'] === 'a.example.com', 'المواقع تُربط بقواعدها، وpoll_options ليس ووردبريس');
ok($siteOf('wp_cron_dead') === ['b.example.com'], 'cron متوقف: مهمة لمجلد يشبهه أو معلَّقة لا تُحسب، والمهمة الصحيحة تُحسب');
ok($siteOf('wp_cron_visitors') === ['a.example.com', 'd.example.com'] && isset($by['wp_cron_visitors']['items'][0]['action']) && !isset($by['wp_cron_visitors']['items'][1]['action']), 'cron حقيقي يُعرض، وشبكة المواقع بلا زر');
ok(array_column($by['wp_big_options']['items'], 'option') === ['good_opt'], 'الخيارات الكبيرة: اسم غريب وخيار نواة لا يُعرضان');
ok($siteOf('wp_expired_transients') === ['a.example.com'], 'المنتهي اليوم تراكم طبيعي: لا توصية إلا لما مضى عليه أكثر من يوم');
ok(($by['old_db_copies']['items'][0]['database'] ?? '') === 'old_ua_wp' && !str_contains(json_encode(array_column($recs, 'items')), '"database":"old_ua_wp","table"'), 'النسخة القديمة: تنبيه بلا زر، ولا تنظيف لها');
ok(!isset($by['old_db_copies']['items'][0]['action']) && $by['old_db_copies']['actions'] === [], 'لا زر لحذف قاعدة أبداً');
ok($siteOf('wp_xmlrpc') === ['a.example.com'] && $siteOf('wp_litespeed_leftovers') === ['a.example.com'], 'xmlrpc وبقايا LiteSpeed من سجل الموقع');
ok(str_contains(json_encode($by['wp_option_writes']['items']), 'hot_opt') && str_contains(json_encode($by['wp_option_writes']['items']), 'views') && !str_contains(json_encode($recs), '9.9.9.9'), 'الخيار من deadlock ومن العيّنة، بلا قيمته');
ok(isset($by['queries_per_request'], $by['repeated_queries'], $by['wp_meta_sort'], $by['wp_big_terms']), 'توصيات العيّنة والترتيب والتصنيف الكبير');
ok(count($rep['undo']['options']) === 1 && !str_contains(implode("\n", $seen), 'OR 1=1'), 'سطر تراجع مزوّر لا يصل إلى أي استعلام');
ok(array_filter($seen, static fn (string $q): bool => preg_match('/^\s*(?:SELECT|SHOW)\b/i', $q) !== 1) === [], 'كل استعلامات التقرير قراءة');
foreach ($recs as $r) {
    foreach ($r['items'] as $i) {
        if (isset($i['action']) && array_diff(DbWpRules::ACTION_FIELDS[$i['action']['action']] ?? ['?'], array_keys($i['action'])) !== []) {
            ok(false, 'زر بلا كل حقوله: ' . $r['id']);
        }
    }
}

// ── ما يُقبل تنفيذه ──
$rej = static function (string $a, array $b, string $ex) use ($recs): bool {
    try {
        Ctl::itemArgs($a, $b, $recs);
        return false;
    } catch (Throwable $t) {
        return $t instanceof $ex;
    }
};
ok(Ctl::itemArgs('autoload_off', ['database' => 'ua_wp', 'table' => 'wp_options', 'option' => 'good_opt'], $recs) === ['autoload_off', 'ua_wp', 'wp_options', 'good_opt'], 'عنصر ظهر في الفحص يُقبل');
ok(Ctl::itemArgs('cron_real', ['domain' => 'a.example.com'], $recs) === ['real', 'a.example.com'], 'cron: الوسيط الأول ثابت من الكود');
ok($rej('autoload_off', ['database' => 'ua_wp', 'table' => 'wp_options', 'option' => 'cron'], ApiException::class)
    && $rej('cron_real', ['domain' => 'd.example.com'], ApiException::class) && $rej('clean_oembed', ['database' => 'old_ua_wp', 'table' => 'wp_posts'], ApiException::class)
    && $rej('cron_undo', ['domain' => 'a.example.com'], ApiException::class), 'ما لم يظهر بزر يُرفض');
ok($rej('drop_index', ['database' => 'x', 'table' => ['y'], 'index' => 'z'], InvalidArgumentException::class), 'نوع خاطئ يُرفض');
exec('rm -rf ' . escapeshellarg($root));
