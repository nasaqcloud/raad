<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;

/**
 * PhpPoolTuning — منطق «⚙️ ضبط PHP-FPM لهذا الموقع» (بلا تنفيذ): التحقق الصارم من القيم،
 * اشتقاق قيم الاحتياط لـ dynamic، القيم المقترحة مع سببها (من محرك التوصيات)، وبوابة الخطر
 * (ذاكرة/معالج). التنفيذ نفسه في modules/php_manager/php_pool_tune.sh عبر CommandRunner::run().
 *
 * المفاتيح أسماء YAML المسطّحة في cPanel (جدول PHPFPM.pm): pm_max_children … إلخ.
 */
final class PhpPoolTuning
{
    public const SCRIPT = 'php_pool_tune';

    /** المفتاح → [min, max] أو قائمة قيم */
    public const KEYS = [
        'pm'                        => ['ondemand', 'dynamic', 'static'],
        'pm_max_children'           => [1, 200],
        'pm_max_requests'           => [0, 100000],
        'pm_process_idle_timeout'   => [1, 3600],
        'pm_start_servers'          => [0, 200],
        'pm_min_spare_servers'      => [1, 200],
        'pm_max_spare_servers'      => [1, 200],
        'request_terminate_timeout' => [0, 3600],
    ];

    /** مفتاح YAML → حقل الـ pool في نتيجة التشخيص */
    public const POOL_FIELD = [
        'pm'                        => 'pm',
        'pm_max_children'           => 'max_children',
        'pm_max_requests'           => 'max_requests',
        'pm_process_idle_timeout'   => 'process_idle_timeout',
        'pm_start_servers'          => 'start_servers',
        'pm_min_spare_servers'      => 'min_spare_servers',
        'pm_max_spare_servers'      => 'max_spare_servers',
        'request_terminate_timeout' => 'request_terminate_timeout',
    ];

    /** افتراضيات قالب cPanel (ما يعود إليه --reset) */
    public const CPANEL_DEFAULTS = [
        'pm'                      => 'ondemand',
        'pm_max_children'         => 5,
        'pm_max_requests'         => 20,
        'pm_process_idle_timeout' => 10,
        'pm_start_servers'        => 0,
        'pm_min_spare_servers'    => 1,
        'pm_max_spare_servers'    => 5,
    ];

    /** بوابة الخطر: مجموع ذاكرة كل الـ pools عند حدها الأقصى > 85% من RAM */
    public const RAM_LIMIT_SHARE = 0.85;
    /** بوابة الخطر: max_children > 2 × حدّ المعالج */
    public const CPU_RISK_FACTOR = 2;
    public const FALLBACK_AVG_MB = 64;

    /**
     * dynamic: start = min_spare = max(2, ⌈mc/4⌉) (لا يتجاوز mc) · max_spare = mc.
     * max_spare أقل من max_children يجعل FPM يقتل الخاملين فوقه ثم يولدهم مع الموجة التالية
     * (قيس على السيرفر الحقيقي: 8/2/2/4 → ~360 ولادة/ساعة غير مرئية في السجل).
     */
    public static function deriveSpares(int $mc): array
    {
        $mc = max(1, $mc);
        $s  = min($mc, max(2, (int) ceil($mc / 4)));
        return ['pm_start_servers' => $s, 'pm_min_spare_servers' => $s, 'pm_max_spare_servers' => $mc];
    }

