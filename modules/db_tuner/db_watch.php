<?php
/**
 * modules/db_tuner/db_watch.php — تنفيذ المتابعة التلقائية (يستدعيه db_watch.sh وحده، بعد أخذ القفل).
 *
 * الحالة تُحفظ قبل كل تغيير وبعده: انقطاع في المنتصف لا يترك تغييراً بلا متابعة.
 */
declare(strict_types=1);

$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\DbDiagnostics;
use Raad\Services\DbTuning;
use Raad\Services\DbWatch;
use Raad\Services\Lang;

$cmd  = $argv[1] ?? '';
$base = rtrim(getenv('RAAD_INSTALL_DIR') ?: '/opt/raad', '/');
$dir  = $base . '/data';
$now  = (int) (getenv('RAAD_WATCH_NOW') ?: time());     // للاختبارات
if ($cmd !== 'tick') {
    Lang::useOnly('ar');    // سطر الأوامر عربي، والتنبيه المرسل بلغة الواجهة
}

/** @param array<string, mixed>|null $baseline */
$diagnostics = static function (?array $baseline = null) use ($dir, $now): DbDiagnostics {
    $opts = ['php_cache_file' => $dir . '/php_diag.json', 'state_dir' => $dir, 'baseline' => $baseline, 'now' => $now];
    if (($bin = getenv('RAAD_MYSQL_BIN')) !== false && $bin !== '') {
        $opts['mysql_bin'] = $bin;
    }
    return new DbDiagnostics($opts);
};
/** @return array{available_mb: float, total_mb: float, swap_mb: float} */
$memory = static function (): array {
    $m = [];
    foreach (explode("\n", (string) @file_get_contents(getenv('RAAD_MEMINFO') ?: '/proc/meminfo')) as $l) {
        if (preg_match('/^(\w+):\s+(\d+)/', $l, $x)) {
            $m[$x[1]] = (int) $x[2] / 1024;
        }
    }
    return ['available_mb' => (float) ($m['MemAvailable'] ?? 0), 'total_mb' => (float) ($m['MemTotal'] ?? 0),
            'swap_mb' => (float) (($m['SwapTotal'] ?? 0) - ($m['SwapFree'] ?? 0))];
};
$liveValue = static fn (string $key): ?string => $diagnostics()->liveValue($key);
/** يرسل للقنوات التي ضبطها صاحب السيرفر (Telegram أو بريد)؛ بلا قناة لا يفعل شيئاً */
$notify = static function (string $title, string $text) use ($base): void {
    $py = $base . '/engine/alert_sender.py';
    if (is_file($py)) {
        exec('timeout 40 python3 ' . escapeshellarg($py) . ' --notice ' . escapeshellarg($title) . ' ' . escapeshellarg($text) . ' >/dev/null 2>&1');
    }
};
/** db_tune.sh بمفتاح واحد، مسجَّلاً في سجل التغييرات. القيمة الحيّة بعده هي الدليل لا رمز الخروج */
$tune = static function (string $key, string $value, string $by, string $why) use ($base, $liveValue): array {
    $before = $liveValue($key);
    $args   = DbTuning::args(DbTuning::validate([$key => $value]));
    $db     = DB::getInstance($base . '/data/metrics.db');
    $r      = (new CommandRunner($db))->runAs($by, $why, DbTuning::SCRIPT, $args, $args);
    $live   = $before;
    for ($i = 0; $r['success'] && $i < 20; $i++) {
        $live = $liveValue($key);
        if ($live !== null && (DbTuning::sameValue($key, $live, $value) || $live !== $before)) {
            break;
        }
        usleep(500000);
    }
    return ['ok' => $r['success'] && $live !== null && ($live !== $before || DbTuning::sameValue($key, $live, $value)),
            'live' => $live, 'log_id' => $r['change_log_id'], 'output' => $r['output']];
};

$st   = DbWatch::load($dir);
$save = static function (array $st) use ($dir): void {
    if (!DbWatch::save($dir, $st)) {
        fwrite(STDERR, "تعذّر حفظ حالة المتابعة في {$dir}\n");
        exit(1);
    }
};

/** @return array{0: array<string, mixed>, 1: bool} */
$rollback = static function (array $st, string $reason) use ($tune, $save, $now, $base): array {
    $c  = $st['change'];
    $by = $reason === 'user' ? 'user' : 'auto_tuner';
    $r  = $tune($c['key'], $c['old'], $by, 'db_watch: ' . $reason);
    $ev = ['key' => $c['key'], 'old' => $c['old'], 'new' => $c['new'], 'reason' => $reason];
    if (!$r['ok']) {
        // يُعاد في الساعة التالية: التغيير يبقى تحت الحراسة
        $st['change']['fails'] = (int) ($c['fails'] ?? 0) + 1;
        if ($st['change']['fails'] === 1) {
            $st = DbWatch::event($st, $now, 'rollback_failed', $ev);
        }
        $save($st);
        fwrite(STDERR, $r['output'] . "\n");
        return [$st, false];
    }
    if ((int) ($c['log_id'] ?? 0) > 0) {
        DB::getInstance($base . '/data/metrics.db')->rollbackChange((int) $c['log_id'], 'db_watch: ' . $reason);
    }
    $st['change']['state'] = 'rolled_back';
    $st['cool'][$c['key']] = $now + DbWatch::COOLDOWN;
    unset($st['streak'][$c['id']], $st['alerts'][$c['id']], $st['held'][$c['id']]);
    $st = DbWatch::event($st, $now, 'rolled_back', $ev);
    $save($st);
    return [$st, true];
};

