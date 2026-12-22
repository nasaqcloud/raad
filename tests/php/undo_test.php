<?php
/**
 * tests/php/undo_test.php — زر «تراجع» في سجل التغييرات، من السكربت حتى الملف:
 * سكربت Bash حقيقي (common.sh) ← CommandRunner ← change_log ← TuningController::rollback.
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» — يقرؤه tests/test_modules.sh.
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

use Raad\Controllers\TuningController;
use Raad\Services\ChangeUndo;
use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\SnapshotService;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }

$T = realpath(sys_get_temp_dir()) . '/raad-undo-' . getmypid();
foreach (['modules/lib', 'modules/php_manager', 'modules/webserver_composer', 'data', 'snapshots', 'etc/nginx', 'etc/my.cnf.d'] as $d) {
    mkdir("$T/$d", 0700, true);
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($T)));
putenv("RAAD_INSTALL_DIR=$T");
putenv("RAAD_SNAPSHOTS_DIR=$T/snapshots");
putenv('RAAD_LOG=/dev/null');
foreach (['common.sh', 'my_cnf.sh'] as $f) {
    copy("$repo/modules/lib/$f", "$T/modules/lib/$f");
}
$db = DB::getInstance("$T/data/metrics.db");
$db->initSchema("$repo/data/schema.sql");

/** يشغّل متن Bash كسكربت مسموح ويعيد رقم صف change_log */
$run = static function (string $body, string $key = 'apply_php_profile') use ($T, $db): int {
    $path = "$T/modules/" . ($key === 'apply_php_profile' ? 'php_manager' : 'webserver_composer') . "/$key.sh";
    file_put_contents($path, "#!/usr/bin/env bash\nsource \"$T/modules/lib/common.sh\"\nE=$T/etc\n$body\n");
    chmod($path, 0755);
    return (int) (new CommandRunner($db))->run($key, [], [])['change_log_id'];
};
// المسارات الوهمية تُعامَل كمسارات النظام، والأوامر تُسجَّل بدل تنفيذها
$undo = new class (new SnapshotService("$T/snapshots", ["$T/etc/"]), $T) extends ChangeUndo {
    public array $calls = [];
    public array $fail  = [];
    public function __construct(SnapshotService $s, private string $root) { parent::__construct($s); }
    protected function servicesFor(array $targets): array
    {
        return parent::servicesFor(array_map(fn (string $t): string => str_replace($this->root, '', $t), $targets));
    }
    protected function run(string ...$cmd): array
    {
        $this->calls[] = $c = implode(' ', $cmd);
        foreach ($this->fail as $f) {
            if (str_contains($c, $f)) {
                return [1, 'broken'];
            }
        }
        return [0, ''];
    }
};
$ctrl = new TuningController($db, new CommandRunner($db), null, $undo);
$back = static function (int $id) use ($ctrl, $undo): array { $undo->calls = []; return $ctrl->rollback(['change_log_id' => $id]); };
$flag = static fn (int $id): int => (int) $db->getPdo()->query("SELECT rolled_back FROM change_log WHERE id = $id")->fetchColumn();
$snap = static fn (int $id): string => (string) $db->getPdo()->query("SELECT snapshot_path FROM change_log WHERE id = $id")->fetchColumn();
$put  = static fn (string $f, string $c) => file_put_contents("$T/etc/$f", $c);
$get  = static fn (string $f): ?string => is_file("$T/etc/$f") ? (string) file_get_contents("$T/etc/$f") : null;

