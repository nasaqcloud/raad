<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * DbAudit — الفحص الشامل لقاعدة البيانات (بديل MySQLTuner داخل رعد).
 *
 * DbRecommendations تحكم على إعدادات الذاكرة والكاش. هذا الملف يضيف ما كان صاحب السيرفر
 * يحتاج MySQLTuner من أجله: أمان الحسابات، الإصدار المنتهي دعمه، الجداول المجزّأة، جداول
 * MyISAM، الجداول بلا مفتاح أساسي، أعمدة AUTO_INCREMENT القريبة من حدّها، سجل الأخطاء،
 * السجل الثنائي بلا انتهاء، وكفاءة thread cache والفرز والربط والأقفال.
 *
 * كل قاعدة تحمل category (performance | security | resilience) لتُحسب «درجة الصحة» لكل محور.
 * العناصر القابلة للإصلاح بضغطة (OPTIMIZE، التحويل إلى InnoDB، حذف المستخدم المجهول، حذف قاعدة
 * test الفارغة) تحمل action — والخادم يقبل التنفيذ فقط على ما ظهر في هذا الفحص نفسه.
 *
 * المدخل: نتيجة DbDiagnostics::collect() (المفاتيح audit وhealth وserver). نص فقط — لا يغيّر شيئاً.
 */
final class DbAudit
{
    /** نهاية الدعم المجتمعي لكل إصدار (endoflife.date، تُحدَّث مع كل إصدار من رعد) */
    public const EOL = [
        'mariadb' => [
            '5.5' => '2020-04-11', '10.0' => '2019-03-31', '10.1' => '2020-10-17', '10.2' => '2022-05-23',
            '10.3' => '2023-05-25', '10.4' => '2024-06-18', '10.5' => '2025-06-24', '10.6' => '2026-07-06',
            '10.7' => '2023-02-09', '10.8' => '2023-05-20', '10.9' => '2023-08-22', '10.10' => '2023-11-17',
            '10.11' => '2028-02-16', '11.0' => '2024-06-06', '11.1' => '2024-08-21', '11.2' => '2024-11-21',
            '11.3' => '2024-05-29', '11.4' => '2029-05-29', '11.5' => '2024-11-21', '11.6' => '2025-02-13',
            '11.7' => '2025-05-12', '11.8' => '2028-06-04', '12.0' => '2025-11-18', '12.1' => '2026-02-13',
            '12.2' => '2026-05-28', '12.3' => '2029-06-12', '13.0' => '2026-12-31', '13.1' => '2027-03-31',
        ],
        'mysql' => [
            '5.5' => '2018-12-31', '5.6' => '2021-02-28', '5.7' => '2023-10-31', '8.0' => '2026-04-30',
            '8.1' => '2023-10-25', '8.2' => '2024-01-16', '8.3' => '2024-04-30', '8.4' => '2032-04-30',
            '9.0' => '2024-10-15', '9.1' => '2025-01-21', '9.2' => '2025-04-15', '9.3' => '2025-07-22',
            '9.4' => '2025-10-21', '9.5' => '2026-01-20', '9.6' => '2026-04-21', '9.7' => '2034-04-30',
        ],
    ];
    /** قرب نهاية الدعم الذي يستحق تحذيراً (أيام) */
    public const EOL_SOON_DAYS = 180;

    /** التجزئة: مساحة مستردّة إجمالية تستحق تحذيراً (بايت) */
    public const FRAG_WARN_BYTES = 104857600;   // 100 MB

    /** AUTO_INCREMENT: نسبة الاستهلاك من أقصى قيمة للنوع */
    public const AUTOINC_WARN_PCT = 75.0;
    public const AUTOINC_CRIT_PCT = 90.0;

    /** thread cache: أدنى عدد اتصالات للحكم، ونسبة الإصابة المطلوبة */
    public const THREAD_MIN_CONN = 1000;
    public const THREAD_HIT_PCT  = 90.0;

    /** ربط بلا فهارس: حدّ أدنى للعدد وللمعدّل في الساعة */
    public const FULL_JOIN_MIN      = 1000;
    public const FULL_JOIN_PER_HOUR = 10.0;

    /** الفرز على القرص: نسبة sort_merge_passes من كل عمليات الفرز */
    public const SORT_MERGE_PCT = 10.0;
    public const SORT_MERGE_MIN = 1000;