switch ($cmd) {
    case 'status':
        $p = DbWatch::present($st, $now);
        echo 'المتابعة التلقائية: ', DbWatch::modeLabel($p['mode']), "\n";
        echo '  ', match ($p['status']) {
            'off'        => 'لا يُفحص شيء',
            'collecting' => 'يجمع القياس. أول حكم بعد 3 أيام متتالية على الأقل',
            'watching'   => 'تغيير تحت المراقبة',
            'attention'  => 'يوجد ما يحتاج نظرك',
            'stale'      => 'الفحص اليومي متوقف، راجع cron',
            default      => 'لا شيء يحتاج تغييراً',
        }, "\n";
        if (is_array($p['last'])) {
            echo '  آخر فحص: ', date('Y-m-d H:i', (int) $p['last']['at']),
                is_numeric($p['last']['reads_per_hour']) ? ' · قراءات القرص ' . round((float) $p['last']['reads_per_hour']) . '/ساعة في آخر يوم' : '', "\n";
        }
        foreach ($p['alerts'] as $a) {
            echo "  - {$a['title']} (منذ {$a['days']} فحوص)", $a['suggested'] !== null ? ": {$a['key']} من {$a['current']} إلى {$a['suggested']}" : '',
                $a['held'] !== null ? ". {$a['held']}" : '', "\n";
        }
        foreach (array_slice($p['events'], 0, 5) as $e) {
            echo '    ', date('m-d H:i', (int) $e['at']), "  {$e['text']}\n";
        }
        echo $p['change'] !== null && $p['change']['can_undo'] ? "للتراجع عن آخر تغيير: raad db watch undo\n" : '';
        exit(0);

    case 'off':
    case 'alert':
    case 'safe':
        if ($st['mode'] !== $cmd) {
            $st['mode'] = $cmd;
            $st['held'] = [];
            $save(DbWatch::event($st, $now, 'mode', ['mode' => $cmd]));
        } else {
            $save($st);
        }
        echo 'وضع المتابعة: ', DbWatch::modeLabel($cmd), "\n";
        if ($cmd === 'off' && ($st['change']['state'] ?? '') === 'watching') {
            echo "آخر تغيير باقٍ بلا مراقبة. للتراجع عنه: raad db watch undo\n";
        }
        exit(0);

    case 'undo':
        if (!DbWatch::canUndo($st)) {
            echo "لا تغيير من المتابعة يمكن التراجع عنه\n";
            exit(1);
        }
        $c    = $st['change'];
        $live = $liveValue($c['key']);
        if ($live === null) {
            fwrite(STDERR, "قاعدة البيانات لا تستجيب\n");
            exit(1);
        }
        if (!DbTuning::sameValue($c['key'], $live, $c['new'])) {
            $st['change']['state'] = 'replaced';
            $save(DbWatch::event($st, $now, 'replaced', ['key' => $c['key']]));
            echo "تغيّرت القيمة بعد تغيير رعد، فلا تراجع حتى لا يضيع التعديل الأحدث\n";
            exit(1);
        }
        [$st, $ok] = $rollback($st, 'user');
        echo $ok ? DbWatch::eventText(end($st['events'])) . "\n" : "فشل التراجع، والقيمة الحالية باقية\n";
        exit($ok ? 0 : 1);

    case 'tick':
        break;

    default:
        exit(2);
}

// ── من cron كل ساعة ─────────────────────────────────────────────────────────
if ($st['mode'] === 'off') {
    exit(0);
}

// 1) حراسة الذاكرة بعد آخر تغيير: ثلاث قراءات، فلحظة ضغط واحدة لا تكفي
if (($st['change']['state'] ?? '') === 'watching') {
    $readings = [];
    for ($i = 0; $i < 3; $i++) {
        $readings[] = $memory();
        if (DbWatch::guard($st, $readings, $now) === null) {
            break;
        }
        $i < 2 && usleep((int) (getenv('RAAD_WATCH_PAUSE_MS') ?: 10000) * 1000);
    }
    if (($why = DbWatch::guard($st, $readings, $now)) !== null) {
        $live = $liveValue($st['change']['key']);
        if ($live === null) {
            exit(0);    // الخادم لا يستجيب الآن: الساعة التالية
        }
        if (DbTuning::sameValue($st['change']['key'], $live, $st['change']['new'])) {
            [$st] = $rollback($st, $why);
            $text = DbWatch::eventText(end($st['events']));
            (int) ($st['change']['fails'] ?? 0) < 2 && $notify(...DbWatch::notice('rolled_back', $text));   // فشل متكرر: رسالة واحدة
            echo $text, "\n";
            exit(0);
        }
    }
}

