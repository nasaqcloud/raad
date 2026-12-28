<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * DbRecommendations — محرك قواعد «تشخيص قواعد البيانات»: يحوّل الأرقام المقيسة إلى توصيات
 * عربية مع الشدة والأدلة. لا يغيّر شيئاً — نص فقط.
 *
 * المبدأ الذي وُلد منه هذا الملف: السكربت القديم (tune_mysql.sh) كان يختار القيم من حجم
 * الذاكرة وحدها، فيرفع innodb_buffer_pool_size إلى 1.4 GB على سيرفر نسبة إصابته 99.99997%
 * ويترك 128 MB من key_buffer_size مهدورة تماماً. هنا لا قاعدة تقترح رقماً دون أن تذكر
 * القياس الذي بُني عليه — وقاعدة buffer_pool تقول صراحةً «لا ترفع» حين لا يوجد ما يُكسب.
 *
 * المدخل: نتيجة DbDiagnostics::collect().
 * المخرج: [{id, severity: critical|warning|info|ok, title, detail, evidence{}, suggest{}}].
 * قيم suggest بصيغة DbTuning المقبولة (128M / ON / 30) لا بصيغة العرض — DbTuning::suggest
 * يمرّرها عبر validateOne، وأي قيمة لا تجتازه تُسقَط بصمت.
 */
final class DbRecommendations
{
    /** key_buffer_size من هذا فأعلى يستحق المراجعة (بايت) */
    public const KEY_BUFFER_MIN     = 67108864;      // 64 MB
    /** طلبات مفاتيح MyISAM/ساعة أقل من هذا = حِمل MyISAM مُهمَل */
    public const KEY_REQ_PER_HOUR   = 100.0;
    /** نسبة استخدام كتل key_buffer الأقل من هذا = الذاكرة محجوزة بلا عمل */
    public const KEY_USED_PCT       = 1.0;
    public const KEY_SUGGEST_MYISAM = 16777216;      // 16 MB (توجد بيانات MyISAM)
    public const KEY_SUGGEST_NONE   = 8388608;       // 8 MB (لا بيانات MyISAM إطلاقاً)

    /** long_query_time من هذا فأعلى = السجل لا يرى شيئاً عملياً */
    public const LQT_TOO_HIGH       = 5.0;
    public const LQT_SUGGESTED      = 2.0;

    /** نسبة إصابة الـ buffer pool من هذا فأعلى = لا فائدة من الرفع */
    public const POOL_HIT_EXCELLENT = 99.9;
    /** تحت هذه النسبة القرص يُقرأ فعلاً → الرفع مبرَّر */
    public const POOL_HIT_LOW       = 99.0;
    /** pool ممتلئ (نسبة الصفحات المستخدمة) */
    public const POOL_FULL_PCT      = 95.0;
    /** قراءات قرص/ساعة تُعدّ «متصاعدة» مع pool ممتلئ */
    public const POOL_READS_PER_HOUR = 100.0;
    /** أصغر زيادة تستحق التطبيق (بايت) */
    public const POOL_MIN_STEP      = 67108864;      // 64 MB
    /** صفحات قُرئت من القرص ÷ سعة الـ pool: فوق هذا فالبيانات تُطرد وتُعاد قراءتها، مهما كانت نسبة الإصابة */
    public const POOL_CHURN_FACTOR  = 3.0;
    /** ومع الطرد: قراءة في الثانية تكفي ليكون الرفع مفيداً */
    public const POOL_CHURN_READS_PER_HOUR = 3600.0;
    /** نصيب الـ pool من الذاكرة المتبقية في خطوة واحدة */
    public const POOL_FREE_SHARE    = 0.5;
    /** ربع الصفحات فارغ (و128 MB على الأقل): لا شيء يُطرد، فالقراءات السابقة من قبل الرفع أو من الإحماء */
    public const POOL_ROOMY_SHARE   = 0.25;
    public const POOL_ROOMY_BYTES   = 134217728;
    /** لا معنى لتجاوز حجم بيانات InnoDB نفسها (× هذا المعامل) */
    public const POOL_DATA_FACTOR   = 1.10;

    /** ذروة الاتصالات كنسبة من الحد — تحتها الحد مبالغ فيه */
    public const CONN_PEAK_PCT      = 25.0;
    /** لا تقترح أقل من ذروة × هذا */
    public const CONN_PEAK_FACTOR   = 3;
    /** ولا أقل من هذا إطلاقاً */
    public const CONN_MIN           = 30;

    /** نصيب القرص من الجداول المؤقتة الذي يستحق تحذيراً */
    public const TMP_DISK_PCT       = 25.0;
    /** أدنى عدد جداول مؤقتة قبل الحكم على النسبة */
    public const TMP_MIN_SAMPLES    = 1000;

    /** autoload: بايت أو صفوف تستحق تحذيراً */
    public const WP_AUTOLOAD_BYTES  = 204800;        // 200 KB
    public const WP_AUTOLOAD_ROWS   = 300;

