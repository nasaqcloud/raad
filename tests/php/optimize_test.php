<?php
/**
 * tests/php/optimize_test.php — معالج «حسّن كل شيء»: بناء الخطة من حقائق وهمية، الحجز
 * والتنفيذ بمعرّف الخطوة فقط، وما يصل إلى المتصفح.
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
 */
declare(strict_types=1);

$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Controllers\OptimizeController;
use Raad\Services\DbTuning;
use Raad\Services\OptimizePlan as OP;
use Raad\Services\SecurityBaseline;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }
function throws(callable $f, string $cls, int $status = 0): bool
{
    try { $f(); } catch (Throwable $e) {
        return $e instanceof $cls && ($status === 0 || ($e instanceof Raad\ApiException && $e->status() === $status));
    }
    return false;
}
/** @return array<string, array<string, mixed>> */
function byId(array $plan): array
{
    $o = [];
    foreach ($plan['steps'] as $s) { $o[$s['id']] = $s; }
    return $o;
}

$MB = 1048576;
// ══ سيرفر لم يُضبط: كل شيء يحتاج تحسيناً ══
$raw = [
    'compat'      => ['conflicts' => [['id' => 'os_unsupported', 'severity' => 'warn', 'title' => 'x', 'detail' => 'y']]],
    'pattern'     => 'apache_only',
    'cache_level' => null,
    'sysctl'      => ['changes' => ['net.core.somaxconn' => '4096', 'vm.swappiness' => '10'], 'writable' => true,
                      'keys' => [['key' => 'net.core.somaxconn', 'current' => '128', 'recommended' => '4096', 'change' => true],
                                 ['key' => 'vm.swappiness', 'current' => '60', 'recommended' => '10', 'change' => true]]],
    'disk'        => ['mounts' => [['mount' => '/', 'used_pct' => 91]],
                      'targets' => ['rotated_logs' => ['bytes' => 300 * $MB, 'available' => true],
                                    'tmp' => ['bytes' => 10 * $MB, 'available' => true],
                                    'journal' => ['bytes' => 900 * $MB, 'available' => false],
                                    'raad_snapshots' => ['bytes' => 5000 * $MB, 'available' => true]]],
    'db'          => ['running' => true, 'dyn_memory_ok' => true,
                      'suggest' => ['apply' => ['thread_cache_size' => '64', 'innodb_buffer_pool_size' => '1G'],
                                    'split' => ['dynamic' => ['thread_cache_size'], 'static' => ['innodb_buffer_pool_size']],
                                    'current' => ['thread_cache_size' => ['value' => '8']], 'risk' => ['memory_ok' => false, 'messages' => ['m']]],
                      'score' => ['score' => 55, 'counts' => ['critical' => 1]]],
    'security'    => ['applied_level' => null, 'report' => ['items' => [
                      ['key' => 'disable_functions', 'label' => 'دوال', 'selected' => true, 'state' => 'needs_change'],
                      ['key' => 'block_xmlrpc', 'label' => 'xmlrpc', 'selected' => false, 'state' => 'needs_change']]]],
    'ssl'         => ['autossl' => true, 'counts' => ['expired' => 0, 'critical' => 1, 'warning' => 0, 'mismatch' => 0, 'unsecured' => 2, 'total' => 5]],
];
$p = OP::build($raw, 1000);
$s = byId($p);
$todo = array_values(array_map(static fn ($x) => $x['id'], array_filter($p['steps'], static fn ($x) => $x['status'] === 'todo')));
ok($todo === ['sysctl', 'db_tune', 'webserver', 'cache', 'security', 'ssl', 'disk'], 'سيرفر لم يُضبط: سبع خطوات بالترتيب (النواة، القاعدة، Nginx، الكاش، التحصين، SSL، ثم القرص آخراً بعد تثبيت Nginx)');
ok($p['counts']['todo'] === 7 && $p['counts']['manual'] === 2 && !isset($s['db']), 'العدّ: 7 تحسينات وبندان يحتاجان قرارك (ولا «مضبوط» للقاعدة ما دام فيها ضبط)');
ok($s['sysctl']['calls'] === [['sysctl_tune', ['apply', 'net.core.somaxconn=4096', 'vm.swappiness=10'], $s['sysctl']['calls'][0][2]]], 'sysctl: الأوامر من SysctlProfile::args');
ok(array_column($s['disk']['calls'], 1) === [['rotated_logs']], 'القرص: هدف فوق 50 MB فقط، journal غير المتاح والنسخ الاحتياطية مستثناة');
ok(str_contains($s['disk']['current'], '91%'), 'القرص: قسم ممتلئ 91% يظهر');
ok($s['db_tune']['calls'][0][1] === ['thread_cache_size=64'] && str_contains($s['db_tune']['proposed'], '8 → 64'), 'القاعدة: الحيّ فقط يُطبَّق (لا innodb_buffer_pool_size الذي يحتاج إعادة تشغيل)');
ok($s['db_restart']['status'] === 'manual' && str_contains($s['db_restart']['why'], 'innodb_buffer_pool_size') && $s['db_restart']['link'] === 'db', 'القاعدة: الثابت قرارك من التبويب، والمعالج لا يعيد تشغيل MariaDB');
ok($s['db_audit']['status'] === 'manual', 'القاعدة: درجة 55 مع مشكلة حرجة ⇒ بند للمراجعة لا إصلاح تلقائي');
ok($s['webserver']['risk'] === 'ports' && $s['webserver']['calls'][0][0] === 'apply_pattern_nginx_apache' && $s['webserver']['post_config'] === ['webserver_pattern' => 'nginx_apache'], 'Nginx أمام Apache: خطر «المنافذ» مع تحديث النمط عند النجاح فقط');
ok($s['cache']['calls'][0][1] === ['medium'] && $s['cache']['needs'] === 'webserver', 'الكاش: medium لأن Nginx سيُفعَّل — ويعتمد على نجاح خطوة Nginx');
ok($s['security']['calls'][0][1] === SecurityBaseline::args('apply', SecurityBaseline::DEFAULT_LEVEL, SecurityBaseline::defaultItems()) && $s['security']['default'] === false && str_contains($s['security']['why'], 'proc_open'), 'التحصين: البنود غير الخطرة فقط، وغير مختار افتراضياً مع ذكر الدوال المحجوبة (proc_open قد تحتاجه إضافات)');
ok($s['ssl']['calls'][0] === ['autossl_run', [], $s['ssl']['calls'][0][2]], 'SSL: شهادة قريبة الانتهاء ودومينان بلا SSL ⇒ AutoSSL');
ok($s['sysctl']['commands'] === ['sysctl_tune apply net.core.somaxconn=4096 vm.swappiness=10'], 'كل خطوة تعرض أوامرها نصاً للشفافية');