// ── الضبط أنشأ ملفاً: التراجع يحذفه (ضبط MySQL بمكتبته الحقيقية) ───────────────────
$put('my.cnf', "[mysqld]\n");
$id = $run('source "' . $T . '/modules/lib/my_cnf.sh"; MC_MY_CNF=$E/my.cnf; MC_CNF_D=$E/my.cnf.d; MC_RAAD_CNF=$E/my.cnf.d/raad.cnf
mc_backup_all && mc_ensure_includedir && echo "[mysqld]" > "$MC_RAAD_CNF"');
$made = $get('my.cnf.d/raad.cnf') !== null && str_contains((string) $get('my.cnf'), 'includedir');
$r = $back($id);
ok($made && $r['success'] && $get('my.cnf.d/raad.cnf') === null && $get('my.cnf') === "[mysqld]\n" && $flag($id) === 1,
    'الملف الذي أنشأه الضبط يُحذف، والمعدَّل يعود كما كان');
ok(count(array_filter($r['notes'] ?? [], static fn (string $n): bool => str_contains($n, 'قاعدة البيانات'))) === 1,
    'بعد إعدادات MySQL: تنبيه أن القيم الحالية باقية حتى إعادة التشغيل');

// ── ملف تغيّر بعد الإجراء: لا يُمحى التعديل الأحدث ─────────────────────────────────
$put('nginx/a.conf', "v1\n");
$id = $run('backup_file $E/nginx/a.conf >/dev/null; echo v2 > $E/nginx/a.conf; backup_file $E/nginx/n.conf; echo new > $E/nginx/n.conf');
$put('nginx/n.conf', "edited by admin\n");
$r = $back($id);
ok(!$r['success'] && $get('nginx/n.conf') === "edited by admin\n" && $get('nginx/a.conf') === "v2\n" && $flag($id) === 0,
    'ملف عُدِّل بعد الإجراء: رفض بلا لمس أي ملف');

// ── إعداد لا يجتاز nginx -t: كل شيء يعود، ولا reload ──────────────────────────────
$put('nginx/n.conf', "new\n");
chmod("$T/etc/nginx/n.conf", 0640);
$undo->fail = ['nginx -t'];
$r = $back($id);
ok(!$r['success'] && $get('nginx/a.conf') === "v2\n" && $get('nginx/n.conf') === "new\n" && $flag($id) === 0
    && (fileperms("$T/etc/nginx/n.conf") & 0777) === 0640 && !preg_grep('/reload/', $undo->calls),
    'nginx -t يفشل بعد الاستعادة: كل ملف يعود بصلاحياته ولا إعادة تحميل');
$undo->fail = ['systemctl reload'];
$r = $back($id);
ok($r['success'] && $r['notes'] !== [] && $get('nginx/a.conf') === "v1\n" && $get('nginx/n.conf') === null,
    'فشل إعادة التحميل يظهر في الملاحظات لا نجاحاً مطلقاً');
$undo->fail = [];
ok(array_search('/usr/sbin/nginx -t', $undo->calls, true) < array_search('systemctl reload nginx', $undo->calls, true),
    'الاختبار قبل إعادة التحميل');

// ── ما لم يتغيّر لا يُسجَّل، وأول نسخة هي الأصل ─────────────────────────────────────
$put('nginx/a.conf', "v1\n");
$put('nginx/same.conf', "x\n");
$id = $run('for i in 2 3; do backup_file $E/nginx/a.conf >/dev/null; echo v$i > $E/nginx/a.conf; done
backup_file $E/nginx/same.conf >/dev/null; backup_file $E/nginx/never.conf');
$list = CommandRunner::decodeSnapshots($snap($id), null);
$r = $back($id);
ok(count($list) === 1 && $r['success'] && $get('nginx/a.conf') === "v1\n",
    'ملف لم يتغيّر أو لم يُنشأ لا يُسجَّل، والاستعادة إلى ما قبل الإجراء لا إلى وسطه');
ok($snap($run('backup_file $E/nginx/same.conf >/dev/null')) === '', 'إجراء لم يغيّر شيئاً: لا زر تراجع');

// ── حيث لا تكفي استعادة الملفات ─────────────────────────────────────────────────────
$put('nginx/nginx.conf', "package\n");
$id = $run('backup_file $E/nginx/nginx.conf >/dev/null; echo raad > $E/nginx/nginx.conf', 'apply_pattern_nginx_apache');
$r = $back($id);
ok(!$r['success'] && $get('nginx/nginx.conf') === "raad\n" && $flag($id) === 0,
    'نمط الويب سيرفر: لا استعادة ملفات من السجل (Apache على منفذ آخر ⇒ المواقع تتوقف)');
$blocked = static fn (string $m): bool => $undo->blockReason(['module' => $m, 'snapshot_path' => "$T/snapshots/x", 'original_path' => "$T/etc/x"]) !== null;
ok($blocked('nginx_sync') && $blocked('set_cache_level') && $blocked('barq_ctl') && $blocked('apply_php_profile+install_php') && !$blocked('apply_php_profile'),
    'والمنع يشمل nginx_sync والكاش وبرق وأي مهمة مركّبة تحويها، لا غيرها');
ok($undo->blockReason(['module' => 'apply_baseline', 'snapshot_path' => "$T/snapshots/x", 'original_path' => '/home/u/public_html/wp-config.php']) !== null,
    'ملف خارج المجلدات المسموحة: لا زر تراجع');

// ── سجل من إصدار أقدم (بلا بصمة) ما زال يعمل، مع تنبيه ─────────────────────────────
file_put_contents("$T/snapshots/old.bak", "old\n");
$put('nginx/a.conf', "now\n");
$id = $db->insertChangeLog(module: 'apply_php_profile', action: 'execute', oldValue: null, newValue: '', reason: '', appliedBy: 'user', snapshotPath: null);
$db->setChangeSnapshot($id, "$T/snapshots/old.bak", "$T/etc/nginx/a.conf");
$r = $back($id);
ok($r['success'] && $get('nginx/a.conf') === "old\n" && preg_grep('/إصدار أقدم/u', $r['notes']) !== [],
    'سجل من إصدار أقدم: يُستعاد مع تنبيه أن ملفاته الجديدة لم تُسجَّل');

// ── الحذف لا يتبع رابطاً رمزياً ──────────────────────────────────────────────────────
file_put_contents("$T/outside", "keep\n");
$id = $run('backup_file $E/nginx/l.conf; echo z > $E/nginx/l.conf');
unlink("$T/etc/nginx/l.conf");
symlink("$T/outside", "$T/etc/nginx/l.conf");
file_put_contents("$T/outside", "z\n");
$r = $back($id);
ok(!$r['success'] && is_file("$T/outside"), 'ملف استُبدل برابط إلى خارج المجلدات: رفض ولا حذف');
