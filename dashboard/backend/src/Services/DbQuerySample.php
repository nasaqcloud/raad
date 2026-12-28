<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * عيّنة قصيرة من كل الاستعلامات: كم استعلاماً يحتاج كل طلب، وأيها يتكرر داخل الطلب نفسه.
 *
 * سجل البطء لا يرى هذا: صفحة تشغّل 400 استعلام سريع لا يظهر منها شيء فيه. المصدر ملف general_log
 * مؤقت يكتبه الخادم ثواني معدودة (modules/db_tuner/db_sample.sh) ثم يُحذف. تُقرأ منه الأنماط بلا قيم.
 *
 * ووردبريس (ومعظم تطبيقات PHP) تفتح اتصالاً واحداً لكل طلب، فـ «الاتصال» هنا = الطلب. يُحسب فقط
 * اتصال رأيناه يُفتح ويُغلق داخل العيّنة: المقطوع من أي طرف عدده ناقص.
 */
final class DbQuerySample
{
    public const SECONDS     = ['10', '20', '60'];
    public const FILE        = 'db_sample.json';
    /** سقف الأسطر المحلَّلة، وأقصى أنماط تُحفظ لكل قاعدة أثناء التحليل */
    private const MAX_LINES    = 3000000;
    private const MAX_PATTERNS = 3000;
    private const TOP          = 8;
    /** الاستعلام الأطول من هذا يُقص قبل التطبيع (الباقي قيم) */
    private const SQL_MAX      = 200000;

    /**
     * صيغ السطر: MariaDB ‏«261224 12:00:00\t    12 Query\t…» (والوقت فارغ إن لم تتغيّر الثانية)،
     * وMySQL 8 ‏«2026-12-24T12:00:00.123456Z\t   12 Query\t…».
     */
    private const RE_ENTRY = '/^(?:\d{6}\s+\d{1,2}:\d\d:\d\d|\d{4}-\d\d-\d\dT[\d:.]+(?:Z|[+-]\d\d:\d\d))?\t+\s*(\d+) (Connect|Init DB|Query|Execute|Prepare|Quit|Close stmt|Reset stmt|Field List|Statistics|Ping|Change user|Reset connection|Set option|Fetch|Long Data|Shutdown|Bulk_execute)(?:\t(.*))?$/s';

    /**
     * @param resource $fh
     * @return array{databases: array<int, array<string, mixed>>, queries: int, truncated: bool}
     */
    public static function parse($fh): array
    {
        $threads = [];   // رقم الاتصال → حالته
        $dbs     = [];
        $total   = 0;
        $lines   = 0;
        $cur     = null; // [رقم الاتصال، نص الاستعلام] الذي قد يمتد أسطراً
        $flush = static function () use (&$cur, &$threads, &$total): void {
            if ($cur === null) {
                return;
            }
            [$id, $sql] = $cur;
            $cur = null;
            $total++;
            if (!isset($threads[$id])) {
                return;   // فُتح قبل العيّنة: قاعدته وعدده غير معروفين
            }
            $t = &$threads[$id];
            if (preg_match('/^\s*use\s+`?([A-Za-z0-9_$-]+)`?\s*;?\s*$/i', $sql, $m)) {
                $t['db'] = $m[1];
                return;
            }
            $t['n']++;
            $norm = DbDiagnostics::normalizeQuery(self::stripComments($sql));
            $key  = md5($norm);
            if (!isset($t['q'][$key])) {
                $t['q'][$key] = [0, $norm, WpQueryHints::source($sql)];
            }
            $t['q'][$key][0]++;
            $opt = WpQueryHints::optionWritten($sql);
            if ($opt !== null) {
                $t['w'][$opt] = ($t['w'][$opt] ?? 0) + 1;
            }
        };

        while (($line = fgets($fh, 1048576)) !== false) {
            if (++$lines > self::MAX_LINES) {
                break;
            }
            $line = rtrim($line, "\r\n");
            if (!preg_match(self::RE_ENTRY, $line, $m)) {
                if ($cur !== null && strlen($cur[1]) < self::SQL_MAX) {
                    $cur[1] .= "\n" . $line;
                }
                continue;
            }
            $flush();
            $id  = (int) $m[1];
            $arg = $m[3] ?? '';
            switch ($m[2]) {
                case 'Connect':
                    if (str_starts_with($arg, 'Access denied')) {
                        unset($threads[$id]);
                        break;
                    }
                    $threads[$id] = ['db' => preg_match('/ on (\S+) using /', $arg, $c) ? $c[1] : null, 'n' => 0, 'q' => [], 'w' => []];
                    break;
                case 'Init DB':
                    if (isset($threads[$id]) && $arg !== '') {
                        $threads[$id]['db'] = trim($arg);
                    }
                    break;
                case 'Query':
                case 'Execute':
                    $cur = [$id, $arg];
                    break;
                case 'Quit':
                    if (isset($threads[$id])) {
                        self::close($dbs, $threads[$id]);
                        unset($threads[$id]);
                    }
                    break;
            }
        }
        $flush();

        $out = [];
        foreach ($dbs as $db => $d) {
            $out[] = self::summary((string) $db, $d);
        }
        usort($out, static fn (array $a, array $b): int => $b['queries'] <=> $a['queries']);
        return ['databases' => $out, 'queries' => $total, 'truncated' => $lines > self::MAX_LINES];
    }