// ══ Engintron مثبّت ══
$e = $raw;
$e['compat']['conflicts'][] = ['id' => 'engintron', 'severity' => 'block', 'title' => 'Engintron مثبّت', 'detail' => 'أزله'];
$s = byId(OP::build($e));
ok($s['webserver']['status'] === 'manual' && str_contains($s['webserver']['why'], 'Engintron') && $s['webserver']['calls'] === [], 'Engintron مثبّت ⇒ لا تبديل للويب سيرفر، بند يشرح السبب');
ok($s['cache']['calls'][0][1] === ['light'], 'بلا Nginx ممكن ⇒ الكاش light (OPcache) لا FastCGI');

// ══ سيرفر مضبوط ══
$good = [
    'compat' => ['conflicts' => []], 'pattern' => 'nginx_apache', 'cache_level' => 'high',
    'sysctl' => ['changes' => [], 'keys' => []],
    'disk'   => ['mounts' => [], 'targets' => ['rotated_logs' => ['bytes' => 3 * $MB]]],
    'db'     => ['running' => true, 'suggest' => ['apply' => [], 'split' => ['dynamic' => [], 'static' => []]], 'score' => ['score' => 92, 'counts' => ['critical' => 0]]],
    'security' => ['applied_level' => 'wp-safe', 'report' => ['items' => [['key' => 'x', 'label' => 'x', 'selected' => true, 'state' => 'ok']]]],
    'ssl'    => ['autossl' => true, 'counts' => ['total' => 4]],
];
$g = OP::build($good);
ok($g['counts'] === ['todo' => 0, 'ok' => 7, 'manual' => 0], 'سيرفر مضبوط: سبعة بنود «مضبوط» ولا خطوة');
$g2 = $good; $g2['cache_level'] = 'light';
$gs = byId(OP::build($g2));
ok($gs['cache']['calls'][0][1] === ['medium'] && $gs['cache']['needs'] === null, 'Nginx مفعَّل أصلاً ⇒ الكاش medium بلا اعتماد على خطوة أخرى');

