<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * DbFirstSetup — الإعداد الأول لقاعدة البيانات بعد التثبيت (اقتراح فقط، بلا تنفيذ).
 *
 * يختلف عن محرك التوصيات: ذاك يحتاج ساعات من القياس، وهذا يبني على ما يُعرف من أول دقيقة —
 * حجم البيانات، وميزانية الذاكرة بعد PHP وبقية الخدمات، ووجود جداول MyISAM.
 *
 * قاعدتان لا تُكسران:
 *   - مفتاح ضبطه صاحب السيرفر لا يُمَس. استثناء واحد: حجم الـ buffer pool ما دام عند الافتراضي
 *     أو أقل، لأن cPanel نفسه يكتب هذه القيمة في my.cnf.
 *   - max_connections وquery_cache وinnodb_flush_log_at_trx_commit خارج هذا الإعداد: قيمها
 *     الصحيحة تأتي من القياس لا من لحظة التثبيت.
 *
 * التنفيذ عبر db_tune.sh نفسه: نسخة احتياطية، وتراجع، وتطبيق حيّ بلا إعادة تشغيل.
 */
final class DbFirstSetup
{
    /** الحجم الافتراضي للـ buffer pool في MariaDB وMySQL: ما فوقه اختاره أحد */
    public const POOL_DEFAULT = 134217728;

    /** حالة الخطة */
    public const READY       = 'ready';
    public const NOTHING     = 'nothing';
    public const UNAVAILABLE = 'unavailable';

