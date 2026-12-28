<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * DbWatch — المتابعة التلقائية لقاعدة البيانات: محرك القرار وحالته (بلا تنفيذ).
 *
 * كل يوم في أهدأ ساعة يُقاس آخر يوم وحده (لا المتوسط منذ الإقلاع)، وتُسأل قواعد DbRecommendations
 * نفسها. نتيجة تتكرر 3 أيام متتالية تصير تنبيهاً، أو تغييراً واحداً في وضع «تطبيق الآمن».
 *
 * الآمن = مفتاح في RULES له اسم، حيّ بلا إعادة تشغيل، لم يضبطه صاحب السيرفر في ملفه، والذاكرة تسمح.
 * لا يعيد تشغيل الخادم، ولا يمس جداول أو فهارس، ولا max_connections.
 *
 * التنفيذ في modules/db_tuner/db_watch.php عبر db_tune.sh نفسه.
 */
final class DbWatch
{
    public const FILE    = 'db_watch.json';
    public const MODES   = ['off', 'alert', 'safe'];
    public const DEFAULT = 'alert';

    /** التوصية ← المفتاح الذي يجوز تطبيقه وحده، أو null = تنبيه فقط. الترتيب أولوية. ما ليس هنا لا يُتابَع */
    public const RULES = [
        'buffer_pool'         => 'innodb_buffer_pool_size',
        'key_buffer_waste'    => 'key_buffer_size',
        'table_open_cache'    => 'table_open_cache',
        'query_cache_harmful' => null,
        'tmp_disk_tables'     => null,
    ];

    /** فحوص متتالية بالنتيجة نفسها قبل أي تنبيه أو تغيير */
    public const STREAK        = 3;
    /** أقل نافذة قياس (ث)، وأقل مدة بين فحصين يوميين */
    public const MIN_WINDOW    = 72000;     // 20 ساعة
    /** فات الموعد الهادئ (السيرفر كان مطفأً): افحص الآن */
    public const MAX_GAP       = 108000;    // 30 ساعة
    public const MIN_UPTIME    = 86400;
    /** مدة حراسة الذاكرة بعد التطبيق */
    public const GUARD_SECONDS = 259200;    // 3 أيام
    /** بعد أي تراجع لا يُعاد المفتاح نفسه */
    public const COOLDOWN      = 2592000;   // 30 يوماً
    /** حد الذاكرة المتاحة: 10% من الكلية، و512 MB على الأقل */
    public const FLOOR_SHARE   = 0.10;
    public const FLOOR_MB      = 512;
    public const SWAP_RISE_MB  = 64;
    public const SWAP_GUARD_MB = 256;
    /** «ساءت»: المعدّل لكل ألف استعلام زاد أكثر من الربع، والعدد في الساعة ملموس */
    public const WORSE_FACTOR  = 1.25;
    public const WORSE_PER_HOUR = 100.0;
    public const DEFAULT_HOUR  = 3;         // UTC

    private const KEEP_SAMPLES = 10;
    private const KEEP_EVENTS  = 30;

    // ── الحالة ──────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public static function load(string $dir): array
    {
        $raw = @file_get_contents($dir . '/' . self::FILE);
        $s   = is_string($raw) ? json_decode($raw, true) : null;
        $s   = is_array($s) ? $s : [];
        $out = ['mode' => in_array($s['mode'] ?? null, self::MODES, true) ? $s['mode'] : self::DEFAULT];
        foreach (['samples', 'streak', 'alerts', 'held', 'cool', 'events'] as $k) {
            $out[$k] = is_array($s[$k] ?? null) ? $s[$k] : [];
        }
        $out['change'] = is_array($s['change'] ?? null) ? $s['change'] : null;
        $out['last']   = is_array($s['last'] ?? null) ? $s['last'] : null;
        return $out;
    }

