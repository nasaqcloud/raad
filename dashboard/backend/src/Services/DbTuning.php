<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;

/**
 * DbTuning — منطق «⚙️ ضبط MariaDB» (بلا تنفيذ): قائمة بيضاء بمدى لكل مفتاح، تحقق صارم،
 * فصل المتغيّرات الحيّة (SET GLOBAL) عن الثابتة (تحتاج إعادة تشغيل)، القيم المقترحة مع سببها
 * (من محرك التوصيات نفسه)، وبوابة خطر الذاكرة المبنية على ميزانية السيرفر كله لا على نسبة من RAM.
 *
 * التنفيذ في modules/db_tuner/db_tune.sh عبر CommandRunner::run().
 */
final class DbTuning
{
    public const SCRIPT = 'db_tune';

    /** نوع المفتاح: size (بايت مع K/M/G) · int · num (عشري) · enum · path */
    public const KEYS = [
        'innodb_buffer_pool_size'        => ['type' => 'size', 'min' => 33554432,  'max' => 68719476736, 'dynamic' => false,
                                             'live_since' => ['mariadb' => [10, 2], 'mysql' => [5, 7]]],
        'key_buffer_size'                => ['type' => 'size', 'min' => 0,         'max' => 17179869184, 'dynamic' => true],
        'max_connections'                => ['type' => 'int',  'min' => 10,        'max' => 10000,       'dynamic' => true],
        'tmp_table_size'                 => ['type' => 'size', 'min' => 1048576,   'max' => 4294967296,  'dynamic' => true],
        'max_heap_table_size'            => ['type' => 'size', 'min' => 16384,     'max' => 4294967296,  'dynamic' => true],
        'slow_query_log'                 => ['type' => 'enum', 'values' => ['ON', 'OFF'],                'dynamic' => true],
        'long_query_time'                => ['type' => 'num',  'min' => 0.0,       'max' => 3600.0,      'dynamic' => true],
        'slow_query_log_file'            => ['type' => 'path',                                            'dynamic' => true],
        'innodb_log_file_size'           => ['type' => 'size', 'min' => 4194304,   'max' => 17179869184, 'dynamic' => false,
                                             'live_since' => ['mariadb' => [10, 9]]],
        'innodb_flush_log_at_trx_commit' => ['type' => 'enum', 'values' => ['0', '1', '2'],              'dynamic' => true],
        'query_cache_size'               => ['type' => 'size', 'min' => 0,         'max' => 1073741824,  'dynamic' => true],
        'query_cache_type'               => ['type' => 'enum', 'values' => ['ON', 'OFF', 'DEMAND'],      'dynamic' => false],
        'table_open_cache'               => ['type' => 'int',  'min' => 400,       'max' => 1000000,     'dynamic' => true],
        'thread_cache_size'              => ['type' => 'int',  'min' => 0,         'max' => 16384,       'dynamic' => true],
    ];

    /** المفاتيح التي تدخل في حساب الذاكرة العامة */
    public const MEMORY_GLOBAL = ['innodb_buffer_pool_size', 'key_buffer_size', 'query_cache_size'];

    /** سقف الذاكرة الملتزمة (من MemTotal) الذي يستدعي تأكيداً صريحاً */
    public const RAM_LIMIT_SHARE = 0.85;

    /** أقصى عدد إعدادات في طلب واحد */
    public const MAX_SETTINGS = 14;

    /** مسار سجل البطء المسموح: مطلق، بلا .. ، بامتداد log */
    private const RE_PATH = '#^/[A-Za-z0-9._/-]{1,200}$#';