// 2) الفحص اليومي في أهدأ ساعة
$load = [];
try {
    $q = DB::getInstance($dir . '/metrics.db')->getPdo()->query(
        "SELECT CAST(strftime('%H', ts) AS INTEGER) h, AVG(cpu_load_1m) l FROM metric_sample WHERE ts > datetime('now', '-7 days') AND cpu_load_1m IS NOT NULL GROUP BY h");
    foreach ($q as $row) {
        $load[(int) $row['h']] = (float) $row['l'];
    }
} catch (Throwable) {
    // بلا قياسات: الساعة الافتراضية
}
if (!DbWatch::due($st, $now, DbWatch::quietHour($load))) {
    exit(0);
}
$d      = $diagnostics(DbWatch::baseline($st, $now));
$diag   = $d->collect();
$sample = $d->sample();
if ($sample === null || ($diag['server']['running'] ?? false) !== true) {
    fwrite(STDERR, "قاعدة البيانات لا تستجيب، فلا فحص\n");
    exit(1);
}
$mem = $memory();
[$st, $new] = DbWatch::observe($st, $diag, $sample, $mem, $now);

// 3) الحكم على تغيير مرّ عليه يوم
if (($st['change']['state'] ?? '') === 'watching') {
    $c    = $st['change'];
    $live = $diag['settings'][$c['key']]['value'] ?? null;
    if (!is_scalar($live) || !DbTuning::sameValue($c['key'], (string) $live, $c['new'])) {
        $st['change']['state'] = 'replaced';
        $st = DbWatch::event($st, $now, 'replaced', ['key' => $c['key']]);
    } elseif ($st['last']['ready'] && $now - (int) $c['at'] >= DbWatch::MIN_WINDOW) {
        $st['change']['after'] = DbWatch::metric($c['id'], $diag['health']);
        if (DbWatch::isWorse($c, $st['change']['after'])) {
            [$st] = $rollback($st, 'worse');
            $text = DbWatch::eventText(end($st['events']));
            (int) ($st['change']['fails'] ?? 0) < 2 && $notify(...DbWatch::notice('rolled_back', $text));   // فشل متكرر: رسالة واحدة
            echo $text, "\n";
            exit(0);
        }
        // الأرقام جيدة، والحراسة تكمل أيامها الثلاثة
        if ($now - (int) $c['at'] >= DbWatch::GUARD_SECONDS) {
            $st['change']['state'] = 'confirmed';
            $st = DbWatch::event($st, $now, 'confirmed', ['key' => $c['key'], 'new' => $c['new']]);
        }
    }
}

$choice = null;
if ($st['mode'] === 'safe' && $st['last']['ready']) {
    [$st, $choice] = DbWatch::pick($st, $diag, $mem, $now);
}
$save($st);
echo 'فحص يومي: ', $st['last']['ready'] ? count($st['alerts']) . ' تنبيه' : 'يجمع القياس', "\n";

if ($choice !== null) {
    // 4) تغيير واحد: يُكتب «تحت المراقبة» قبل التنفيذ، فلا يبقى بلا حراسة لو انقطع السكربت
    $ev = ['key' => $choice['key'], 'old' => $choice['old'], 'new' => $choice['new']];
    $st['change'] = $choice + ['at' => $now, 'state' => 'watching', 'swap_mb' => $mem['swap_mb'],
                               'before' => DbWatch::metric($choice['id'], $diag['health'])];
    $save($st);
    $r = $tune($choice['key'], $choice['new'], 'auto_tuner', 'db_watch: ' . $choice['id']);
    if ($r['ok']) {
        // الخادم قد يقرّب القيمة: ما يُراقَب ويُقارن هو القيمة الحيّة
        $st['change']['new']    = DbTuning::validateOne($choice['key'], $r['live']);
        $st['change']['log_id'] = $r['log_id'];
        unset($st['streak'][$choice['id']], $st['alerts'][$choice['id']]);
        $st  = DbWatch::event($st, $now, 'applied', ['new' => $st['change']['new']] + $ev);
        $new = array_values(array_diff($new, [$choice['id']]));
    } else {
        // db_tune.sh أعاد الملفات إن فشل. إن كتبها ورفض الخادم القيمة حيّاً تُعاد القيمة القديمة
        $tune($choice['key'], $choice['old'], 'auto_tuner', 'db_watch: not_live');
        $st['change']['state']      = 'failed';
        $st['cool'][$choice['key']] = $now + DbWatch::COOLDOWN;
        $st = DbWatch::event($st, $now, 'apply_failed', $ev);
        fwrite(STDERR, $r['output'] . "\n");
    }
    $save($st);
    $text = DbWatch::eventText(end($st['events']));
    $notify(...DbWatch::notice($r['ok'] ? 'applied' : 'apply_failed', $text));
    echo $text, "\n";
}
if ($new !== []) {
    $notice = DbWatch::notice('attention', '', $new);
    $notify(...$notice);
    echo $notice[1], "\n";
}
exit(0);
