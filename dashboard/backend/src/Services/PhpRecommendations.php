<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * PhpRecommendations — محرك قواعد «تشخيص PHP»: يحوّل الأرقام المقيسة إلى توصيات عربية
 * مع الشدة والأدلة (الأرقام التي بُنيت عليها). لا يغيّر شيئاً — نص فقط.
 *
 * المدخل: نتيجة PhpDiagnostics::collect() (server, versions, domains).
 * المخرج: [{id, severity: critical|warning|info, domain|null, title, detail, evidence{}}] مرتّبة بالشدة.
 */
final class PhpRecommendations
{
    public const AVG_RSS_HEAVY_MB  = 128;
    /** نافذة السجل تتغيّر (20k سطر = دقائق على موقع مزدحم) → كل قواعد الطلبات معدّلات/ساعة */
    public const MIN_RATE_HOURS    = 0.05;
    /** أدنى عدد طلبات مرصود قبل حساب معدّل (نافذة صغيرة لا تصنع معدّلاً جنونياً) */
    public const RATE_MIN_HITS     = 10;
    public const WP_CRON_PER_HOUR  = 60;
    public const AJAX_PER_HOUR     = 60;
    public const AJAX_MIN_SHARE    = 0.20;   // من الطلبات الديناميكية
    public const XMLRPC_PER_HOUR   = 30;
    /** ملفات ثابتة مفقودة تُقلع PHP: نسبتها من كل الطلبات ومعدّلها/ساعة */
    public const STATIC_MISS_MIN_PCT  = 20.0;
    public const STATIC_MISS_PER_HOUR = 100;
    /** زحف ثقيل: نسبة الزواحف من الطلبات ومعدّلها/ساعة */
    public const BOT_MIN_PCT       = 15.0;
    public const BOT_PER_HOUR      = 200;
    /** كاش الكائنات: طلب PHP مكلف فعلاً (معالج% أو زمن ms مقيسان من صفحة الحالة) */
    public const OBJ_CACHE_MIN_CPU = 30.0;
    public const OBJ_CACHE_MIN_MS  = 100.0;
    public const OPCACHE_MIN_MEM   = 128;
    public const OPCACHE_MIN_FILES = 10000;

    // ── عتبات قاعدة OPcache المبنية على قياس حقيقي (OpcacheProbe) ──────────────
    /** «سليم»: معدّل الإصابة من هذا فأعلى */
    public const OPC_OK_HIT_RATE   = 99.0;
    /** «سليم»: الملفات المخزَّنة أقل من هذه النسبة من max_accelerated_files */
    public const OPC_OK_FILES_PCT  = 90.0;
    /** «سليم»: المهدور أقل من هذه النسبة */
    public const OPC_OK_WASTED_PCT = 15.0;
    /** «امتلأ»: الملفات المخزَّنة من max_accelerated_files */
    public const OPC_FULL_FILES_PCT = 90.0;
    /** المهدور من هذه النسبة فأعلى = إعادة تحليل متكرر بسبب تغيّر الملفات على القرص */
    public const OPC_WASTED_HIGH_PCT = 25.0;
    /** interned strings ممتلئ */
    public const OPC_INTERNED_FULL_PCT = 90.0;
    /** ذاكرة OPcache الحرّة أقل من هذه النسبة = الذاكرة هي المُقيِّد */
    public const OPC_MEM_LOW_PCT   = 5.0;
    /** درجات max_accelerated_files المقترحة (لا نقترح رقماً عشوائياً) */
    public const OPC_FILE_STEPS    = [10000, 20000, 50000, 100000];
    /** درجات opcache.memory_consumption المقترحة (MB) */
    public const OPC_MEM_STEPS     = [128, 192, 256, 384, 512, 768, 1024];
    /** أقصى نسبة من الذاكرة المتاحة يجوز أن تلتهمها زيادة OPcache المقترحة */
    public const OPC_MEM_BUDGET_SHARE = 0.50;
    public const TOP_CONSUMERS     = 3;
    /** نسبة RAM القصوى المخصصة لـ PHP عند حساب max_children المقترح */
    public const PHP_RAM_SHARE     = 0.60;
    /** churn: ولادات/ساعة تُعدّ «عالية» (موقع بزيارات مستمرة) */
    public const CHURN_PER_HOUR    = 60;
    /** churn: متوسط عمر العملية (ث) الأقصر من هذا يُعدّ قصيراً */
    public const SHORT_LIFE_S      = 60;
    /** pm.max_requests أقل من هذا مع churn عالٍ → اقتراح 500/1000 */
    public const LOW_MAX_REQUESTS  = 200;
    /** أدنى عدد ولادات في 24 س قبل الحكم على متوسط العمر (عيّنة ذات معنى) */
    public const CHURN_MIN_SAMPLES = 20;
    /** pm.process_idle_timeout (ث) لا يزيد عن هذا → قصير لموقع بزيارات مستمرة */
    public const SHORT_IDLE_S      = 10;
    /** process_idle_timeout المقترح لـ ondemand بزيارات مستمرة */
    public const SUGGESTED_IDLE_S  = 60;
    /** dynamic: دوران (من الأعمار) من هذا فأعلى مع max_spare < max_children = قتل خاملين ثم إعادة ولادة */
    public const DYNAMIC_KILLS_PER_HOUR = 120;
    /** متوسط عملية افتراضي حين لا توجد عمليات حية لقياسها */
    public const FALLBACK_AVG_MB   = 64;