    /** @param array<string, mixed> $dbs @param array{db: ?string, n: int, q: array<string, array{0:int,1:string,2:?string}>, w: array<string, int>} $t */
    private static function close(array &$dbs, array $t): void
    {
        if ($t['db'] === null || $t['n'] === 0 || in_array(strtolower($t['db']), DbDiagnostics::SYSTEM_SCHEMAS, true)) {
            return;
        }
        $dbs[$t['db']] ??= ['counts' => [], 'patterns' => [], 'writes' => []];
        $d = &$dbs[$t['db']];
        $d['counts'][] = $t['n'];
        foreach ($t['q'] as $key => [$n, $norm, $hint]) {
            if (!isset($d['patterns'][$key])) {
                if (count($d['patterns']) >= self::MAX_PATTERNS) {
                    continue;
                }
                $d['patterns'][$key] = ['pattern' => $norm, 'hint' => $hint, 'count' => 0, 'requests' => 0, 'max_per_request' => 0];
            }
            $p = &$d['patterns'][$key];
            $p['count'] += $n;
            $p['requests']++;
            $p['max_per_request'] = max($p['max_per_request'], $n);
            unset($p);
        }
        foreach ($t['w'] as $opt => $n) {
            // عدد الطلبات التي كتبته، لا عدد الكتابات
            $d['writes'][$opt] = ($d['writes'][$opt] ?? 0) + 1;
        }
    }

    /** @param array{counts: int[], patterns: array<string, array<string, mixed>>, writes: array<string, int>} $d @return array<string, mixed> */
    private static function summary(string $db, array $d): array
    {
        $c = $d['counts'];
        sort($c);
        $n    = count($c);
        $rows = array_values($d['patterns']);
        foreach ($rows as &$r) {
            $r['per_request'] = round($r['count'] / max(1, $r['requests']), 1);
        }
        unset($r);
        usort($rows, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        // متكرر داخل الطلب الواحد (N+1): الأثر = المرات الزائدة عن مرة واحدة لكل طلب
        $rep = array_values(array_filter($rows, static fn (array $r): bool => $r['per_request'] >= 5));
        usort($rep, static fn (array $a, array $b): int => ($b['count'] - $b['requests']) <=> ($a['count'] - $a['requests']));
        arsort($d['writes']);
        return [
            'database' => $db, 'requests' => $n, 'queries' => array_sum($c),
            'avg' => round(array_sum($c) / max(1, $n), 1), 'median' => $c[intdiv($n, 2)],
            'p95' => $c[(int) floor(($n - 1) * 0.95)], 'max' => $c[$n - 1],
            'top' => array_slice($rows, 0, self::TOP), 'repeated' => array_slice($rep, 0, self::TOP),
            'option_writes' => array_slice($d['writes'], 0, 10, true),
        ];
    }

    /** تعليق في أول الاستعلام قد يحمل مسار الصفحة أو اسم المستخدم */
    private static function stripComments(string $sql): string
    {
        return preg_replace('~^\s*(?:/\*(?!!).*?\*/\s*)+~s', '', $sql) ?? '?';
    }

    /**
     * آخر عيّنة محفوظة، أو null.
     *
     * @return array<string, mixed>|null
     */
    public static function load(string $stateDir, int $now): ?array
    {
        $raw = @file_get_contents($stateDir . '/' . self::FILE, false, null, 0, 2097152);
        $d   = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($d) || !is_int($d['at'] ?? null) || !is_array($d['databases'] ?? null)) {
            return null;
        }
        return $d + ['age_s' => max(0, $now - $d['at'])];
    }
}