    /**
     * تحقق صارم + تطبيع + اشتقاق/تحقق قيم dynamic (نفس منطق php_pool_tune.sh).
     *
     * @param array<string, mixed> $pool pool الدومين من التشخيص (القيم الحالية)
     * @return array<string, int|string> مرتّبة بترتيب KEYS
     */
    public static function validate(mixed $settings, array $pool): array
    {
        if (!is_array($settings) || $settings === [] || array_is_list($settings)) {
            throw new InvalidArgumentException(Lang::t('settings مطلوب ككائن {المفتاح: القيمة}'));
        }
        $out = [];
        foreach ($settings as $k => $v) {
            if (!is_string($k) || !array_key_exists($k, self::KEYS)) {
                throw new InvalidArgumentException(Lang::t('مفتاح غير مسموح: {0}', self::clip((string) $k)));
            }
            $rule = self::KEYS[$k];
            if ($k === 'pm') {
                if (!is_string($v) || !in_array($v, $rule, true)) {
                    throw new InvalidArgumentException(Lang::t('pm يجب أن يكون ondemand أو dynamic أو static'));
                }
                $out[$k] = $rule[array_search($v, $rule, true)];
                continue;
            }
            if (is_string($v) && preg_match('/^(0|[1-9]\d{0,5})$/', $v)) {
                $v = (int) $v;
            }
            if (!is_int($v) || $v < $rule[0] || $v > $rule[1]) {
                throw new InvalidArgumentException(Lang::t('{0}: عدد صحيح بين {1} و{2}', $k, $rule[0], $rule[1]));
            }
            $out[$k] = $v;
        }

        $cur = static fn (string $k) => $pool[self::POOL_FIELD[$k]] ?? (self::CPANEL_DEFAULTS[$k] ?? null);
        $pm  = $out['pm'] ?? $cur('pm') ?? 'ondemand';
        if ($pm === 'dynamic') {
            $mc = (int) ($out['pm_max_children'] ?? $cur('pm_max_children') ?? 5);
            $given = array_intersect_key($out, array_flip(['pm_start_servers', 'pm_min_spare_servers', 'pm_max_spare_servers']));
            if ($given === []) {
                $s = (int) $cur('pm_start_servers');
                $mn = (int) $cur('pm_min_spare_servers');
                $mx = (int) $cur('pm_max_spare_servers');
                $curOk = $cur('pm') === 'dynamic' && $s >= 1 && $mn <= $s && $s <= $mx && $mx <= $mc;
                if (!$curOk) {
                    $out += self::deriveSpares($mc);
                }
            }
            $s  = (int) ($out['pm_start_servers'] ?? $cur('pm_start_servers'));
            $mn = (int) ($out['pm_min_spare_servers'] ?? $cur('pm_min_spare_servers'));
            $mx = (int) ($out['pm_max_spare_servers'] ?? $cur('pm_max_spare_servers'));
            if (!($s >= 1 && $mn <= $s && $s <= $mx && $mx <= $mc)) {
                throw new InvalidArgumentException(
                    Lang::t('dynamic يتطلب: min_spare ({0}) ≤ start ({1}) ≤ max_spare ({2}) ≤ max_children ({3}) و start ≥ 1', $mn, $s, $mx, $mc));
            }
        }
        $sorted = [];
        foreach (array_keys(self::KEYS) as $k) {
            if (array_key_exists($k, $out)) {
                $sorted[$k] = $out[$k];
            }
        }
        return $sorted;
    }

    /** @param array<string, int|string> $settings @return string[] وسائط السكربت (key=value) */
    public static function args(array $settings): array
    {
        $a = [];
        foreach ($settings as $k => $v) {
            $a[] = "{$k}={$v}";
        }
        return $a;
    }

    /**
     * @param array<string, mixed> $row صف الدومين من التشخيص
     * @return array<string, array{value: mixed, source: string}>
     */
    public static function current(array $row): array
    {
        $pool = is_array($row['pool'] ?? null) ? $row['pool'] : [];
        $out  = [];
        foreach (self::POOL_FIELD as $k => $field) {
            $out[$k] = ['value' => $pool[$field] ?? null, 'source' => (string) ($pool['sources'][$field] ?? 'default')];
        }
        return $out;
    }