    /** انتظار أقفال الجداول */
    public const LOCK_WAIT_PCT = 1.0;
    public const LOCK_WAIT_MIN = 100;

    /** الاتصالات الفاشلة (كلمات سر خاطئة / تخمين) */
    public const ABORTED_PCT = 5.0;
    public const ABORTED_MIN = 100;

    /** خصم درجة الصحة لكل شدة */
    public const PENALTY = ['critical' => 20, 'warning' => 8, 'info' => 2, 'ok' => 0];

    public const CATEGORIES = ['performance', 'security', 'resilience'];
    /** سقف الدرجة الإجمالية ما دامت توجد مشكلة حرجة */
    public const CRITICAL_CAP = 59;

    /** فئة توصيات DbRecommendations القديمة (الافتراضي performance) */
    private const LEGACY_CATEGORY = ['flush_log_at_trx_commit' => 'resilience', 'wp_autoload' => 'performance'];

    /** معرّف جدول/قاعدة يقبله db_maintain.sh (أضيق من DbDiagnostics::safeIdent: ASCII فقط) */
    public const IDENT_RE = '/^[A-Za-z0-9_$]{1,64}$/';

    /**
     * يضيف قواعد الفحص الشامل إلى $recs ويضع category لكل توصية.
     *
     * @param array<string, mixed> $diag
     * @param array<int, array<string, mixed>> $recs
     */
    public static function evaluate(array $diag, array &$recs): void
    {
        $a = is_array($diag['audit'] ?? null) ? $diag['audit'] : [];
        $h = is_array($diag['health'] ?? null) ? $diag['health'] : [];
        $server = is_array($diag['server'] ?? null) ? $diag['server'] : [];
        $now = isset($diag['generated_at']) ? (strtotime((string) $diag['generated_at']) ?: time()) : time();

        foreach ($recs as &$r) {
            $r['category'] ??= self::LEGACY_CATEGORY[$r['id']] ?? 'performance';
        }
        unset($r);

        self::eolVersion($server, $now, $recs);
        self::security($a, $h, $recs);
        self::threadCache($h, $recs);
        self::fullJoins($h, $recs);
        self::sortMerge($h, $recs);
        self::tableLocks($h, $recs);
        self::binlogExpiry($h, $recs);
        self::filePerTable($h, $recs);
        self::fragmentation($a, $recs);
        self::myisam($a, $recs);
        self::noPrimaryKey($a, $recs);
        self::autoIncrement($a, $recs);
        self::errorLog($a, $recs);
    }

    /**
     * درجة الصحة من 100 لكل محور (حرج −20، تحذير −8، اقتراح −2، بحد أدنى صفر)، والإجمالي متوسطها
     * بسقف 59 ما دامت هناك مشكلة حرجة — فلا يبدو سيرفر فيه ثغرة حرجة «جيداً».
     *
     * @param array<int, array<string, mixed>> $recs
     * @return array<string, mixed>
     */
    public static function score(array $recs, bool $running = true): array
    {
        if (!$running) {
            return ['score' => null, 'grade' => null, 'categories' => [], 'counts' => []];
        }
        $cats   = array_fill_keys(self::CATEGORIES, ['score' => 100, 'issues' => 0]);
        $counts = ['critical' => 0, 'warning' => 0, 'info' => 0, 'ok' => 0];
        foreach ($recs as $r) {
            $sev = (string) ($r['severity'] ?? 'info');
            $pen = self::PENALTY[$sev] ?? 0;
            $cat = in_array($r['category'] ?? null, self::CATEGORIES, true) ? $r['category'] : 'performance';
            $counts[$sev] = ($counts[$sev] ?? 0) + 1;
            $cats[$cat]['score'] -= $pen;
            if ($pen > 0) {
                $cats[$cat]['issues']++;
            }
        }
        foreach ($cats as &$c) {
            $c['score'] = max(0, $c['score']);
            $c['grade'] = self::grade($c['score']);
        }
        unset($c);
        // الإجمالي = متوسط المحاور الثلاثة، ولا يتجاوز 59 (C) ما دامت هناك مشكلة حرجة واحدة
        $total = (int) round(array_sum(array_column($cats, 'score')) / count($cats));
        if ($counts['critical'] > 0) {
            $total = min($total, self::CRITICAL_CAP);
        }
        return ['score' => $total, 'grade' => self::grade($total), 'categories' => $cats, 'counts' => $counts];
    }