    /** كتابات/ثانية من هذا فأعلى = حِمل كتابة حقيقي (لقاعدة flush_log_at_trx_commit) */
    public const WRITES_PER_S       = 2.0;

    /** نسبة إخفاقات كاش الجداول التي تستحق ذكراً */
    public const TOC_MISS_PCT       = 1.0;
    public const TOC_MIN_MISSES     = 1000;

    /** سقف الذاكرة الملتزمة قبل أن يُعدّ أي رفع خطراً */
    public const RAM_LIMIT_SHARE    = 0.85;

    private const SEVERITY_ORDER = ['critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];

    /**
     * @param array<string, mixed> $diag
     * @param string[] $notes
     * @return array<int, array<string, mixed>>
     */
    public static function evaluate(array $diag, array &$notes = []): array
    {
        $recs = [];
        $server = is_array($diag['server'] ?? null) ? $diag['server'] : [];
        if (($server['running'] ?? false) !== true) {
            $notes[] = Lang::t('الخادم غير متاح — لا توصيات (لا أرقام حيّة تُبنى عليها)');
            return $recs;
        }
        $h = is_array($diag['health'] ?? null) ? $diag['health'] : [];

        self::keyBufferWaste($diag, $h, $recs);
        self::slowLogOff($diag, $recs);
        self::bufferPool($diag, $h, $recs);
        self::maxConnections($diag, $h, $recs);
        self::tmpDiskTables($diag, $h, $recs);
        self::wpAutoload($diag, $recs);
        self::queryCache($diag, $server, $recs);
        self::flushLogAtTrxCommit($diag, $h, $recs);
        self::logFileSize($diag, $h, $recs);
        self::tableOpenCache($diag, $h, $recs);
        DbWpRules::evaluate($diag, $recs);
        DbAudit::evaluate($diag, $recs);

        usort($recs, static fn (array $a, array $b): int =>
            [self::SEVERITY_ORDER[$a['severity']] ?? 9, $a['id']] <=> [self::SEVERITY_ORDER[$b['severity']] ?? 9, $b['id']]);
        return $recs;
    }

    /**
     * @param array<string, mixed> $evidence
     * @param array<string, mixed> $suggest  {المتغيّر: القيمة} — ما يُملأ في نموذج الضبط
     * @param array<int, array<string, mixed>> $recs
     */
    private static function add(array &$recs, string $id, string $severity, string $title, string $detail,
                                array $evidence, array $suggest = [], string $verdict = 'change'): void
    {
        $recs[] = ['id' => $id, 'severity' => $severity, 'title' => $title, 'detail' => $detail,
                   'evidence' => $evidence, 'suggest' => $suggest, 'verdict' => $verdict];
    }

    /** @param array<string, mixed> $d */
    private static function set(array $d, string $name): ?string
    {
        $v = $d['settings'][$name]['value'] ?? null;
        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : null);
    }

    private static function bytesOf(array $d, string $name): ?int
    {
        $b = $d['settings'][$name]['bytes'] ?? null;
        return is_int($b) ? $b : DbDiagnostics::parseBytes(self::set($d, $name));
    }

    private static function mb(?int $bytes): string
    {
        return $bytes === null ? Lang::t('؟') : (string) round($bytes / 1048576, 1);
    }

    // ── 1) key_buffer مهدور ────────────────────────────────────────────────