    /**
     * @param array<string, mixed> $diag نتيجة DbDiagnostics::collect()
     * @param bool $canRotate هل يوجد logrotate؟ بلا تدوير لا نقترح تشغيل سجل يكبر بلا حد
     * @return array{status: string, settings: array<string, string>, items: list<array<string, mixed>>, kept: list<array{key: string, reason: string}>}
     */
    public static function plan(array $diag, bool $canRotate = true): array
    {
        if (($diag['server']['running'] ?? false) !== true) {
            return ['status' => self::UNAVAILABLE, 'settings' => [], 'items' => [], 'kept' => []];
        }
        $items = [];
        $kept  = [];
        self::pool($diag, $items, $kept);
        self::keyBuffer($diag, $items, $kept);
        self::slowLog($diag, $canRotate, $items, $kept);

        $settings = [];
        foreach ($items as $i) {
            $settings[$i['key']] = $i['value'];
        }
        if (isset($settings['innodb_buffer_pool_size']) && DbTuning::risk($diag, $settings)['needs_confirm']) {
            // الإعداد الأول لا يحمل خطراً أبداً: ما يحتاج تأكيداً مكانه جدول الضبط لا هنا
            unset($settings['innodb_buffer_pool_size']);
            $items  = array_values(array_filter($items, static fn (array $i): bool => $i['key'] !== 'innodb_buffer_pool_size'));
            $kept[] = ['key' => 'innodb_buffer_pool_size', 'reason' => Lang::t('الذاكرة لا تسمح بالرفع بأمان')];
        }
        $settings = $settings === [] ? [] : DbTuning::validate($settings);
        return ['status' => $settings === [] ? self::NOTHING : self::READY, 'settings' => $settings, 'items' => $items, 'kept' => $kept];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private static function setting(array $d, string $key): array
    {
        return is_array($d['settings'][$key] ?? null) ? $d['settings'][$key] : [];
    }

    /**
     * سبب ترك المفتاح إن كان قد ضُبط من قبل، أو null إن كان على الافتراضي.
     *
     * @param array<string, mixed> $d
     */
    private static function ownedReason(array $d, string $key): ?string
    {
        return match (self::setting($d, $key)['source'] ?? 'default') {
            'raad'  => Lang::t('ضبطه رعد من قبل'),
            'file'  => Lang::t('ضبطه صاحب السيرفر في {0}', (string) (self::setting($d, $key)['file'] ?? 'my.cnf')),
            default => null,
        };
    }

    /** @param array<string, mixed> $d @param list<array<string, mixed>> $items */
    private static function add(array $d, array &$items, string $key, string $value, string $reason): void
    {
        $cur   = self::setting($d, $key);
        $size  = DbTuning::KEYS[$key]['type'] === 'size';
        $human = static fn (?int $b, string $raw): string => $size && $b !== null ? (string) DbDiagnostics::humanBytes($b) : $raw;
        $items[] = [
            'key'       => $key,
            'value'     => $value,
            'value_h'   => $human(DbDiagnostics::parseBytes($value), $value),
            'current'   => $cur['value'] ?? null,
            'current_h' => $human(is_int($cur['bytes'] ?? null) ? $cur['bytes'] : null,
                // الخادم يعيد المدد بست خانات عشرية (10.000000) — تُعرض «10»
                (string) preg_replace('/^(\d+(?:\.\d*?[1-9])?)\.?0*$/D', '$1', (string) ($cur['value'] ?? '—'))),
            'dynamic'   => DbTuning::isDynamic($key, is_array($d['server'] ?? null) ? $d['server'] : []),
            'reason'    => $reason,
        ];
    }

    /**
     * @param array<string, mixed> $d
     * @param list<array<string, mixed>> $items
     * @param list<array{key: string, reason: string}> $kept
     */
    private static function pool(array $d, array &$items, array &$kept): void
    {
        $key  = 'innodb_buffer_pool_size';
        $s    = self::setting($d, $key);
        $live = $s['bytes'] ?? null;
        if (!is_int($live)) {
            return;
        }
        // الملف قد يحمل قيمة أكبر تنتظر إعادة تشغيل: هي أيضاً اختيار صاحب السيرفر
        $file = is_string($s['file_value'] ?? null) ? DbDiagnostics::parseBytes($s['file_value']) : null;
        if (($s['source'] ?? '') === 'raad' || max($live, (int) $file) > self::POOL_DEFAULT) {
            $kept[] = ['key' => $key, 'reason' => self::ownedReason($d, $key) ?? Lang::t('أكبر من الافتراضي، فقد اختاره أحد')];
            return;
        }
        $cap = DbRecommendations::bufferPoolCap($d);
        if (!is_int($cap['cap_bytes']) || (int) $cap['data_bytes'] <= 0) {
            $kept[] = ['key' => $key, 'reason' => Lang::t('لا بيانات InnoDB مقيسة نبني عليها الحجم')];
            return;
        }
        $want = min($cap['cap_bytes'], DbTuning::KEYS[$key]['max']);
        $step = self::poolStep(is_array($d['server'] ?? null) ? $d['server'] : [], $want);
        $want = intdiv($want, $step) * $step;
        if ($want - $live < DbRecommendations::POOL_MIN_STEP) {
            $kept[] = ['key' => $key, 'reason' => $cap['limited_by'] === 'data_size'
                ? Lang::t('الحجم الحالي يسع بيانات InnoDB كلها') : Lang::t('الذاكرة لا تسمح بالرفع بأمان')];
            return;
        }
        self::add($d, $items, $key, DbTuning::canonicalSize($want), $cap['limited_by'] === 'data_size'
            ? Lang::t('بيانات InnoDB {0}، وهذا الحجم يسعها كلها في الذاكرة', (string) DbDiagnostics::humanBytes($cap['data_bytes']))
            : Lang::t('بيانات InnoDB {0}، وهذا ما تسمح به الذاكرة بعد PHP وبقية الخدمات (نصف المتبقي على الأكثر)', (string) DbDiagnostics::humanBytes($cap['data_bytes'])));
    }

    /**
     * وحدة التقريب. الخادم يرفع الحجم إلى مضاعف (chunk × instances): في MySQL وMariaDB قبل 10.5 تصير
     * الوحدة 1 GB حين يبلغ الـ pool جيجابايت، فطلب 1600M يصبح 2G بعد الإقلاع ويتجاوز الميزانية.
     *
     * @param array<string, mixed> $server
     */
    public static function poolStep(array $server, int $want): int
    {
        $ver = [(int) ($server['version_major'] ?? 0), (int) ($server['version_minor'] ?? 0)];
        if (($server['fork'] ?? '') === 'mariadb' && $ver >= [10, 5]) {
            return DbRecommendations::POOL_MIN_STEP;
        }
        return $want >= 1073741824 ? 1073741824 : self::POOL_DEFAULT;
    }

    /**
     * @param array<string, mixed> $d
     * @param list<array<string, mixed>> $items
     * @param list<array{key: string, reason: string}> $kept
     */
    private static function keyBuffer(array $d, array &$items, array &$kept): void
    {
        $key  = 'key_buffer_size';
        $size = self::setting($d, $key)['bytes'] ?? null;
        if (!is_int($size) || $size <= DbRecommendations::KEY_SUGGEST_NONE) {
            return;
        }
        if (($why = self::ownedReason($d, $key)) !== null) {
            $kept[] = ['key' => $key, 'reason' => $why];
            return;
        }
        $engines = $d['storage']['engines'] ?? null;
        if (!is_array($engines) || $engines === []) {
            $kept[] = ['key' => $key, 'reason' => Lang::t('لم نستطع التأكد من عدم وجود جداول MyISAM')];
            return;
        }
        foreach ($engines as $e) {
            if (strcasecmp((string) ($e['engine'] ?? ''), 'MyISAM') === 0) {
                $kept[] = ['key' => $key, 'reason' => Lang::t('توجد جداول MyISAM تستعمله')];
                return;
            }
        }
        self::add($d, $items, $key, DbTuning::canonicalSize(DbRecommendations::KEY_SUGGEST_NONE),
            Lang::t('لا جداول MyISAM، فهذه الذاكرة لا يستعملها أحد'));
    }

    /**
     * @param array<string, mixed> $d
     * @param list<array<string, mixed>> $items
     * @param list<array{key: string, reason: string}> $kept
     */
    private static function slowLog(array $d, bool $canRotate, array &$items, array &$kept): void
    {
        $key = 'slow_query_log';
        $sl  = is_array($d['slowlog'] ?? null) ? $d['slowlog'] : [];
        if (($sl['enabled'] ?? null) !== false) {
            return;
        }
        $why = self::ownedReason($d, $key);
        if ($why === null && !str_contains(strtoupper((string) ($sl['output'] ?? 'FILE')), 'FILE')) {
            $why = Lang::t('السجل يُكتب في جدول لا في ملف (log_output)');
        }
        if ($why === null && !$canRotate) {
            $why = Lang::t('لا logrotate على السيرفر، والسجل سيكبر بلا حد');
        }
        if ($why !== null) {
            $kept[] = ['key' => $key, 'reason' => $why];
            return;
        }
        self::add($d, $items, $key, 'ON', Lang::t('يكشف الاستعلامات التي تبطئ المواقع. الملف يُدوَّر أسبوعياً فلا يكبر بلا حد'));
        $lqt = $sl['long_query_time'] ?? null;
        if (self::ownedReason($d, 'long_query_time') === null && (!is_numeric($lqt) || abs((float) $lqt - DbRecommendations::LQT_SUGGESTED) > 1e-6)) {
            self::add($d, $items, 'long_query_time', (string) (int) DbRecommendations::LQT_SUGGESTED,
                Lang::t('يُسجَّل ما يتجاوز ثانيتين فقط'));
        }
    }
}