    /**
     * القيم المقترحة مع سبب كل منها (من محرك التوصيات نفسه) + أرقام الخطر للقيمة المقترحة.
     *
     * @param array<string, mixed> $diag
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function suggest(array $diag, array $row): array
    {
        $server  = is_array($diag['server'] ?? null) ? $diag['server'] : [];
        $domains = array_values(array_filter(is_array($diag['domains'] ?? null) ? $diag['domains'] : [], 'is_array'));
        $pool    = is_array($row['pool'] ?? null) ? $row['pool'] : [];
        $cur     = self::current($row);
        $val     = static fn (string $k) => $cur[$k]['value'] ?? self::CPANEL_DEFAULTS[$k] ?? null;
        $fs      = is_array($row['fpm_status'] ?? null) ? $row['fpm_status'] : [];
        $churn   = is_array($row['churn'] ?? null) ? $row['churn'] : [];
        $perHour = (float) ($churn['per_hour'] ?? 0);
        $avgLife = is_numeric($churn['avg_life_s'] ?? null) ? (float) $churn['avg_life_s'] : null;
        $isWp    = !empty($row['is_wordpress']);
        $sug     = [];

        // max_children: الأصغر بين حدّ الذاكرة وحدّ المعالج — يُرفع فقط عند تشبّع فعلي
        $calc  = PhpRecommendations::maxChildrenCalc($row, $domains, $server);
        $mcNow = (int) ($val('pm_max_children') ?? 5);
        $saturated = (int) ($row['saturation']['d1'] ?? 0) > 0 || (int) ($fs['max_children_reached'] ?? 0) > 0
            || (int) ($fs['listen_queue'] ?? 0) > 0 || (int) ($row['live']['procs'] ?? 0) >= $mcNow;
        $coresAr = PhpRecommendations::coresAr((int) $calc['cpu']['cores']);
        if ($saturated && $calc['suggested'] > $mcNow) {
            $sug['pm_max_children'] = [$calc['suggested'], $calc['bound_by'] === 'cpu'
                ? Lang::t('الذاكرة تسمح بـ {0} لكن المعالج ({1}) يحدّ إلى {2}', $calc['memory_cap'], $coresAr, $calc['cpu']['cap'])
                : Lang::t('المعالج يسمح بـ {0} والذاكرة تحدّ إلى {1}', $calc['cpu']['cap'], $calc['memory_cap'])];
        } elseif ($saturated) {
            $sug['pm_max_children'] = [$mcNow, Lang::t('لا مجال للرفع: الذاكرة {0} · المعالج {1}', $calc['memory_cap'], $calc['cpu']['cap'])];
        } else {
            $sug['pm_max_children'] = [$mcNow, Lang::t('لا تشبّع مسجّل — لا حاجة للرفع')];
        }
        $mcNew = (int) $sug['pm_max_children'][0];

        // max_requests: 1000 لووردبريس (500 لغيره) حين يكون صغيراً والعمليات تتجدد باستمرار
        $mrNow  = (int) ($val('pm_max_requests') ?? 20);
        $target = $isWp ? 1000 : 500;
        $churnHigh = $perHour >= PhpRecommendations::CHURN_PER_HOUR
            || ($avgLife !== null && $avgLife < PhpRecommendations::SHORT_LIFE_S && (int) ($churn['respawns_24h'] ?? 0) >= PhpRecommendations::CHURN_MIN_SAMPLES);
        if ($mrNow > 0 && $mrNow < $target && ($mrNow < PhpRecommendations::LOW_MAX_REQUESTS || $churnHigh)) {
            $sug['pm_max_requests'] = [$target, Lang::t('كل عملية تُقتل بعد {0} طلباً فيُعاد إقلاع PHP{1}{2}', $mrNow, ($perHour > 0 ? Lang::t(' ({0} ولادة/ساعة)', round($perHour)) : ''), ($isWp ? Lang::t(' — 1000 لووردبريس بلا تسرّب ذاكرة') : ''))];
        } else {
            $sug['pm_max_requests'] = [$mrNow, Lang::t('مناسب')];
        }

        // churn عالٍ (من السجل أو من أعمار العمليات): الاقتراح الافتراضي البسيط = ondemand + idle 60
        // (تبقى العملية حية ما دامت تخدم طلباً كل دقيقة). dynamic فقط إن اختاره المستخدم — وحينها
        // الاحتياط المشتق start = min = max(2, ⌈mc/4⌉) و max_spare = mc (لا قتل للخاملين).
        $pmNow   = (string) ($val('pm') ?? 'ondemand');
        $idleNow = (int) ($val('pm_process_idle_timeout') ?? 10);
        $warming = !empty($churn['warming_up']);
        $spares  = self::deriveSpares($mcNew);
        if ($warming) {
            $sug['pm'] = [$pmNow, Lang::t('قيد الإحماء (أقل من 10 دقائق منذ إعادة التحميل) — أعد القياس لاحقاً')];
            $sug['pm_process_idle_timeout'] = [$idleNow, Lang::t('قيد الإحماء')];
        } elseif ($perHour >= PhpRecommendations::CHURN_PER_HOUR) {
            $why = Lang::t('{0} ولادة/ساعة{1}', round($perHour), (($churn['source'] ?? '') !== 'log' ? Lang::t(' (مقدّرة من أعمار العمليات)') : ''));
            $sug['pm'] = ['ondemand', $pmNow === 'dynamic'
                ? Lang::t('dynamic هنا يقتل الخاملين فوق max_spare ثم يعيد ولادتهم ({0}) — ondemand مع idle 60 أبسط وأثبت', $why)
                : Lang::t('ondemand مع idle 60: العملية تبقى حية ما دامت تخدم طلباً كل دقيقة ({0})', $why)];
            $sug['pm_process_idle_timeout'] = [PhpRecommendations::SUGGESTED_IDLE_S, Lang::t('العمليات تموت بعد {0} ث خمول وتولد مع الطلب التالي — 60 ث تبقيها جاهزة بين الطلبات المتقاربة', $idleNow)];
        } else {
            $sug['pm'] = [$pmNow, $pmNow === 'ondemand' ? Lang::t('ondemand يوفّر الذاكرة حين يهدأ الموقع') : Lang::t('مناسب')];
            $sug['pm_process_idle_timeout'] = [$idleNow, Lang::t('مناسب')];
        }
        // قيم الاحتياط: تُستخدم إن اختار المستخدم dynamic (الواجهة تعبئها تلقائياً عند التبديل)
        foreach ($spares as $k => $v) {
            $sug[$k] = [$v, $k === 'pm_max_spare_servers'
                ? Lang::t('dynamic فقط: = max_children — أقل منه يجعل FPM يقتل الخاملين ويعيد ولادتهم')
                : Lang::t('dynamic فقط: max(2, ⌈max_children/4⌉)')];
        }
        $sug['request_terminate_timeout'] = [$val('request_terminate_timeout'), Lang::t('لا تغيير')];

        $suggested = [];
        foreach (array_keys(self::KEYS) as $k) {
            [$v, $why] = $sug[$k];
            $suggested[$k] = ['value' => $v, 'reason' => $why, 'changed' => $v !== null && (string) $v !== (string) ($cur[$k]['value'] ?? '')];
        }
        return [
            'domain'          => $row['domain'] ?? null,
            'pool'            => $pool['name'] ?? null,
            'current'         => $cur,
            'suggested'       => $suggested,
            'risk'            => self::risk($diag, $row, $mcNew),
            'calc'            => [
                'memory_cap' => $calc['memory_cap'],
                'cpu_cap'    => $calc['cpu']['cap'],
                'bound_by'   => $calc['bound_by'],
                'cores'      => $calc['cpu']['cores'],
                'per_core'   => $calc['cpu']['k'],
            ],
            'cpanel_defaults' => self::CPANEL_DEFAULTS,
            'limits'          => self::KEYS,
        ];
    }

    /**
     * بوابة الخطر: (max_children الجديد لهذا الـ pool + الحالي لكل pool آخر) × متوسط العملية
     * (المقيس أو 64 MB) > 85% من RAM، أو max_children > 2 × حدّ المعالج.
     *
     * @param array<string, mixed> $diag
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function risk(array $diag, array $row, int $newMc): array
    {
        $server  = is_array($diag['server'] ?? null) ? $diag['server'] : [];
        $domains = array_values(array_filter(is_array($diag['domains'] ?? null) ? $diag['domains'] : [], 'is_array'));
        $memTot  = (float) ($server['mem_total_mb'] ?? 0);
        $avgOf   = static function (array $d): float {
            $a = (float) ($d['live']['avg_rss_mb'] ?? 0);
            return $a > 0 ? $a : self::FALLBACK_AVG_MB;
        };
        $mine  = $newMc * $avgOf($row);
        $other = 0.0;
        foreach ($domains as $d) {
            if (empty($d['fpm']) || ($d['domain'] ?? null) === ($row['domain'] ?? null)) {
                continue;
            }
            $other += (int) ($d['pool']['max_children'] ?? 0) * $avgOf($d);
        }
        $total  = $mine + $other;
        $limit  = self::RAM_LIMIT_SHARE * $memTot;
        $cpu    = PhpRecommendations::cpuCap($row, $domains, (int) ($server['cpus'] ?? 1));
        $cpuLim = self::CPU_RISK_FACTOR * $cpu['cap'];
        $memOk  = $memTot <= 0 || $total <= $limit;
        $cpuOk  = $newMc <= $cpuLim;
        $msgs   = [];
        if (!$memOk) {
            $msgs[] = Lang::t('لو امتلأت كل الـ pools معاً: {0} MB (هذا الموقع {1} × {2} MB + المواقع الأخرى {3} MB) — أكثر من 85% من ذاكرة السيرفر ({4} من {5} MB). خطر نفاد الذاكرة وقتل العمليات.', round($total), $newMc, round($avgOf($row)), round($other), round($limit), round($memTot));
        }
        if (!$cpuOk) {
            $msgs[] = Lang::t('max_children = {0} أكثر من ضعف ما يتحمله المعالج ({1} × {2} = {3}): العمليات ستتزاحم على الأنوية فيبطؤ كل طلب.', $newMc, PhpRecommendations::coresAr($cpu['cores']), $cpu['k'], $cpu['cap']);
        }
        return [
            'new_max_children' => $newMc,
            'avg_rss_mb'       => round($avgOf($row), 1),
            'memory_needed_mb' => (int) round($total),
            'memory_this_mb'   => (int) round($mine),
            'memory_others_mb' => (int) round($other),
            'memory_limit_mb'  => (int) round($limit),
            'mem_total_mb'     => (int) round($memTot),
            'memory_ok'        => $memOk,
            'cpu_cap'          => $cpu['cap'],
            'cpu_limit'        => $cpuLim,
            'cores'            => $cpu['cores'],
            'cpu_ok'           => $cpuOk,
            'needs_confirm'    => !$memOk || !$cpuOk,
            'messages'         => $msgs,
        ];
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