    private const SEVERITY_ORDER = ['critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];

    /**
     * @param array<string, mixed> $diag
     * @return array<int, array<string, mixed>>
     */
    public static function evaluate(array $diag, array &$notes = []): array
    {
        $server  = is_array($diag['server'] ?? null) ? $diag['server'] : [];
        $domains = array_values(array_filter(is_array($diag['domains'] ?? null) ? $diag['domains'] : [], 'is_array'));
        $recs    = [];

        $top = self::topConsumers($domains);
        $versions = [];
        foreach (is_array($diag['versions'] ?? null) ? $diag['versions'] : [] as $v) {
            if (is_array($v) && isset($v['version'])) {
                $versions[$v['version']] = $v;
            }
        }

        foreach ($domains as $d) {
            if (!empty($d['fpm'])) {
                self::liveSaturation($d, $recs);
                self::maxChildren($d, $domains, $server, $recs);
                self::maxRequestsChurn($d, $versions[$d['php_version'] ?? ''] ?? null, $recs);
                self::idleTimeout($d, $recs);
                self::dynamicIdleKills($d, $recs);
                self::signals($d, $recs);
                self::heavyProcesses($d, $recs);
                self::slowlogOff($d, $top, $recs);
            }
            self::cgiMode($d, $recs);
            self::eol($d, $recs);
            if (is_array($d['requests'] ?? null)) {
                $hours = self::rateWindow($d, $notes);
                if ($hours !== null) {
                    self::botLoad($d, $hours, $recs);
                    self::staticToPhp($d, $hours, $recs);
                    if (!empty($d['is_wordpress'])) {
                        self::wpCron($d, $hours, $recs);
                        self::adminAjax($d, $hours, $recs);
                        self::xmlrpc($d, $hours, $recs);
                    }
                }
            }
            if (!empty($d['is_wordpress'])) {
                self::objectCache($d, $server, $recs);
            }
        }
        foreach (is_array($diag['versions'] ?? null) ? $diag['versions'] : [] as $v) {
            if (is_array($v)) {
                self::opcache($v, $server, $recs);
            }
        }

        usort($recs, static fn (array $a, array $b): int =>
            [self::SEVERITY_ORDER[$a['severity']] ?? 9, $a['domain'] ?? '~', $a['id']]
            <=> [self::SEVERITY_ORDER[$b['severity']] ?? 9, $b['domain'] ?? '~', $b['id']]);
        return $recs;
    }

    /**
     * أعلى الدومينات استهلاكاً (score > 0 فقط — بلا عمليات حية لا يُعدّ مستهلكاً).
     *
     * @param array<int, array<string, mixed>> $domains
     * @return string[]
     */
    public static function topConsumers(array $domains): array
    {
        $c = array_values(array_filter($domains, static fn (array $d): bool => !empty($d['fpm']) && (float) ($d['score'] ?? 0) > 0));
        usort($c, static fn (array $a, array $b): int => [(float) $b['score'], $a['domain']] <=> [(float) $a['score'], $b['domain']]);
        return array_column(array_slice($c, 0, self::TOP_CONSUMERS), 'domain');
    }

    /**
     * @param array<string, mixed> $evidence
     * @param array<int, array<string, mixed>> $recs
     */
    private static function add(array &$recs, string $id, string $severity, ?string $domain, string $title, string $detail, array $evidence): void
    {
        $recs[] = [
            'id'       => $id,
            'severity' => $severity,
            'domain'   => $domain,
            'title'    => $title,
            'detail'   => $detail,
            'evidence' => $evidence,
        ];
    }

    /**
     * نافذة السجل بالساعات للقواعد المبنية على معدّل. مجهولة أو أقصر من MIN_RATE_HOURS
     * → لا معدّل (تُخطّى القواعد) + ملاحظة للمستخدم.
     *
     * @param array<string, mixed> $d
     * @param string[] $notes
     */
    private static function rateWindow(array $d, array &$notes): ?float
    {
        $h = $d['requests']['hours'] ?? null;
        if (!is_numeric($h) || (float) $h < self::MIN_RATE_HOURS) {
            $notes[] = Lang::t('{0}: نافذة سجل الوصول {1} — تُخطّى قواعد المعدّل (طلبات/ساعة)', ($d['domain'] ?? '?'), (is_numeric($h) ? Lang::t('قصيرة جداً ({0})', self::windowAr((float) $h)) : Lang::t('غير معروفة')));
            return null;
        }
        return (float) $h;
    }

    /** «آخر 24 دقيقة» / «آخر 3.9 ساعة» */
    public static function windowAr(float $hours): string
    {
        return $hours < 1
            ? Lang::t('آخر {0} دقيقة', max(1, (int) round($hours * 60)))
            : Lang::t('آخر {0} ساعة', rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.'));
    }

    // ── القواعد ─────────────────────────────────────────────────────────────

    /** عمليات لكل نواة: افتراضي / CPU-bound (≥ 80% معالج للطلب) / IO-bound (≤ 30%) */
    public const PER_CORE_DEFAULT = 4;
    public const PER_CORE_CPU     = 2;
    public const PER_CORE_IO      = 6;

    /** «نواة واحدة / نواتان / 3 أنوية / 12 نواة» */
    public static function coresAr(int $n): string
    {
        return match (true) {
            $n === 1              => Lang::t('نواة واحدة'),
            $n === 2              => Lang::t('نواتان'),
            $n >= 3 && $n <= 10   => Lang::t('{0} أنوية', $n),
            default               => Lang::t('{0} نواة', $n),
        };
    }

    /**
     * حدّ المعالج لـ max_children: cores × k، مقسوماً على الـ pools المشغولة بنسبة max_children الحالية
     * (مجموع كل الـ pools المشغولة يبقى ضمن cores × k).
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $domains
     * @return array{cap: int, k: int, k_reason: string, cores: int, share: float, avg_req_cpu: ?float}
     */
    public static function cpuCap(array $d, array $domains, int $cores): array
    {
        $cores  = max(1, $cores);
        $avgCpu = $d['fpm_status']['per_request']['avg_cpu_pct'] ?? null;
        $k      = self::PER_CORE_DEFAULT;
        $why    = 'default';
        if (is_numeric($avgCpu)) {
            if ((float) $avgCpu >= 80) {
                $k   = self::PER_CORE_CPU;
                $why = 'cpu_bound';
            } elseif ((float) $avgCpu <= 30) {
                $k   = self::PER_CORE_IO;
                $why = 'io_bound';
            }
        }
        $mine = max(1, (int) ($d['pool']['max_children'] ?? 1));
        $sum  = 0;
        $seen = false;
        foreach ($domains as $x) {
            if (empty($x['fpm']) || ((int) ($x['live']['procs'] ?? 0) === 0 && $x['domain'] !== $d['domain'])) {
                continue;
            }
            $sum += max(1, (int) ($x['pool']['max_children'] ?? 1));
            $seen = $seen || $x['domain'] === $d['domain'];
        }
        if (!$seen) {
            $sum += $mine;
        }
        $share = $sum > 0 ? $mine / $sum : 1.0;
        return ['cap' => (int) floor($cores * $k * $share), 'k' => $k, 'k_reason' => $why, 'cores' => $cores,
                'share' => $share, 'avg_req_cpu' => is_numeric($avgCpu) ? (float) $avgCpu : null];
    }

    /**
     * max_children المقترح = الأصغر بين حدّ الذاكرة وحدّ المعالج، لا أقل من الحالي.
     * (يستخدمه مولّد التوصيات ونموذج «ضبط PHP-FPM» وبوابة الخطر.)
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $domains
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public static function maxChildrenCalc(array $d, array $domains, array $server): array
    {
        $current = (int) ($d['pool']['max_children'] ?? 0);
        $memTot  = (float) ($server['mem_total_mb'] ?? 0);
        $avail   = (float) ($server['mem_available_mb'] ?? 0);
        $phpRss  = (float) ($server['php_rss_mb'] ?? 0);
        $budget  = min(self::PHP_RAM_SHARE * $memTot, $avail + $phpRss);

        // حصة الدومين من الذاكرة: من ذاكرة الـ pools الحية، وإن لم تكن له عمليات الآن فمن نسبة max_children
        $poolRss = 0.0;
        $sumMc   = 0;
        $fpmN    = 0;
        foreach ($domains as $x) {
            if (empty($x['fpm'])) {
                continue;
            }
            $fpmN++;
            $poolRss += (float) ($x['live']['rss_mb'] ?? 0);
            $sumMc   += (int) ($x['pool']['max_children'] ?? 0);
        }
        $myRss = (float) ($d['live']['rss_mb'] ?? 0);
        if ($poolRss > 0 && $myRss > 0) {
            $share = $myRss / $poolRss;
        } elseif ($sumMc > 0 && $current > 0) {
            $share = $current / $sumMc;
        } else {
            $share = 1 / max(1, $fpmN);
        }
        $avg    = (float) ($d['live']['avg_rss_mb'] ?? 0);
        $avgSrc = 'measured';
        if ($avg <= 0) {
            $avg    = self::FALLBACK_AVG_MB;
            $avgSrc = 'assumed';
        }
        $memCap = (int) floor($budget * $share / $avg);
        $cpu    = self::cpuCap($d, $domains, (int) ($server['cpus'] ?? 1));
        $bound  = min($memCap, $cpu['cap']);
        return [
            'current'        => $current,
            'budget_mb'      => $budget,
            'share'          => $share,
            'avg_rss_mb'     => $avg,
            'avg_rss_source' => $avgSrc,
            'memory_cap'     => $memCap,
            'cpu'            => $cpu,
            'bound_by'       => $cpu['cap'] < $memCap ? 'cpu' : 'memory',
            'suggested'      => max($current, $bound),
        ];
    }

    /**
     * رفع max_children حين: بلوغ الحد في السجل خلال 24 س، أو «max children reached» > 0 في صفحة حالة FPM
     * منذ بدء الخدمة، أو طابور انتظار الآن (listen queue > 0).
     * المقترح = الأصغر بين حدّ الذاكرة وحدّ المعالج، لا أقل من الحالي، ولا أكثر من حدّ الذاكرة.
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $domains
     * @param array<string, mixed> $server
     * @param array<int, array<string, mixed>> $recs
     */
    private static function maxChildren(array $d, array $domains, array $server, array &$recs): void
    {
        $sat     = is_array($d['saturation'] ?? null) ? $d['saturation'] : [];
        $fs      = is_array($d['fpm_status'] ?? null) ? $d['fpm_status'] : null;
        $d1      = (int) ($sat['d1'] ?? 0);
        $reached = (int) ($fs['max_children_reached'] ?? 0);
        $queue   = (int) ($fs['listen_queue'] ?? 0);
        if ($d1 <= 0 && $reached <= 0 && $queue <= 0) {
            return;
        }
        // بلوغ الحد في السجل كله قبل آخر reload (أي قبل الإعداد الحالي) ولا دليل حي بعده → ليس عن هذا الإعداد
        $poolStart = $d['churn']['pool_start'] ?? null;
        $lastHit   = $sat['last'] ?? null;
        $preChange = is_string($poolStart) && is_string($lastHit) && strtotime($lastHit) < strtotime($poolStart);
        if ($preChange && $reached <= 0 && $queue <= 0) {
            return;
        }
        $calc      = self::maxChildrenCalc($d, $domains, $server);
        $current   = $calc['current'];
        $budget    = $calc['budget_mb'];
        $share     = $calc['share'];
        $avg       = $calc['avg_rss_mb'];
        $avgSrc    = $calc['avg_rss_source'];
        $memCap    = $calc['memory_cap'];
        $cpu       = $calc['cpu'];
        $binding   = $calc['bound_by'];
        $suggested = $calc['suggested'];
        $coresAr   = self::coresAr($cpu['cores']);
        $kWhy = match ($cpu['k_reason']) {
            'cpu_bound' => Lang::t(' (الطلبات ثقيلة على المعالج: متوسط {0}% للطلب → {1} لكل نواة)', round((float) $cpu['avg_req_cpu']), $cpu['k']),
            'io_bound'  => Lang::t(' (الطلبات تنتظر قاعدة البيانات/الشبكة غالباً: متوسط {0}% معالج للطلب → {1} لكل نواة)', round((float) $cpu['avg_req_cpu']), $cpu['k']),
            default     => Lang::t(' ({0} عمليات لكل نواة)', $cpu['k']),
        };

        $slow   = $d['slowlog'] ?? null;
        $slowN  = is_array($slow) ? (int) ($slow['d7'] ?? 0) : 0;
        $why    = [];
        if ($d1 > 0) {
            $why[] = Lang::t('وصل الـ pool إلى الحد الأقصى من العمليات {0} مرة خلال 24 ساعة ({1} خلال 7 أيام)', $d1, (int) ($sat['d7'] ?? 0));
        }
        if ($reached > 0) {
            $why[] = Lang::t('صفحة حالة PHP-FPM تسجّل بلوغ الحد {0} مرة منذ بدء الخدمة', $reached);
        }
        if ($queue > 0) {
            $why[] = Lang::t('وفي الطابور الآن {0} زائر ينتظرون عملية فارغة', $queue);
        }
        $detail = implode(' — ', $why) . '. ';
        $limits = $binding === 'cpu'
            ? Lang::t('الذاكرة تسمح بـ {0} لكن المعالج ({1}) يحدّ إلى {2}{3}', $memCap, $coresAr, $cpu['cap'], $kWhy)
            : Lang::t('المعالج ({0}) يسمح بـ {1}{2} لكن الذاكرة تحدّ إلى {3} (ميزانية PHP {4} MB × حصة الدومين {5}% ÷ {6} MB للعملية)', $coresAr, $cpu['cap'], $kWhy, $memCap, round($budget), round($share * 100), round($avg));
        if ($suggested > $current) {
            $detail .= Lang::t('المقترح: pm.max_children = {0} (بدل {1}). {2}. عمليات أكثر من طاقة المعالج لا تخدم أسرع — تتزاحم على الأنوية فيبطؤ كل طلب. تجاوز هذا الرقم يحتاج أنوية أكثر، أو كاش الصفحات (رعد) الذي يقلّل عدد الطلبات التي تصل إلى PHP أصلاً.', $suggested, $current, $limits);
        } else {
            $detail .= Lang::t('لا مجال لرفعه الآن: {0}. الحل: كاش الصفحات (رعد) لتقليل الطلبات التي تصل إلى PHP، أو تخفيف الإضافات الثقيلة، أو ترقية المعالج/الذاكرة.', $limits);
        }
        if ($slowN > 0) {
            $detail .= Lang::t(' تنبيه: سجل البطء فيه {0} طلباً بطيئاً خلال 7 أيام — عالج السكربتات البطيئة أولاً، فالطلب البطيء يحجز العملية طويلاً.', $slowN);
        }
        // عند الحد المقترح أصلاً: لا «رفع» — الحل كاش/تخفيف/ترقية (تحذير لا حرج، إلا مع طابور الآن)
        $canRaise = $suggested > $current;
        $severity = ($canRaise || $queue > 0) ? 'critical' : 'warning';
        $title    = $canRaise ? Lang::t('رفع pm.max_children — الموقع يصل للحد الأقصى') : Lang::t('الموقع عند حد المعالج/الذاكرة — قلّل الطلبات التي تصل إلى PHP');
        self::add($recs, 'max_children', $severity, $d['domain'], $title, $detail, [
            'hits_24h'             => $d1,
            'hits_7d'              => (int) ($sat['d7'] ?? 0),
            'last'                 => $sat['last'] ?? null,
            'max_children_reached' => $fs !== null ? $reached : null,
            'listen_queue'         => $fs !== null ? $queue : null,
            'max_listen_queue'     => $fs['max_listen_queue'] ?? null,
            'current'              => $current,
            'suggested'            => $suggested,
            'memory_cap'           => $memCap,
            'cpu_cap'              => $cpu['cap'],
            'bound_by'             => $binding,
            'cores'                => $cpu['cores'],
            'per_core'             => $cpu['k'],
            'avg_req_cpu_pct'      => $cpu['avg_req_cpu'],
            'avg_rss_mb'           => round($avg, 1),
            'avg_rss_source'       => $avgSrc,
            'php_budget_mb'        => (int) round($budget),
            'domain_share_pct'     => round($share * 100, 1),
            'slow_7d'              => $slowN,
        ]);
    }

    /**
     * (b) الموقع عند الحد الآن: العمليات الحية ≥ pm.max_children. حرج إن اقترن ببلوغ الحد في السجل
     * خلال 24 س أو «seems busy» أو كل العمليات مشغولة (R) الآن، وإلا تحذير.
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function liveSaturation(array $d, array &$recs): void
    {
        $max   = (int) ($d['pool']['max_children'] ?? 0);
        $procs = (int) ($d['live']['procs'] ?? 0);
        $queue = (int) ($d['fpm_status']['listen_queue'] ?? 0);
        if ($max <= 0 || ($procs < $max && $queue <= 0)) {
            return;
        }
        $busy     = (int) ($d['live']['busy'] ?? 0);
        $d1       = (int) ($d['saturation']['d1'] ?? 0);
        $busyWarn = (int) ($d['saturation']['busy_d1'] ?? 0);
        // طابور > 0 في صفحة الحالة = زوار ينتظرون فعلاً الآن (أقوى دليل)
        $critical = $queue > 0 || $d1 > 0 || $busyWarn > 0 || ($procs > 0 && $busy >= $procs);
        $detail   = $queue > 0
            ? Lang::t('{0} زائر ينتظرون الآن في طابور PHP-FPM لأن كل العمليات ({1}/{2}) مشغولة. ', $queue, $procs, $max)
            : Lang::t('كل العمليات المسموح بها ({0}) تعمل الآن — أي زائر إضافي ينتظر في الطابور حتى تتحرر عملية. ', $max);
        $detail  .= $critical
            ? Lang::t('وهذا ليس لحظياً: {0}{1}{2}', ($d1 > 0 ? Lang::t('السجل يُظهر بلوغ الحد {0} مرة خلال 24 ساعة. ', $d1) : ''), ($busyWarn > 0 ? Lang::t('وتحذير «seems busy» {0} مرة. ', $busyWarn) : ''), ($busy >= $procs ? Lang::t('وكل العمليات مشغولة فعلاً في لحظة القياس. ') : ''))
            : Lang::t('قد يكون لحظياً — راقبه بالتحديث بعد دقائق. ');
        $detail  .= Lang::t('راجع توصية max_children (إن ظهرت) وسجل البطء قبل الرفع.');
        self::add($recs, 'live_saturation', $critical ? 'critical' : 'warning', $d['domain'],
            Lang::t('الموقع عند حدّ العمليات الآن ({0}/{1})', $procs, $max), $detail, [
                'procs'        => $procs,
                'max_children' => $max,
                'busy_now'     => $busy,
                'hits_24h'     => $d1,
                'busy_warn_24h' => $busyWarn,
                'listen_queue'  => isset($d['fpm_status']) ? $queue : null,
                'max_children_reached' => $d['fpm_status']['max_children_reached'] ?? null,
            ]);
    }

    /** @param array<string, mixed> $d */
    private static function churnRate(array $d): array
    {
        $c = is_array($d['churn'] ?? null) ? $d['churn'] : [];
        return [(float) ($c['per_hour'] ?? 0), is_numeric($c['avg_life_s'] ?? null) ? (float) $c['avg_life_s'] : null,
                (int) ($c['respawns_24h'] ?? 0), $c];
    }

    /**
     * (a) pm.max_requests صغير + churn عالٍ: كل عملية تُقتل بعد عدد قليل من الطلبات فيُعاد إقلاع PHP
     * (تحميل الامتدادات، الاتصال بقاعدة البيانات، تسخين الكاش المحلي) ويُكتب سطران في السجل لكل مرة.
     *
     * @param array<string, mixed> $d
     * @param array<string, mixed>|null $version
     * @param array<int, array<string, mixed>> $recs
     */
    private static function maxRequestsChurn(array $d, ?array $version, array &$recs): void
    {
        $mr = $d['pool']['max_requests'] ?? null;
        if (!is_int($mr) || $mr <= 0 || $mr >= self::LOW_MAX_REQUESTS) {
            return;
        }
        if (!empty($d['churn']['warming_up'])) {
            return;   // أقل من 10 دقائق منذ إعادة التحميل: لا حكم على churn
        }
        [$perHour, $avgLife, $n24, $c] = self::churnRate($d);
        $shortLife = $avgLife !== null && $avgLife < self::SHORT_LIFE_S && $n24 >= self::CHURN_MIN_SAMPLES;
        if ($perHour < self::CHURN_PER_HOUR && !$shortLife) {
            return;
        }
        $suggest = !empty($d['is_wordpress']) ? 1000 : 500;
        $logMb   = $version['error_log']['size_mb'] ?? null;
        $detail  = Lang::t('pm.max_requests = {0} يعني أن كل عملية PHP تُقتل بعد {1} طلباً فقط وتولد عملية جديدة مكانها. كل ولادة تعيد إقلاع PHP من الصفر (تحميل الامتدادات وفتح الاتصالات وتسخين الذاكرة) — وقت معالج ضائع وزمن استجابة أعلى للزائر. هنا تولد {2} عملية في الساعة{3}. وكل ولادة تكتب سطرين في سجل أخطاء PHP-FPM{4} فيغرق السجل بضجيج يخفي الأخطاء الحقيقية. {5} — راقب متوسط ذاكرة العملية بعد التغيير. يُضبط من MultiPHP Manager ← PHP-FPM لهذا الدومين.', $mr, $mr, round($perHour), ($avgLife !== null ? Lang::t(' ومتوسط عمر العملية {0} ثانية فقط', round($avgLife)) : ''), (is_numeric($logMb) ? Lang::t(' (حجمه الآن {0} MB)', $logMb) : ''), ($suggest === 1000
                ? Lang::t('المقترح: pm.max_requests = 1000 لووردبريس إن لم تكن فيه إضافة تسرّب الذاكرة (أو 500 إن كنت تشك في تسرّب)')
                : Lang::t('المقترح: pm.max_requests = 500')));
        self::add($recs, 'max_requests_churn', 'warning', $d['domain'], Lang::t('العمليات تُقتل وتولد باستمرار — ارفع pm.max_requests'), $detail, [
            'respawns_per_hour' => round($perHour, 1),
            'respawns_24h'      => $n24,
            'avg_life_s'        => $avgLife,
            'max_requests'      => $mr,
            'suggested'         => $suggest,
            'error_log_mb'      => $logMb,
        ]);
    }

    /**
     * (c) ondemand مع process_idle_timeout قصير على موقع بزيارات مستمرة: العمليات تموت بعد ثوانٍ من الخمول
     * ثم تولد من جديد مع الطلب التالي.
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function idleTimeout(array $d, array &$recs): void
    {
        $idle = $d['pool']['process_idle_timeout'] ?? null;
        if (($d['pool']['pm'] ?? null) !== 'ondemand' || !is_int($idle) || $idle > self::SHORT_IDLE_S) {
            return;
        }
        if (!empty($d['churn']['warming_up'])) {
            return;
        }
        [$perHour, $avgLife, $n24] = self::churnRate($d);
        if ($perHour < self::CHURN_PER_HOUR) {
            return;
        }
        self::add($recs, 'idle_timeout', 'info', $d['domain'], Lang::t('pm.process_idle_timeout قصير لموقع بزيارات مستمرة'),
            Lang::t('النمط ondemand يقتل العملية بعد {0} ثوانٍ من الخمول، والموقع يستقبل زيارات باستمرار فتولد عمليات جديدة {1} مرة في الساعة. اجعلها 60 ثانية: تبقى العملية حية ما دامت تخدم طلباً واحداً على الأقل كل دقيقة، وتُحرَّر ذاكرتها حين يهدأ الموقع.', $idle, round($perHour)), [
                'pm'                   => 'ondemand',
                'process_idle_timeout' => $idle,
                'respawns_per_hour'    => round($perHour, 1),
                'avg_life_s'           => $avgLife,
                'suggested'            => self::SUGGESTED_IDLE_S,
            ]);
    }

    /**
     * dynamic مع max_spare_servers < max_children: كل ثانية يقتل FPM العمليات الخاملة فوق max_spare
     * ثم يولد غيرها مع الموجة التالية — ولا يظهر ذلك في سجل الأخطاء (مستوى debug في وضع dynamic)،
     * لذا الدليل من أعمار العمليات الحية.
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function dynamicIdleKills(array $d, array &$recs): void
    {
        $c = is_array($d['churn'] ?? null) ? $d['churn'] : [];
        if (($d['pool']['pm'] ?? null) !== 'dynamic' || !empty($c['warming_up'])) {
            return;
        }
        $est = $c['estimated_per_hour_from_ages'] ?? null;
        $mc  = (int) ($d['pool']['max_children'] ?? 0);
        $mx  = (int) ($d['pool']['max_spare_servers'] ?? 0);
        if (!is_numeric($est) || (float) $est < self::DYNAMIC_KILLS_PER_HOUR || $mc <= 0 || $mx >= $mc) {
            return;
        }
        $spares = PhpPoolTuning::deriveSpares($mc);
        self::add($recs, 'dynamic_idle_kills', 'warning', $d['domain'], Lang::t('dynamic يقتل العمليات الخاملة ثم يعيد ولادتها — ارفع max_spare_servers'),
            Lang::t('في وضع dynamic يقتل PHP-FPM كل عملية خاملة زائدة عن max_spare_servers ({0})، ثم يولد عمليات جديدة مع موجة الزيارات التالية — فكل موجة تعيد إقلاع PHP. أعمار العمليات الحية الآن: متوسط {1} ث، وسيط {2} ث، أصغرها {3} ث — أي نحو {4} ولادة في الساعة. سجل أخطاء PHP-FPM لا يُظهر ذلك في وضع dynamic (يسجّله بمستوى debug فقط)، لذا يبدو «هادئاً». الحل: max_spare_servers = {5} (= max_children) مع start = min_spare = {6}، أو الأبسط: pm = ondemand مع process_idle_timeout = 60 (تبقى العملية حية ما دامت تخدم طلباً كل دقيقة).', $mx, round((float) $c['age_avg_s']), round((float) $c['age_median_s']), round((float) $c['age_min_s']), round((float) $est), $mc, $spares['pm_start_servers']), [
                'estimated_per_hour' => (float) $est,
                'age_n'              => (int) ($c['age_n'] ?? 0),
                'age_avg_s'          => $c['age_avg_s'] ?? null,
                'age_median_s'       => $c['age_median_s'] ?? null,
                'age_min_s'          => $c['age_min_s'] ?? null,
                'max_spare_servers'  => $mx,
                'max_children'       => $mc,
                'suggested_max_spare' => $mc,
                'suggested_start'    => $spares['pm_start_servers'],
                'log_per_hour'       => $c['log_per_hour'] ?? null,
            ]);
    }

    /**
     * (d) عمليات قُتلت بإشارة (SIGSEGV = انهيار، SIGKILL = قتل قسري غالباً لنفاد الذاكرة/حد الموارد).
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function signals(array $d, array &$recs): void
    {
        $c = is_array($d['churn'] ?? null) ? $d['churn'] : [];
        $n24 = (int) ($c['signals_24h_total'] ?? 0);
        $n7  = (int) ($c['signals_7d'] ?? 0);
        if ($n24 <= 0 && $n7 <= 0) {
            return;
        }
        $sig    = is_array($c['signals_24h'] ?? null) ? $c['signals_24h'] : [];
        $parts  = [];
        foreach ($sig as $name => $n) {
            $parts[] = "{$name} × {$n}";
        }
        $detail = Lang::t('عمليات PHP انتهت بإشارة بدل الخروج الطبيعي{0}. ', ($parts !== [] ? Lang::t(' خلال 24 ساعة: {0}', implode(Lang::t('، '), $parts)) : Lang::t(' ({0} مرة خلال 7 أيام)', $n7)));
        if (($c['segfaults_24h'] ?? 0) > 0) {
            $detail .= Lang::t('SIGSEGV = انهيار PHP نفسه (امتداد معطوب أو خلل في OPcache/JIT) — الزائر يرى 502/503. ');
        }
        if (($c['sigkill_24h'] ?? 0) > 0) {
            $detail .= Lang::t('SIGKILL = قتل قسري، غالباً نفاد الذاكرة (OOM killer) أو حدود CloudLinux LVE. ');
        }
        $detail .= Lang::t('راجع سجل أخطاء PHP-FPM لهذا الإصدار وسجل النظام (journalctl -k) لنفس الوقت.');
        self::add($recs, 'signals', 'critical', $d['domain'], Lang::t('عمليات PHP تنهار أو تُقتل قسرياً'), $detail, [
            'signals_24h' => $parts,
            'signals_7d'  => $n7,
            'segfaults'   => (int) ($c['segfaults_24h'] ?? 0),
            'sigkill'     => (int) ($c['sigkill_24h'] ?? 0),
        ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function heavyProcesses(array $d, array &$recs): void
    {
        $avg = $d['live']['avg_rss_mb'] ?? null;
        if (!is_numeric($avg) || (float) $avg <= self::AVG_RSS_HEAVY_MB) {
            return;
        }
        $plugins = [];
        foreach (($d['slowlog']['top_plugins'] ?? []) as $p) {
            if (is_array($p) && count($plugins) < 3) {
                $plugins[] = $p['name'] . ' (' . $p['count'] . ')';
            }
        }
        $detail = Lang::t('كل عملية PHP تستهلك {0} MB في المتوسط (الحد المريح {1} MB) — غالباً إضافات أو قالب ثقيل يحمّل الكثير في كل طلب.', round((float) $avg), self::AVG_RSS_HEAVY_MB);
        $detail .= $plugins !== []
            ? Lang::t(' الأكثر ظهوراً في سجل البطء: {0}.', implode(Lang::t('، '), $plugins))
            : Lang::t(' فعّل سجل البطء لمعرفة الإضافة المسؤولة.');
        self::add($recs, 'heavy_processes', 'warning', $d['domain'], Lang::t('عمليات PHP ثقيلة الذاكرة'), $detail, [
            'avg_rss_mb'  => round((float) $avg, 1),
            'procs'       => (int) ($d['live']['procs'] ?? 0),
            'threshold'   => self::AVG_RSS_HEAVY_MB,
            'top_plugins' => $plugins,
        ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param string[] $top
     * @param array<int, array<string, mixed>> $recs
     */
    private static function slowlogOff(array $d, array $top, array &$recs): void
    {
        if (!in_array($d['domain'], $top, true) || !empty($d['slowlog']['enabled'])) {
            return;
        }
        $rank = array_search($d['domain'], $top, true) + 1;
        self::add($recs, 'enable_slowlog', 'info', $d['domain'], Lang::t('فعّل سجل البطء لهذا الموقع'),
            Lang::t('الموقع ضمن أعلى {0} مستهلكين لـ PHP (الترتيب {1}) وسجل البطء معطّل — فعّله من صف الدومين لمعرفة السكربت والإضافة المسؤولة عن الطلبات البطيئة.', self::TOP_CONSUMERS, $rank), [
                'rank'    => $rank,
                'cpu_pct' => (float) ($d['live']['cpu_pct'] ?? 0),
                'rss_mb'  => (float) ($d['live']['rss_mb'] ?? 0),
            ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function cgiMode(array $d, array &$recs): void
    {
        $c = $d['cgi'] ?? null;
        if (!is_array($c)) {
            return;
        }
        self::add($recs, 'php_cgi_mode', 'warning', $d['domain'], Lang::t('الموقع يشغّل PHP بنمط CGI البطيء'),
            Lang::t('السيرفر مضبوط على {0}، لكن ملف ‎.htaccess لهذا الموقع ما زال فيه سطر التشغيل القديم. لذلك يبدأ كل طلب عملية PHP جديدة تقرأ ملفات الموقع من الصفر، ولا يفيده OPcache. يحدث هذا غالباً بعد نقل الموقع أو تغيير نوع التشغيل. الحل: خذ نسخة من ‎.htaccess، ثم من WHM » MultiPHP Manager اختر الموقع وطبّق عليه الإصدار نفسه ({1})، فيكتب cPanel السطر الصحيح ويعيد تحميل Apache مرة واحدة. بعدها تبقى عمليات PHP مفتوحة وتستهلك ذاكرة أكثر، فراقبها.',
                $c['server_sapi'] === 'fcgi' ? 'fcgid' : 'LSAPI', $c['version']), [
                'file'    => $c['file'],
                'handler' => $c['handler'],
                'command' => "whmapi1 php_set_vhost_versions version={$c['version']} vhost={$c['vhost']}",
            ]);
    }

    private static function eol(array $d, array &$recs): void
    {
        if (empty($d['eol']) || !is_string($d['php_version'] ?? null)) {
            return;
        }
        $label = (string) ($d['php_label'] ?? $d['php_version']);
        self::add($recs, 'php_eol', 'warning', $d['domain'], Lang::t('PHP {0} منتهي الدعم — رقِّ الإصدار', $label),
            Lang::t('هذا الإصدار لم يعد يتلقى تحديثات أمنية، وPHP {0}+ أسرع بوضوح لووردبريس. غيّر الإصدار من MultiPHP Manager بعد تجربة الموقع على نسخة staging.', PhpDiagnostics::EOL_BEFORE), [
                'php_version' => $d['php_version'],
                'eol_before'  => PhpDiagnostics::EOL_BEFORE,
            ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function wpCron(array $d, float $hours, array &$recs): void
    {
        $hits = (int) ($d['requests']['wp_cron'] ?? 0);
        $rate = $hits / $hours;
        if ($hits < self::RATE_MIN_HITS || $rate < self::WP_CRON_PER_HOUR || ($d['wp']['disable_wp_cron'] ?? null) !== false) {
            return;
        }
        self::add($recs, 'wp_cron', 'warning', $d['domain'], Lang::t('wp-cron.php يُستدعى مع الزيارات — استبدله بـ cron حقيقي'),
            Lang::t('ووردبريس يشغّل wp-cron.php عند الزيارات: {0} استدعاء في {1} أي ~{2} استدعاء/ساعة، وكل استدعاء عملية PHP كاملة. الحل (يدوياً — رعد لا يغيّره تلقائياً): أضف define(\'DISABLE_WP_CRON\', true); إلى wp-config.php ثم مهمة cron في cPanel كل 5 دقائق: wget -q -O - https://{3}/wp-cron.php?doing_wp_cron >/dev/null 2>&1', $hits, self::windowAr($hours), round($rate), $d['domain']), [
                'wp_cron_hits'       => $hits,
                'per_hour'           => round($rate, 1),
                'window_hours'       => $hours,
                'threshold_per_hour' => self::WP_CRON_PER_HOUR,
                'min_hits'           => self::RATE_MIN_HITS,
            ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function adminAjax(array $d, float $hours, array &$recs): void
    {
        $r    = is_array($d['requests'] ?? null) ? $d['requests'] : [];
        $hits = (int) ($r['admin_ajax'] ?? 0);
        $base = (int) ($r['dynamic'] ?? 0) > 0 ? (int) $r['dynamic'] : (int) ($r['total'] ?? 0);
        $rate = $hits / $hours;
        if ($hits < self::RATE_MIN_HITS || $rate < self::AJAX_PER_HOUR || $base <= 0 || $hits / $base < self::AJAX_MIN_SHARE) {
            return;
        }
        $pct = round($hits / $base * 100, 1);
        self::add($recs, 'admin_ajax', 'warning', $d['domain'], Lang::t('admin-ajax.php يستهلك حصة كبيرة من الطلبات'),
            Lang::t('{0}% من طلبات PHP تذهب إلى admin-ajax.php ({1} طلباً في {2} أي ~{3} طلب/ساعة) — غالباً Heartbeat API في لوحة التحكم أو إضافة تستعلم دورياً (سلة، إحصائيات، دردشة). قلّل تكرار Heartbeat (إضافة Heartbeat Control) وراجع الإضافات التي تستدعيه.', $pct, $hits, self::windowAr($hours), round($rate)), [
                'admin_ajax_hits'    => $hits,
                'per_hour'           => round($rate, 1),
                'window_hours'       => $hours,
                'threshold_per_hour' => self::AJAX_PER_HOUR,
                'share_pct'          => $pct,
                'dynamic'            => $base,
            ]);
    }

    /**
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function xmlrpc(array $d, float $hours, array &$recs): void
    {
        $hits = (int) ($d['requests']['xmlrpc'] ?? 0);
        $rate = $hits / $hours;
        if ($hits < self::RATE_MIN_HITS || $rate < self::XMLRPC_PER_HOUR) {
            return;
        }
        self::add($recs, 'xmlrpc', 'warning', $d['domain'], Lang::t('طلبات xmlrpc.php كثيرة — احجبه'),
            Lang::t('{0} طلباً إلى xmlrpc.php في {1} أي ~{2} طلب/ساعة — غالباً محاولات تخمين كلمات مرور أو pingback spam، وكل طلب عملية PHP. فعّل «حظر xmlrpc.php» من تبويب الويب سيرفر في رعد (يعطّل Jetpack وتطبيق الجوال)، أو حماية البوتات.', $hits, self::windowAr($hours), round($rate)), [
                'xmlrpc_hits'        => $hits,
                'per_hour'           => round($rate, 1),
                'window_hours'       => $hours,
                'threshold_per_hour' => self::XMLRPC_PER_HOUR,
            ]);
    }

    /**
     * ملفات ثابتة غير موجودة تُقلع PHP: طلب صورة محذوفة يُردّ عليه 301/404، وسبب ذلك أن
     * Raad اليوم يوسّط الملفات الثابتة إلى Apache، و.htaccess ووردبريس القياسي يمرّر أي
     * ملف غير موجود (RewriteCond !-f) إلى index.php فيقلع ووردبريس كاملاً ليردّ 301.
     * الخيار strict في «الملفات الثابتة» يجعل Nginx يردّ 404 بنفسه فلا يصل الطلب إلى PHP.
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function staticToPhp(array $d, float $hours, array &$recs): void
    {
        $r    = is_array($d['requests'] ?? null) ? $d['requests'] : [];
        $hits = (int) ($r['static_missing'] ?? 0);
        $tot  = (int) ($r['total'] ?? 0);
        $pct  = $tot > 0 ? round($hits / $tot * 100, 1) : 0.0;
        $rate = $hits / $hours;
        if ($hits < self::RATE_MIN_HITS || $tot <= 0 || $pct < self::STATIC_MISS_MIN_PCT || $rate < self::STATIC_MISS_PER_HOUR) {
            return;
        }
        self::add($recs, 'static_to_php', 'warning', $d['domain'],
            Lang::t('{0}% من الطلبات ملفات ثابتة غير موجودة — وكل واحد منها يُقلع PHP', round($pct)),
            Lang::t('{0}% من طلبات هذا الموقع في {1} لملفات ثابتة (صور، CSS، JS) لم تعد موجودة على القرص: {2} طلباً من {3}، أي ~{4} طلب/ساعة، كلها رُدّ عليها 301 أو 404. الملفات الثابتة تمر اليوم عبر Apache، و.htaccess ووردبريس يمرّر أي ملف غير موجود إلى index.php، فكل طلب صورة محذوفة يُقلع ووردبريس كاملاً ليردّ 301 — عمل PHP كامل مقابل لا شيء. الحل: من WHM ← Raad ← إعدادات الويب سيرفر، اضبط «الملفات الثابتة» على strict («تقديم الموجود و404 للمفقود») فيردّ Nginx 404 بنفسه ولا يصل أي من هذه الطلبات إلى PHP إطلاقاً. تنبيه قبل التبديل: بعض الإضافات تُنشئ الصور عند أول طلب (محوّلات WebP، مُعيدات توليد المقاسات المصغّرة) وتعتمد على وصول الطلب إلى PHP — هذه تتعطل مع strict. ابدأ بالخيار serve («تقديم الموجود من القرص») فهو يوفّر قراءة الملفات الموجودة من Nginx ويُبقي المفقود على Apache كما هو، ثم انتقل إلى strict بعد التأكد.', round($pct), self::windowAr($hours), $hits, $tot, round($rate)), [
                'static_missing'     => $hits,
                'total'              => $tot,
                'share_pct'          => $pct,
                'per_hour'           => round($rate, 1),
                'window_hours'       => $hours,
                'threshold_pct'      => self::STATIC_MISS_MIN_PCT,
                'threshold_per_hour' => self::STATIC_MISS_PER_HOUR,
                'min_hits'           => self::RATE_MIN_HITS,
                'setting'            => 'static_files=strict',
            ]);
    }

    /** أسماء عربية لأنواع الزواحف (نفسها في php-manager.js) */
    public static function kindAr(string $kind): string
    {
        return match ($kind) {
            'ai'      => Lang::t('ذكاء اصطناعي'),
            'search'  => Lang::t('محرك بحث'),
            'seo'     => 'SEO',
            'social'  => Lang::t('تواصل'),
            'scanner' => Lang::t('فاحص'),
            'tool'    => Lang::t('أداة'),
            'unknown' => Lang::t('بلا معرّف'),
            default   => Lang::t('زاحف'),
        };
    }

    /**
     * زحف ثقيل: نسبة الزواحف من الطلبات + معدّلها/ساعة. كل طلب زاحف = صفحة PHP كاملة.
     *
     * @param array<string, mixed> $d
     * @param array<int, array<string, mixed>> $recs
     */
    private static function botLoad(array $d, float $hours, array &$recs): void
    {
        $r    = is_array($d['requests'] ?? null) ? $d['requests'] : [];
        $tot  = (int) ($r['bot_total'] ?? 0);
        $pct  = (float) ($r['bot_pct'] ?? 0);
        $rate = $tot / $hours;
        if ($tot < self::RATE_MIN_HITS || $pct < self::BOT_MIN_PCT || $rate < self::BOT_PER_HOUR) {
            return;
        }
        $top  = array_slice(array_values(array_filter(is_array($r['top_bots'] ?? null) ? $r['top_bots'] : [], 'is_array')), 0, 5);
        $list = [];
        foreach ($top as $b) {
            $n     = (int) ($b['count'] ?? 0);
            $ph    = isset($b['per_hour']) ? (int) $b['per_hour'] : (int) round($n / $hours);
            $list[] = Lang::t('{0}: {1} طلباً (~{2}/ساعة، {3})', ($b['name'] ?? '?'), $n, $ph, self::kindAr((string) ($b['kind'] ?? 'other')));
        }
        $ai    = (int) (($r['bot_kinds'] ?? [])['ai'] ?? 0);
        $aiTxt = $ai > 0
            ? Lang::t(' منها {0} طلباً (~{1}/ساعة) لزواحف الذكاء الاصطناعي — هذه لا تجلب زواراً إطلاقاً.', $ai, round($ai / $hours))
            : '';
        self::add($recs, 'bot_load', 'warning', $d['domain'], Lang::t('الزواحف تستهلك {0}% من الطلبات', round($pct)),
            Lang::t('{0}% من الطلبات في {1} زواحف لا بشر ({2} طلباً، ~{3} طلب/ساعة). أكثرها: {4}.{5} كل واحد من هذه الطلبات يولّد صفحة PHP كاملة (نفس تكلفة زائر حقيقي). الحل: حدّد معدّلها أو احجب الأسوأ منها من تبويب «حماية البوتات» في رعد، وفعّل كاش الصفحات حتى لا يصل الزحف المتكرر إلى PHP أصلاً.', round($pct), self::windowAr($hours), $tot, round($rate), implode(' · ', $list), $aiTxt), [
                'bot_total'          => $tot,
                'bot_pct'            => $pct,
                'bot_per_hour'       => round($rate, 1),
                'ai_total'           => $ai,
                'ai_per_hour'        => $ai > 0 ? round($ai / $hours, 1) : 0,
                'window_hours'       => $hours,
                'top_bots'           => $top,
                'threshold_pct'      => self::BOT_MIN_PCT,
                'threshold_per_hour' => self::BOT_PER_HOUR,
            ]);
    }

    /**
     * كاش الكائنات: موقع ووردبريس بلا object-cache.php وطلباته PHP مكلفة فعلياً (معالج أو زمن).
     *
     * @param array<string, mixed> $d
     * @param array<string, mixed> $server
     * @param array<int, array<string, mixed>> $recs
     */
    private static function objectCache(array $d, array $server, array &$recs): void
    {
        if (!is_array($d['wp'] ?? null) || !empty($d['wp']['object_cache']['present'])) {
            return;
        }
        $pr  = is_array($d['fpm_status']['per_request'] ?? null) ? $d['fpm_status']['per_request'] : [];
        $cpu = is_numeric($pr['avg_cpu_pct'] ?? null) ? (float) $pr['avg_cpu_pct'] : null;
        $ms  = is_numeric($pr['avg_duration_ms'] ?? null) ? (float) $pr['avg_duration_ms'] : null;
        if (!(($cpu !== null && $cpu >= self::OBJ_CACHE_MIN_CPU) || ($ms !== null && $ms >= self::OBJ_CACHE_MIN_MS))) {
            return;
        }
        $redis = !empty($server['redis_running']);
        $meas  = [];
        if ($cpu !== null) {
            $meas[] = Lang::t('متوسط معالج الطلب {0}%', round($cpu, 1));
        }
        if ($ms !== null) {
            $meas[] = Lang::t('متوسط زمن الطلب {0} ms', round($ms));
        }
        self::add($recs, 'object_cache', 'info', $d['domain'], Lang::t('فعّل كاش الكائنات (Redis) لهذا الموقع'),
            Lang::t('الموقع بلا object-cache.php: كل طلب يعيد تنفيذ نفس استعلامات قاعدة البيانات من الصفر. كاش الكائنات يحفظ نتائج الاستعلامات المتكررة في الذاكرة بين الطلبات، فيقلّل زمن PHP وحمل MySQL. المقياس هنا: {0}. {1}', implode(' · ', $meas), ($redis
                ? Lang::t('Redis يعمل على السيرفر الآن — يكفي تثبيت إضافة «Redis Object Cache» وتفعيلها.')
                : Lang::t('Redis لا يعمل على السيرفر الآن، وهو شرط لعمل الكاش: ثبّته/شغّله أولاً من تبويب «البرامج» في رعد، ثم ثبّت إضافة «Redis Object Cache» وفعّلها.'))), [
                'redis_running'     => $redis,
                'avg_req_cpu_pct'   => $cpu,
                'avg_duration_ms'   => $ms,
                'threshold_cpu_pct' => self::OBJ_CACHE_MIN_CPU,
                'threshold_ms'      => self::OBJ_CACHE_MIN_MS,
            ]);
    }

    /**
     * قاعدة OPcache — مبنية على القياس لا على شكل الإعداد.
     *
     * لماذا تغيّرت؟ كان الإصدار السابق يطلق «تحذير» لمجرد أن max_accelerated_files = 4000
     * (افتراضي EA4) أو interned_strings_buffer = 8. على سيرفر حقيقي بموقع واحد قد تكون 4000
     * كافية تماماً — والتحذير حينها ادّعاء بلا دليل. الآن:
     *   • بلا قياس        → info فقط: «الإعداد يبدو صغيراً، والحالة الحقيقية غير مقيسة» + زر القياس
     *   • قياس سليم       → ok: «OPcache سليم — لا تغيير» بالأرقام
     *   • قياس يقول امتلأ → warning باقتراح رقم محسوب من العدد المقيس
     *   • مهدور ≥ 25%     → قاعدة مستقلة (سببها تغيّر الملفات على القرص)
     *   • interned ≥ 90%  → قاعدة مستقلة
     *
     * @param array<string, mixed> $v صف الإصدار من التشخيص
     * @param array<string, mixed> $server
     * @param array<int, array<string, mixed>> $recs
     */
    private static function opcache(array $v, array $server, array &$recs): void
    {
        $oc = $v['opcache'] ?? null;
        // إصدار بلا مواقع ولا FPM يعمل لا يهم
        if (!is_array($oc) || empty($oc['config_found']) || ((int) ($v['domains'] ?? 0) === 0 && empty($v['fpm_active']))) {
            return;
        }
        $label = (string) ($v['label'] ?? $v['version']);
        if (empty($oc['enabled'])) {
            self::add($recs, 'opcache', 'critical', null, Lang::t('OPcache غير مفعّل في PHP {0}', $label),
                Lang::t('بدون OPcache يُعاد تحليل كل ملفات PHP في كل طلب — أكبر هدر للمعالج. فعّله عبر بروفايل PHP في رعد.'), [
                    'version' => $v['version'],
                    'loaded'  => (bool) ($oc['loaded'] ?? false),
                ]);
            return;
        }

        $m = is_array($oc['measured'] ?? null) && !empty($oc['measured']['ok']) ? $oc['measured'] : null;
        if ($m === null) {
            self::opcacheUnmeasured($v, $oc, $label, $recs);
            return;
        }
        if (($m['verdict'] ?? null) === 'disabled') {
            self::add($recs, 'opcache', 'critical', null, Lang::t('OPcache غير مفعّل داخل عمليات PHP-FPM في PHP {0}', $label),
                Lang::t('القياس الحقيقي عبر socket الـ pool يقول إن OPcache غير مفعّل داخل عمليات FPM (وإن بدا مفعّلاً في ini) — كل طلب يعيد تحليل كل ملفات PHP. راجع 10-opcache.ini وتحميل الامتداد zend_extension=opcache.so.'), [
                    'version' => $v['version'],
                    'measured_at' => self::opcWhen($m),
                    'domain'  => $m['domain'] ?? null,
                ]);
            return;
        }

        if (($m['verdict'] ?? null) === 'cold') {
            self::opcacheCold($v, $m, $label, $recs);
            return;   // لا «سليم»، ولا اقتراح حجم: كلاهما يُبنى على أرقام لا تعني شيئاً
        }

        self::opcacheMeasured($v, $oc, $m, $server, $label, $recs);
        self::opcacheWasted($v, $m, $label, $recs);
        self::opcacheInterned($v, $oc, $m, $label, $recs);
    }

    /**
     * القياس نجح لكنه بارد: العملية وُلِّدت للفحص أو لم تخدم طلباً بعد.
     *
     * لا نقول «سليم» ولا نقترح حجماً. قياس على pool نائم قاس عملية خلقها الفحص
     * نفسه: hits 0، misses 1، num_cached_scripts 0 — ثم verdict = healthy. هذا
     * طمأنينة كاذبة، وهي نفسها نمط الفشل الذي وُجد هذا المشروع ليمنعه.
     *
     * @param array<string, mixed> $v
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $recs
     */
    private static function opcacheCold(array $v, array $m, string $label, array &$recs): void
    {
        $s      = is_array($m['statistics'] ?? null) ? $m['statistics'] : [];
        $hits   = $s['hits'] ?? null;
        $miss   = $s['misses'] ?? null;
        $cached = $s['num_cached_scripts'] ?? null;
        $up     = $s['uptime_s'] ?? null;

        $why = [];
        if (($m['spawned'] ?? null) === true) {
            $why[] = Lang::t('الـ pool كان نائماً (لا عملية واحدة تعمل) فولّد الفحص عملية جديدة');
        }
        if (is_int($cached) && $cached === 0) {
            $why[] = Lang::t('لا ملف واحد مخزَّن في OPcache');
        }
        if (is_numeric($hits) && is_numeric($miss)) {
            $why[] = "hits {$hits} · misses {$miss}";
        }
        if (is_numeric($up)) {
            $why[] = Lang::t('عمر العملية {0} ثانية', $up);
        }

        self::add($recs, 'opcache', 'info', null, Lang::t('قياس OPcache في PHP {0} بارد — الأرقام غير ذات معنى', $label),
            Lang::t('العمليات كانت نائمة فوُلِّدت عملية جديدة — ذاكرة OPcache فارغة، الأرقام غير ذات معنى. أعد القياس والموقع تحت زيارات فعلية. {0}لا نقول «سليم» ولا نقترح رفع max_accelerated_files أو memory_consumption من هذه الأرقام: حكمٌ على كاش فارغ لا يخبرك بشيء عن موقعك، ورفع الحجم بلا سبب يحجز ذاكرة مشتركة بلا فائدة. الطريقة الصحيحة: اجعل الموقع يستقبل زيارات حقيقية (أو افتح صفحاته بنفسك دقيقة) ثم اضغط «قياس OPcache» مرة أخرى.', ($why !== [] ? Lang::t('التفاصيل: {0}. ', implode(' · ', $why)) : '')), [
                'version'            => $v['version'],
                'domain'             => $m['domain'] ?? null,
                'measured_at'        => self::opcWhen($m),
                'verdict'            => 'cold',
                'spawned'            => $m['spawned'] ?? null,
                'procs'              => $m['procs'] ?? null,
                'hits'               => $hits,
                'misses'             => $miss,
                'num_cached_scripts' => $cached,
                'uptime_s'           => $up,
            ]);
    }

    /**
     * بلا قياس: نقول إن الإعداد يبدو صغيراً — ولا ندّعي أنه مشكلة. info، لا warning.
     *
     * @param array<string, mixed> $v
     * @param array<string, mixed> $oc
     * @param array<int, array<string, mixed>> $recs
     */
    private static function opcacheUnmeasured(array $v, array $oc, string $label, array &$recs): void
    {
        $mem      = $oc['memory_consumption'] ?? null;
        $files    = $oc['max_accelerated_files'] ?? null;
        $interned = $oc['interned_strings_buffer'] ?? null;
        $low      = [];
        if (is_int($mem) && $mem < self::OPCACHE_MIN_MEM) {
            $low[] = "memory_consumption = {$mem} MB";
        }
        if (is_int($files) && $files < self::OPCACHE_MIN_FILES) {
            $low[] = "max_accelerated_files = {$files}";
        }
        // interned_strings_buffer وحده لا يُطلق توصية (افتراضي 8 MB يكفي مواقع كثيرة) —
        // يُذكر فقط حين يكون هناك سبب آخر أصلاً
        if ($low === []) {
            return;
        }
        if (is_int($interned) && $interned < 16) {
            $low[] = "interned_strings_buffer = {$interned} MB";
        }
        $failed = is_array($oc['measured'] ?? null) && !empty($oc['measured']['error'])
            ? Lang::t(' آخر محاولة قياس فشلت: {0}.', (string) $oc['measured']['error']) : '';
        self::add($recs, 'opcache', 'info', null, Lang::t('إعداد OPcache يبدو صغيراً في PHP {0} — لكنه لم يُقَس بعد', $label),
            Lang::t('{0} — هذه أرقام الإعداد فقط. حالة OPcache الحقيقية (معدّل الإصابة، كم ملفاً مخزَّناً فعلاً، الذاكرة المهدورة) تعيش داخل عمليات PHP-FPM ولا تظهر من CLI ولا من صفحة الحالة، فلا نستطيع القول إن هناك مشكلة قبل أن نقيس: 4000 ملفاً قد تكفي موقعاً واحداً وتضيق بمتجر WooCommerce. اضغط «قياس OPcache» لهذا الإصدار في بطاقة OPcache، وستتحوّل هذه التوصية إلى رقم — أو تختفي.{1}', implode(' · ', $low), $failed), [
                'version'                 => $v['version'],
                'memory_consumption'      => $mem,
                'max_accelerated_files'   => $files,
                'interned_strings_buffer' => $interned,
                'measured'                => false,
            ]);
    }

    /**
     * القياس موجود: إمّا «سليم» (ok) أو «امتلأ» (warning) بأرقام حقيقية.
     *
     * @param array<string, mixed> $v
     * @param array<string, mixed> $oc
     * @param array<string, mixed> $m
     * @param array<string, mixed> $server
     * @param array<int, array<string, mixed>> $recs
     */
    private static function opcacheMeasured(array $v, array $oc, array $m, array $server, string $label, array &$recs): void
    {
        $s        = is_array($m['statistics'] ?? null) ? $m['statistics'] : [];
        $mem      = is_array($m['memory'] ?? null) ? $m['memory'] : [];
        $hit      = is_numeric($s['hit_rate_pct'] ?? null) ? (float) $s['hit_rate_pct'] : null;
        $cached   = is_int($s['num_cached_scripts'] ?? null) ? $s['num_cached_scripts'] : null;
        $maxFiles = is_int($s['max_accelerated_files'] ?? null) ? $s['max_accelerated_files'] : ($oc['max_accelerated_files'] ?? null);
        $filesPct = is_numeric($s['scripts_pct'] ?? null) ? (float) $s['scripts_pct'] : null;
        $wasted   = is_numeric($mem['wasted_pct'] ?? null) ? (float) $mem['wasted_pct'] : null;
        $freePct  = is_numeric($mem['free_pct'] ?? null) ? (float) $mem['free_pct'] : null;
        $oom      = is_int($s['oom_restarts'] ?? null) ? $s['oom_restarts'] : 0;

        $ev = [
            'version'               => $v['version'],
            'domain'                => $m['domain'] ?? null,
            'measured_at'           => self::opcWhen($m),
            'hit_rate_pct'          => $hit,
            'num_cached_scripts'    => $cached,
            'max_accelerated_files' => $maxFiles,
            'scripts_pct'           => $filesPct,
            'memory_used_mb'        => $mem['used_mb'] ?? null,
            'memory_free_mb'        => $mem['free_mb'] ?? null,
            'wasted_pct'            => $wasted,
            'oom_restarts'          => $oom,
            'verdict'               => $m['verdict'] ?? null,
        ];

        $full = ($filesPct !== null && $filesPct >= self::OPC_FULL_FILES_PCT) || $oom > 0 || ($m['full'] ?? null) === true;
        if (!$full) {
            $healthy = ($hit === null || $hit >= self::OPC_OK_HIT_RATE)
                && ($filesPct === null || $filesPct < self::OPC_OK_FILES_PCT)
                && ($wasted === null || $wasted < self::OPC_OK_WASTED_PCT)
                && $oom === 0;
            if ($healthy) {
                self::add($recs, 'opcache', 'ok', null, Lang::t('OPcache سليم في PHP {0} — لا تغيير', $label),
                    Lang::t('{0} هذه أرقام مقيسة من داخل عمليات PHP-FPM عبر socket الـ pool، لا تخمين من ملف ini. لا ترفع max_accelerated_files ولا memory_consumption: الرفع بلا سبب يحجز ذاكرة مشتركة بلا فائدة.', self::opcNumbers($hit, $cached, $maxFiles, $mem)), $ev);
            }
            return;
        }

        // ── امتلأ: نقترح رقماً محسوباً من العدد المقيس، لا رقماً من كتاب ──
        $sugFiles = $cached !== null ? self::opcSuggestFiles($cached, is_int($maxFiles) ? $maxFiles : null) : null;
        $memBound = $oom > 0 || ($freePct !== null && $freePct < self::OPC_MEM_LOW_PCT);
        $curMem   = is_int($oc['memory_consumption'] ?? null) ? $oc['memory_consumption'] : null;
        $sugMem   = $memBound ? self::opcSuggestMemory($curMem, $server) : null;

        $why = [];
        if ($oom > 0) {
            $why[] = Lang::t('أُعيد تشغيل الكاش {0} مرة لنفاد ذاكرته (oom_restarts)', $oom);
        }
        if ($filesPct !== null && $cached !== null && $maxFiles !== null) {
            $why[] = Lang::t('المخزَّن {0} ملفاً من {1} ({2})', $cached, $maxFiles, self::pct($filesPct));
        }
        $detail = Lang::t('قياس حقيقي: {0}. حين يمتلئ OPcache يُطرد ملف ليدخل غيره، فيُعاد تحليله مع الطلب التالي — وهذا بالضبط ما يُفترض أن يمنعه. ', implode(' · ', $why !== [] ? $why : [Lang::t('الكاش ممتلئ')]));
        if ($sugFiles !== null) {
            $detail .= Lang::t('ارفع opcache.max_accelerated_files إلى {0} (العدد المقيس + هامش ~50%). ', $sugFiles);
            $ev['suggested_files'] = $sugFiles;
        }
        if ($sugMem !== null) {
            $detail .= Lang::t('والذاكرة هي المُقيِّد هنا (الحرّ {0}) → ارفع opcache.memory_consumption إلى {1} MB. ', self::pct($freePct ?? 0.0), $sugMem);
            $ev['suggested_memory_mb'] = $sugMem;
            $ev['memory_free_pct']     = $freePct;
        } elseif ($memBound) {
            $detail .= Lang::t('والذاكرة مقيِّدة أيضاً، لكن ميزانية ذاكرة السيرفر لا تسمح برفع memory_consumption الآن — راجع الذاكرة المتاحة أولاً. ');
            $ev['memory_free_pct'] = $freePct;
        }
        $detail .= Lang::t('التطبيق من بروفايل PHP في رعد (يكتب php.d/zz-raad-profile.ini للإصدار كله).');

        self::add($recs, 'opcache', 'warning', null, Lang::t('OPcache امتلأ في PHP {0} (مقيس)', $label), $detail, $ev);
    }

    /**
     * الذاكرة المهدورة عالية — سببها ليس حجم الكاش بل تغيّر الملفات على القرص.
     *
     * @param array<string, mixed> $v
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $recs
     */
    private static function opcacheWasted(array $v, array $m, string $label, array &$recs): void
    {
        $mem    = is_array($m['memory'] ?? null) ? $m['memory'] : [];
        $wasted = is_numeric($mem['wasted_pct'] ?? null) ? (float) $mem['wasted_pct'] : null;
        if ($wasted === null || $wasted < self::OPC_WASTED_HIGH_PCT) {
            return;
        }
        self::add($recs, 'opcache_wasted', 'info', null, Lang::t('ذاكرة OPcache المهدورة عالية في PHP {0}', $label),
            Lang::t('المهدور {0} ({1} MB من {2} MB). الذاكرة المهدورة ليست دليلاً على صغر الكاش: حين يتغيّر ملف PHP على القرص (نشر جديد، تحديث ووردبريس أو إضافة) تبقى النسخة القديمة محجوزة في الذاكرة المشتركة حتى إعادة التشغيل — لا تُسترجع تلقائياً. إعادة تشغيل PHP-FPM لهذا الإصدار وحده تستعيدها كاملة. لا ترفع memory_consumption لهذا السبب؛ ارفعها فقط إن امتلأت الذاكرة فعلاً (oom_restarts).', self::pct($wasted), self::num($mem['wasted_mb'] ?? null), self::num($mem['total_mb'] ?? null)), [
                'version'     => $v['version'],
                'wasted_pct'  => $wasted,
                'wasted_mb'   => $mem['wasted_mb'] ?? null,
                'total_mb'    => $mem['total_mb'] ?? null,
                'threshold'   => self::OPC_WASTED_HIGH_PCT,
                'measured_at' => self::opcWhen($m),
            ]);
    }

    /**
     * @param array<string, mixed> $v
     * @param array<string, mixed> $oc
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $recs
     */
    private static function opcacheInterned(array $v, array $oc, array $m, string $label, array &$recs): void
    {
        $i   = is_array($m['interned'] ?? null) ? $m['interned'] : [];
        $pct = is_numeric($i['used_pct'] ?? null) ? (float) $i['used_pct'] : null;
        if ($pct === null || $pct < self::OPC_INTERNED_FULL_PCT) {
            return;
        }
        $cur = is_int($oc['interned_strings_buffer'] ?? null) ? $oc['interned_strings_buffer'] : null;
        $sug = $cur === null ? 32 : min(64, max(16, $cur * 2));
        self::add($recs, 'opcache_interned', 'warning', null, Lang::t('مخزن النصوص المشتركة (interned strings) ممتلئ في PHP {0}', $label),
            Lang::t('المستخدَم {0} من {1} MB{2}. حين يمتلئ هذا المخزن تتوقف PHP عن مشاركة النصوص المتكررة بين العمليات فتتضخم ذاكرة كل عملية ويبطؤ المقارنة بينها. ارفع opcache.interned_strings_buffer من {3} إلى {4} MB (تُقتطع من memory_consumption نفسها، لا تُضاف إليها).', self::pct($pct), self::num($i['buffer_bytes'] === null ? null : round((float) $i['buffer_bytes'] / 1048576, 1)), ($i['strings'] !== null ? Lang::t(' ({0} نصاً)', (int) $i['strings']) : ''), ($cur ?? Lang::t('؟')), $sug), [
                'version'                 => $v['version'],
                'interned_used_pct'       => $pct,
                'interned_strings_buffer' => $cur,
                'suggested'               => $sug,
                'threshold'               => self::OPC_INTERNED_FULL_PCT,
                'measured_at'             => self::opcWhen($m),
            ]);
    }

    /**
     * max_accelerated_files المقترح: العدد المقيس + هامش 50%، مرفوعاً إلى أقرب درجة معروفة،
     * وبشرط أن يكون أكبر فعلاً من الحالي.
     */
    public static function opcSuggestFiles(int $measured, ?int $current): ?int
    {
        $want = (int) ceil($measured * 1.5);
        foreach (self::OPC_FILE_STEPS as $step) {
            if ($want <= $step && ($current === null || $step > $current)) {
                return $step;
            }
        }
        $last = self::OPC_FILE_STEPS[count(self::OPC_FILE_STEPS) - 1];
        return ($current === null || $last > $current) ? $last : null;
    }

    /**
     * opcache.memory_consumption المقترح: الدرجة التالية (≈ الضعف)، بشرط أن تتسع لها
     * ميزانية ذاكرة السيرفر — الزيادة تُحجز فعلياً كذاكرة مشتركة لهذا الإصدار.
     *
     * @param array<string, mixed> $server
     */
    public static function opcSuggestMemory(?int $current, array $server): ?int
    {
        $cur  = $current ?? self::OPCACHE_MIN_MEM;
        $want = $cur * 2;
        $sug  = null;
        foreach (self::OPC_MEM_STEPS as $step) {
            if ($step >= $want && $step > $cur) {
                $sug = $step;
                break;
            }
        }
        if ($sug === null) {
            return null;
        }
        $avail = is_numeric($server['mem_available_mb'] ?? null) ? (float) $server['mem_available_mb'] : null;
        if ($avail === null) {
            return null;   // بلا ميزانية معروفة لا نقترح حجز ذاكرة
        }
        return ($sug - $cur) <= $avail * self::OPC_MEM_BUDGET_SHARE ? $sug : null;
    }

    /** @param array<string, mixed> $mem */
    private static function opcNumbers(?float $hit, ?int $cached, ?int $maxFiles, array $mem): string
    {
        $p = [];
        if ($hit !== null) {
            $p[] = Lang::t('معدّل الإصابة {0}', self::pct($hit));
        }
        if ($cached !== null && $maxFiles !== null) {
            $p[] = Lang::t('المخزَّن {0} ملفاً من {1}', $cached, $maxFiles);
        }
        if (isset($mem['used_mb'], $mem['total_mb'])) {
            $p[] = Lang::t('الذاكرة {0} من {1} MB', self::num($mem['used_mb']), self::num($mem['total_mb']));
        }
        if (isset($mem['wasted_pct'])) {
            $p[] = Lang::t('المهدور {0}', self::pct((float) $mem['wasted_pct']));
        }
        return implode(' · ', $p) . '.';
    }

    /** @param array<string, mixed> $m */
    private static function opcWhen(array $m): ?string
    {
        return is_int($m['measured_at'] ?? null) ? date('c', $m['measured_at']) : null;
    }

    private static function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') . '%';
    }

    private static function num(mixed $v): string
    {
        return is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.') : Lang::t('؟');
    }
}