    /**
     * تحقق صارم + تطبيع. يعيد خريطة {المفتاح: القيمة المطبَّعة} بترتيب KEYS.
     *
     * @return array<string, string>
     */
    public static function validate(mixed $settings): array
    {
        if (!is_array($settings) || $settings === [] || array_is_list($settings)) {
            throw new InvalidArgumentException(Lang::t('settings مطلوب ككائن {المفتاح: القيمة}'));
        }
        if (count($settings) > self::MAX_SETTINGS) {
            throw new InvalidArgumentException(Lang::t('عدد الإعدادات أكبر من {0}', self::MAX_SETTINGS));
        }
        $out = [];
        foreach ($settings as $k => $v) {
            if (!is_string($k) || !array_key_exists($k, self::KEYS)) {
                throw new InvalidArgumentException(Lang::t('مفتاح غير مسموح: {0}', self::clip((string) $k)));
            }
            $out[$k] = self::validateOne($k, $v);
        }
        $sorted = [];
        foreach (array_keys(self::KEYS) as $k) {
            if (array_key_exists($k, $out)) {
                $sorted[$k] = $out[$k];
            }
        }
        self::crossCheck($sorted);
        return $sorted;
    }

    public static function validateOne(string $key, mixed $v): string
    {
        $rule = self::KEYS[$key];
        if (is_bool($v)) {
            throw new InvalidArgumentException(Lang::t('{0}: قيمة غير صالحة', $key));
        }
        if (is_int($v) || is_float($v)) {
            $v = is_float($v) ? rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.') : (string) $v;
        }
        if (!is_string($v)) {
            throw new InvalidArgumentException(Lang::t('{0}: القيمة يجب أن تكون نصاً أو عدداً', $key));
        }
        $v = trim($v);
        if ($v === '' || strlen($v) > 220) {
            throw new InvalidArgumentException(Lang::t('{0}: قيمة فارغة أو طويلة جداً', $key));
        }

        switch ($rule['type']) {
            case 'enum':
                foreach ($rule['values'] as $allowed) {
                    if (strcasecmp($v, $allowed) === 0) {
                        return $allowed;   // القيمة من القائمة الثابتة لا من نص المستخدم
                    }
                }
                // ON/OFF تُقبل أيضاً كـ 1/0
                if ($rule['values'] === ['ON', 'OFF']) {
                    if ($v === '1') {
                        return 'ON';
                    }
                    if ($v === '0') {
                        return 'OFF';
                    }
                }
                throw new InvalidArgumentException(Lang::t('{0}: القيم المسموحة {1}', $key, implode(' | ', $rule['values'])));

            case 'int':
                if (!preg_match('/^(0|[1-9]\d{0,9})$/', $v)) {
                    throw new InvalidArgumentException(Lang::t('{0}: عدد صحيح مطلوب', $key));
                }
                $n = (int) $v;
                if ($n < $rule['min'] || $n > $rule['max']) {
                    throw new InvalidArgumentException(Lang::t('{0}: خارج المدى {1}–{2}', $key, $rule['min'], $rule['max']));
                }
                return (string) $n;

            case 'num':
                if (!preg_match('/^\d{1,6}(\.\d{1,6})?$/', $v)) {
                    throw new InvalidArgumentException(Lang::t('{0}: عدد مطلوب (بلا إشارة)', $key));
                }
                $f = (float) $v;
                if ($f < $rule['min'] || $f > $rule['max']) {
                    throw new InvalidArgumentException(Lang::t('{0}: خارج المدى {1}–{2}', $key, $rule['min'], $rule['max']));
                }
                return rtrim(rtrim(number_format($f, 6, '.', ''), '0'), '.') ?: '0';

            case 'size':
                $b = DbDiagnostics::parseBytes($v);
                if ($b === null) {
                    throw new InvalidArgumentException(Lang::t('{0}: حجم غير صالح (أمثلة: 128M، 1G، 134217728)', $key));
                }
                if ($b < $rule['min'] || $b > $rule['max']) {
                    throw new InvalidArgumentException(Lang::t('{0}: خارج المدى {1}–{2}', $key, DbDiagnostics::humanBytes($rule['min']), DbDiagnostics::humanBytes($rule['max'])));
                }
                return self::canonicalSize($b);

            case 'path':
                if (!preg_match(self::RE_PATH, $v) || str_contains($v, '..') || str_contains($v, '//')) {
                    throw new InvalidArgumentException(Lang::t('{0}: مسار مطلق بسيط مطلوب (بلا .. )', $key));
                }
                if (!str_ends_with($v, '.log')) {
                    throw new InvalidArgumentException(Lang::t('{0}: يجب أن ينتهي بـ .log', $key));
                }
                return $v;
        }
        throw new InvalidArgumentException(Lang::t('{0}: نوع غير معروف', $key));
    }