// ══ تراجع إلى Apache وحده بعد ضبط الكاش (كُشف على cPanel حقيقي: الكاش بقي «مضبوط» وهو لا يعمل) ══
$r1 = $good; $r1['pattern'] = 'apache_only';
$rp = OP::build($r1); $rs = byId($rp);
ok(!isset($rs['cache']) && $rs['cache_inactive']['status'] === 'manual' && $rs['cache_inactive']['link'] === 'webserver', 'medium/high بلا Nginx ⇒ ليس «مضبوط»: بند «كاش الصفحات غير فعّال» يوجّه إلى الويب سيرفر');
ok($rs['webserver']['status'] === 'todo' && $rs['cache_inactive']['calls'] === [], 'وخطوة Nginx هي التي تُعيد الكاش — لا إعادة تطبيق لمستوى محفوظ أصلاً');
$r2 = $r1; $r2['compat']['conflicts'][] = ['id' => 'engintron', 'severity' => 'block', 'title' => 'Engintron', 'detail' => 'x'];
ok(byId(OP::build($r2))['cache_inactive']['link'] === 'cache', 'وإن كان Nginx محجوباً بتعارض ⇒ البند يوجّه إلى تبويب الكاش');

// ══ بعد تطبيق ضبط القاعدة: يظهر «مضبوط» حتى مع بند الفحص الشامل ══
$a = $raw; $a['db']['suggest']['apply'] = []; $a['db']['suggest']['split'] = ['dynamic' => [], 'static' => []];
$as = byId(OP::build($a));
ok(($as['db']['status'] ?? null) === 'ok' && ($as['db_audit']['status'] ?? null) === 'manual', 'بعد ضبط القاعدة: «مضبوط» يظهر ولا يختفي البند (كان يختفي حين يوجد بند الفحص الشامل)');

// ══ قياس قصير / تخفيض max_connections (اكتُشفا على سيرفر تجربة حقيقي) ══
$y = $raw; $y['db']['uptime_s'] = 1800;
$ys = byId(OP::build($y));
ok($ys['db_tune']['status'] === 'manual' && $ys['db_tune']['calls'] === [], 'MariaDB يعمل منذ نصف ساعة ⇒ لا ضبط تلقائي، بند يشرح أن القياس لا يمثّل الحمل');
$y = $raw; $y['db']['uptime_s'] = 200000;
$y['db']['suggest']['apply']['max_connections'] = '30'; $y['db']['suggest']['split']['dynamic'][] = 'max_connections';
$y['db']['suggest']['current']['max_connections'] = ['value' => '151'];
$ys = byId(OP::build($y));
ok($ys['db_tune']['calls'][0][1] === ['thread_cache_size=64'] && $ys['db_conn']['status'] === 'manual', 'المعالج لا يخفّض max_connections أبداً (151 → 30 يصير قرارك) ويطبّق الباقي');
$y['db']['suggest']['apply']['max_connections'] = '300';
ok(byId(OP::build($y))['db_tune']['calls'][0][1] === ['thread_cache_size=64', 'max_connections=300'], 'رفع max_connections مسموح');