    /** @param array<string, mixed> $st */
    public static function save(string $dir, array $st): bool
    {
        $tmp = $dir . '/.' . self::FILE . '.' . getmypid();
        $old = umask(0077);
        $ok  = @file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) !== false
            && @rename($tmp, $dir . '/' . self::FILE);
        umask($old);
        if (!$ok) {
            @unlink($tmp);
        }
        return $ok;
    }

    /** @param array<string, mixed> $st @param array<string, mixed> $data @return array<string, mixed> */
    public static function event(array $st, int $now, string $type, array $data = []): array
    {
        $st['events'][] = ['at' => $now, 'type' => $type] + $data;
        $st['events']   = array_slice($st['events'], -self::KEEP_EVENTS);
        return $st;
    }

    // ── الموعد والنافذة ─────────────────────────────────────────────────────

    /** أهدأ ساعة (UTC) من متوسط الحمل لكل ساعة، وإلا الافتراضية @param array<int|string, float> $loadByHour */
    public static function quietHour(array $loadByHour): int
    {
        if (count($loadByHour) < 20) {
            return self::DEFAULT_HOUR;
        }
        asort($loadByHour);
        return (int) array_key_first($loadByHour);
    }

    /** هل حان الفحص اليومي؟ @param array<string, mixed> $st */
    public static function due(array $st, int $now, int $quietHour): bool
    {
        $last = $st['samples'] === [] ? null : (int) (end($st['samples'])['at'] ?? 0);
        if ($last === null || $last > $now) {
            return true;
        }
        $age = $now - $last;
        return $age >= self::MAX_GAP || ($age >= self::MIN_WINDOW && (int) gmdate('G', $now) === $quietHour);
    }

    /** أحدث قياس عمره 20 ساعة أو أكثر @param array<string, mixed> $st @return array<string, mixed>|null */
    public static function baseline(array $st, int $now): ?array
    {
        foreach (array_reverse($st['samples']) as $s) {
            if (is_array($s) && $now - (int) ($s['at'] ?? $now) >= self::MIN_WINDOW) {
                return $s;
            }
        }
        return null;
    }

    // ── الفحص اليومي ────────────────────────────────────────────────────────

    /**
     * ما تقوله القواعد عن هذه النافذة، من القائمة المتابَعة وحدها.
     *
     * @param array<string, mixed> $diag
     * @return array<string, array{key: ?string, value: ?string, blocked: bool}>
     */
    public static function findings(array $diag): array
    {
        $out = [];
        foreach (is_array($diag['recommendations'] ?? null) ? $diag['recommendations'] : [] as $r) {
            $id = $r['id'] ?? '';
            if (!array_key_exists($id, self::RULES) || in_array($r['verdict'] ?? '', ['no_change'], true)) {
                continue;
            }
            $key = self::RULES[$id];
            $v   = $key !== null ? ($r['suggest'][$key] ?? null) : null;
            $out[$id] = ['key' => $key, 'value' => $v !== null ? DbTuning::validateOne($key, $v) : null,
                         'blocked' => ($r['verdict'] ?? '') === 'blocked'];
        }
        return $out;
    }

    /**
     * يسجّل فحص اليوم: القياس، وعدد الأيام المتتالية لكل نتيجة، والتنبيهات التي بدأت أو انتهت.
     *
     * @param array<string, mixed> $st
     * @param array<string, mixed> $diag نتيجة collect() بنافذة آخر يوم (window_hours = null: لا نافذة صالحة)
     * @param array{at: int, counters: array<string, int>} $sample
     * @param array{available_mb: float, total_mb: float, swap_mb: float} $mem
     * @return array{0: array<string, mixed>, 1: string[]} الحالة، ومعرّفات التنبيهات الجديدة
     */
    public static function observe(array $st, array $diag, array $sample, array $mem, int $now): array
    {
        $window = is_numeric($diag['window_hours'] ?? null) ? (float) $diag['window_hours'] : null;
        $new    = [];
        $ready  = $window !== null && $sample['counters']['uptime'] >= self::MIN_UPTIME;
        if ($window === null && self::baseline($st, $now) !== null) {
            $st['samples'] = [];    // أُعيد تشغيل الخادم: ما قبله لا يُقارن به
            $st['streak']  = [];
        }
        if ($ready) {
            $found = self::findings($diag);
            $st['streak'] = array_map(static fn (string $id): int => (int) ($st['streak'][$id] ?? 0) + 1, array_combine(array_keys($found), array_keys($found)));
            foreach (array_keys($st['alerts']) as $id) {
                if (!isset($found[$id])) {
                    unset($st['alerts'][$id], $st['held'][$id]);
                    $st = self::event($st, $now, 'cleared', ['id' => $id]);
                }
            }
            foreach ($found as $id => $f) {
                if ($st['streak'][$id] < self::STREAK) {
                    continue;
                }
                if (!isset($st['alerts'][$id])) {
                    $new[] = $id;
                    $st    = self::event($st, $now, 'alert', ['id' => $id]);
                }
                $st['alerts'][$id] = ['since' => $st['alerts'][$id]['since'] ?? $now, 'days' => $st['streak'][$id],
                    'key' => $f['key'], 'current' => $f['key'] !== null ? ($diag['settings'][$f['key']]['value'] ?? null) : null,
                    'suggested' => $f['value'], 'blocked' => $f['blocked']];
            }
        }
        $st['samples'][] = $sample + ['swap_mb' => $mem['swap_mb']];
        $st['samples']   = array_slice($st['samples'], -self::KEEP_SAMPLES);
        $st['last']      = ['at' => $now, 'ready' => $ready, 'window_hours' => $window,
            'reads_per_hour' => $ready ? ($diag['health']['buffer_pool']['reads_per_hour'] ?? null) : null,
            'pool_used_pct'  => $diag['health']['buffer_pool']['used_pct'] ?? null,
            'available_mb'   => round($mem['available_mb'])];
        return [$st, $new];
    }

    /**
     * التغيير الآمن الواحد لهذا اليوم، أو null. سبب انتظار كل نتيجة يُكتب في held.
     *
     * @param array<string, mixed> $st بعد observe()
     * @param array<string, mixed> $diag
     * @param array{available_mb: float, total_mb: float, swap_mb: float} $mem
     * @return array{0: array<string, mixed>, 1: array{id: string, key: string, old: string, new: string}|null}
     */
    public static function pick(array $st, array $diag, array $mem, int $now): array
    {
        $st['held'] = [];
        $chosen     = null;
        foreach (array_keys(self::RULES) as $id) {
            $a = $st['alerts'][$id] ?? null;
            if (!is_array($a)) {
                continue;
            }
            $new = null;
            $why = self::holdReason($st, $id, $a, $diag, $mem, $now, $new);
            if ($why === null && $chosen !== null) {
                $why = 'one_at_a_time';
            }
            if ($why !== null) {
                $st['held'][$id] = $why;
                continue;
            }
            $chosen = ['id' => $id, 'key' => $a['key'], 'old' => DbTuning::validateOne($a['key'], $a['current']), 'new' => $new];
        }
        return [$st, $chosen];
    }

    /**
     * @param array<string, mixed> $st
     * @param array<string, mixed> $a
     * @param array<string, mixed> $diag
     * @param array{available_mb: float, total_mb: float, swap_mb: float} $mem
     */
    private static function holdReason(array $st, string $id, array $a, array $diag, array $mem, int $now, ?string &$new): ?string
    {
        $key = $a['key'] ?? null;
        if ($key === null) {
            return 'manual';
        }
        if (!empty($a['blocked']) || !is_string($a['suggested'] ?? null) || !is_scalar($a['current'] ?? null)) {
            return 'no_memory';
        }
        $server  = is_array($diag['server'] ?? null) ? $diag['server'] : [];
        $setting = is_array($diag['settings'][$key] ?? null) ? $diag['settings'][$key] : [];
        $isPool  = $key === 'innodb_buffer_pool_size';
        $cur     = (int) ($setting['bytes'] ?? 0);
        if (($setting['source'] ?? '') === 'file' && !($isPool && $cur <= DbFirstSetup::POOL_DEFAULT)) {
            return 'owner';
        }
        if (!empty($setting['pending']) || !DbTuning::isDynamic($key, $server)) {
            return 'restart';
        }
        if ((int) ($st['cool'][$key] ?? 0) > $now) {
            return 'cooldown';
        }
        if (($st['change']['state'] ?? '') === 'watching') {
            return 'one_at_a_time';
        }
        $new  = $a['suggested'];
        $grow = 0.0;
        if ($isPool) {
            // الضعف على الأكثر، بمضاعف يقبله الخادم كما هو
            $want = min((int) DbDiagnostics::parseBytes($new), $cur * 2);
            $step = DbFirstSetup::poolStep($server, $want);
            $want = intdiv($want, $step) * $step;
            if ($cur <= 0 || $want - $cur < DbRecommendations::POOL_MIN_STEP) {
                return 'no_memory';
            }
            $new  = DbTuning::canonicalSize($want);
            $grow = ($want - $cur) / 1048576;
        } elseif ($key === 'table_open_cache') {
            $files = (int) ($diag['health']['table_cache']['open_files_limit'] ?? 0);
            $conns = (int) ($diag['health']['connections']['max_connections'] ?? 0);
            if ((int) $new <= $cur || $files < (int) $new * 2 + $conns) {
                return 'files_limit';
            }
        }
        if ($mem['available_mb'] - $grow < self::floorMb($mem['total_mb'])) {
            return 'no_memory';
        }
        $prev = count($st['samples']) >= 2 ? $st['samples'][count($st['samples']) - 2] : null;
        if ($prev === null || $mem['swap_mb'] - (float) ($prev['swap_mb'] ?? 0) > self::SWAP_RISE_MB) {
            return 'swap';
        }
        return DbTuning::risk($diag, [$key => $new])['needs_confirm'] ? 'no_memory' : null;
    }

    // ── بعد التطبيق ─────────────────────────────────────────────────────────

    public static function floorMb(float $totalMb): float
    {
        return max((float) self::FLOOR_MB, $totalMb * self::FLOOR_SHARE);
    }

    /** الرقم الذي يُحكم به على التغيير @param array<string, mixed> $health @return array{rate: float, per_hour: float}|null */
    public static function metric(string $id, array $health): ?array
    {
        $n = match ($id) {
            'buffer_pool'      => $health['buffer_pool']['disk_reads'] ?? null,
            'key_buffer_waste' => $health['key_buffer']['disk_reads'] ?? null,
            'table_open_cache' => $health['table_cache']['misses'] ?? null,
            default            => null,
        };
        $q = (int) ($health['rates']['questions'] ?? 0);
        $h = (int) ($health['rates']['uptime_s'] ?? 0) / 3600;
        return is_int($n) && $q > 0 && $h > 0 ? ['rate' => round($n / $q * 1000, 4), 'per_hour' => round($n / $h, 1)] : null;
    }

    /** @param array<string, mixed> $change @param array{rate: float, per_hour: float}|null $after */
    public static function isWorse(array $change, ?array $after): bool
    {
        $before = $change['before'] ?? null;
        return is_array($before) && $after !== null && $after['per_hour'] >= self::WORSE_PER_HOUR
            && $after['rate'] > (float) $before['rate'] * self::WORSE_FACTOR;
    }

    /**
     * حراسة الذاكرة بين الفحوص اليومية: سبب التراجع أو null.
     *
     * @param array<string, mixed> $st
     * @param list<array{available_mb: float, total_mb: float, swap_mb: float}> $readings قراءات متتابعة: لحظة واحدة لا تكفي
     */
    public static function guard(array $st, array $readings, int $now): ?string
    {
        $c = $st['change'];
        if (($c['state'] ?? '') !== 'watching' || $readings === [] || $now - (int) $c['at'] > self::GUARD_SECONDS) {
            return null;
        }
        $low = $swap = true;
        foreach ($readings as $m) {
            $low  = $low && $m['available_mb'] < self::floorMb($m['total_mb']);
            $swap = $swap && $m['swap_mb'] - (float) ($c['swap_mb'] ?? 0) > self::SWAP_GUARD_MB;
        }
        return $low ? 'memory_low' : ($swap ? 'swap_rise' : null);
    }

    // ── العرض (الواجهة وسطر الأوامر والتنبيه) ──────────────────────────────

    public static function title(string $id): string
    {
        return match ($id) {
            'buffer_pool'         => Lang::t('ذاكرة قاعدة البيانات أصغر من حاجتها'),
            'key_buffer_waste'    => Lang::t('ذاكرة محجوزة لجداول MyISAM بلا استعمال'),
            'table_open_cache'    => Lang::t('كاش الجداول المفتوحة صغير'),
            'query_cache_harmful' => Lang::t('كاش الاستعلامات مفعَّل ويبطئ السيرفر'),
            'tmp_disk_tables'     => Lang::t('جداول مؤقتة كثيرة تُكتب على القرص'),
            default               => $id,
        };
    }

    public static function reason(string $code): string
    {
        return match ($code) {
            'manual'        => Lang::t('يحتاج قرارك، ولا يطبّقه رعد وحده'),
            'no_memory'     => Lang::t('الذاكرة المتاحة لا تسمح الآن'),
            'owner'         => Lang::t('ضبطه صاحب السيرفر في ملفه، فلا يغيّره رعد وحده'),
            'restart'       => Lang::t('يحتاج إعادة تشغيل قاعدة البيانات، ورعد لا يفعلها وحده'),
            'cooldown'      => Lang::t('جُرّب وتُراجع عنه، ولا يُعاد قبل 30 يوماً'),
            'one_at_a_time' => Lang::t('ينتظر: تغيير واحد فقط كل مرة'),
            'files_limit'   => Lang::t('حد الملفات المفتوحة (open_files_limit) لا يسمح'),
            'swap'          => Lang::t('استعمال swap يزيد، فالذاكرة ليست مستقرة'),
            'memory_low'    => Lang::t('قلّت الذاكرة المتاحة عن الحد'),
            'swap_rise'     => Lang::t('زاد استعمال swap بعد التغيير'),
            'worse'         => Lang::t('ساءت الأرقام بعد التغيير'),
            'user'          => Lang::t('بطلب منك'),
            'not_live'      => Lang::t('لم يقبل الخادم القيمة الجديدة'),
            default         => $code,
        };
    }

    public static function human(?string $key, mixed $v): string
    {
        if (!is_scalar($v) || $v === '') {
            return '—';
        }
        return $key !== null && DbTuning::KEYS[$key]['type'] === 'size'
            ? (string) (DbDiagnostics::humanBytes(DbDiagnostics::parseBytes((string) $v)) ?? $v) : (string) $v;
    }

    /** @param array<string, mixed> $e @param bool $isolate للواجهة: «512 MB» لا تنقلب داخل جملة عربية */
    public static function eventText(array $e, bool $isolate = false): string
    {
        $iso = static fn (string $v): string => $isolate ? "\u{2066}{$v}\u{2069}" : $v;
        $k   = is_string($e['key'] ?? null) && isset(DbTuning::KEYS[$e['key']]) ? $e['key'] : null;
        $old = $iso(self::human($k, $e['old'] ?? null));
        $new = $iso(self::human($k, $e['new'] ?? null));
        return match ($e['type'] ?? '') {
            'alert'           => Lang::t('تنبيه: {0}', self::title((string) $e['id'])),
            'cleared'         => Lang::t('انتهى: {0}', self::title((string) $e['id'])),
            'applied'         => Lang::t('طبّق رعد {0}: من {1} إلى {2}', (string) $k, $old, $new),
            'confirmed'       => Lang::t('ثبت {0} = {1}: الأرقام بعد 3 أيام جيدة', (string) $k, $new),
            'rolled_back'     => Lang::t('أُعيد {0} إلى {1}. السبب: {2}', (string) $k, $old, self::reason((string) ($e['reason'] ?? ''))),
            'rollback_failed' => Lang::t('فشلت إعادة {0} إلى {1} — راجعه يدوياً', (string) $k, $old),
            'apply_failed'    => Lang::t('فشل تطبيق {0} = {1}، ولم يتغير شيء', (string) $k, $new),
            'replaced'        => Lang::t('تغيّرت قيمة {0} يدوياً، فتوقفت متابعة تغيير رعد', (string) $k),
            'mode'            => Lang::t('وضع المتابعة: {0}', self::modeLabel((string) ($e['mode'] ?? ''))),
            default           => (string) ($e['type'] ?? ''),
        };
    }

    public static function modeLabel(string $mode): string
    {
        return match ($mode) {
            'off'   => Lang::t('متوقفة'),
            'safe'  => Lang::t('تطبيق الآمن'),
            default => Lang::t('تنبيه فقط'),
        };
    }

    /**
     * رسالة Telegram أو البريد (بلغة الواجهة).
     *
     * @param string[] $ids تنبيهات اليوم الجديدة، لنوع attention وحده
     * @return array{0: string, 1: string} العنوان والنص
     */
    public static function notice(string $type, string $text = '', array $ids = []): array
    {
        return match ($type) {
            'applied'     => [Lang::t('رعد غيّر إعداداً في قاعدة البيانات'), $text . "\n" . Lang::t('للتراجع: raad db watch undo')],
            'apply_failed' => [Lang::t('لم يُطبَّق إعداد في قاعدة البيانات'), $text],
            'rolled_back' => [Lang::t('رعد أعاد إعداداً في قاعدة البيانات'), $text],
            default       => [Lang::t('قاعدة البيانات تحتاج نظرة'),
                implode("\n", array_map(static fn (string $id): string => '- ' . self::title($id), $ids)) . "\n" . Lang::t('التفاصيل: صفحة قواعد البيانات في رعد')],
        };
    }

    /** هل يمكن التراجع عن آخر تغيير؟ @param array<string, mixed> $st */
    public static function canUndo(array $st): bool
    {
        return in_array($st['change']['state'] ?? '', ['watching', 'confirmed'], true);
    }

    /** هل صف سجل التغييرات هذا هو آخر تغيير للمتابعة وما زال قائماً؟ @param array<string, mixed> $st */
    public static function ownsChange(array $st, int $logId): bool
    {
        return $logId > 0 && (int) ($st['change']['log_id'] ?? 0) === $logId && self::canUndo($st);
    }

    /** @param array<string, mixed> $st @return array<string, mixed> */
    public static function present(array $st, int $now): array
    {
        $alerts = [];
        foreach ($st['alerts'] as $id => $a) {
            $alerts[] = ['id' => $id, 'title' => self::title((string) $id), 'days' => (int) $a['days'], 'key' => $a['key'],
                'current' => $a['key'] !== null ? self::human($a['key'], $a['current'] ?? null) : null,
                'suggested' => is_string($a['suggested'] ?? null) ? self::human($a['key'], $a['suggested']) : null,
                'held' => $st['mode'] === 'safe' && isset($st['held'][$id]) ? self::reason($st['held'][$id]) : null];
        }
        $c     = $st['change'];
        $last  = $st['last'];
        $first = $st['samples'][0]['at'] ?? null;
        $status = match (true) {
            $st['mode'] === 'off'                    => 'off',
            ($c['state'] ?? '') === 'watching'       => 'watching',
            $alerts !== []                           => 'attention',
            $last === null || $last['ready'] !== true => 'collecting',
            $now - (int) $last['at'] > 2 * self::MAX_GAP => 'stale',
            default                                  => 'ok',
        };
        return [
            'mode' => $st['mode'], 'status' => $status, 'last' => $last, 'since' => $first,
            'alerts' => $alerts,
            'change' => $c === null ? null : ['key' => $c['key'], 'old' => self::human($c['key'], $c['old']), 'new' => self::human($c['key'], $c['new']),
                'at' => $c['at'], 'state' => $c['state'], 'can_undo' => self::canUndo($st),
                'before' => $c['before']['per_hour'] ?? null, 'after' => $c['after']['per_hour'] ?? null],
            'events' => array_map(static fn (array $e): array => ['at' => $e['at'], 'text' => self::eventText($e, true)], array_reverse(array_slice($st['events'], -8))),
        ];
    }
}