    /** فحوص بين المفاتيح (تناقضات تُفشل mysqld أو تُبطل المعنى) */
    private static function crossCheck(array $s): void
    {
        if (isset($s['tmp_table_size'], $s['max_heap_table_size'])) {
            $a = DbDiagnostics::parseBytes($s['tmp_table_size']);
            $b = DbDiagnostics::parseBytes($s['max_heap_table_size']);
            if ($a !== null && $b !== null && $a !== $b) {
                throw new InvalidArgumentException(
                    Lang::t('tmp_table_size و max_heap_table_size يجب أن يتساويا (يسود الأصغر منهما فعلياً)'));
            }
        }
        if (isset($s['query_cache_type']) && $s['query_cache_type'] !== 'OFF'
            && isset($s['query_cache_size']) && DbDiagnostics::parseBytes($s['query_cache_size']) === 0) {
            throw new InvalidArgumentException(Lang::t('query_cache_type مفعَّل مع query_cache_size = 0 — تناقض'));
        }
        if (isset($s['slow_query_log']) && $s['slow_query_log'] === 'OFF' && isset($s['long_query_time'])) {
            throw new InvalidArgumentException(Lang::t('long_query_time بلا معنى مع slow_query_log = OFF'));
        }
    }

    /** 134217728 → «128M» */
    public static function canonicalSize(int $b): string
    {
        if ($b === 0) {
            return '0';
        }
        if ($b % 1073741824 === 0) {
            return intdiv($b, 1073741824) . 'G';
        }
        if ($b % 1048576 === 0) {
            return intdiv($b, 1048576) . 'M';
        }
        if ($b % 1024 === 0) {
            return intdiv($b, 1024) . 'K';
        }
        return (string) $b;
    }

    /**
     * @param array<string, string> $settings
     * @return string[] وسائط السكربت key=value
     */
    public static function args(array $settings): array
    {
        $a = [];
        foreach ($settings as $k => $v) {
            $a[] = "{$k}={$v}";
        }
        return $a;
    }

    /**
     * هل يُطبَّق المفتاح بلا إعادة تشغيل على هذا الخادم؟ حجم الـ buffer pool وسجل InnoDB صارا حيّين
     * في إصدارات أحدث (live_since). إصدار مجهول ← الأحوط: يحتاج إعادة تشغيل.
     * هذا للعرض والتخطيط فقط؛ db_tune.sh يسأل الخادم نفسه عند التطبيق.
     *
     * @param array<string, mixed> $server
     */
    public static function isDynamic(string $key, array $server = []): bool
    {
        $rule = self::KEYS[$key];
        if ($rule['dynamic']) {
            return true;
        }
        $since = $rule['live_since'][$server['fork'] ?? ''] ?? null;
        $major = $server['version_major'] ?? null;
        $minor = $server['version_minor'] ?? null;
        return $since !== null && is_int($major) && is_int($minor) && [$major, $minor] >= $since;
    }

    /** @param array<string, mixed> $diag @return array<string, mixed> */
    private static function server(array $diag): array
    {
        return is_array($diag['server'] ?? null) ? $diag['server'] : [];
    }

    /**
     * فصل الحيّ عن الثابت: أيهما يُطبَّق بـ SET GLOBAL وأيهما يحتاج إعادة تشغيل.
     *
     * @param array<string, string> $settings
     * @param array<string, mixed> $server قسم server من التشخيص (النوع والإصدار)
     * @return array{dynamic: string[], static: string[]}
     */
    public static function split(array $settings, array $server = []): array
    {
        $dyn = [];
        $sta = [];
        foreach (array_keys($settings) as $k) {
            if (self::isDynamic($k, $server)) {
                $dyn[] = $k;
            } else {
                $sta[] = $k;
            }
        }
        return ['dynamic' => $dyn, 'static' => $sta];
    }