    public static function grade(int $score): string
    {
        return match (true) {
            $score >= 90 => 'A',
            $score >= 75 => 'B',
            $score >= 60 => 'C',
            $score >= 40 => 'D',
            default      => 'F',
        };
    }

    /**
     * نهاية دعم الإصدار: {cycle, eol, days_left, status: eol|soon|supported|unknown}
     *
     * @return array<string, mixed>
     */
    public static function eolInfo(?string $fork, ?int $major, ?int $minor, int $now): array
    {
        $cycle = ($major !== null && $minor !== null) ? "{$major}.{$minor}" : null;
        $date  = ($fork !== null && $cycle !== null) ? (self::EOL[$fork][$cycle] ?? null) : null;
        if ($date === null) {
            return ['cycle' => $cycle, 'eol' => null, 'days_left' => null, 'status' => 'unknown'];
        }
        $days = (int) floor((strtotime($date . ' 23:59:59 UTC') - $now) / 86400);
        $status = $days < 0 ? 'eol' : ($days <= self::EOL_SOON_DAYS ? 'soon' : 'supported');
        return ['cycle' => $cycle, 'eol' => $date, 'days_left' => $days, 'status' => $status];
    }

    /**
     * أقصى قيمة لعمود AUTO_INCREMENT من COLUMN_TYPE (tinyint(4) unsigned …) — null لغير الأعداد الصحيحة.
     */
    public static function intTypeMax(string $columnType): ?int
    {
        if (!preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint)\b/i', trim($columnType), $m)) {
            return null;
        }
        $unsigned = stripos($columnType, 'unsigned') !== false;
        return match (strtolower($m[1])) {
            'tinyint'        => $unsigned ? 255 : 127,
            'smallint'       => $unsigned ? 65535 : 32767,
            'mediumint'      => $unsigned ? 16777215 : 8388607,
            'int', 'integer' => $unsigned ? 4294967295 : 2147483647,
            default          => PHP_INT_MAX,   // bigint: unsigned يتجاوز PHP_INT_MAX — لا خطر عملياً
        };
    }

    // ── مساعدات ─────────────────────────────────────────────────────────────

    /**
     * @param array<int, array<string, mixed>> $recs
     * @param array<string, mixed> $evidence
     * @param array<string, mixed> $extra  items / actions / fix
     */
    private static function add(array &$recs, string $id, string $severity, string $category, string $title,
                                string $detail, array $evidence, array $extra = []): void
    {
        $recs[] = ['id' => $id, 'severity' => $severity, 'category' => $category, 'title' => $title,
                   'detail' => $detail, 'evidence' => $evidence, 'suggest' => $extra['suggest'] ?? [],
                   'verdict' => $extra['verdict'] ?? 'review', 'items' => $extra['items'] ?? [],
                   'actions' => $extra['actions'] ?? [], 'fix' => $extra['fix'] ?? null];
    }

    private static function ident(string $db, string $table): bool
    {
        return preg_match(self::IDENT_RE, $db) === 1 && preg_match(self::IDENT_RE, $table) === 1;
    }

    /** @param array<string, mixed> $a */
    private static function int(array $a, string $k): ?int
    {
        return isset($a[$k]) && is_numeric($a[$k]) ? (int) $a[$k] : null;
    }

    // ── 1) الإصدار المنتهي دعمه ────────────────────────────────────────────

    /** @param array<string, mixed> $server */
    private static function eolVersion(array $server, int $now, array &$recs): void
    {
        $fork = $server['fork'] ?? null;
        $info = self::eolInfo(is_string($fork) ? $fork : null,
            is_int($server['version_major'] ?? null) ? $server['version_major'] : null,
            is_int($server['version_minor'] ?? null) ? $server['version_minor'] : null, $now);
        if ($info['status'] === 'unknown') {
            return;
        }
        $label = (string) ($server['fork_label'] ?? $fork);
        $ev = ['version' => $server['version'] ?? null, 'cycle' => $info['cycle'], 'eol' => $info['eol'], 'days_left' => $info['days_left']];
        $how = Lang::t('الترقية من WHM » MySQL/MariaDB Upgrade إلى إصدار مدعوم طويل الأمد (MariaDB 10.11 أو 11.4، أو MySQL 8.4). خذ نسخة احتياطية كاملة قبلها.');
        if ($info['status'] === 'eol') {
            self::add($recs, 'eol_version', 'critical', 'security',
                Lang::t('{0} {1} انتهى دعمه', $label, $info['cycle']),
                Lang::t('انتهى الدعم المجتمعي لهذا الإصدار في {0}: لا تحديثات أمنية ولا إصلاحات لأي ثغرة تُكتشف بعد هذا التاريخ. {1}', $info['eol'], $how),
                $ev, ['fix' => 'whm_upgrade']);
        } elseif ($info['status'] === 'soon') {
            self::add($recs, 'eol_version', 'warning', 'security',
                Lang::t('{0} {1} ينتهي دعمه خلال {2} يوماً', $label, $info['cycle'], $info['days_left']),
                Lang::t('ينتهي الدعم المجتمعي في {0}. خطّط للترقية الآن بدل أن تفعلها تحت ضغط. {1}', $info['eol'], $how),
                $ev, ['fix' => 'whm_upgrade']);
        } else {
            self::add($recs, 'eol_version', 'ok', 'security',
                Lang::t('{0} {1} مدعوم حتى {2}', $label, $info['cycle'], $info['eol']),
                Lang::t('الإصدار يتلقى تحديثات أمنية. لا إجراء مطلوب.'), $ev, ['verdict' => 'keep']);
        }
    }

    // ── 2) أمان الحسابات ───────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $h
     */
    private static function security(array $a, array $h, array &$recs): void
    {
        $u = is_array($a['users'] ?? null) ? $a['users'] : null;
        $issues = 0;
        if ($u !== null && ($u['available'] ?? false) === true) {
            $anon = is_array($u['anonymous'] ?? null) ? $u['anonymous'] : [];
            if ($anon !== []) {
                $issues++;
                self::add($recs, 'anonymous_users', 'critical', 'security', Lang::t('مستخدمون مجهولون (بلا اسم) في MySQL'),
                    Lang::t('{0} حساب باسم فارغ يسمح لأي شخص على هذا السيرفر بالدخول إلى MySQL بلا اسم ولا كلمة سر، ورؤية قاعدة test وما شابهها. لا يستعملها cPanel ولا أي تطبيق سليم — mysql_secure_installation يحذفها افتراضياً. الحذف آمن ويُحفظ تعريفها قبله.', count($anon)),
                    ['count' => count($anon)],
                    ['items' => array_map(static fn ($x) => ['user' => "''@" . $x], $anon),
                     'actions' => [['action' => 'remove_anonymous', 'label' => Lang::t('احذف المستخدمين المجهولين')]], 'verdict' => 'change']);
            }
            $empty = is_array($u['empty_password'] ?? null) ? $u['empty_password'] : [];
            if ($empty !== []) {
                $issues++;
                self::add($recs, 'empty_password', 'critical', 'security', Lang::t('حسابات MySQL بلا كلمة سر'),
                    Lang::t('{0} حساب يدخل بكلمة سر فارغة. أي برنامج على السيرفر (أو من الشبكة إن كان المضيف بعيداً) يدخل بها. عيّن كلمة سر من cPanel » MySQL Databases أو WHM » Change MySQL User Password، أو احذف الحساب إن لم يعد مستعملاً. لا نغيّرها تلقائياً: تطبيق ما قد يعتمد على الحساب كما هو.', count($empty)),
                    ['count' => count($empty)], ['items' => array_map(static fn ($x) => ['user' => $x], $empty)]);
            }
            $remote = is_array($u['remote_root'] ?? null) ? $u['remote_root'] : [];
            if ($remote !== []) {
                $issues++;
                self::add($recs, 'remote_root', 'warning', 'security', Lang::t('root يستطيع الدخول من خارج السيرفر'),
                    Lang::t('حساب root مسموح له من مضيف غير محلي ({0}). أي تخمين لكلمة السر من الشبكة يعطي تحكماً كاملاً بكل قواعد العملاء. إن لم تكن تدير MySQL عن بُعد فاحذف هذه الحسابات من WHM » Additional MySQL Access Hosts أو بـ DROP USER، وأغلق المنفذ 3306 في الجدار الناري. لا نحذفها تلقائياً: قد تكون أداة نسخ احتياطي خارجية تعتمد عليها.', implode(', ', $remote)),
                    ['count' => count($remote)], ['items' => array_map(static fn ($x) => ['user' => 'root@' . $x], $remote)]);
            }
        }
        $test = is_array($a['test_db'] ?? null) ? $a['test_db'] : null;
        if ($test !== null && ($test['exists'] ?? false) === true) {
            $issues++;
            $tables = (int) ($test['tables'] ?? 0);
            $empty  = $tables === 0;
            self::add($recs, 'test_database', 'warning', 'security', Lang::t('قاعدة test موجودة'),
                $empty
                    ? Lang::t('قاعدة test الافتراضية موجودة وفارغة. في كثير من التثبيتات يستطيع أي مستخدم (حتى المجهول) الكتابة فيها، فتصبح مكاناً لملء القرص أو تخزين ما لا يجب. حذفها لا يمسّ أي موقع.')
                    : Lang::t('قاعدة test موجودة وفيها {0} جدول — لن نحذفها تلقائياً لأن فيها بيانات. راجع محتواها واحذفها يدوياً إن لم تكن مستعملة.', $tables),
                ['tables' => $tables],
                $empty ? ['actions' => [['action' => 'drop_test_db', 'label' => Lang::t('احذف قاعدة test الفارغة')]], 'verdict' => 'change'] : []);
        }
        $c = is_array($h['connections'] ?? null) ? $h['connections'] : [];
        $ab = $c['aborted'] ?? null;
        $abPct = $c['aborted_pct'] ?? null;
        if (is_int($ab) && $ab >= self::ABORTED_MIN && is_numeric($abPct) && (float) $abPct >= self::ABORTED_PCT) {
            $issues++;
            self::add($recs, 'aborted_connects', 'warning', 'security', Lang::t('محاولات دخول فاشلة كثيرة إلى MySQL'),
                Lang::t('{0} اتصال فاشل ({1}% من كل الاتصالات) منذ الإقلاع. السبب عادةً كلمة سر قديمة في wp-config.php بعد تغييرها، أو تخمين من الشبكة إن كان المنفذ 3306 مفتوحاً. راجع سجل الأخطاء بحثاً عن «Access denied»، وتأكد أن 3306 مغلق في CSF/firewalld إلا لمن يحتاجه.', $ab, $abPct),
                ['aborted' => $ab, 'aborted_pct' => $abPct, 'total' => $c['total'] ?? null]);
        }
        if ($issues === 0 && $u !== null && ($u['available'] ?? false) === true) {
            self::add($recs, 'security_accounts', 'ok', 'security', Lang::t('حسابات MySQL سليمة'),
                Lang::t('لا مستخدمين مجهولين، ولا حسابات بلا كلمة سر، ولا root من الخارج، ولا قاعدة test.'),
                ['users' => $u['total'] ?? null], ['verdict' => 'keep']);
        }
    }

    // ── 3) الأداء: thread cache، الربط، الفرز، الأقفال ─────────────────────

    /** @param array<string, mixed> $h */
    private static function threadCache(array $h, array &$recs): void
    {
        $t = is_array($h['threads'] ?? null) ? $h['threads'] : [];
        $conn = $t['connections'] ?? null;
        $hit  = $t['cache_hit_pct'] ?? null;
        $size = $t['thread_cache_size'] ?? null;
        if (!is_int($conn) || $conn < self::THREAD_MIN_CONN || !is_numeric($hit) || (float) $hit >= self::THREAD_HIT_PCT) {
            return;
        }
        $peak = is_int($h['connections']['peak_used'] ?? null) ? $h['connections']['peak_used'] : 16;
        $cur  = is_int($size) ? $size : 0;
        $sugg = min(256, max(16, $cur * 2, (int) (ceil($peak / 8) * 8)));
        self::add($recs, 'thread_cache', $cur === 0 ? 'warning' : 'info', 'performance', Lang::t('thread cache لا يكفي'),
            Lang::t('أُنشئ {0} خيطاً جديداً لـ {1} اتصال — نسبة إعادة الاستعمال {2}% فقط. كل خيط جديد يكلّف تخصيص ذاكرة ونداءات نظام عند كل زيارة PHP. رفع thread_cache_size إلى {3} رخيص جداً (بضع مئات KB) ويُطبَّق فوراً بلا إعادة تشغيل.', $t['created'] ?? '?', $conn, $hit, $sugg),
            ['threads_created' => $t['created'] ?? null, 'connections' => $conn, 'cache_hit_pct' => $hit, 'thread_cache_size' => $size, 'suggested' => $sugg],
            $sugg > $cur ? ['suggest' => ['thread_cache_size' => $sugg], 'verdict' => 'change'] : []);
    }

    /** @param array<string, mixed> $h */
    private static function fullJoins(array $h, array &$recs): void
    {
        $q = is_array($h['queries'] ?? null) ? $h['queries'] : [];
        $fj = $q['select_full_join'] ?? null;
        $ph = $q['full_join_per_hour'] ?? null;
        if (!is_int($fj) || $fj < self::FULL_JOIN_MIN || !is_numeric($ph) || (float) $ph < self::FULL_JOIN_PER_HOUR) {
            return;
        }
        self::add($recs, 'full_joins', 'info', 'performance', Lang::t('استعلامات ربط (JOIN) بلا فهارس'),
            Lang::t('{0} عملية ربط مسحت جدولاً كاملاً لعدم وجود فهرس ({1} في الساعة). رفع join_buffer_size يخفي العَرَض فقط — الحل فهرس على عمود الربط. فعّل سجل البطء أدناه لتعرف أي استعلام وأي إضافة ووردبريس مسؤولة.', $fj, $ph),
            ['select_full_join' => $fj, 'per_hour' => $ph]);
    }

    /** @param array<string, mixed> $h */
    private static function sortMerge(array $h, array &$recs): void
    {
        $q = is_array($h['queries'] ?? null) ? $h['queries'] : [];
        $passes = $q['sort_merge_passes'] ?? null;
        $pct    = $q['sort_merge_pct'] ?? null;
        if (!is_int($passes) || $passes < self::SORT_MERGE_MIN || !is_numeric($pct) || (float) $pct < self::SORT_MERGE_PCT) {
            return;
        }
        self::add($recs, 'sort_merge_passes', 'info', 'performance', Lang::t('عمليات فرز تنسكب إلى القرص'),
            Lang::t('{0} مرور دمج للفرز ({1}% من عمليات الفرز) — أي أن الفرز لم يتّسع في sort_buffer_size ({2}) فكُتب إلى ملفات مؤقتة. غالباً سببه ORDER BY على عمود بلا فهرس؛ ابدأ بسجل البطء. رفع sort_buffer_size يُضرب في عدد الاتصالات، فلا ترفعه إلا قليلاً (512K–2M) وبعد معرفة الاستعلام.', $passes, $pct, $q['sort_buffer_size_h'] ?? '?'),
            ['sort_merge_passes' => $passes, 'sort_merge_pct' => $pct, 'sorts' => $q['sorts'] ?? null]);
    }

    /** @param array<string, mixed> $h */
    private static function tableLocks(array $h, array &$recs): void
    {
        $q = is_array($h['queries'] ?? null) ? $h['queries'] : [];
        $w = $q['table_locks_waited'] ?? null;
        $p = $q['table_locks_waited_pct'] ?? null;
        if (!is_int($w) || $w < self::LOCK_WAIT_MIN || !is_numeric($p) || (float) $p < self::LOCK_WAIT_PCT) {
            return;
        }
        self::add($recs, 'table_locks', 'warning', 'performance', Lang::t('استعلامات تنتظر أقفال جداول'),
            Lang::t('{0} مرة انتظر استعلام قفل جدول كامل ({1}% من الأقفال). هذا توقيع جداول MyISAM: كتابة واحدة توقف كل القراءات على الجدول. التحويل إلى InnoDB (قفل على مستوى الصف) يحلّه — راجع قائمة MyISAM أدناه.', $w, $p),
            ['table_locks_waited' => $w, 'waited_pct' => $p, 'immediate' => $q['table_locks_immediate'] ?? null]);
    }

    // ── 4) المتانة: السجل الثنائي، file_per_table ─────────────────────────

    /** @param array<string, mixed> $h */
    private static function binlogExpiry(array $h, array &$recs): void
    {
        $s = is_array($h['server_vars'] ?? null) ? $h['server_vars'] : [];
        if (($s['log_bin'] ?? false) !== true) {
            return;
        }
        $days = $s['expire_logs_days'] ?? null;
        $secs = $s['binlog_expire_logs_seconds'] ?? null;
        if ($days === null && $secs === null) {
            return;
        }
        if ((float) ($days ?? 0) > 0 || (int) ($secs ?? 0) > 0) {
            return;
        }
        $line = $secs !== null ? 'binlog_expire_logs_seconds = 604800' : 'expire_logs_days = 7';
        self::add($recs, 'binlog_no_expiry', 'warning', 'resilience', Lang::t('السجل الثنائي يكبر بلا حدّ'),
            Lang::t('log_bin مفعَّل ولا مدة انتهاء للسجلات، فملفات binlog تتراكم إلى أن يمتلئ القرص ويتوقف MySQL (ومعه كل المواقع). إن لم يكن لديك نسخ متماثل (replication) أضف «{0}» في قسم [mysqld] من /etc/my.cnf ثم PURGE BINARY LOGS BEFORE NOW() - INTERVAL 7 DAY.', $line),
            ['log_bin' => true, 'expire_logs_days' => $days, 'binlog_expire_logs_seconds' => $secs, 'suggested_line' => $line]);
    }

    /** @param array<string, mixed> $h */
    private static function filePerTable(array $h, array &$recs): void
    {
        $s = is_array($h['server_vars'] ?? null) ? $h['server_vars'] : [];
        if (($s['innodb_file_per_table'] ?? null) !== false) {
            return;
        }
        self::add($recs, 'file_per_table_off', 'warning', 'resilience', Lang::t('innodb_file_per_table مطفأ'),
            Lang::t('كل جداول InnoDB تعيش في ملف ibdata1 واحد لا يصغر أبداً: حذف قاعدة أو OPTIMIZE لا يعيد مساحة للقرص، ونسخ موقع واحد يعني نسخ الملف كله. فعّله (innodb_file_per_table = ON في [mysqld]) — يسري على الجداول الجديدة وعلى أي جدول يُعاد بناؤه.'),
            ['innodb_file_per_table' => false]);
    }

    // ── 5) الجداول: التجزئة، MyISAM، المفتاح الأساسي، AUTO_INCREMENT ──────

    /** @param array<string, mixed> $a */
    private static function fragmentation(array $a, array &$recs): void
    {
        $list = is_array($a['fragmented'] ?? null) ? $a['fragmented'] : [];
        if ($list === []) {
            return;
        }
        $total = (int) array_sum(array_column($list, 'free_bytes'));
        $items = [];
        foreach ($list as $t) {
            $it = $t;
            if (self::ident((string) $t['database'], (string) $t['table'])) {
                $it['action'] = ['action' => 'optimize', 'database' => $t['database'], 'table' => $t['table']];
            }
            $items[] = $it;
        }
        self::add($recs, 'fragmentation', $total >= self::FRAG_WARN_BYTES ? 'warning' : 'info', 'performance',
            Lang::t('جداول مجزّأة — {0} يمكن استردادها', DbDiagnostics::humanBytes($total)),
            Lang::t('{0} جدول فيها مساحة فارغة داخلية كبيرة (صفوف حُذفت ولم تُسترد مساحتها) — عادةً wp_options بعد حذف transients، أو جداول السجلات. OPTIMIZE يعيد بناء الجدول فيصغر حجمه على القرص وفي الذاكرة. يحتاج مساحة حرة بحجم الجدول، وعلى الجداول الكبيرة نفّذه خارج وقت الذروة.', count($list)),
            ['tables' => count($list), 'reclaimable_bytes' => $total, 'reclaimable_h' => DbDiagnostics::humanBytes($total)],
            ['items' => $items, 'verdict' => 'change']);
    }

    /** @param array<string, mixed> $a */
    private static function myisam(array $a, array &$recs): void
    {
        $m = is_array($a['myisam'] ?? null) ? $a['myisam'] : [];
        $list  = is_array($m['tables'] ?? null) ? $m['tables'] : [];
        $count = (int) ($m['count'] ?? count($list));
        if ($count === 0) {
            return;
        }
        $items = [];
        foreach ($list as $t) {
            $it = $t;
            if (self::ident((string) $t['database'], (string) $t['table'])) {
                $it['action'] = ['action' => 'convert', 'database' => $t['database'], 'table' => $t['table']];
            }
            $items[] = $it;
        }
        self::add($recs, 'myisam_tables', 'warning', 'resilience', Lang::t('{0} جدول MyISAM', $count),
            Lang::t('MyISAM لا يتحمّل الانهيار (انقطاع كهرباء = جدول «marked as crashed» يحتاج إصلاحاً) ويقفل الجدول كله عند كل كتابة. InnoDB هو الافتراضي منذ سنوات ويدعم FULLTEXT. التحويل بضغطة: نأخذ نسخة SQL كاملة من الجدول أولاً، ثم ALTER TABLE … ENGINE=InnoDB، ثم نتحقق من عدد الصفوف. الجدول مقفل للكتابة أثناء التحويل.'),
            ['count' => $count, 'listed' => count($list)], ['items' => $items, 'verdict' => 'change']);
    }

    /** @param array<string, mixed> $a */
    private static function noPrimaryKey(array $a, array &$recs): void
    {
        $n = is_array($a['no_pk'] ?? null) ? $a['no_pk'] : [];
        $list = is_array($n['tables'] ?? null) ? $n['tables'] : [];
        if ($list === []) {
            return;
        }
        self::add($recs, 'no_primary_key', 'info', 'resilience', Lang::t('جداول InnoDB بلا مفتاح أساسي'),
            Lang::t('{0} جدول بلا PRIMARY KEY. InnoDB يخترع مفتاحاً مخفياً مشتركاً بين كل هذه الجداول (قفل واحد)، والنسخ المتماثل وأدوات مثل Galera تتعطل أو تبطؤ عليها. الإصلاح يحتاج قراراً من صاحب التطبيق (أي عمود هو المعرّف)، لذا لا زر هنا.', count($list) . (($n['truncated'] ?? false) ? '+' : '')),
            ['count' => count($list), 'truncated' => (bool) ($n['truncated'] ?? false)], ['items' => $list]);
    }

    /** @param array<string, mixed> $a */
    private static function autoIncrement(array $a, array &$recs): void
    {
        $list = is_array($a['autoinc'] ?? null) ? $a['autoinc'] : [];
        $hot  = array_values(array_filter($list, static fn ($t) => (float) ($t['pct'] ?? 0) >= self::AUTOINC_WARN_PCT));
        if ($hot === []) {
            return;
        }
        $max = max(array_map(static fn ($t) => (float) $t['pct'], $hot));
        self::add($recs, 'autoinc_capacity', $max >= self::AUTOINC_CRIT_PCT ? 'critical' : 'warning', 'resilience',
            Lang::t('أعمدة AUTO_INCREMENT تقترب من حدّها'),
            Lang::t('{0} عمود استهلك أكثر من {1}% من أقصى قيمة لنوعه (الأعلى {2}%). عند الوصول للحد يفشل كل INSERT بخطأ «Duplicate entry» ويتوقف الموقع عن حفظ الطلبات أو التعليقات. الحل تكبير النوع (مثلاً INT → BIGINT UNSIGNED) بـ ALTER TABLE بعد نسخة احتياطية.', count($hot), self::AUTOINC_WARN_PCT, $max),
            ['count' => count($hot), 'max_pct' => $max], ['items' => $hot]);
    }

    // ── 6) سجل الأخطاء ────────────────────────────────────────────────────

    /** @param array<string, mixed> $a */
    private static function errorLog(array $a, array &$recs): void
    {
        $e = is_array($a['error_log'] ?? null) ? $a['error_log'] : [];
        $n = (int) ($e['recent_errors'] ?? 0);
        if (($e['readable'] ?? false) !== true || $n === 0) {
            return;
        }
        self::add($recs, 'error_log_errors', 'warning', 'resilience', Lang::t('أخطاء حديثة في سجل MySQL'),
            Lang::t('{0} سطر [ERROR] في آخر {1} يوماً في {2}. آخرها معروض أدناه — جداول «crashed» تحتاج REPAIR، و«Too many connections» تعني أن max_connections أو PHP-FPM يحتاج نظرة، و«InnoDB: corruption» تحتاج تدخلاً فورياً.', $n, DbDiagnostics::ERRLOG_DAYS, $e['file'] ?? '?'),
            ['recent_errors' => $n, 'recent_warnings' => $e['recent_warnings'] ?? null, 'file' => $e['file'] ?? null],
            ['items' => array_map(static fn ($l) => ['line' => $l], $e['last_errors'] ?? [])]);
    }
}
