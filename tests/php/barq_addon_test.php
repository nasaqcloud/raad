<?php
/**
 * tests/php/barq_addon_test.php — برق إضافة اختيارية: بدون modules/barq في مجلد التثبيت
 * لا تظهر بطاقته ولا مفاتيحه، وكل طلب يغيّر شيئًا يُرفض. ومعه يعود كل شيء كما كان.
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

use Raad\Controllers\BarqController;
use Raad\Controllers\WebServerController;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }
function throwsAny(callable $f): bool { try { $f(); return false; } catch (InvalidArgumentException $e) { return true; } }
function throws(callable $f): bool { try { $f(); return false; } catch (Throwable $e) { return str_contains($e->getMessage(), 'برق') || str_contains($e->getMessage(), 'Barq'); } }

$tmp = sys_get_temp_dir() . '/raad-barq-addon-' . getmypid();
@mkdir($tmp . '/config', 0700, true);
@mkdir($tmp . '/data', 0700, true);
copy($repo . '/config/webserver.schema.json', $tmp . '/config/webserver.schema.json');
register_shutdown_function(static function () use ($tmp): void { exec('rm -rf ' . escapeshellarg($tmp)); });
// قاعدة بيانات مؤقتة: بدونها يحاول DB::getInstance() إنشاء /opt/raad/data فيفشل على أي جهاز بلا رعد مثبَّت
\Raad\Services\DB::getInstance($tmp . '/data/metrics.db');

// ── بدون الإضافة ───────────────────────────────────────────────────────────
ok(!BarqController::addonInstalled($tmp), 'بلا modules/barq: الإضافة غير مثبَّتة');

$barq = new BarqController(null, null, $tmp);
ok($barq->getStatus([]) === ['addon' => false, 'installable' => true], 'GET /api/cache/barq يعيد addon=false وinstallable فقط (لا قراءة دومينات ولا تشغيل أوامر)');
ok(throwsAny(fn() => $barq->addon(['_body' => ['action' => 'rm -rf /']])), 'POST /api/cache/barq/addon يرفض أي إجراء غير install/remove');
ok(throws(fn() => $barq->addon(['_body' => ['action' => 'remove']])), 'إزالة برق مرفوضة وهو غير مثبَّت');
ok(throws(fn() => $barq->toggleHost(['_body' => ['domain' => 'a.test', 'enabled' => true]])), 'تفعيل برق لدومين مرفوض بلا الإضافة');
ok(throws(fn() => $barq->install([])), 'تثبيت محرك برق مرفوض بلا الإضافة');
ok(throws(fn() => $barq->killSwitch(['_body' => ['enabled' => true]])), 'مفتاح طوارئ برق مرفوض بلا الإضافة');

$ws  = new WebServerController(null, $tmp);
$set = $ws->getSettings([])['schema']['settings'];
ok(!isset($set['barq']) && !isset($set['barq_engine_addr']), 'إعدادات الويب سيرفر: مفتاحا برق مخفيان بلا الإضافة');
ok(isset($set['client_max_body_mb']), 'إعدادات الويب سيرفر: بقية المفاتيح كما هي');
ok(throws(fn() => $ws->validateValues(['barq' => true])), 'حفظ barq=true مرفوض بلا الإضافة');
ok(!throws(fn() => $ws->validateValues(['barq' => false])), 'حفظ barq=false (الافتراضي) مقبول بلا الإضافة');

// ── مع الإضافة ─────────────────────────────────────────────────────────────
@mkdir($tmp . '/modules/barq', 0700, true);
file_put_contents($tmp . '/modules/barq/barq_ctl.sh', "#!/bin/bash\n");
ok(BarqController::addonInstalled($tmp), 'مع modules/barq/barq_ctl.sh: الإضافة مثبَّتة');

$ws2  = new WebServerController(null, $tmp);
$set2 = $ws2->getSettings([])['schema']['settings'];
ok(isset($set2['barq']) && isset($set2['barq_engine_addr']), 'مع الإضافة: مفتاحا برق يظهران في الإعدادات');
ok(!throws(fn() => $ws2->validateValues(['barq' => true])), 'مع الإضافة: حفظ barq=true مقبول');

// ── ملاحظات preflight (3.1.1): أكواد ثابتة تُترجم، ولا نص حر من السكربت ────────────
$n = BarqController::notes("[INFO] x\n@@BARQ_NOTE@@ no_nasaq\n@@BARQ_NOTE@@ other_cache WP Rocket\n@@BARQ_NOTE@@ evil <script>\n@@BARQ_NOTE@@ no_nasaq\n");
ok(count($n) === 2, 'notes: كودان معروفان، والمكرر والمجهول يُتجاهلان');
ok(str_contains($n[1] ?? '', 'WP Rocket') && !str_contains(implode('', $n), '<script>'), 'notes: اسم الإضافة يُمرَّر منقّى ولا نص حر');
ok(BarqController::notes("@@BARQ_NOTE@@ other_cache <b>x</b>\n") !== [] && !str_contains(implode('', BarqController::notes("@@BARQ_NOTE@@ other_cache <b>x</b>\n")), '<'), 'notes: الوسيط يُنقّى من < و>');