    /**
     * القيم الحالية ومصادرها من نتيجة التشخيص.
     *
     * @param array<string, mixed> $diag
     * @return array<string, array{value: ?string, bytes: ?int, source: string, file: ?string, pending: bool}>
     */
    public static function current(array $diag): array
    {
        $out = [];
        foreach (array_keys(self::KEYS) as $k) {
            $s = is_array($diag['settings'][$k] ?? null) ? $diag['settings'][$k] : [];
            $out[$k] = [
                'value'   => is_string($s['value'] ?? null) ? $s['value'] : null,
                'bytes'   => is_int($s['bytes'] ?? null) ? $s['bytes'] : null,
                'source'  => (string) ($s['source'] ?? 'default'),
                'file'    => is_string($s['file'] ?? null) ? $s['file'] : null,
                'pending' => ($s['pending'] ?? false) === true,
                'dynamic' => self::isDynamic($k, self::server($diag)),
            ];
        }
        return $out;
    }

    /**
     * القيم المقترحة مع سبب كل منها — من محرك التوصيات نفسه (مصدر حقيقة واحد).
     *
     * @param array<string, mixed> $diag
     * @return array<string, mixed>
     */
    public static function suggest(array $diag): array
    {
        $cur = self::current($diag);
        $sug = [];
        $why = [];
        foreach (is_array($diag['recommendations'] ?? null) ? $diag['recommendations'] : [] as $r) {
            if (!is_array($r) || !is_array($r['suggest'] ?? null)) {
                continue;
            }
            foreach ($r['suggest'] as $k => $v) {
                if (!array_key_exists($k, self::KEYS)) {
                    continue;
                }
                try {
                    $sug[$k] = self::validateOne($k, $v);
                } catch (InvalidArgumentException) {
                    continue;
                }
                $why[$k] = ['id' => $r['id'] ?? null, 'severity' => $r['severity'] ?? null, 'title' => $r['title'] ?? null];
            }
        }
        $suggested = [];
        foreach (array_keys(self::KEYS) as $k) {
            $has = array_key_exists($k, $sug);
            $curVal = $cur[$k]['value'];
            $same = $has && $curVal !== null && self::sameValue($k, $sug[$k], $curVal);
            $suggested[$k] = [
                'value'   => $has ? $sug[$k] : $curVal,
                'changed' => $has && !$same,
                'reason'  => $has
                    ? ($why[$k]['title'] ?? Lang::t('مقترح من التوصيات'))
                    : Lang::t('لا تغيير — لا قياس يبرّره'),
                'from'    => $why[$k] ?? null,
                'dynamic' => self::isDynamic($k, self::server($diag)),
            ];
        }
        $limits = self::KEYS;
        foreach (array_keys($limits) as $k) {
            unset($limits[$k]['live_since']);
            $limits[$k]['dynamic'] = self::isDynamic($k, self::server($diag));
        }
        $apply = [];
        foreach ($suggested as $k => $s) {
            if ($s['changed']) {
                $apply[$k] = $s['value'];
            }
        }
        return [
            'current'   => $cur,
            'suggested' => $suggested,
            'apply'     => $apply,
            'split'     => self::split($apply, self::server($diag)),
            'risk'      => self::risk($diag, $apply),
            'limits'    => $limits,
            'budget'    => is_array($diag['budget'] ?? null) ? $diag['budget'] : [],
        ];
    }

    public static function sameValue(string $key, string $a, string $b): bool
    {
        if (self::KEYS[$key]['type'] === 'size') {
            return DbDiagnostics::parseBytes($a) === DbDiagnostics::parseBytes($b);
        }
        if (self::KEYS[$key]['type'] === 'enum') {
            $n = static fn (string $s): string => match (strtoupper(trim($s))) {
                '1' => 'ON', '0' => 'OFF', default => strtoupper(trim($s)),
            };
            return $n($a) === $n($b);
        }
        if (self::KEYS[$key]['type'] === 'num') {
            return is_numeric($a) && is_numeric($b) && abs((float) $a - (float) $b) < 1e-6;
        }
        return $a === $b;
    }