    private static function keyBufferWaste(array $d, array $h, array &$recs): void
    {
        $kb = is_array($h['key_buffer'] ?? null) ? $h['key_buffer'] : [];
        $size = $kb['size_bytes'] ?? null;
        if (!is_int($size) || $size < self::KEY_BUFFER_MIN) {
            return;
        }
        $perHour = $kb['requests_per_hour'] ?? null;
        $usedPct = $kb['used_pct'] ?? null;
        $idle = (is_numeric($perHour) && (float) $perHour < self::KEY_REQ_PER_HOUR)
             || (is_numeric($usedPct) && (float) $usedPct < self::KEY_USED_PCT);
        if (!$idle) {
            return;
        }
        $myisamMb = 0.0;
        foreach (is_array($d['storage']['engines'] ?? null) ? $d['storage']['engines'] : [] as $e) {
            if (strcasecmp((string) ($e['engine'] ?? ''), 'MyISAM') === 0 || strcasecmp((string) ($e['engine'] ?? ''), 'Aria') === 0) {
                $myisamMb += (float) ($e['mb'] ?? 0);
            }
        }
        $suggested = $myisamMb > 0 ? self::KEY_SUGGEST_MYISAM : self::KEY_SUGGEST_NONE;
        if ($suggested >= $size) {
            return;
        }
        $freedMb = round(($size - $suggested) / 1048576, 1);
        $detail = Lang::t('key_buffer_size محجوز عند {0} لكن MyISAM لا يكاد يُقرأ: {1} طلب مفاتيح منذ إقلاع الخادم{2}، و{3} كتلة مستخدمة من {4}. {5} خفضه يحرّر {6} MB للذاكرة المشتركة (PHP وApache) بلا أي خسارة مقيسة.', DbDiagnostics::humanBytes($size), (is_numeric($kb['read_requests'] ?? null) ? (int) $kb['read_requests'] : Lang::t('؟')), (is_numeric($perHour) ? Lang::t(' ({0}/ساعة)', $perHour) : ''), (is_numeric($kb['blocks_used'] ?? null) ? (int) $kb['blocks_used'] : Lang::t('؟')), (is_numeric($kb['blocks_total'] ?? null) ? (int) $kb['blocks_total'] : Lang::t('؟')), ($myisamMb > 0
                ? Lang::t('توجد بيانات MyISAM ({0} MB) لكنها ساكنة — 16 MB تكفيها.', round($myisamMb))
                : Lang::t('لا توجد بيانات MyISAM إطلاقاً — 8 MB تكفي لجداول النظام.')), $freedMb);
        self::add($recs, 'key_buffer_waste', 'warning', Lang::t('key_buffer_size مهدور — {0} MB بلا عمل', $freedMb), $detail, [
            'key_buffer_size'   => $size,
            'key_buffer_size_h' => DbDiagnostics::humanBytes($size),
            'read_requests'     => $kb['read_requests'] ?? null,
            'requests_per_hour' => $perHour,
            'blocks_used'       => $kb['blocks_used'] ?? null,
            'blocks_total'      => $kb['blocks_total'] ?? null,
            'used_pct'          => $usedPct,
            'myisam_mb'         => round($myisamMb, 1),
            'suggested'         => $suggested,
            'suggested_h'       => DbDiagnostics::humanBytes($suggested),
            'freed_mb'          => $freedMb,
        ], ['key_buffer_size' => DbTuning::canonicalSize($suggested)]);
    }

    // ── 2) سجل البطء مطفأ ──────────────────────────────────────────────────

    private static function slowLogOff(array $d, array &$recs): void
    {
        $sl  = is_array($d['slowlog'] ?? null) ? $d['slowlog'] : [];
        $on  = ($sl['enabled'] ?? false) === true;
        $lqt = is_numeric($sl['long_query_time'] ?? null) ? (float) $sl['long_query_time'] : null;
        if ($on && ($lqt === null || $lqt < self::LQT_TOO_HIGH)) {
            return;
        }
        $sev = $on ? 'info' : 'warning';
        $why = $on
            ? Lang::t('سجل الاستعلامات البطيئة يعمل لكن long_query_time = {0} ثانية: استعلام يستغرق 3 ثوانٍ لا يُسجَّل، فالسجل عملياً فارغ.', $lqt)
            : Lang::t('سجل الاستعلامات البطيئة مطفأ، فلا توجد أي وسيلة لمعرفة أين يذهب وقت قاعدة البيانات.');
        $detail = Lang::t('{0} تشغيله على 2 ثانية لا يكلّف شيئاً حين تكون الاستعلامات البطيئة قليلة (لا يُكتب سطر إلا عند تجاوز الحد)، وهو المصدر الوحيد الذي يحوّل «الموقع بطيء» إلى استعلام باسمه وجدوله. راجعه بعد يوم: الأنماط العشرة الأولى تكشف عادةً إضافة واحدة أو فهرساً ناقصاً.', $why);
        self::add($recs, 'slow_log_off', $sev, $on ? Lang::t('long_query_time مرتفع جداً') : Lang::t('سجل الاستعلامات البطيئة مطفأ'), $detail, [
            'slow_query_log'   => $on ? 'ON' : 'OFF',
            'long_query_time'  => $lqt,
            'slow_queries'     => $sl['slow_queries'] ?? null,
            'suggested_seconds' => self::LQT_SUGGESTED,
        ], ['slow_query_log' => 'ON', 'long_query_time' => self::LQT_SUGGESTED]);
    }

    // ── 3) buffer pool — في الاتجاهين ──────────────────────────────────────

    /**
     * أكبر حجم buffer pool تسمح به ميزانية الذاكرة (لا نسبة ثابتة من RAM).
     *
     * @param array<string, mixed> $diag
     * @return array{cap_bytes: ?int, free_mb: float, data_bytes: ?int, limited_by: string}
     */
    public static function bufferPoolCap(array $diag): array
    {
        $b   = is_array($diag['budget'] ?? null) ? $diag['budget'] : [];
        $cur = $diag['health']['buffer_pool']['size_bytes'] ?? null;
        $free = (float) ($b['free_mb'] ?? 0);
        // الأصغر من المتبقي في أسوأ حالة ومن المتاح الآن، ونصفه فقط: الميزانية تقدير، والباقي هامش
        $avail = is_numeric($b['mem_available_mb'] ?? null) ? (float) $b['mem_available_mb'] : $free;
        $room  = max(0.0, min($free, $avail)) * self::POOL_FREE_SHARE;
        $cap  = is_int($cur) ? $cur + (int) round($room * 1048576) : null;
        $limited = 'budget';
        $dataBytes = null;
        foreach (is_array($diag['storage']['engines'] ?? null) ? $diag['storage']['engines'] : [] as $e) {
            if (strcasecmp((string) ($e['engine'] ?? ''), 'InnoDB') === 0) {
                $dataBytes = (int) ($e['bytes'] ?? 0);
            }
        }
        if ($cap !== null && $dataBytes !== null && $dataBytes > 0) {
            $dataCap = (int) round($dataBytes * self::POOL_DATA_FACTOR);
            if ($dataCap < $cap) {
                $cap = $dataCap;
                $limited = 'data_size';
            }
        }
        return ['cap_bytes' => $cap, 'free_mb' => round($free, 1), 'data_bytes' => $dataBytes, 'limited_by' => $limited];
    }