// ══ القاعدة فوق ميزانية الذاكرة / غير متاحة ══
$m = $raw; $m['db']['dyn_memory_ok'] = false; $m['db']['dyn_messages'] = ['الذاكرة 95%'];
$s = byId(OP::build($m));
ok($s['db_tune']['status'] === 'manual' && str_contains($s['db_tune']['why'], '95%'), 'قيم القاعدة فوق ميزانية الذاكرة ⇒ قرارك، لا تطبيق تلقائي');
$m = $raw; $m['db'] = ['running' => false];
ok(byId(OP::build($m))['db']['status'] === 'manual', 'MariaDB متوقف ⇒ بند يشرح، لا ضبط');

// ══ جزء معطوب لا يُسقط الخطة ══
$b = $raw; $b['sysctl']['changes'] = ['kernel.panic' => '1'];
$bp = byId(OP::build($b));
ok(isset($bp['sysctl_error']) && $bp['sysctl_error']['status'] === 'manual' && isset($bp['webserver']), 'مفتاح sysctl خارج القائمة ⇒ بند خطأ لذلك الجزء وبقية الخطة سليمة');

// ══ التخزين والحجز ══
$T = sys_get_temp_dir() . '/raad-opt-' . getmypid();
@mkdir($T, 0777, true);
$store = new OP("$T/data/optimize_plan.json");
$store->save(OP::build($raw, 5000));
ok((fileperms("$T/data/optimize_plan.json") & 0777) === 0600, 'الخطة على القرص 0600');
$c = $store->claim('sysctl', 5100);
ok($c['calls'][0][0] === 'sysctl_tune', 'حجز خطوة todo يعيد أوامرها المحفوظة');
ok(throws(fn () => $store->claim('sysctl', 5101), Raad\ApiException::class, 409), 'الخطوة نفسها مرة ثانية ⇒ 409 (لا تنفيذ مزدوج)');
ok(throws(fn () => $store->claim('db_restart', 5101), Raad\ApiException::class, 409), 'بند manual ⇒ 409');
ok(throws(fn () => $store->claim('nope', 5101), Raad\ApiException::class, 404), 'معرّف غير موجود ⇒ 404');
ok(throws(fn () => $store->claim('../x', 5101), InvalidArgumentException::class) && throws(fn () => $store->claim(['sysctl'], 5101), InvalidArgumentException::class), 'معرّف بصيغة غير صالحة ⇒ رفض');
ok(throws(fn () => $store->claim('disk', 5000 + OP::TTL + 1), Raad\ApiException::class, 409), 'خطة أقدم من 15 دقيقة ⇒ 409 أعد الفحص');
$js = OP::jobSteps($store->claim('disk', 5200));
ok($js === [['script_key' => 'disk_cleanup', 'allowed_args' => ['rotated_logs'], 'args' => ['rotated_logs'], 'label' => $js[0]['label']]], 'خطوات المهمة: الوسائط = القائمة المسموحة كما بناها الخادم');
ok(throws(fn () => OP::jobSteps(['calls' => [['service_ctl', ['restart', 'mysql'], 'x']]]), InvalidArgumentException::class), 'سكربت خارج قائمة المعالج ⇒ رفض حتى لو عُدّلت الخطة على القرص');
$pub = OptimizeController::strip(OP::build($raw));
ok(!array_key_exists('calls', $pub['steps'][0]) && !array_key_exists('post_config', $pub['steps'][0]) && isset($pub['steps'][0]['commands']), 'المتصفح يرى الأوامر نصاً فقط، لا calls ولا post_config');
$rc = new ReflectionClassConstant(Raad\Services\JobRunner::class, 'ALLOWED_POST_CONFIG_KEYS');
ok(in_array('security_baseline_level', $rc->getValue(), true) && in_array('webserver_pattern', $rc->getValue(), true), 'JobRunner يقبل تحديثات الإعداد التي يحتاجها المعالج');
exec('rm -rf ' . escapeshellarg($T));