    /**
     * بوابة الخطر: ميزانية الذاكرة بعد تطبيق القيم الجديدة > 85% من MemTotal.
     * (ليست نسبة من RAM مخصَّصة لقاعدة البيانات — بل ما يبقى فعلاً بعد PHP وApache وnginx.)
     *
     * @param array<string, mixed> $diag
     * @param array<string, string> $settings
     * @return array<string, mixed>
     */
    public static function risk(array $diag, array $settings): array
    {
        $b = is_array($diag['budget'] ?? null) ? $diag['budget'] : [];
        $memTotal = (float) ($b['mem_total_mb'] ?? 0);
        $globalMb = (float) ($b['mysql_global_mb'] ?? 0);
        $perConn  = (float) ($b['mysql_per_conn_mb'] ?? 0);
        $maxConn  = (int) ($diag['health']['connections']['max_connections'] ?? 0);

        $deltaGlobal = 0.0;
        $parts = is_array($b['mysql_global_parts'] ?? null) ? $b['mysql_global_parts'] : [];
        foreach (self::MEMORY_GLOBAL as $k) {
            if (!array_key_exists($k, $settings)) {
                continue;
            }
            $new = DbDiagnostics::parseBytes($settings[$k]);
            $old = (int) ($parts[$k] ?? 0);
            if ($new !== null) {
                $deltaGlobal += ($new - $old) / 1048576;
            }
        }
        $newMaxConn = array_key_exists('max_connections', $settings) ? (int) $settings['max_connections'] : $maxConn;
        $newGlobal  = $globalMb + $deltaGlobal;
        $newConn    = $newMaxConn * $perConn;
        $newMysql   = $newGlobal + $newConn;

        $others = (float) ($b['php_worst_mb'] ?? 0) + (float) ($b['apache_rss_mb'] ?? 0)
                + (float) ($b['nginx_rss_mb'] ?? 0) + (float) ($b['other_rss_mb'] ?? 0) + (float) ($b['os_reserve_mb'] ?? DbDiagnostics::OS_RESERVE_MB);
        $committed = $others + $newMysql;
        $limit     = self::RAM_LIMIT_SHARE * $memTotal;
        // تغيير لا يزيد ذاكرة MariaDB ليس خطراً ولو كان السيرفر مثقلاً أصلاً (خفض key_buffer مثلاً)
        $ok        = $memTotal <= 0 || $committed <= $limit || $newMysql <= $globalMb + $maxConn * $perConn + 0.05;

        $msgs = [];
        if (!$ok) {
            $msgs[] = Lang::t('الذاكرة الملتزمة بعد التغيير {0} MB من {1} MB (MariaDB {2} MB = مخازن عامة {3} + أسوأ حالة {4} اتصالاً {5} · PHP {6} · Apache {7} · nginx {8} · خدمات أخرى {9} · نظام {10}) — أكثر من 85% ({11} MB). خطر نفاد الذاكرة وقتل عمليات PHP أو MariaDB نفسه.', round($committed), round($memTotal), round($newMysql), round($newGlobal), $newMaxConn, round($newConn), round((float) ($b['php_worst_mb'] ?? 0)), round((float) ($b['apache_rss_mb'] ?? 0)), round((float) ($b['nginx_rss_mb'] ?? 0)), round((float) ($b['other_rss_mb'] ?? 0)), round((float) ($b['os_reserve_mb'] ?? 0)), round($limit));
        }
        return [
            'mem_total_mb'      => round($memTotal, 1),
            'committed_now_mb'  => round((float) ($b['committed_mb'] ?? 0), 1),
            'committed_new_mb'  => round($committed, 1),
            'limit_mb'          => round($limit, 1),
            'mysql_new_mb'      => round($newMysql, 1),
            'mysql_global_new_mb' => round($newGlobal, 1),
            'mysql_conn_new_mb' => round($newConn, 1),
            'max_connections_new' => $newMaxConn,
            'others_mb'         => round($others, 1),
            'memory_ok'         => $ok,
            'needs_confirm'     => !$ok,
            'messages'          => $msgs,
        ];
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