    private static function bufferPool(array $d, array $h, array &$recs): void
    {
        $bp = is_array($h['buffer_pool'] ?? null) ? $h['buffer_pool'] : [];
        $hit  = is_numeric($bp['hit_rate'] ?? null) ? (float) $bp['hit_rate'] : null;
        $size = $bp['size_bytes'] ?? null;
        $usedPct = is_numeric($bp['used_pct'] ?? null) ? (float) $bp['used_pct'] : null;
        $full = $usedPct !== null ? $usedPct >= self::POOL_FULL_PCT : null;
        if ($hit === null || !is_int($size)) {
            return;
        }
        $ev = [
            'hit_rate'      => $hit,
            'read_requests' => $bp['read_requests'] ?? null,
            'disk_reads'    => $bp['disk_reads'] ?? null,
            'reads_per_hour' => $bp['reads_per_hour'] ?? null,
            'size'          => $size,
            'size_h'        => DbDiagnostics::humanBytes($size),
            'used_bytes'    => $bp['used_bytes'] ?? null,
            'used_h'        => DbDiagnostics::humanBytes(is_int($bp['used_bytes'] ?? null) ? $bp['used_bytes'] : null),
            'used_pct'      => $usedPct,
            'full'          => $full,
        ];

        // نسبة الإصابة وحدها تخدع: 99.94% من مليارات الطلبات قد تعني عشرات الآلاف من قراءات القرص كل
        // ساعة. وInnoDB يُبقي صفحات حرة عمداً، فـ «غير ممتلئ» لا تعني أن البيانات تسع. الدليل القاطع:
        // قُرئ من القرص أضعاف سعة الـ pool ← الصفحات تُطرد ثم تُقرأ من جديد.
        $readsPerHour = is_numeric($bp['reads_per_hour'] ?? null) ? (float) $bp['reads_per_hour'] : 0.0;
        $pages = is_numeric($bp['pages_total'] ?? null) ? (float) $bp['pages_total'] : 0.0;
        $reads = is_numeric($bp['disk_reads'] ?? null) ? (float) $bp['disk_reads'] : 0.0;
        // العدّادات متوسط منذ الإقلاع: بعد رفع الـ pool حيّاً تبقى قراءات الحجم القديم فيها أياماً
        $freePages = is_numeric($bp['pages_free'] ?? null) ? (float) $bp['pages_free'] : 0.0;
        $roomy = $pages > 0 && $freePages >= $pages * self::POOL_ROOMY_SHARE
            && $freePages * (float) ($bp['page_size'] ?? 16384) >= self::POOL_ROOMY_BYTES;
        $churn = !$roomy && $pages > 0 && $reads >= $pages * self::POOL_CHURN_FACTOR && $readsPerHour >= self::POOL_CHURN_READS_PER_HOUR;
        $ev['churn'] = $churn;

        // (أ) لا ترفع: الإصابة ممتازة والـ pool غير ممتلئ ولا يُعاد تدوير صفحاته
        if ($hit >= self::POOL_HIT_EXCELLENT && $full === false && !$churn) {
            $days = is_numeric($d['health']['rates']['uptime_days'] ?? null) ? (float) $d['health']['rates']['uptime_days'] : null;
            $detail = Lang::t('نسبة إصابة الـ buffer pool {0}% — {1} قراءة قرص فقط مقابل {2} طلب{3}، والمستخدم منه فعلاً {4} من {5} ({6}%). رفع innodb_buffer_pool_size هنا يسحب ذاكرة من PHP-FPM مقابل صفر مكسب: البيانات الساخنة كلها في الذاكرة أصلاً والـ pool لم يمتلئ بعد. أي أداة تقترح رقماً من حجم الذاكرة وحدها (نسبة مئوية من RAM) تخطئ هنا.', self::pct($hit), (is_numeric($bp['disk_reads'] ?? null) ? (int) $bp['disk_reads'] : Lang::t('؟')), (is_numeric($bp['read_requests'] ?? null) ? number_format((int) $bp['read_requests']) : Lang::t('؟')), ($days !== null ? Lang::t(' خلال {0} يوم', $days) : ''), ($ev['used_h'] ?? Lang::t('؟')), DbDiagnostics::humanBytes($size), $usedPct);
            self::add($recs, 'buffer_pool', 'ok', Lang::t('innodb_buffer_pool_size مناسب — لا ترفعه'), $detail, $ev, [], 'no_change');
            return;
        }

        // (ب) ارفع: الإصابة منخفضة، أو الصفحات تُطرد وتُعاد، أو ممتلئ والقراءات تتصاعد
        $shouldRaise = !$roomy && ($hit < self::POOL_HIT_LOW || $churn || ($full === true && $readsPerHour >= self::POOL_READS_PER_HOUR));
        if (!$shouldRaise) {
            return;
        }
        $cap = self::bufferPoolCap($d);
        $capBytes = $cap['cap_bytes'];
        if ($capBytes !== null && $cap['limited_by'] === 'data_size' && $capBytes - $size < self::POOL_MIN_STEP) {
            return;   // الـ pool يسع بيانات InnoDB كلها: لا مكسب من الرفع، والذاكرة ليست السبب
        }
        if ($capBytes === null || $capBytes - $size < self::POOL_MIN_STEP) {
            $detail = Lang::t('نسبة الإصابة {0}% والـ pool {1}، لكن ميزانية الذاكرة لا تسمح بالرفع: المتبقي {2} MB بعد PHP وApache وnginx وMariaDB وبقية الخدمات. الحل هنا ليس ذاكرة أكثر لقاعدة البيانات بل تقليل ما يستهلكه غيرها أولاً (أو ذاكرة أكبر للسيرفر).', self::pct($hit), ($full ? Lang::t('ممتلئ') : Lang::t('غير ممتلئ')), $cap['free_mb']);
            self::add($recs, 'buffer_pool', 'warning', Lang::t('innodb_buffer_pool_size صغير لكن لا ذاكرة متاحة'), $detail,
                $ev + ['budget_free_mb' => $cap['free_mb'], 'cap' => $capBytes], [], 'blocked');
            return;
        }
        $suggested = (int) (intdiv($capBytes, self::POOL_MIN_STEP) * self::POOL_MIN_STEP);
        $detail = Lang::t('نسبة الإصابة {0}% ({1} قراءة قرص{2}){3} — هنا الرفع مبرَّر فعلاً. الحدّ ليس نسبة من الذاكرة بل ما تسمح به الميزانية: المتبقي {4} MB بعد أسوأ حالة PHP وApache وnginx وMariaDB وبقية الخدمات، ونصفه على الأكثر في خطوة واحدة{5} → {6}.{7}', self::pct($hit), (is_numeric($bp['disk_reads'] ?? null) ? number_format((int) $bp['disk_reads']) : Lang::t('؟')), ($readsPerHour > 0 ? Lang::t('، {0}/ساعة', $readsPerHour) : ''), ($full ? Lang::t(' والـ pool ممتلئ ({0}% من صفحاته مشغولة)', $usedPct)
            : ($churn ? Lang::t(' والبيانات تُطرد من الـ pool وتُعاد قراءتها (قُرئ من القرص {0} ضعف سعته)', round($reads / $pages)) : '')), $cap['free_mb'], ($cap['limited_by'] === 'data_size' ? Lang::t('، والسقف الأعلى هو حجم بيانات InnoDB نفسها (لا معنى لتجاوزه)') : ''), DbDiagnostics::humanBytes($suggested), self::restartNote($d, 'innodb_buffer_pool_size'));
        self::add($recs, 'buffer_pool', 'warning', Lang::t('ارفع innodb_buffer_pool_size إلى {0}', DbDiagnostics::humanBytes($suggested)), $detail,
            $ev + ['budget_free_mb' => $cap['free_mb'], 'cap' => $capBytes, 'limited_by' => $cap['limited_by'],
                   'suggested' => $suggested, 'suggested_h' => DbDiagnostics::humanBytes($suggested)],
            ['innodb_buffer_pool_size' => DbTuning::canonicalSize($suggested)], 'raise');
    }

    /** تنبيه إعادة التشغيل حيث يلزم فقط: إصدارات حديثة تغيّر القيمة حيّة */
    private static function restartNote(array $d, string $key): string
    {
        return DbTuning::isDynamic($key, is_array($d['server'] ?? null) ? $d['server'] : [])
            ? Lang::t(' يُطبَّق فوراً بلا إعادة تشغيل.') : Lang::t(' تغييره يتطلب إعادة تشغيل MariaDB.');
    }

    private static function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 5, '.', ''), '0'), '.');
    }

    // ── 4) max_connections مبالغ فيه ───────────────────────────────────────

    private static function maxConnections(array $d, array $h, array &$recs): void
    {
        $c = is_array($h['connections'] ?? null) ? $h['connections'] : [];
        $max  = $c['max_connections'] ?? null;
        $peak = $c['peak_used'] ?? null;
        $pct  = $c['peak_pct'] ?? null;
        if (!is_int($max) || !is_int($peak) || !is_numeric($pct) || (float) $pct > self::CONN_PEAK_PCT) {
            return;
        }
        $suggested = max(self::CONN_MIN, $peak * self::CONN_PEAK_FACTOR);
        if ($suggested >= $max) {
            return;
        }
        $perConn = (float) ($c['per_conn_mb'] ?? 0);
        $now = round($max * $perConn, 1);
        $new = round($suggested * $perConn, 1);
        $detail = Lang::t('أقصى ما استُخدم فعلاً منذ إقلاع الخادم {0} اتصالاً من {1} مسموح ({2}%). كل اتصال قد يحجز {3} MB من المخازن الخاصة (sort + read + read_rnd + join + thread_stack)، فأسوأ حالة اليوم {4} MB مقابل {5} MB عند {6}. هذا لا يسرّع استعلاماً واحداً، لكنه يجعل أسوأ حالة الذاكرة رقماً واقعياً بدل رقم ورقي، ويترك مساحة أوسع لبقية الخدمات. القيمة المقترحة = ذروتك × 3 (بحدّ أدنى 30) — هامش وفير.', $peak, $max, $pct, $perConn, $now, $new, $suggested);
        self::add($recs, 'max_connections_oversized', 'info', Lang::t('max_connections أكبر بكثير من الذروة الحقيقية'), $detail, [
            'max_connections'  => $max,
            'peak_used'        => $peak,
            'peak_pct'         => $pct,
            'per_conn_mb'      => $perConn,
            'worst_case_now_mb' => $now,
            'worst_case_new_mb' => $new,
            'suggested'        => $suggested,
        ], ['max_connections' => $suggested]);
    }

    // ── 5) الجداول المؤقتة على القرص ───────────────────────────────────────

    private static function tmpDiskTables(array $d, array $h, array &$recs): void
    {
        $t = is_array($h['temp_tables'] ?? null) ? $h['temp_tables'] : [];
        $pct = $t['disk_pct'] ?? null;
        $created = $t['created'] ?? null;
        if (!is_numeric($pct) || (float) $pct < self::TMP_DISK_PCT) {
            return;
        }
        if (!is_int($created) || $created < self::TMP_MIN_SAMPLES) {
            return;
        }
        $budget = is_array($d['budget'] ?? null) ? $d['budget'] : [];
        $free   = (float) ($budget['free_mb'] ?? 0);
        $cur    = $t['tmp_table_size'] ?? null;
        $maxHeap = $t['max_heap_table_size'] ?? null;
        $effective = ($cur !== null && $maxHeap !== null) ? min($cur, $maxHeap) : ($cur ?? $maxHeap);
        $suggest = [];
        $canRaise = $free > 64 && is_int($effective) && $effective < 67108864;
        if ($canRaise) {
            $suggest = ['tmp_table_size' => '64M', 'max_heap_table_size' => '64M'];
        }
        $detail = Lang::t('{0} من {1} جدولاً مؤقتاً ({2}%) كُتبت على القرص. في ووردبريس السبب الأغلب ليس صِغَر tmp_table_size بل أعمدة TEXT/BLOB في الاستعلام: جدول مؤقت يحوي عموداً من هذا النوع ينزل إلى القرص مهما كان الحجم المسموح، لذلك رفع tmp_table_size وحده قد لا يغيّر شيئاً — ولا يجوز تقديمه على أنه الحل. العلاج الحقيقي: تشغيل سجل البطء ورؤية أي استعلام يصنعها (غالباً postmeta أو options)، ثم كاش كائنات (Redis) يمنع تكرارها أصلاً. {3}', (int) $t['on_disk'], $created, $pct, ($canRaise
                ? Lang::t('الميزانية تسمح برفع tmp_table_size و max_heap_table_size معاً إلى 64M كمحاولة (الاثنان معاً وإلا ساد الأصغر) — قد لا تساعد.')
                : Lang::t('الميزانية لا تسمح برفعها الآن ({0} MB متبقية) — ابدأ بسجل البطء والكاش.', round($free))));
        self::add($recs, 'tmp_disk_tables', 'warning', Lang::t('نصف الجداول المؤقتة تقريباً تُكتب على القرص'), $detail, [
            'created_tmp_tables'      => $created,
            'created_tmp_disk_tables' => $t['on_disk'] ?? null,
            'disk_pct'                => $pct,
            'tmp_table_size'          => $cur,
            'tmp_table_size_h'        => DbDiagnostics::humanBytes(is_int($cur) ? $cur : null),
            'max_heap_table_size'     => $maxHeap,
            'effective'               => $effective,
            'budget_free_mb'          => round($free, 1),
            'may_not_help'            => true,
        ], $suggest);
    }

    // ── 6) autoload ووردبريس ───────────────────────────────────────────────

    private static function wpAutoload(array $d, array &$recs): void
    {
        foreach (is_array($d['wordpress']['sites'] ?? null) ? $d['wordpress']['sites'] : [] as $site) {
            if (!is_array($site)) {
                continue;
            }
            $bytes = (int) ($site['autoload_bytes'] ?? 0);
            $rows  = (int) ($site['autoload_rows'] ?? 0);
            if ($bytes < self::WP_AUTOLOAD_BYTES && $rows < self::WP_AUTOLOAD_ROWS) {
                continue;
            }
            $top = [];
            foreach (array_slice(is_array($site['top_options'] ?? null) ? $site['top_options'] : [], 0, 3) as $o) {
                $top[] = (string) ($o['option'] ?? '') . ' (' . ($o['kb'] ?? 0) . ' KB)';
            }
            $detail = Lang::t('الجدول {0}.{1} يحمّل {2} خياراً بحجم {3} KB في كل طلب — قبل أي استعلام آخر، ولكل زائر وكل طلب admin-ajax وكل نبضة wp-cron. {4}الأغلب بقايا إضافات مُزالة (transients قديمة وخيارات لم تُحذف عند الإلغاء). العلاج: تنظيف خيارات autoload غير المستعملة، ثم كاش كائنات (Redis) يجعل القراءة مرة واحدة لا في كل طلب. لاحظ البادئة المخصصة للجدول — لا تفترض wp_.', $site['database'], $site['table'], $rows, round($bytes / 1024, 1), ($top !== [] ? Lang::t('الأثقل: {0}. ', implode(Lang::t('، '), $top)) : ''));
            self::add($recs, 'wp_autoload', 'warning',
                Lang::t('autoload ثقيل في {0} ({1} KB في كل طلب)', $site['database'], round($bytes / 1024)), $detail, [
                    'database'       => $site['database'] ?? null,
                    'table'          => $site['table'] ?? null,
                    'prefix'         => $site['prefix'] ?? null,
                    'autoload_rows'  => $rows,
                    'autoload_bytes' => $bytes,
                    'autoload_kb'    => round($bytes / 1024, 1),
                    'top_options'    => array_slice(is_array($site['top_options'] ?? null) ? $site['top_options'] : [], 0, 5),
                    'threshold_kb'   => round(self::WP_AUTOLOAD_BYTES / 1024),
                    'threshold_rows' => self::WP_AUTOLOAD_ROWS,
                ]);
        }
    }

    // ── 7) كاش الاستعلامات ضار ─────────────────────────────────────────────

    private static function queryCache(array $d, array $server, array &$recs): void
    {
        $type = self::set($d, 'query_cache_type');
        $size = self::bytesOf($d, 'query_cache_size');
        if ($type === null || $size === null || $size <= 0) {
            return;
        }
        $t = strtoupper(trim($type));
        if ($t === 'OFF' || $t === '0') {
            return;
        }
        $fork  = $server['fork'] ?? null;
        $major = $server['version_major'] ?? null;
        $minor = $server['version_minor'] ?? null;
        $applies = $fork === 'mariadb' && is_int($major)
            && ($major > 10 || ($major === 10 && is_int($minor) && $minor >= 1));
        if (!$applies) {
            return;
        }
        $detail = Lang::t('query_cache_type = {0} وquery_cache_size = {1}. كاش الاستعلامات في MariaDB يحمي نفسه بقفل عام واحد: كل كتابة على جدول تُبطل كل نتائجه المخزَّنة، وكل قراءة تتنافس على القفل نفسه. على أكثر من نواة واحدة ومع ووردبريس (كتابة مستمرة في options وpostmeta) يتحوّل إلى عنق زجاجة يبطّئ بدل أن يسرّع — ولهذا أُلغي كلياً من MySQL 8. أطفئه (query_cache_type = OFF و query_cache_size = 0) واستعمل كاش كائنات على مستوى التطبيق بدلاً منه.', $t, DbDiagnostics::humanBytes($size));
        self::add($recs, 'query_cache_harmful', 'warning', Lang::t('كاش الاستعلامات مفعَّل — أطفئه'), $detail, [
            'query_cache_type' => $t,
            'query_cache_size' => $size,
            'query_cache_size_h' => DbDiagnostics::humanBytes($size),
            'fork'    => $fork,
            'version' => $server['version'] ?? null,
        ], ['query_cache_type' => 'OFF', 'query_cache_size' => '0']);
    }

    // ── 8) innodb_flush_log_at_trx_commit ──────────────────────────────────

    private static function flushLogAtTrxCommit(array $d, array $h, array &$recs): void
    {
        $v = self::set($d, 'innodb_flush_log_at_trx_commit');
        if ($v === null || trim($v) !== '1') {
            return;
        }
        $wps = $h['rates']['writes_per_s'] ?? null;
        if (!is_numeric($wps) || (float) $wps < self::WRITES_PER_S) {
            return;
        }
        $detail = Lang::t('القيمة 1 تعني: كل عملية COMMIT تنتظر كتابة فعلية على القرص (fsync). بمعدّل {0} كتابة/ثانية هذا ثمن حقيقي في زمن الاستجابة. القيمة 2 تكتب السجل في كل COMMIT لكن تترك المزامنة للنظام مرة كل ثانية — أسرع ملموساً، والثمن صريح: عند انقطاع كهرباء أو انهيار للنظام قد تُفقد آخر ثانية من المعاملات المؤكَّدة، أي طلبات ووردبريس أو مدفوعات أكّدتها للمستخدم بالفعل. لا نوصي بها تلقائياً ولا نصفها بأنها «مجانية» — القرار قرارك بحسب ما يحمله هذا السيرفر. (انهيار عملية mysqld وحدها لا يفقد شيئاً بالقيمة 2 — الخطر هو انهيار النظام أو الكهرباء.)', $wps);
        self::add($recs, 'flush_log_at_trx_commit', 'info', Lang::t('innodb_flush_log_at_trx_commit = 1 مع حِمل كتابة ملموس'), $detail, [
            'current'      => 1,
            'alternative'  => 2,
            'writes_per_s' => $wps,
            'writes'       => $h['rates']['writes'] ?? null,
            'risk'         => Lang::t('فقدان حتى ثانية واحدة من المعاملات المؤكَّدة عند انهيار النظام أو انقطاع الكهرباء'),
        ]);
    }

    // ── 9) innodb_log_file_size ────────────────────────────────────────────

    private static function logFileSize(array $d, array $h, array &$recs): void
    {
        $size = self::bytesOf($d, 'innodb_log_file_size');
        $perHour = $h['rates']['log_written_per_hour'] ?? null;
        if (!is_int($size) || $size <= 0 || !is_numeric($perHour) || (float) $perHour <= 0) {
            return;
        }
        if ((float) $perHour <= $size) {
            return;
        }
        $recycles = round((float) $perHour / $size, 1);
        $target = (int) (ceil((float) $perHour / 67108864) * 67108864);
        $detail = Lang::t('InnoDB يكتب {0} في السجل كل ساعة بينما حجم السجل {1} — أي أنه يُعاد استخدامه {2} مرة في الساعة. كلما دار السجل أسرع أُجبر InnoDB على دفع صفحات متّسخة إلى القرص قبل أوانها (checkpoint قسري)، فتظهر موجات بطء قصيرة تحت الكتابة. حجم أكبر ({3}) يوسّع النافذة. الثمن: زمن استرداد أطول قليلاً بعد انهيار.{4}', DbDiagnostics::humanBytes((int) round((float) $perHour)), DbDiagnostics::humanBytes($size), $recycles, DbDiagnostics::humanBytes($target), self::restartNote($d, 'innodb_log_file_size'));
        self::add($recs, 'innodb_log_file_size', 'info', Lang::t('innodb_log_file_size صغير مقابل حجم الكتابة'), $detail, [
            'innodb_log_file_size'   => $size,
            'innodb_log_file_size_h' => DbDiagnostics::humanBytes($size),
            'written_per_hour'       => (int) round((float) $perHour),
            'written_per_hour_h'     => DbDiagnostics::humanBytes((int) round((float) $perHour)),
            'recycles_per_hour'      => $recycles,
            'suggested'              => $target,
            'suggested_h'            => DbDiagnostics::humanBytes($target),
        ], ['innodb_log_file_size' => DbTuning::canonicalSize($target)]);
    }

    // ── 10) table_open_cache ───────────────────────────────────────────────

    private static function tableOpenCache(array $d, array $h, array &$recs): void
    {
        $tc = is_array($h['table_cache'] ?? null) ? $h['table_cache'] : [];
        $misses = $tc['misses'] ?? null;
        $pct    = $tc['miss_pct'] ?? null;
        $cur    = $tc['table_open_cache'] ?? null;
        if (!is_int($misses) || $misses < self::TOC_MIN_MISSES || !is_numeric($pct) || (float) $pct < self::TOC_MISS_PCT) {
            return;
        }
        $suggested = is_int($cur) ? min(16384, $cur * 2) : 4000;
        $detail = Lang::t('{0} إخفاق في كاش الجداول ({1}% من محاولات الفتح) مقابل table_open_cache = {2}. كل إخفاق يعني فتح ملف الجدول من جديد: نداءات نظام وقفل على مستوى الخادم. مضاعفته إلى {3} رخيصة (بضع ميغابايت)، بشرط أن يسمح open_files_limit ({4}) بذلك.', (string) $misses, $pct, ($cur ?? Lang::t('؟')), $suggested, ($tc['open_files_limit'] ?? Lang::t('؟')));
        self::add($recs, 'table_open_cache', 'info', Lang::t('إخفاقات كاش الجداول ملموسة'), $detail, [
            'table_open_cache' => $cur,
            'misses'           => $misses,
            'hits'             => $tc['hits'] ?? null,
            'miss_pct'         => $pct,
            'misses_per_hour'  => $tc['misses_per_hour'] ?? null,
            'opened_tables'    => $tc['opened_tables'] ?? null,
            'open_files_limit' => $tc['open_files_limit'] ?? null,
            'suggested'        => $suggested,
        ], ['table_open_cache' => $suggested]);
    }
}
