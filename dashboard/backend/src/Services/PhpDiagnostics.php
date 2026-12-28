<?php

declare(strict_types=1);

namespace Raad\Services;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * PhpDiagnostics — «تشخيص PHP»: أين تذهب موارد السيرفر لكل دومين؟ (قراءة فقط)
 *
 * PHP خالص يقرأ ملفات cPanel و/proc مباشرة (إضافة WHM تعمل كـ root) — بلا shell وبلا ps:
 *   - الدومينات: /etc/userdatadomains (المتوقفة parked تشارك pool الأب → ليست صفوفاً)
 *   - إصدار PHP: مكان ملف الـ pool الفعلي ← /var/cpanel/userdata/<user>/<domain> (phpversion) ← /etc/cpanel/ea4/php.conf
 *   - إعداد الـ pool: /opt/cpanel/ea-phpNN/root/etc/php-fpm.d/<domain>.conf + مصدر كل قيمة
 *     (system_pool_defaults.yaml = «عام»، <domain>.php-fpm.yaml = «مخصص»، وإلا «افتراضي»)
 *   - الاستهلاك الحي: /proc/<pid>/{cmdline,stat,status} مرتين بفاصل ~1 ث (CPU% من فرق الـ jiffies)
 *   - تشبّع max_children: ذيل error.log لكل إصدار (≤ 2 MB لكل ملف)
 *   - سجل البطء: ذيل slowlog → أكثر السكربتات/الإضافات/الدوال ظهوراً
 *   - مزيج الطلبات: ذيل domlogs لأعلى ~10 مواقع ووردبريس استهلاكاً فقط
 *   - إشارات wp-config.php + object-cache.php، وإعداد OPcache لكل إصدار (الإعداد فقط — لا نزيّف hit-rate)
 *
 * كل المسارات تمرّ عبر بادئة root قابلة للحقن (الاختبارات تستخدم شجرة fixture)، وكل ملف مفقود
 * أو بصيغة غير متوقعة → null + ملاحظة في notes، بلا تحذيرات ولا استثناءات.
 * النتيجة الكاملة تُخزَّن 30 ثانية (cache_file) — ?refresh=1 يتجاوزها.
 */
final class PhpDiagnostics
{
    public const CACHE_TTL          = 30;
    /** أقصى ما يُقرأ من ذيل أي سجل (بايت) */
    public const MAX_LOG_BYTES      = 2097152;
    /** ميزانية القراءة الكلية لكل السجلات في تشخيص واحد (بايت) */
    public const TOTAL_LOG_BUDGET   = 48 * 1048576;
    /**
     * أقصى ما يُمسح من سجل أخطاء FPM لكل ملف (بايت) — يُمسح سطراً بسطر (بلا تحميل كامل في الذاكرة)
     * لأن ذيل 2 MB على موقع مزدحم لا يغطي إلا ساعات (سطور churn) فتخطئ أعداد 24 س / 7 أيام.
     */
    public const MAX_SCAN_BYTES     = 64 * 1048576;
    /** مسار ملف إعداد PHP-FPM الداخلي لـ cPanel (ليس مواقع العملاء) */
    public const CPANEL_FPM_CONF    = '/usr/local/cpanel/etc/php-fpm.conf';
    /** jiffies في الثانية (sysconf(_SC_CLK_TCK) = 100 على كل نوى لينكس x86_64 الشائعة — لا يمكن قراءته من PHP) */
    public const CLK_TCK            = 100;
    /** أسطر سجل الوصول المحلَّلة لكل دومين */
    public const MAX_DOMLOG_LINES   = 20000;
    /** عدد مواقع ووردبريس (الأعلى استهلاكاً) التي تُحلَّل سجلات وصولها */
    public const DOMLOG_TOP         = 10;
    /**
     * أقدم إصدار ما زال مدعوماً أمنياً: 8.1 انتهى دعمه الأمني في 31-12-2025
     * (التوجيه الأصلي كان < 8.1 — حُدِّث لأن اليوم بعد ذلك التاريخ).
     */
    public const EOL_BEFORE         = '8.2';

    /** مفتاح الواجهة → اسم التوجيه في ملف الـ pool */
    public const POOL_KEYS = [
        'pm'                        => 'pm',
        'max_children'              => 'pm.max_children',
        'start_servers'             => 'pm.start_servers',
        'min_spare_servers'         => 'pm.min_spare_servers',
        'max_spare_servers'         => 'pm.max_spare_servers',
        'process_idle_timeout'      => 'pm.process_idle_timeout',
        'max_requests'              => 'pm.max_requests',
        'request_slowlog_timeout'   => 'request_slowlog_timeout',
        'slowlog'                   => 'slowlog',
        'request_terminate_timeout' => 'request_terminate_timeout',
        'listen'                    => 'listen',
        'user'                      => 'user',
        'memory_limit'              => 'php_admin_value[memory_limit]',
        'status_path'               => 'pm.status_path',
    ];

    private const INT_KEYS = ['max_children', 'start_servers', 'min_spare_servers', 'max_spare_servers', 'max_requests', 'process_idle_timeout'];

    /** قيم OPcache الافتراضية في PHP 8 (عند غياب السطر من ini) */
    private const OPCACHE_DEFAULTS = [
        'enable'                  => '1',
        'memory_consumption'      => '128',
        'max_accelerated_files'   => '10000',
        'interned_strings_buffer' => '8',
        'validate_timestamps'     => '1',
        'revalidate_freq'         => '2',
        'jit'                     => 'tracing',
        'jit_buffer_size'         => '0',
    ];

    private const DOMLOG_DIRS = ['/etc/apache2/logs/domlogs', '/usr/local/apache/domlogs'];

    private const RE_DOMAIN = '/^(?:\*\.)?[a-z0-9](?:[a-z0-9-]{0,62})(?:\.[a-z0-9-]{1,63})+$/i';
    private const RE_USER   = '/^[a-z0-9_][a-z0-9_.-]{0,31}$/i';

    private string $root;
    private int $now;
    private int $sampleMs;
    private ?string $cacheFile;
    /** مجلد كاش قياس OPcache (OpcacheProbe::writeCache) — يُقرأ فقط، لا يُقاس شيء من هنا */
    private ?string $opcacheDir;
    private int $maxLogBytes;
    private int $maxScanBytes;
    private int $logBudget;
    private int $budgetMs;
    private ?DateTimeZone $tz = null;
    private ?string $tzName;
    /** @var callable|null يُستدعى بين قراءتَي /proc (للاختبارات: تغيير الـ jiffies) */
    private $betweenSamples;
    private bool $fpmStatus;
    /** @var callable|null */
    private $fpmSocket;
    private int $fpmBudgetMs;

    /** @var string[] */
    private array $notes = [];
    private int $bytesRead = 0;
    private int $filesRead = 0;
    private int $scanBytes = 0;
    private int $scanMs = 0;
    private float $started = 0.0;

    /** @var array<string, string>|null */
    private ?array $sapis = null;

    /**
     * @param array<string, mixed> $opts
     *   root            بادئة لكل المسارات المطلقة ('' في الإنتاج)
     *   now             وقت ثابت (للاختبارات)
     *   sample_ms       فاصل قياس CPU (افتراضي 1000)
     *   cache_file      مسار ملف الكاش (null = بلا كاش)
     *   opcache_dir     مجلد كاش قياس OPcache (null = بلا قياس معروض؛ القياس لا يحدث هنا أبداً)
     *   max_log_bytes   أقصى ذيل لكل سجل
     *   max_scan_bytes  أقصى مسح لسجل أخطاء FPM لكل ملف (افتراضي 64 MB)
     *   log_budget      ميزانية القراءة الكلية
     *   budget_ms       مهلة ناعمة: بعدها تُتخطّى التحليلات الاختيارية (domlogs) مع ملاحظة
     *   timezone        منطقة زمنية لسجلات FPM (الافتراضي: /etc/localtime ثم إعداد PHP)
     *   between_samples callable
     *   fpm_status      false لتعطيل سؤال صفحة حالة PHP-FPM (افتراضي true)
     *   fpm_socket      callable(string $listen): string — مسار الاتصال الفعلي (الاختبارات: socket وهمي)
     *   fpm_status_budget_ms  مهلة كلية لكل أسئلة الحالة (افتراضي 3000)
     */
    public function __construct(array $opts = [])
    {
        $this->root           = rtrim((string) ($opts['root'] ?? ''), '/');
        $this->now            = (int) ($opts['now'] ?? time());
        $this->sampleMs       = max(0, (int) ($opts['sample_ms'] ?? 1000));
        $this->cacheFile      = isset($opts['cache_file']) ? (string) $opts['cache_file'] : null;
        $this->opcacheDir     = isset($opts['opcache_dir']) ? rtrim((string) $opts['opcache_dir'], '/') : null;
        $this->maxLogBytes    = max(4096, (int) ($opts['max_log_bytes'] ?? self::MAX_LOG_BYTES));
        $this->maxScanBytes   = max(4096, (int) ($opts['max_scan_bytes'] ?? self::MAX_SCAN_BYTES));
        $this->logBudget      = max(4096, (int) ($opts['log_budget'] ?? self::TOTAL_LOG_BUDGET));
        $this->budgetMs       = max(100, (int) ($opts['budget_ms'] ?? 2600));
        $this->tzName         = isset($opts['timezone']) ? (string) $opts['timezone'] : null;
        $this->fpmStatus      = ($opts['fpm_status'] ?? true) !== false;
        $this->fpmSocket      = isset($opts['fpm_socket']) && is_callable($opts['fpm_socket']) ? $opts['fpm_socket'] : null;
        $this->fpmBudgetMs    = max(200, (int) ($opts['fpm_status_budget_ms'] ?? 3000));
        $this->betweenSamples = isset($opts['between_samples']) && is_callable($opts['between_samples'])
            ? $opts['between_samples'] : null;
    }

    // ── الكاش ───────────────────────────────────────────────────────────────

    /**
     * النتيجة الكاملة — من الكاش إن كان عمره < 30 ثانية (إلا مع refresh).
     *
     * @return array<string, mixed>
     */
    public function get(bool $refresh = false): array
    {
        if (!$refresh && $this->cacheFile !== null && is_file($this->cacheFile)) {
            $raw    = @file_get_contents($this->cacheFile);
            $cached = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($cached) && is_int($cached['at'] ?? null) && is_array($cached['data'] ?? null)
                && time() - $cached['at'] >= 0 && time() - $cached['at'] < self::CACHE_TTL) {
                return $cached['data'] + ['cached' => true, 'cache_age_s' => time() - $cached['at']];
            }
        }

        $data = $this->collect();
        $this->writeCache($data);
        return $data + ['cached' => false, 'cache_age_s' => 0];
    }

    public function invalidateCache(): void
    {
        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    /** @param array<string, mixed> $data */
    private function writeCache(array $data): void
    {
        if ($this->cacheFile === null) {
            return;
        }
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $json = json_encode(['at' => time(), 'data' => $data],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json)) {
            return;
        }
        $tmp = $dir . '/.php_diag.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $this->cacheFile)) {
                @unlink($tmp);
            }
        }
    }

    // ── الجمع ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $this->started   = microtime(true);
        $this->notes     = [];
        $this->bytesRead = 0;
        $this->filesRead = 0;
        $this->scanBytes = 0;
        $this->scanMs    = 0;

        $meminfo  = $this->readMeminfo();
        $default  = $this->systemDefaultPhp();
        $poolDefs = $this->readYamlFile('/var/cpanel/ApachePHPFPM/system_pool_defaults.yaml', 'system_pool_defaults.yaml');
        $index    = $this->poolIndex();
        // ملفات .conf.save — PHP-FPM مُعطَّل لهذه الدومينات، لا «غير موجود»
        $savedIdx = $this->savedPoolIndex();
        $domains  = $this->buildDomains($index, $savedIdx, $default, $poolDefs);
        $versions = $this->buildVersions($index, $domains);

        // تشبّع max_children + churn من سجل أخطاء كل إصدار (مسح كامل للنافذة، لا ذيل فقط)
        $sat = [];
        foreach ($versions as &$v) {
            if ($v['pools'] > 0) {   // إصدار بلا pools لا يهم سجله
                $sat[$v['version']] = $this->readFpmErrorLog($v['version']);
                $log = $sat[$v['version']];
                $v['error_log'] = $log['found'] ? [
                    'size_mb'     => round($log['size'] / 1048576, 1),
                    'scanned_mb'  => round($log['scanned'] / 1048576, 1),
                    'truncated'   => $log['truncated'],
                    'reloads_24h' => $log['reloads_d1'],
                ] : null;
            }
        }
        unset($v);
        foreach ($domains as &$d) {
            if ($d['pool'] !== null) {
                $log             = $sat[$d['php_version']] ?? null;
                $d['saturation'] = $this->saturationFor($log, $d['pool']['name']);
            }
        }
        unset($d);

        // سجل البطء + إشارات ووردبريس (لا تحتاج ترتيب الاستهلاك)
        $slowCache = [];
        foreach ($domains as &$d) {
            if ($d['pool'] !== null) {
                $d['slowlog'] = $this->slowlogFor($d['pool'], $slowCache);
            }
            if ($d['is_wordpress']) {
                $d['wp'] = $this->wpSignals((string) $d['wp_root']);
            }
        }
        unset($d);

        // ── قياس CPU: قراءتان كاملتان لـ /proc متتاليتان حول نوم مخصص بالضبط sample_ms ──
        // (كل العمل الثقيل قبلهما — لا تداخل: الوضوح أهم من توفير ثانية)
        $s1 = $this->readSample();
        if ($this->sampleMs > 0) {
            usleep($this->sampleMs * 1000);
        }
        if ($this->betweenSamples !== null) {
            ($this->betweenSamples)();
        }
        $s2 = $this->readSample();

        $cpus       = max(1, $s1['cpu']['cpus']);
        $elapsed    = $s2['t'] - $s1['t'];
        $totalDelta = ($s1['cpu']['total'] !== null && $s2['cpu']['total'] !== null) ? $s2['cpu']['total'] - $s1['cpu']['total'] : 0;
        $totalSrc   = 'proc_stat';
        if ($totalDelta <= 0) {
            // /proc/stat غير متاح أو لم يتغيّر — تقدير من الزمن المنقضي (CLK_TCK = 100 في لينكس)
            $totalDelta = max(1, (int) round($elapsed * self::CLK_TCK * $cpus));
            $totalSrc   = 'elapsed';
        }

        $live   = $this->aggregateLive($s1, $s2, $totalDelta, $cpus);
        $server = $this->serverSummary($meminfo, $live, $cpus);
        $cpuSample = [
            't1'                   => self::isoMs($s1['t']),
            't2'                   => self::isoMs($s2['t']),
            'sleep_ms'             => $this->sampleMs,
            'elapsed_ms'           => (int) round($elapsed * 1000),
            'cpu_total_delta'      => $totalDelta,
            'cpu_total_source'     => $totalSrc,
            'expected_total_delta' => (int) round($elapsed * self::CLK_TCK * $cpus),
            'cpus'                 => $cpus,
            'clk_tck_assumed'      => self::CLK_TCK,
            'uptime1'              => $s1['uptime'],
            'uptime2'              => $s2['uptime'],
        ] + $live['sample'] + [
            'php_binary'           => PHP_BINARY,
            'php_sapi'             => PHP_SAPI,
            'php_version'          => PHP_VERSION,
        ];
        $procs1 = $s1['procs'];

        foreach ($domains as &$d) {
            if ($d['pool'] !== null) {
                $d['live'] = $live['pools'][$d['pool']['name']] ?? self::emptyLive();
            }
        }
        unset($d);

        // صفحة حالة PHP-FPM لكل pool فيه عمليات حية (ondemand بلا عمليات: الطلب نفسه سيولد عملية — نتجنبه)
        $this->queryFpmStatuses($domains);

        // churn: السجل (ondemand/max_requests) + أعمار العمليات الحية (كل الأنماط) — بعد /proc وصفحة الحالة
        foreach ($domains as &$d) {
            if ($d['pool'] !== null) {
                $d['churn'] = $this->churnFor($sat[$d['php_version']] ?? null, $d);
            }
        }
        unset($d);

        foreach ($domains as &$d) {
            $d['score'] = self::score($d, $server['mem_total_mb']);
        }
        unset($d);
        foreach ($versions as &$v) {
            $v['fpm_active'] = isset($live['masters'][$v['version']]);
        }
        unset($v);

        usort($domains, static fn (array $a, array $b): int =>
            [$b['score'], $a['domain']] <=> [$a['score'], $b['domain']]);

        // مزيج الطلبات: أعلى DOMLOG_TOP مواقع ووردبريس فقط (الأغلى تكلفة)
        $done = 0;
        foreach ($domains as &$d) {
            if (!$d['is_wordpress'] || $done >= self::DOMLOG_TOP) {
                continue;
            }
            if ($this->elapsedMs() > $this->budgetMs) {
                $this->note(Lang::t('تُخطّي تحليل سجلات الوصول لبعض المواقع (تجاوز الوقت {0} ms)', $this->budgetMs));
                break;
            }
            $d['requests'] = $this->requestsFor($d);
            $done++;
        }
        unset($d);

        foreach ($domains as &$d) {
            unset($d['wp_root']);
        }
        unset($d);

        $result = [
            'generated_at' => date('c', $this->now),
            'duration_ms'  => 0,
            'server'       => $server,
            'versions'     => array_values($versions),
            'domains'      => array_values($domains),
            'recommendations' => [],
            'notes'        => [],
            'stats'        => ['bytes_read' => 0, 'files_read' => 0, 'procs_scanned' => count($procs1),
                               'errlog_scanned_bytes' => 0, 'errlog_scan_ms' => 0, 'cpu_sample' => $cpuSample],
        ];
        $result['recommendations'] = PhpRecommendations::evaluate($result, $this->notes);

        $result['notes']       = array_values(array_unique($this->notes));
        $result['stats']['bytes_read'] = $this->bytesRead;
        $result['stats']['files_read'] = $this->filesRead;
        $result['stats']['errlog_scanned_bytes'] = $this->scanBytes;
        $result['stats']['errlog_scan_ms']       = $this->scanMs;
        $result['duration_ms'] = $this->elapsedMs();
        return $result;
    }

    private function elapsedMs(): int
    {
        return (int) round((microtime(true) - $this->started) * 1000);
    }

    private function note(string $n): void
    {
        $this->notes[] = $n;
    }

    // ── مسارات وملفات ───────────────────────────────────────────────────────

    private function p(string $abs): string
    {
        return $this->root . $abs;
    }

    /** قراءة ملف صغير كامل (ملف عادي فقط — لا FIFO/أجهزة) بحدّ أقصى */
    private function readSmall(string $abs, int $max = 262144): ?string
    {
        $f = $this->p($abs);
        if (!@is_file($f) || !@is_readable($f)) {
            return null;
        }
        $s = @file_get_contents($f, false, null, 0, $max);
        if (!is_string($s)) {
            return null;
        }
        $this->filesRead++;
        return $s;
    }

    /**
     * ذيل ملف سجل: آخر $cap بايت (مع حذف السطر الأول المقطوع) — لا يُقرأ ما قبله إطلاقاً.
     */
    private function tail(string $abs, ?int $cap = null, ?bool &$truncated = null): ?string
    {
        $truncated = false;
        $f = $this->p($abs);
        if (!@is_file($f) || !@is_readable($f)) {
            return null;
        }
        $size = @filesize($f);
        if ($size === false) {
            return null;
        }
        $remaining = $this->logBudget - $this->bytesRead;
        if ($remaining <= 0) {
            $this->note(Lang::t('نفدت ميزانية قراءة السجلات — بعض السجلات لم تُحلَّل'));
            return null;
        }
        $cap = min($cap ?? $this->maxLogBytes, $this->maxLogBytes, $remaining);
        $fh  = @fopen($f, 'rb');
        if ($fh === false) {
            return null;
        }
        $start = max(0, $size - $cap);
        if ($start > 0) {
            @fseek($fh, $start);
        }
        $data = @stream_get_contents($fh, $cap);
        @fclose($fh);
        if (!is_string($data)) {
            return null;
        }
        $this->bytesRead += strlen($data);
        $this->filesRead++;
        if ($start > 0) {
            $truncated = true;
            $nl        = strpos($data, "\n");
            $data      = $nl === false ? '' : substr($data, $nl + 1);
        }
        return $data;
    }

    private function timezone(): DateTimeZone
    {
        if ($this->tz !== null) {
            return $this->tz;
        }
        $names = [];
        if ($this->tzName !== null) {
            $names[] = $this->tzName;
        } else {
            // سجلات FPM تُكتب بتوقيت النظام (localtime) — وليس بتوقيت PHP الخاص بـ WHM
            $lt   = $this->p('/etc/localtime');
            $link = is_link($lt) ? @readlink($lt) : false;
            if (is_string($link) && preg_match('~zoneinfo/(.+)$~', $link, $m)) {
                $names[] = $m[1];
            }
            $tzFile = $this->readSmall('/etc/timezone', 128);
            if ($tzFile !== null) {
                $names[] = trim($tzFile);
            }
            $names[] = date_default_timezone_get();
        }
        foreach ($names as $n) {
            try {
                return $this->tz = new DateTimeZone($n);
            } catch (Throwable) {
                continue;
            }
        }
        return $this->tz = new DateTimeZone('UTC');
    }

    // ── /proc ───────────────────────────────────────────────────────────────

    /**
     * العمليات التي تهمنا فقط: php-fpm (pool/master) وlsphp وhttpd وnginx وmysqld/mariadbd وredis.
     *
     * @return array<int, array<string, mixed>>
     */
    private function scanProcs(): array
    {
        $dir  = $this->p('/proc');
        $ents = is_dir($dir) ? @scandir($dir) : false;
        if ($ents === false) {
            $this->note(Lang::t('تعذّرت قراءة /proc — لا أرقام استهلاك حية'));
            return [];
        }
        $out = [];
        foreach ($ents as $e) {
            if (!ctype_digit($e)) {
                continue;
            }
            $pid = (int) $e;
            $cmd = @file_get_contents("{$dir}/{$e}/cmdline", false, null, 0, 512);
            if (!is_string($cmd) || $cmd === '') {
                continue;   // خيوط النواة / عملية انتهت
            }
            $cmd  = trim(str_replace("\0", ' ', $cmd));
            $info = self::classify($cmd);
            if ($info === null) {
                continue;
            }
            $st = $this->readStat($pid);
            if ($st === null) {
                continue;
            }
            $info['state']  = $st['state'];
            $info['ticks']  = $st['ticks'];
            $info['ppid']   = $st['ppid'];
            $info['start']  = $st['start'];
            $info['rss_kb'] = $this->readRssKb($pid);
            $out[$pid] = $info;
        }
        // عمليات PHP-FPM الداخلية لـ cPanel: الـ master (من مسار إعداده) وكل ابن له (ppid) — ليست مواقع العملاء
        foreach ($out as $pid => $info) {
            if ($info['kind'] === 'php' && isset($out[$info['ppid']]) && $out[$info['ppid']]['kind'] === 'cpanel') {
                $out[$pid]['kind'] = 'cpanel';
                $out[$pid]['pool'] = null;
            }
        }
        return $out;
    }

    /**
     * تصنيف سطر الأوامر. null = لا يهمنا.
     *
     * @return array{kind: string, pool: ?string, master: bool, version: ?string}|null
     */
    public static function classify(string $cmd): ?array
    {
        if (preg_match('/^php-fpm: pool (\S+)/', $cmd, $m)) {
            return ['kind' => 'php', 'pool' => $m[1], 'master' => false, 'version' => null];
        }
        if (str_starts_with($cmd, 'php-fpm: master process')) {
            if (str_contains($cmd, '(' . self::CPANEL_FPM_CONF . ')')) {
                return ['kind' => 'cpanel', 'pool' => null, 'master' => true, 'version' => null];
            }
            $ver = preg_match('~/opt/cpanel/(ea-php\d{2,3})/~', $cmd, $m) ? $m[1] : null;
            return ['kind' => 'php', 'pool' => null, 'master' => true, 'version' => $ver];
        }
        $argv0 = strtok($cmd, ' ') ?: '';
        $base  = basename(rtrim($argv0, ':'));
        if ($base === 'lsphp' || str_starts_with($base, 'lsphp')) {
            return ['kind' => 'php', 'pool' => null, 'master' => false, 'version' => null];
        }
        if (str_starts_with($cmd, 'nginx:') || $base === 'nginx') {
            return ['kind' => 'nginx', 'pool' => null, 'master' => false, 'version' => null];
        }
        return match ($base) {
            'httpd', 'apache2'    => ['kind' => 'apache', 'pool' => null, 'master' => false, 'version' => null],
            'mysqld', 'mariadbd'  => ['kind' => 'mysql', 'pool' => null, 'master' => false, 'version' => null],
            'redis-server'        => ['kind' => 'redis', 'pool' => null, 'master' => false, 'version' => null],
            default               => null,
        };
    }

    /** @return array{state: string, ticks: int, ppid: int, start: ?int}|null */
    private function readStat(int $pid): ?array
    {
        $raw = @file_get_contents($this->p("/proc/{$pid}/stat"), false, null, 0, 1024);
        return is_string($raw) ? self::parseStat($raw) : null;
    }

    /**
     * /proc/<pid>/stat — الاسم (comm) قد يحتوي مسافات وأقواساً، لذا نبدأ بعد آخر ')'.
     * بعده: الحقل 3 state، 4 ppid … الحقل 14 utime، 15 stime.
     *
     * @return array{state: string, ticks: int, ppid: int, start: ?int}|null
     */
    public static function parseStat(string $raw): ?array
    {
        $p = strrpos($raw, ')');
        if ($p === false) {
            return null;
        }
        $f = preg_split('/\s+/', trim(substr($raw, $p + 1)));
        if (!is_array($f) || count($f) < 13) {
            return null;
        }
        // starttime = الحقل 22 (jiffies منذ الإقلاع) → الفهرس 19 بعد ')'
        return ['state' => (string) $f[0], 'ticks' => (int) $f[11] + (int) $f[12], 'ppid' => (int) $f[1],
                'start' => isset($f[19]) ? (int) $f[19] : null];
    }

    private function readRssKb(int $pid): int
    {
        $raw = @file_get_contents($this->p("/proc/{$pid}/status"), false, null, 0, 8192);
        if (is_string($raw) && preg_match('/^VmRSS:\s+(\d+)\s*kB/mi', $raw, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /** @return array{total: ?int, cpus: int} */
    private function readCpuTotal(): array
    {
        $f   = $this->p('/proc/stat');
        $raw = is_file($f) ? @file_get_contents($f, false, null, 0, 65536) : false;
        if (!is_string($raw) || !preg_match('/^cpu\s+(.+)$/m', $raw, $m)) {
            return ['total' => null, 'cpus' => 1];
        }
        $f = array_map('intval', preg_split('/\s+/', trim($m[1])) ?: []);
        // user nice system idle iowait irq softirq steal (guest مُضمَّن في user)
        $total = array_sum(array_slice($f, 0, 8));
        $cpus  = preg_match_all('/^cpu\d+\s/m', $raw);
        return ['total' => $total, 'cpus' => max(1, (int) $cpus)];
    }

    /** @return array<string, int> kB */
    private function readMeminfo(): array
    {
        $out = [];
        $f   = $this->p('/proc/meminfo');
        $raw = is_file($f) ? @file_get_contents($f, false, null, 0, 65536) : false;
        if (!is_string($raw)) {
            $this->note(Lang::t('تعذّرت قراءة /proc/meminfo'));
            return $out;
        }
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $out[$m[1]] = (int) $m[2];
            }
        }
        return $out;
    }

    /** @return array{procs: array<int, array<string, mixed>>, cpu: array{total: ?int, cpus: int}, uptime: ?float, t: float} */
    private function readSample(): array
    {
        return ['procs' => $this->scanProcs(), 'cpu' => $this->readCpuTotal(), 'uptime' => $this->readUptime(), 't' => microtime(true)];
    }

    private function readUptime(): ?float
    {
        $f   = $this->p('/proc/uptime');
        $raw = is_file($f) ? @file_get_contents($f, false, null, 0, 128) : false;
        return is_string($raw) && preg_match('/^(\d+(?:\.\d+)?)/', $raw, $m) ? (float) $m[1] : null;
    }

    private static function isoMs(float $t): string
    {
        return date('Y-m-d\TH:i:s', (int) $t) . sprintf('.%03d', (int) (($t - floor($t)) * 1000)) . date('P', (int) $t);
    }

    /** @return array<string, mixed> */
    private static function emptyLive(): array
    {
        return ['procs' => 0, 'busy' => 0, 'busy_source' => 'proc_state', 'rss_mb' => 0.0, 'avg_rss_mb' => null,
                'cpu_pct' => 0.0, 'cpu_pct_sample' => 0.0, 'cpu_pct_lifetime' => null, 'cpu_source' => 'sample'] + self::ageStats([]);
    }

    /**
     * أعمار العمليات الحية (ث): متوسط/وسيط/أدنى — للـ churn في كل أنماط pm (dynamic لا يسجّل ولاداته).
     *
     * @param float[] $ages
     * @return array{age_n: int, age_avg_s: ?float, age_median_s: ?float, age_min_s: ?float}
     */
    public static function ageStats(array $ages): array
    {
        sort($ages);
        $n = count($ages);
        if ($n === 0) {
            return ['age_n' => 0, 'age_avg_s' => null, 'age_median_s' => null, 'age_min_s' => null];
        }
        $median = $n % 2 ? $ages[intdiv($n, 2)] : ($ages[$n / 2 - 1] + $ages[$n / 2]) / 2;
        return ['age_n' => $n, 'age_avg_s' => round(array_sum($ages) / $n, 1), 'age_median_s' => round($median, 1), 'age_min_s' => round($ages[0], 1)];
    }

    /**
     * CPU لكل عملية من قراءتين كاملتين:
     *  - عاشت في القراءتين (نفس pid ونفس starttime) → فرق utime+stime
     *  - وُلدت بين القراءتين (starttime ≥ uptime الأول) → كل ticks التي استهلكتها (حدثت داخل النافذة)
     *  - ماتت بين القراءتين → لا نعرف ما استهلكته بعد القراءة الأولى (تُعدّ في died)
     * وتقدير ثانٍ «مدى العمر»: (utime+stime) ÷ عمر العملية — مثل %CPU في ps — يُستخدم للـ pool إن كان
     * الفرق المقيس صفراً والعمليات موجودة (cpu_source = lifetime).
     *
     * @param array{procs: array<int, array<string, mixed>>, uptime: ?float} $s1
     * @param array{procs: array<int, array<string, mixed>>, uptime: ?float} $s2
     * @return array{pools: array<string, array<string, mixed>>, kinds: array<string, array<string, mixed>>, masters: array<string, true>, sample: array<string, mixed>}
     */
    private function aggregateLive(array $s1, array $s2, int $totalDelta, int $cpus): array
    {
        $p1   = $s1['procs'];
        $snap = $s2['procs'] !== [] ? $s2['procs'] : $p1;   // اللقطة الأحدث للعدد والذاكرة والحالة
        $up1  = $s1['uptime'];
        $up2  = $s2['uptime'] ?? $up1;

        $pools   = [];
        $kinds   = [];
        $masters = [];
        foreach (['php', 'cpanel', 'apache', 'nginx', 'mysql', 'redis'] as $k) {
            $kinds[$k] = ['procs' => 0, 'rss_kb' => 0, 'ticks' => 0, 'life' => 0.0];
        }
        $alive = $born = 0;
        foreach ($snap as $pid => $p) {
            $delta = 0;
            if ($s2['procs'] !== [] && isset($p1[$pid]) && $p1[$pid]['start'] === $p['start']) {
                $delta = max(0, $p['ticks'] - $p1[$pid]['ticks']);
                $alive++;
            } elseif ($s2['procs'] !== [] && $up1 !== null && $p['start'] !== null && $p['start'] / self::CLK_TCK >= $up1 - 0.02) {
                $delta = $p['ticks'];
                $born++;
            }
            // CPU مدى العمر كنسبة من نواة واحدة
            $life = 0.0;
            if ($up2 !== null && $p['start'] !== null) {
                $age = $up2 - $p['start'] / self::CLK_TCK;
                if ($age >= 1.0) {
                    $life = $p['ticks'] / self::CLK_TCK / $age * 100;
                }
            }
            $k = $p['kind'];
            $kinds[$k]['procs']++;
            $kinds[$k]['rss_kb'] += $p['rss_kb'];
            $kinds[$k]['ticks']  += $delta;
            $kinds[$k]['life']   += $life;
            if ($p['master'] && $p['version'] !== null) {
                $masters[$p['version']] = true;
            }
            if ($p['pool'] === null) {
                continue;
            }
            $pool = &$pools[$p['pool']];
            $pool ??= ['procs' => 0, 'busy' => 0, 'rss_kb' => 0, 'ticks' => 0, 'life' => 0.0, 'ages' => []];
            $pool['procs']++;
            if ($up2 !== null && $p['start'] !== null) {
                $pool['ages'][] = max(0.0, $up2 - $p['start'] / self::CLK_TCK);   // عمر العملية (ث) من starttime
            }
            $pool['rss_kb'] += $p['rss_kb'];
            $pool['ticks']  += $delta;
            $pool['life']   += $life;
            if ($p['state'] === 'R') {
                $pool['busy']++;
            }
            unset($pool);
        }
        $died = 0;
        foreach ($p1 as $pid => $p) {
            if (!isset($snap[$pid]) || $snap[$pid]['start'] !== $p['start']) {
                $died++;
            }
        }

        $outPools = [];
        foreach ($pools as $name => $p) {
            $rssMb   = $p['rss_kb'] / 1024;
            $sampled = round($p['ticks'] / $totalDelta * 100, 2);
            $life    = $up2 !== null ? round($p['life'] / $cpus, 2) : null;
            $useLife = $p['ticks'] === 0 && $p['procs'] > 0 && $life !== null && $life > 0;
            $outPools[$name] = [
                'procs'            => $p['procs'],
                'busy'             => $p['busy'],
                'busy_source'      => 'proc_state',
                'rss_mb'           => round($rssMb, 1),
                'avg_rss_mb'       => $p['procs'] > 0 ? round($rssMb / $p['procs'], 1) : null,
                'cpu_pct'          => $useLife ? $life : $sampled,
                'cpu_pct_sample'   => $sampled,
                'cpu_pct_lifetime' => $life,
                'cpu_source'       => $useLife ? 'lifetime' : 'sample',
            ] + self::ageStats($p['ages']);
        }
        $ticksByKind = [];
        foreach ($kinds as $k => $v) {
            $kinds[$k]['rss_mb']       = round($v['rss_kb'] / 1024, 1);
            $kinds[$k]['cpu_pct']      = round($v['ticks'] / $totalDelta * 100, 2);
            $kinds[$k]['cpu_lifetime'] = $up2 !== null ? round($v['life'] / $cpus, 2) : null;
            $kinds[$k]['cpu_source']   = 'sample';
            $ticksByKind[$k]           = $v['ticks'];
        }
        // مجموع PHP: إن كان الفرق المقيس صفراً والعمليات موجودة → تقدير مدى العمر (موسوم)
        if ($kinds['php']['ticks'] === 0 && $kinds['php']['procs'] > 0 && ($kinds['php']['cpu_lifetime'] ?? 0) > 0) {
            $kinds['php']['cpu_pct']    = $kinds['php']['cpu_lifetime'];
            $kinds['php']['cpu_source'] = 'lifetime';
        }
        return [
            'pools'   => $outPools,
            'kinds'   => $kinds,
            'masters' => $masters,
            'sample'  => [
                'procs_read1'     => count($p1),
                'procs_read2'     => count($s2['procs']),
                'alive_read2'     => $alive,
                'died'            => $died,
                'born_in_window'  => $born,
                'tick_deltas'     => $ticksByKind,
            ],
        ];
    }

    /**
     * @param array<string, int> $mem
     * @param array{kinds: array<string, array<string, float|int>>} $live
     * @return array<string, mixed>
     */
    private function serverSummary(array $mem, array $live, int $cpus): array
    {
        $k = $live['kinds'];
        return [
            'mem_total_mb'     => intdiv($mem['MemTotal'] ?? 0, 1024),
            'mem_available_mb' => intdiv($mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0), 1024),
            'cpus'             => $cpus,
            'php_procs'        => (int) $k['php']['procs'],
            'php_rss_mb'       => $k['php']['rss_mb'],
            'php_cpu_pct'      => $k['php']['cpu_pct'],
            'php_cpu_source'   => $k['php']['cpu_source'],
            'php_cpu_lifetime' => $k['php']['cpu_lifetime'],
            // PHP-FPM الداخلي لـ cPanel (واجهة WHM/cPanel نفسها) — خارج أرقام PHP أعلاه
            'cpanel_procs'     => (int) $k['cpanel']['procs'],
            'cpanel_rss_mb'    => $k['cpanel']['rss_mb'],
            'cpanel_cpu_pct'   => $k['cpanel']['cpu_pct'],
            'apache_rss_mb'    => $k['apache']['rss_mb'],
            'apache_cpu_pct'   => $k['apache']['cpu_pct'],
            'nginx_rss_mb'     => $k['nginx']['rss_mb'],
            'nginx_cpu_pct'    => $k['nginx']['cpu_pct'],
            'mysql_rss_mb'     => $k['mysql']['rss_mb'],
            'mysql_cpu_pct'    => $k['mysql']['cpu_pct'],
            'redis_running'    => $k['redis']['procs'] > 0,
            'sample_ms'        => $this->sampleMs,
            'rss_note'         => Lang::t('RSS يشمل الذاكرة المشتركة (مثل OPcache) — مجموعه تقدير أعلى من الفعلي'),
        ];
    }

    /** @param array<string, mixed> $d */
    public static function score(array $d, int $memTotalMb): float
    {
        $live = $d['live'] ?? null;
        if (!is_array($live)) {
            return 0.0;
        }
        $ramPct = $memTotalMb > 0 ? (float) $live['rss_mb'] / $memTotalMb * 100 : 0.0;
        return round((float) $live['cpu_pct'] + $ramPct, 3);
    }

    // ── cPanel: الدومينات والإصدارات والـ pools ──────────────────────────────

    /**
     * @return array<int, array{domain: string, user: string, owner: string, type: string, parent: string, docroot: string, php: ?string}>
     */
    public static function parseUserdataDomains(string $raw): array
    {
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            $p    = strpos($line, ': ');
            if ($line === '' || $p === false) {
                continue;
            }
            $domain = strtolower(substr($line, 0, $p));
            $f      = explode('==', substr($line, $p + 2));
            if (count($f) < 5) {
                continue;
            }
            $out[] = [
                'domain'  => $domain,
                'user'    => $f[0],
                'owner'   => $f[1],
                'type'    => $f[2],
                'parent'  => strtolower($f[3]),
                'docroot' => $f[4],
                // cPanel 11.13x: الحقل العاشر (الأخير) هو إصدار PHP للدومين (ea-php83)
                'php'     => isset($f[9]) && preg_match('/^ea-php\d{2,3}$/', trim($f[9])) ? trim($f[9]) : null,
            ];
        }
        return $out;
    }

    /**
     * YAML مبسّط يكفي ملفات cPanel: key: value، قيم مقتبسة، {name: x, value: y}، وخرائط متداخلة بمستوى واحد.
     *
     * @return array<string, mixed>
     */
    public static function parseYaml(string $raw): array
    {
        $out     = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (trim($line) === '' || trim($line) === '---' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $indented = (bool) preg_match('/^\s+/', $line);
            if (!preg_match('/^\s*([^:#\s][^:]*?)\s*:(?:\s+(.*))?$/', $line, $m)) {
                continue;
            }
            $key = trim($m[1], "\"' ");
            $val = isset($m[2]) ? trim($m[2]) : '';
            if ($indented && $current !== null && is_array($out[$current] ?? null)) {
                $out[$current][$key] = self::yamlScalar($val);
                continue;
            }
            if ($indented) {
                continue;   // قوائم/مستويات أعمق لا نحتاجها
            }
            if ($val === '') {
                $out[$key] = [];
                $current   = $key;
                continue;
            }
            $current = null;
            if (str_starts_with($val, '{') && str_ends_with($val, '}')) {
                $map = [];
                foreach (self::splitFlow(substr($val, 1, -1)) as $pair) {
                    $c = strpos($pair, ':');
                    if ($c !== false) {
                        $map[trim(substr($pair, 0, $c), "\"' ")] = self::yamlScalar(trim(substr($pair, $c + 1)));
                    }
                }
                $out[$key] = $map;
                continue;
            }
            $out[$key] = self::yamlScalar($val);
        }
        return $out;
    }

    /** @return string[] */
    private static function splitFlow(string $s): array
    {
        $parts = [];
        $buf   = '';
        $q     = null;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($q !== null) {
                if ($c === $q) {
                    $q = null;
                }
                $buf .= $c;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === ',') {
                $parts[] = trim($buf);
                $buf     = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $parts[] = trim($buf);
        }
        return $parts;
    }

    private static function yamlScalar(string $v): string
    {
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[strlen($v) - 1] === $v[0]) {
            return substr($v, 1, -1);
        }
        // تعليق في نهاية السطر
        $h = strpos($v, ' #');
        return $h !== false ? rtrim(substr($v, 0, $h)) : $v;
    }

    /** @return array<string, mixed>|null */
    private function readYamlFile(string $abs, string $label): ?array
    {
        $raw = $this->readSmall($abs, 131072);
        if ($raw === null) {
            return null;
        }
        return self::parseYaml($raw);
    }

    /**
     * ملف pool بصيغة ini: [section] ثم key = value. لا نستخدم parse_ini_* (تفسّر الثوابت و& و~).
     *
     * @return array{section: ?string, values: array<string, string>}
     */
    public static function parsePoolConf(string $raw): array
    {
        $section = null;
        $values  = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^\[([^\]]+)\]$/', $line, $m)) {
                if ($section === null) {
                    $section = trim($m[1]);
                }
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $k = trim(substr($line, 0, $eq));
            $v = trim(substr($line, $eq + 1));
            if (strlen($v) >= 2 && $v[0] === '"' && $v[strlen($v) - 1] === '"') {
                $v = substr($v, 1, -1);
            }
            $values[$k] = $v;
        }
        return ['section' => $section, 'values' => $values];
    }

    /** اسم التوجيه → مفتاح YAML في cPanel (النقاط والأقواس → _) */
    public static function yamlKey(string $directive): string
    {
        return rtrim(str_replace(['.', '[', ']'], ['_', '_', ''], $directive), '_');
    }

    /** "5s" / "5" / "1m" / "0" → ثوانٍ */
    public static function seconds(?string $v): ?int
    {
        if ($v === null || !preg_match('/^\s*(\d+)\s*([smhd]?)\s*$/i', $v, $m)) {
            return null;
        }
        $mult = ['' => 1, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][strtolower($m[2])];
        return (int) $m[1] * $mult;
    }

    /**
     * معالج PHP الذي يفرضه نص `.htaccess` على ملفات .php، أو null إن لم يفرض شيئاً.
     * السطر الأخير يغلب (كما في Apache). كتلة `<IfModule>` لوحدة غير mime/fcgid/actions تُتجاهل.
     */
    public static function htaccessPhpHandler(string $src): ?string
    {
        $found = null;
        $skip  = [];     // لكل <IfModule> مفتوحة: هل نتجاهل ما بداخلها؟
        $php   = [];     // لكل <Files>/<FilesMatch> مفتوحة: هل تخص .php؟
        foreach (preg_split('/\r\n|\r|\n/', $src) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^<IfModule\s+"?([^">\s]+)/i', $line, $m)) {
                $skip[] = !preg_match('/^(mime|fcgid|actions)_module$|^mod_(mime|fcgid|actions)\.c$/i', $m[1]);
            } elseif (preg_match('/^<\/IfModule/i', $line)) {
                array_pop($skip);
            } elseif (preg_match('/^<Files(?:Match)?\s+(.+?)>?$/i', $line, $m)) {
                $php[] = stripos($m[1], 'php') !== false && !str_contains($m[1], '/');
            } elseif (preg_match('/^<\/Files/i', $line)) {
                array_pop($php);
            } elseif (in_array(true, $skip, true) || in_array(false, $php, true)) {
                continue;
            } elseif (preg_match('/^AddHandler\s+"?([^"\s]+)"?\s+(.+)$/i', $line, $m)) {
                if (preg_match('/(?:^|\s)\.?php(?:\s|$)/i', $m[2])) {
                    $found = $m[1];
                }
            } elseif ($php !== [] && preg_match('/^SetHandler\s+"?([^"\s]+)/i', $line, $m)) {
                $found = $m[1];
            }
        }
        return $found;
    }

    /** نوع تشغيل كل إصدار كما ضبطه cPanel (`ea-php83: fcgi`) @return array<string, string> */
    private function serverSapis(): array
    {
        if ($this->sapis === null) {
            $this->sapis = [];
            foreach (self::parseYaml($this->readSmall('/etc/cpanel/ea4/php.conf', 65536) ?? '') as $k => $v) {
                if (is_string($v) && preg_match('/^ea-php\d{2,3}$/', (string) $k)) {
                    $this->sapis[(string) $k] = strtolower($v);
                }
            }
        }
        return $this->sapis;
    }

    /**
     * موقع بقي على CGI والسيرفر على fcgid أو LSAPI: `.htaccess` فيه المعالج القديم
     * `application/x-httpd-ea-phpNN`، وcPanel يوصله احتياطياً بـ `Action /cgi-sys/ea-phpNN`، فيعمل
     * الموقع بلا خطأ لكن بعملية PHP جديدة لكل طلب، ولا يفيده OPcache. يحدث بعد نقل موقع أو تغيير
     * نوع التشغيل. PHP-FPM يتجاوز `.htaccess`، فلا يُفحص موقع يعمل به.
     *
     * @return array{file: string, handler: string, version: string, server_sapi: string}|null
     */
    private function cgiFallback(string $docroot): ?array
    {
        if (!str_starts_with($docroot, '/') || str_contains($docroot, '..')) {
            return null;
        }
        // المجلد الأعمق يغلب، ومجلد بلا معالج يرث من فوقه (دومين إضافي داخل public_html)
        for ($dir = rtrim($docroot, '/'); substr_count($dir, '/') >= 2; $dir = dirname($dir)) {
            $file = $dir . '/.htaccess';
            $src  = $this->readSmall($file);
            $h    = $src !== null ? self::htaccessPhpHandler($src) : null;
            if ($h === null) {
                continue;
            }
            if (!preg_match('#^application/x-httpd-(ea-php\d{2,3})$#', $h, $m)) {
                return null;
            }
            $sapi = $this->serverSapis()[$m[1]] ?? '';
            return in_array($sapi, ['fcgi', 'lsapi'], true)
                ? ['file' => $file, 'handler' => $h, 'version' => $m[1], 'server_sapi' => $sapi] : null;
        }
        return null;
    }

    /**
     * المواقع العاملة بـ CGI وحدها، بلا قياس ولا سجلات (`raad doctor`).
     *
     * @return array<int, array{domain: string, vhost: string, version: string, file: string}>
     */
    public function cgiSites(): array
    {
        $out = [];
        foreach ($this->buildDomains($this->poolIndex(), $this->savedPoolIndex(), $this->systemDefaultPhp(), null) as $d) {
            if ($d['cgi'] !== null) {
                $out[] = ['domain' => $d['domain'], 'vhost' => $d['cgi']['vhost'], 'version' => $d['cgi']['version'], 'file' => $d['cgi']['file']];
            }
        }
        return $out;
    }

    private function systemDefaultPhp(): ?string
    {
        $raw = $this->readSmall('/etc/cpanel/ea4/php.conf', 65536);
        if ($raw === null) {
            $this->note(Lang::t('لم يُعثر على /etc/cpanel/ea4/php.conf — الإصدار الافتراضي للسيرفر غير معروف'));
            return null;
        }
        $y   = self::parseYaml($raw);
        $def = is_string($y['default'] ?? null) ? $y['default'] : null;
        return ($def !== null && preg_match('/^ea-php\d{2,3}$/', $def)) ? $def : null;
    }

    /**
     * فهرس ملفات الـ pools: اسم الملف (بلا .conf) → [ea-phpNN, المسار]
     *
     * @return array<string, array<int, array{version: string, path: string}>>
     */
    private function poolIndex(): array
    {
        $idx  = [];
        $base = $this->p('/opt/cpanel');
        foreach (@glob($base . '/ea-php*/root/etc/php-fpm.d/*.conf') ?: [] as $f) {
            if (!preg_match('~/(ea-php\d{2,3})/root/etc/php-fpm\.d/([^/]+)\.conf$~', $f, $m) || $m[2] === 'www') {
                continue;
            }
            $idx[strtolower($m[2])][] = ['version' => $m[1], 'path' => substr($f, strlen($this->root))];
        }
        return $idx;
    }

    /**
     * فهرس ملفات الـ pool المُعطَّلة: اسم الدومين → [ea-phpNN, المسار]
     *
     * حين يُطفئ المدير (أو cPanel) PHP-FPM لدومين في MultiPHP Manager، لا يُحذف ملف
     * المجموعة بل يُعاد تسميته إلى <domain>.conf.save ويُحذف yaml الخاص بالدومين.
     * الدومين يعمل بعدها عبر معالج fcgi (suPHP/CGI) بلا أي مجموعة عمليات.
     *
     * بلا هذا الفهرس كانت الواجهة تقول «لا يوجد أي pool من PHP-FPM لهذا الإصدار» —
     * صحيحٌ حرفياً وغير مفيد إطلاقاً: كل ميزة ضبط لكل دومين معطّلة في هذه الحالة،
     * ولا يعرف المستخدم لا السبب ولا أين يُعيد التفعيل.
     *
     * @return array<string, array<int, array{version: string, path: string}>>
     */
    private function savedPoolIndex(): array
    {
        $idx  = [];
        $base = $this->p('/opt/cpanel');
        foreach (@glob($base . '/ea-php*/root/etc/php-fpm.d/*.conf.save') ?: [] as $f) {
            if (!preg_match('~/(ea-php\d{2,3})/root/etc/php-fpm\.d/([^/]+)\.conf\.save$~', $f, $m) || $m[2] === 'www') {
                continue;
            }
            $idx[strtolower($m[2])][] = ['version' => $m[1], 'path' => substr($f, strlen($this->root))];
        }
        return $idx;
    }

    /** نص واحد لحالة «PHP-FPM مُعطَّل لهذا الدومين» — الواجهة والتوصيات والفحص تستخدمه حرفياً */
    public const FPM_SAVED_MSG = 'PHP-FPM مُعطَّل لهذا الدومين في MultiPHP Manager (ملف المجموعة محفوظ باسم .conf.save)'
        . ' — الموقع يعمل عبر معالج fcgi، ولا مجموعة عمليات لقياسها أو ضبطها';

    /**
     * دومينات PHP-FPM المسموح استهداف إجراء سجل البطء لها: domain → {user, version, conf}
     * (أخفّ من collect: بلا /proc ولا سجلات) — يستخدمها التحقق في الـ controller.
     *
     * @return array<string, array{user: string, version: string, conf: string}>
     */
    public function poolDomains(): array
    {
        $raw = $this->readSmall('/etc/userdatadomains', 8388608);
        if ($raw === null) {
            return [];
        }
        $idx = $this->poolIndex();
        $out = [];
        foreach (self::parseUserdataDomains($raw) as $r) {
            if (!in_array($r['type'], ['main', 'addon', 'sub'], true) || !preg_match(self::RE_DOMAIN, $r['domain'])
                || str_starts_with($r['domain'], '*') || !preg_match(self::RE_USER, $r['user'])) {
                continue;
            }
            $hits = $idx[$r['domain']] ?? [];
            if (count($hits) >= 1) {
                $out[$r['domain']] = ['user' => $r['user'], 'version' => $hits[0]['version'], 'conf' => $hits[0]['path']];
            }
        }
        return $out;
    }

    /**
     * مرشَّحو الفحص: **كل** دومين على السيرفر، ولكل واحد إما جذر صالح أو سبب استبعاد صريح.
     *
     * لا يُحذف صف أبداً بصمت. درسٌ من سيرفر حقيقي: موقعان ووردبريس على السيرفر، والفحص
     * أعاد موقعاً واحداً وملاحظات فارغة — فقرأ المشغّل ذلك على أنه «الموقع الآخر سليم».
     * أسوأ فشل ممكن في أداة أمنية هو صمتها عن موقع لم تفحصه. لذلك كل استبعاد يحمل
     * skip_reason عربياً ويظهر في المخرجات والواجهة.
     *
     * مصدران مدموجان، والمصدر مسجَّل في كل صف:
     *   1) /etc/userdatadomains — الأسرع والأشمل عادةً.
     *   2) /var/cpanel/userdata/<user>/ — ملفات الحساب نفسها: الملف لكل دومين
     *      (servername + documentroot) وملف `main` (main_domain + addon_domains + sub_domains).
     *      هذا المصدر ضروري لأن ملف userdata قد لا يُسمّى باسم الدومين إطلاقاً (الدومين
     *      الرئيسي يُوصَف في ملف اسمه `main`)، فالاعتماد على مصدر واحد يُسقِط مواقع حقيقية.
     *
     * الاستبعاد الذي لا يُستردّ أبداً: parked (تشارك جذر الأب حرفياً فيُفحص مرتين)،
     * wildcard، اسم/مستخدم غير صالح، وجذر مكرَّر لدومين آخر (نفس الملفات بالضبط).
     *
     * @return array<int, array{domain: string, user: string, type: string, docroot: string,
     *     is_wordpress: bool, wp_root: ?string, wp_detect: ?string, php_version: ?string,
     *     source: string, skip_reason: ?string}>
     */
    public function siteRoots(): array
    {
        $rows = [];   // domain → صف
        $raw  = $this->readSmall('/etc/userdatadomains', 8388608);
        if ($raw === null) {
            $this->note(Lang::t('لم يُعثر على /etc/userdatadomains — يُعتمد على /var/cpanel/userdata وحده'));
        } else {
            foreach (self::parseUserdataDomains($raw) as $r) {
                $domain = $r['domain'];
                // skip_kind رمز ثابت للمنطق؛ skip_reason نص للعرض (يُترجم) — لا يُقارن أبداً
                $reason = null;
                $kind   = null;
                if (str_starts_with($domain, '*')) {
                    [$kind, $reason] = ['wildcard', Lang::t('اسم بحرف بدل (wildcard) — ليس موقعاً مستقلاً')];
                } elseif (!preg_match(self::RE_DOMAIN, $domain)) {
                    [$kind, $reason] = ['invalid_name', Lang::t('اسم دومين غير صالح في /etc/userdatadomains')];
                } elseif (!preg_match(self::RE_USER, $r['user'])) {
                    [$kind, $reason] = ['invalid_user', Lang::t('اسم مستخدم غير صالح في /etc/userdatadomains')];
                } elseif ($r['type'] === 'parked') {
                    [$kind, $reason] = ['parked', Lang::t('دومين متوقف (parked) يشارك جذر «{0}» حرفياً — يُفحص مع الأب لا مرتين', $r['parent'])];
                } elseif (!in_array($r['type'], ['main', 'addon', 'sub'], true)) {
                    [$kind, $reason] = ['type', Lang::t('نوع دومين غير مفحوص: {0}', ($r['type'] !== '' ? $r['type'] : Lang::t('غير معروف')))];
                }
                if (isset($rows[$domain])) {
                    continue;   // أول ظهور يفوز (كما في بقية رعد)
                }
                $rows[$domain] = [
                    'domain'      => $domain,
                    'user'        => $r['user'],
                    'type'        => $r['type'],
                    'docroot'     => rtrim((string) $r['docroot'], '/'),
                    'php_version' => $r['php'],
                    'source'      => 'userdatadomains',
                    'skip_reason' => $reason,
                    'skip_kind'   => $kind,
                ];
            }
        }

        // ── المصدر الثاني: ملفات الحساب — يستردّ ما أسقطه المصدر الأول أو أغفله ──
        foreach ($this->userdataSites() as $u) {
            $domain = $u['domain'];
            $cur    = $rows[$domain] ?? null;
            if ($cur === null) {
                $rows[$domain] = $u + ['php_version' => null, 'skip_reason' => null, 'skip_kind' => null];
                $this->note(Lang::t('{0}: وُجد في /var/cpanel/userdata ولم يكن في /etc/userdatadomains — أُضيف للفحص', $domain));
                continue;
            }
            // استرداد صف استُبعد لسبب قابل للتصحيح (جذر مفقود/غير صالح) أو بلا جذر
            $recoverable = $cur['skip_reason'] === null
                ? ($cur['docroot'] === '' || !str_starts_with($cur['docroot'], '/'))
                : in_array($cur['skip_kind'], ['invalid_name', 'invalid_user'], true);
            if ($recoverable && str_starts_with($u['docroot'], '/')) {
                $rows[$domain] = ['domain' => $domain, 'user' => $u['user'], 'type' => $u['type'],
                    'docroot' => $u['docroot'], 'php_version' => $cur['php_version'],
                    'source' => 'userdata', 'skip_reason' => null, 'skip_kind' => null];
                $this->note(Lang::t('{0}: صفّه في /etc/userdatadomains غير مكتمل — اعتُمد جذره من /var/cpanel/userdata', $domain));
            }
        }

        // ── الجذر: لا بد أن يكون مساراً مطلقاً موجوداً، ولا يتكرر بين دومينين ──
        $byRoot = [];
        $out    = [];
        foreach ($rows as $r) {
            $docroot = $r['docroot'];
            if ($r['skip_reason'] === null) {
                if ($docroot === '' || !str_starts_with($docroot, '/') || str_contains($docroot, '..')) {
                    $r['skip_kind']   = 'no_root';
                    $r['skip_reason'] = Lang::t('جذر الموقع (DocumentRoot) غير معروف أو غير صالح — لا شيء نفحصه');
                } elseif (!@is_dir($this->p($docroot))) {
                    $r['skip_kind']   = 'missing_root';
                    $r['skip_reason'] = Lang::t('جذر الموقع غير موجود أو غير مقروء على القرص: {0}', $docroot);
                } elseif (isset($byRoot[$docroot])) {
                    $r['skip_kind']   = 'same_root';
                    $r['skip_reason'] = Lang::t('نفس جذر الموقع «{0}» — الملفات ذاتها تُفحص هناك', $byRoot[$docroot]);
                } else {
                    $byRoot[$docroot] = $r['domain'];
                }
            }
            [$isWp, $wpRoot, $how] = $r['skip_reason'] === null
                ? $this->detectWordpressWhere($docroot)
                : [false, null, null];
            $out[] = $r + ['is_wordpress' => $isWp, 'wp_root' => $wpRoot, 'wp_detect' => $how];
        }
        if ($out === []) {
            $this->note(Lang::t('لم يُعثر على أي دومين لا في /etc/userdatadomains ولا في /var/cpanel/userdata — هل هذا سيرفر cPanel؟'));
        }
        return $out;
    }

    /**
     * مواقع من /var/cpanel/userdata/<user>/: الملف لكل دومين، وملف `main` للحساب.
     *
     * ملف userdata لدومين قد لا يُسمّى باسمه (الدومين الرئيسي يُوصَف في ملف `main`)،
     * فنقرأ servername من داخل الملف ولا نعتمد على اسمه، ونقرأ `main` صراحةً.
     *
     * @return array<int, array{domain: string, user: string, type: string, docroot: string, source: string}>
     */
    private function userdataSites(): array
    {
        $out  = [];
        $base = $this->p('/var/cpanel/userdata');
        foreach (@glob($base . '/*', GLOB_ONLYDIR) ?: [] as $userDir) {
            $user = basename($userDir);
            if ($user === 'nobody' || !preg_match(self::RE_USER, $user)) {
                continue;
            }
            // الدومين الرئيسي والإضافية والفرعية من ملف الحساب `main`
            $main = $this->readYamlFile("/var/cpanel/userdata/{$user}/main", 'userdata/main');
            $named = [];
            if (is_array($main)) {
                if (is_string($main['main_domain'] ?? null)) {
                    $named[strtolower($main['main_domain'])] = 'main';
                }
                foreach (['addon_domains' => 'addon', 'sub_domains' => 'sub'] as $key => $type) {
                    $v = $main[$key] ?? null;
                    if (is_array($v)) {
                        foreach ($v as $k => $vv) {
                            // addon_domains خريطة (دومين → فرعي)، sub_domains قائمة
                            $d = is_string($k) && !is_int($k) ? $k : (is_string($vv) ? $vv : null);
                            if (is_string($d) && $d !== '') {
                                $named[strtolower($d)] = $type;
                            }
                        }
                    }
                }
            }
            foreach (@glob($userDir . '/*') ?: [] as $f) {
                $name = basename($f);
                if (!@is_file($f) || @is_link($f) || str_ends_with($name, '_SSL')
                    || preg_match('/\.(?:yaml|json|cache|db|lock)$/', $name) || $name === 'cache') {
                    continue;
                }
                $d = $this->readYamlFile("/var/cpanel/userdata/{$user}/{$name}", 'userdata');
                if (!is_array($d)) {
                    continue;
                }
                $server  = is_string($d['servername'] ?? null) ? strtolower(trim($d['servername'])) : null;
                $docroot = is_string($d['documentroot'] ?? null) ? rtrim(trim($d['documentroot']), '/') : null;
                // الاسم من داخل الملف أولاً (الملف قد يُسمّى `main`)، ثم اسم الملف نفسه
                $domain = $server !== null && preg_match(self::RE_DOMAIN, $server) ? $server
                    : (preg_match(self::RE_DOMAIN, $name) ? strtolower($name) : null);
                if ($domain === null || $docroot === null || !str_starts_with($docroot, '/')) {
                    continue;
                }
                $out[] = ['domain' => $domain, 'user' => $user, 'source' => 'userdata',
                    'docroot' => $docroot, 'type' => $named[$domain] ?? 'main'];
            }
        }
        return $out;
    }

    /**
     * كشف ووردبريس مع تسجيل **كيف** عُرِف — حتى لا تتعارض حقول المخرجات أبداً
     * (موقع يُقال عنه «ليس ووردبريس» ثم تُقارَن ملفات نواته بالبصمات الرسمية تناقض صريح).
     *
     * @return array{0: bool, 1: ?string, 2: ?string}
     */
    public function detectWordpressWhere(string $docroot): array
    {
        if ($docroot === '' || !str_starts_with($docroot, '/') || str_contains($docroot, '..')) {
            return [false, null, null];
        }
        $docroot = rtrim($docroot, '/');
        if (@is_file($this->p($docroot . '/wp-config.php'))) {
            return [true, $docroot, Lang::t('wp-config.php في الجذر')];
        }
        if (@is_file($this->p($docroot . '/wp-settings.php')) && @is_file($this->p(dirname($docroot) . '/wp-config.php'))) {
            return [true, $docroot, Lang::t('wp-settings.php في الجذر و wp-config.php في المستوى الأعلى')];
        }
        // نواة موجودة بلا wp-config: تثبيت لم يكتمل — ووردبريس فعلاً، وملفاته مكشوفة
        if (@is_file($this->p($docroot . '/wp-includes/version.php'))
            && @is_file($this->p($docroot . '/wp-settings.php'))) {
            return [true, $docroot, Lang::t('نواة ووردبريس موجودة بلا wp-config.php (تثبيت غير مكتمل)')];
        }
        return [false, null, null];
    }

    /** ملاحظات آخر استدعاء (siteRoots لا يمرّ عبر collect) @return string[] */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @param array<string, array<int, array{version: string, path: string}>> $index
     * @param array<string, mixed>|null $poolDefs
     * @return array<int, array<string, mixed>>
     */
    private function buildDomains(array $index, array $savedIndex, ?string $default, ?array $poolDefs): array
    {
        $raw = $this->readSmall('/etc/userdatadomains', 8388608);
        if ($raw === null) {
            $this->note(Lang::t('لم يُعثر على /etc/userdatadomains — لا قائمة دومينات (هل هذا سيرفر cPanel؟)'));
            return [];
        }
        if ($poolDefs === null) {
            $this->note(Lang::t('لم يُعثر على system_pool_defaults.yaml — كل قيم الـ pools غير المخصصة تُعرض كـ «افتراضي»'));
        }

        // المجموعات: (user, docroot) — الإضافي addon له سطر sub بنفس المجلد (addon.main.com)
        $groups = [];
        $parked = 0;
        foreach (self::parseUserdataDomains($raw) as $r) {
            if ($r['type'] === 'parked') {
                $parked++;
                continue;
            }
            if (!in_array($r['type'], ['main', 'addon', 'sub'], true) || str_starts_with($r['domain'], '*')
                || !preg_match(self::RE_DOMAIN, $r['domain']) || !preg_match(self::RE_USER, $r['user'])) {
                continue;
            }
            $groups[$r['user'] . "\0" . $r['docroot']][] = $r;
        }

        $rank = ['main' => 0, 'addon' => 1, 'sub' => 2];
        $rows = [];
        foreach ($groups as $members) {
            usort($members, static fn (array $a, array $b): int =>
                [$rank[$a['type']], $a['domain']] <=> [$rank[$b['type']], $b['domain']]);
            $withPool = array_values(array_filter($members, static fn (array $m): bool => isset($index[$m['domain']])));
            $primary  = $withPool !== [] ? $withPool : [$members[0]];
            $names    = array_column($members, 'domain');
            foreach ($primary as $m) {
                $aliases = array_values(array_diff($names, array_column($primary, 'domain')));
                $rows[]  = $this->domainRow($m, $aliases, $index[$m['domain']] ?? [], $default, $poolDefs,
                    $savedIndex[strtolower($m['domain'])] ?? []);
            }
        }
        if ($parked > 0) {
            $this->note(Lang::t('{0} دومين متوقف (parked) — يشارك pool الدومين الأب ولا يظهر كصف مستقل', $parked));
        }
        return $rows;
    }

    /**
     * @param array{domain: string, user: string, type: string, parent: string, docroot: string} $m
     * @param string[] $aliases
     * @param array<int, array{version: string, path: string}> $pools
     * @param array<string, mixed>|null $poolDefs
     * @return array<string, mixed>
     */
    private function domainRow(array $m, array $aliases, array $pools, ?string $default, ?array $poolDefs,
        array $savedPools = []): array
    {
        $domain   = $m['domain'];
        $user     = $m['user'];
        $userdata = $this->readYamlFile("/var/cpanel/userdata/{$user}/{$domain}", 'userdata');
        $udVer    = is_string($userdata['phpversion'] ?? null) && preg_match('/^ea-php\d{2,3}$/', $userdata['phpversion'])
            ? $userdata['phpversion'] : null;

        $pool = null;
        $ver  = null;
        $src  = null;
        if ($pools !== []) {
            // أكثر من ملف pool لنفس الدومين (بقايا تغيير إصدار) — نفضّل ما يطابق userdatadomains ثم userdata
            $pick = $pools[0];
            $want = $m['php'] ?? $udVer;
            foreach ($pools as $pc) {
                if ($pc['version'] === $want) {
                    $pick = $pc;
                }
            }
            if (count($pools) > 1) {
                $this->note(Lang::t('{0}: أكثر من ملف pool ({1}) — اعتُمد {2}', $domain, implode(', ', array_column($pools, 'version')), $pick['version']));
            }
            $ver  = $pick['version'];
            $src  = 'pool';
            $pool = $this->poolInfo($domain, $user, $pick['path'], $poolDefs);
            if ($udVer !== null && $udVer !== $ver) {
                $this->note(Lang::t('{0}: userdata يقول {1} لكن ملف الـ pool تحت {2}', $domain, $udVer, $ver));
            }
        } elseif (($m['php'] ?? null) !== null) {
            $ver = $m['php'];
            $src = 'userdatadomains';
        } elseif ($udVer !== null) {
            $ver = $udVer;
            $src = 'userdata';
        } elseif ($default !== null) {
            $ver = $default;
            $src = 'default';
        }

        [$isWp, $wpRoot] = $this->detectWordpress($m['docroot']);
        $cgi = $pool === null ? $this->cgiFallback($m['docroot']) : null;
        if ($cgi !== null) {
            // cPanel يسمّي vhost الدومين الإضافي باسم الـ subdomain المقابل له
            $cgi['vhost'] = $m['type'] === 'addon' && $m['parent'] !== '' ? $m['parent'] : $domain;
        }

        // PHP-FPM مُعطَّل لهذا الدومين: ملف مجموعة محفوظ باسم .conf.save ولا مجموعة حيّة.
        // نميّزها صراحةً عن «لا مجموعة إطلاقاً» — الحالتان تبدوان أصفاراً وسببهما مختلف تماماً.
        $fpmSaved = $pool === null && $savedPools !== [];
        if ($fpmSaved) {
            $savedVer = (string) $savedPools[0]['version'];
            if ($ver === null) {
                $ver = $savedVer;
                $src = 'pool_saved';
            }
            $this->note("{$domain}: " . Lang::t(self::FPM_SAVED_MSG) . " — {$savedPools[0]['path']}");
        }

        return [
            'domain'             => $domain,
            'user'               => $user,
            'type'               => $m['type'],
            'docroot'            => $m['docroot'],
            'aliases'            => $aliases,
            'fpm'                => $pool !== null,
            'php_version'        => $ver,
            'php_label'          => $ver !== null ? self::versionLabel($ver) : null,
            'php_version_source' => $src,
            'eol'                => $ver !== null && self::isEol($ver),
            'is_wordpress'       => $isWp,
            'wp_root'            => $wpRoot,
            'pool'               => $pool,
            'live'               => null,
            'saturation'         => null,
            'churn'              => null,
            'fpm_status'         => null,
            'fpm_status_reason'  => $pool === null ? ($fpmSaved ? 'PHP-FPM disabled (.conf.save)' : 'no PHP-FPM pool') : null,
            // الحالة الرابعة الصريحة: مُعطَّل عن قصد، لا مفقود
            'fpm_disabled'       => $fpmSaved,
            'fpm_disabled_note'  => $fpmSaved ? Lang::t(self::FPM_SAVED_MSG) : null,
            'cgi'                => $cgi,
            'fpm_saved_conf'     => $fpmSaved ? (string) $savedPools[0]['path'] : null,
            'slowlog'            => null,
            'requests'           => null,
            'wp'                 => null,
            'score'              => 0.0,
        ];
    }

    public static function versionLabel(string $ver): string
    {
        return preg_match('/^ea-php(\d)(\d{1,2})$/', $ver, $m) ? "{$m[1]}.{$m[2]}" : $ver;
    }

    public static function isEol(string $ver): bool
    {
        $label = self::versionLabel($ver);
        return preg_match('/^\d+\.\d+$/', $label) === 1 && version_compare($label, self::EOL_BEFORE, '<');
    }

    /**
     * @param array<string, mixed>|null $poolDefs
     * @return array<string, mixed>|null
     */
    private function poolInfo(string $domain, string $user, string $confPath, ?array $poolDefs): ?array
    {
        $raw = $this->readSmall($confPath, 131072);
        if ($raw === null) {
            return null;
        }
        $conf     = self::parsePoolConf($raw);
        $override = $this->readYamlFile("/var/cpanel/userdata/{$user}/{$domain}.php-fpm.yaml", 'php-fpm.yaml');
        $name     = $conf['section'] ?? str_replace('.', '_', $domain);
        if ($conf['section'] === null) {
            $this->note(Lang::t('{0}: ملف الـ pool بلا [section] — افتُرض الاسم {1}', $domain, $name));
        }

        $out     = ['name' => $name, 'conf' => $confPath];
        $sources = [];
        $pending = [];
        foreach (self::POOL_KEYS as $key => $directive) {
            $val = $conf['values'][$directive] ?? null;
            if ($key === 'memory_limit' && $val === null) {
                $val = $conf['values']['php_value[memory_limit]'] ?? null;
            }
            if ($val !== null && in_array($key, self::INT_KEYS, true) && ctype_digit($val)) {
                $val = (int) $val;
            }
            $out[$key] = $val;

            $yk = self::yamlKey($directive);
            if ($override !== null && array_key_exists($yk, $override)) {
                $sources[$key] = 'domain';
                $yv = self::yamlValue($override[$yk]);
                if ($yv !== null && $val !== null && (string) $yv !== (string) $val) {
                    $pending[] = $key;
                }
            } elseif ($poolDefs !== null && array_key_exists($yk, $poolDefs)) {
                $sources[$key] = 'system';
            } else {
                $sources[$key] = 'default';
            }
        }
        $out['slowlog_timeout_s'] = self::seconds(is_string($out['request_slowlog_timeout']) ? $out['request_slowlog_timeout'] : null);
        // homedir من chdir في القالب؛ مسار cPanel الافتراضي للسجل البطيء (جدول PHPFPM.pm):
        // '[% homedir %]/logs/[% scrubbed_domain %].php-fpm.slow.log' — present_ifdefault 0 يحذف السطر من
        // ملف الـ pool حين تساوي القيمة الافتراضية، فنستنتجه نحن حين المهلة > 0 ولا سطر slowlog
        $home = $conf['values']['chdir'] ?? "/home/{$user}";
        $home = (is_string($home) && str_starts_with($home, '/') && !str_contains($home, '..')) ? rtrim($home, '/') : "/home/{$user}";
        $out['homedir']         = $home;
        $out['slowlog_default'] = "{$home}/logs/" . str_replace('.', '_', $domain) . '.php-fpm.slow.log';
        $out['sources']           = $sources;
        $out['has_override']      = $override !== null;
        $out['pending_rebuild']   = $pending;
        if ($pending !== []) {
            $this->note(Lang::t('{0}: قيم مخصصة لم تُطبَّق بعد على ملف الـ pool ({1}) — php_fpm_config --rebuild', $domain, implode(', ', $pending)));
        }
        return $out;
    }

    private static function yamlValue(mixed $v): ?string
    {
        if (is_array($v)) {
            return isset($v['value']) && is_string($v['value']) ? $v['value'] : null;
        }
        return is_string($v) ? $v : null;
    }

    /**
     * @param array<string, array<int, array{version: string, path: string}>> $index
     * @param array<int, array<string, mixed>> $domains
     * @return array<string, array<string, mixed>>
     */
    private function buildVersions(array $index, array $domains): array
    {
        $versions = [];
        foreach (@glob($this->p('/opt/cpanel') . '/ea-php*', GLOB_ONLYDIR) ?: [] as $dir) {
            $v = basename($dir);
            if (preg_match('/^ea-php\d{2,3}$/', $v)) {
                $versions[$v] = null;
            }
        }
        ksort($versions, SORT_NATURAL);
        $pools = [];
        foreach ($index as $hits) {
            foreach ($hits as $h) {
                $pools[$h['version']] = ($pools[$h['version']] ?? 0) + 1;
            }
        }
        $out = [];
        foreach (array_keys($versions) as $v) {
            $out[$v] = [
                'version'    => $v,
                'label'      => self::versionLabel($v),
                'eol'        => self::isEol($v),
                'fpm_active' => false,
                'pools'      => $pools[$v] ?? 0,
                'domains'    => count(array_filter($domains, static fn (array $d): bool => $d['php_version'] === $v)),
                'opcache'    => $this->opcacheFor($v),
            ];
        }
        return $out;
    }

    // ── OPcache (الإعداد فقط) ────────────────────────────────────────────────

    /** @return array<string, string> key → value (آخر قيمة تفوز، مثل PHP) */
    public static function parseIni(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';' || $line[0] === '[' || $line[0] === '#') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $k = trim(substr($line, 0, $eq));
            $v = trim(substr($line, $eq + 1));
            if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) {
                $end = strpos($v, $v[0], 1);
                $v   = $end !== false ? substr($v, 1, $end - 1) : substr($v, 1);
            } else {
                $sc = strpos($v, ';');
                if ($sc !== false) {
                    $v = rtrim(substr($v, 0, $sc));
                }
            }
            if ($k === 'zend_extension' || $k === 'extension') {
                $out[$k . ':' . $v] = $v;   // عدة امتدادات — لا تُستبدل
                continue;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function opcacheFor(string $ver): array
    {
        $files = ["/opt/cpanel/{$ver}/root/etc/php.ini"];
        $d     = @glob($this->p("/opt/cpanel/{$ver}/root/etc/php.d") . '/*.ini') ?: [];
        sort($d, SORT_STRING);   // PHP يمسح المجلد أبجدياً
        foreach ($d as $f) {
            $files[] = substr($f, strlen($this->root));
        }

        $vals   = [];
        $from   = [];
        $loaded = false;
        $read   = 0;
        foreach ($files as $f) {
            $raw = $this->readSmall($f, 524288);
            if ($raw === null) {
                continue;
            }
            $read++;
            foreach (self::parseIni($raw) as $k => $v) {
                if (str_starts_with($k, 'zend_extension:') && stripos($v, 'opcache') !== false) {
                    $loaded = true;
                }
                if (str_starts_with($k, 'opcache.')) {
                    $vals[substr($k, 8)] = $v;
                    $from[substr($k, 8)] = basename($f);
                }
            }
        }

        $settings = [];
        $noJit    = version_compare(self::versionLabel($ver), '8.0', '<');
        foreach (self::OPCACHE_DEFAULTS as $k => $def) {
            if ($noJit && str_starts_with($k, 'jit')) {
                $settings[$k] = ['value' => null, 'source' => 'n/a'];   // JIT بدأ في PHP 8.0
                continue;
            }
            $settings[$k] = [
                'value'  => $vals[$k] ?? $def,
                'source' => isset($vals[$k]) ? $from[$k] : 'default',
            ];
        }
        // 10-opcache.ini على السيرفر الحقيقي قد لا يُظهر سطر zend_extension ضمن العينة: إعدادات opcache.* موجودة
        // → التحميل «غير مؤكد» (null) ولا نحكم بأنه معطّل
        $loadedState = $loaded ? true : ($vals !== [] ? null : false);
        $enabled     = $loadedState !== false && self::iniBool((string) $settings['enable']['value']);
        return [
            'config_found'          => $read > 0,
            'loaded'                => $loadedState,
            'enabled'               => $enabled,
            'memory_consumption'    => self::iniInt($settings['memory_consumption']['value']),
            'max_accelerated_files' => self::iniInt($settings['max_accelerated_files']['value']),
            'interned_strings_buffer' => self::iniInt($settings['interned_strings_buffer']['value']),
            'settings'              => $settings,
            // القياس الحقيقي لا يحدث هنا إطلاقاً: نقرأ ما كتبه OpcacheProbe عند طلب المستخدم فقط
            'measured'              => $this->opcacheDir === null
                ? null
                : OpcacheProbe::readCache($this->opcacheDir, $ver, $this->now),
            'hit_rate'              => null,
            'hit_rate_note'         => Lang::t('لم يُقَس بعد — OPcache الخاص بـ FPM لا يظهر من CLI'),
        ];
    }

    private static function iniBool(string $v): bool
    {
        return in_array(strtolower(trim($v)), ['1', 'on', 'yes', 'true'], true);
    }

    private static function iniInt(string $v): ?int
    {
        return preg_match('/^\s*(\d+)/', $v, $m) ? (int) $m[1] : null;
    }

    // ── سجل أخطاء FPM: تشبّع max_children + churn (مسح كامل للنافذة) ─────────

    private const SIGNALS = [6 => 'SIGABRT', 7 => 'SIGBUS', 9 => 'SIGKILL', 11 => 'SIGSEGV', 15 => 'SIGTERM'];

    /** @return array{pools: array<string, array<string, mixed>>, reloads_d1: int, first: ?int, lines: int} */
    public static function newScanAcc(): array
    {
        return ['pools' => [], 'reloads_d1' => 0, 'last_reload' => null, 'first' => null, 'lines' => 0];
    }

    /** @return array<string, mixed> */
    private static function newPoolAcc(): array
    {
        return ['max' => [], 'busy' => [], 'exits_h1' => 0, 'exits_d1' => 0, 'exit_min' => [], 'life' => [], 'nonzero_d1' => 0,
                'signals_d1' => [], 'signals_d7' => 0, 'timeouts_d1' => 0];
    }

    public static function sigName(int $n): string
    {
        return self::SIGNALS[$n] ?? "SIG{$n}";
    }

    /**
     * يمسح سجل أخطاء FPM سطراً بسطر من الموضع الحالي حتى النهاية (ذاكرة ثابتة مهما كبر الملف).
     * التكلفة: strpos على "[pool " قبل أي تحليل، والطابع الزمني من substr + كاش لكل ساعة
     * (createFromFormat مرة واحدة لكل ساعة، لا لكل سطر). preg_match فقط لأسطر الإشارات النادرة.
     *
     * الأسطر المعروفة (الصيغة الحقيقية من ea-php83 على cPanel 11.138):
     *   [26-Sep-2026 07:18:20] NOTICE: [pool example_com] child 289150 exited with code 0 after 26.526113 seconds from start
     *   [..] NOTICE: [pool x] child 289365 started · NOTICE: Reloading in progress ... · NOTICE: fpm is running, pid N
     *   [..] WARNING: [pool x] server reached pm.max_children setting (5), consider raising it
     *   [..] WARNING: [pool x] seems busy (you may need to increase pm.start_servers, …)
     *   [..] WARNING: [pool x] child N exited on signal 11 (SIGSEGV - core dumped) after 3.2 seconds from start
     *   [..] WARNING: [pool x] child N, script '/p' (request: "GET /") execution timed out (30.1 sec), terminating
     *
     * @param resource $fh
     * @param array{pools: array<string, array<string, mixed>>, reloads_d1: int, first: ?int, lines: int} $acc
     */
    public static function scanFpmLog($fh, DateTimeZone $tz, ?int $now, array &$acc): void
    {
        $d7    = $now === null ? PHP_INT_MIN : $now - 604800;
        $d1    = $now === null ? PHP_INT_MIN : $now - 86400;
        $h1    = $now === null ? PHP_INT_MIN : $now - 3600;
        $hours = [];
        $first = null;
        $lines = 0;
        $cur   = null;   // آخر pool (الأسطر المتتالية غالباً لنفس الـ pool) — مرجع واحد بدل مرجع لكل سطر
        $curN  = 0;
        $P     = null;
        while (($line = fgets($fh)) !== false) {
            $lines++;
            // "child N started" = نصف السجل تقريباً ولا معنى له هنا — يُتخطّى قبل أي تحليل
            // (بعد أول سطر مؤرَّخ فقط، ليبقى أقدم طابع زمني صحيحاً)
            if ($first !== null && str_ends_with($line, " started\n")) {
                continue;
            }
            // [26-Sep-2026 07:18:20] أو [26-Sep-2026 07:18:20.123456] — عرض ثابت (%d-%b-%Y %H:%M:%S)
            if (!isset($line[22]) || $line[0] !== '[' || $line[3] !== '-' || $line[7] !== '-' || $line[12] !== ' '
                || $line[15] !== ':' || $line[18] !== ':') {
                continue;
            }
            $hk = substr($line, 1, 14);
            if (!isset($hours[$hk])) {
                $dt         = DateTimeImmutable::createFromFormat('!d-M-Y H', $hk, $tz);
                $hours[$hk] = $dt === false ? false : $dt->getTimestamp();
            }
            if ($hours[$hk] === false) {
                continue;
            }
            $ts = $hours[$hk] + (int) substr($line, 16, 2) * 60 + (int) substr($line, 19, 2);
            $first ??= $ts;

            $pp = strpos($line, '[pool ', 21);
            if ($pp === false) {
                $isReload = strpos($line, 'Reloading in progress', 21) !== false;
                if ($isReload && $ts > $d1) {
                    $acc['reloads_d1']++;
                }
                // بداية/إعادة تحميل الـ master: حدّ نافذة churn من السجل (الإعداد الجديد يبدأ هنا)
                if ($isReload || strpos($line, 'fpm is running, pid', 21) !== false) {
                    $acc['last_reload'] = $acc['last_reload'] === null ? $ts : max($acc['last_reload'], $ts);
                }
                continue;
            }
            if ($ts <= $d7) {
                continue;
            }
            $pe = strpos($line, '] ', $pp + 6);
            if ($pe === false) {
                continue;
            }
            $o  = $pe + 2;          // بداية الرسالة بعد "[pool x] "
            $c0 = $line[$o] ?? '';
            if ($c0 !== 'c' && $c0 !== 's') {
                continue;
            }
            if ($cur === null || $pe - $pp - 6 !== $curN || substr_compare($line, $cur, $pp + 6, $curN) !== 0) {
                $cur  = substr($line, $pp + 6, $pe - $pp - 6);
                $curN = strlen($cur);
                if (!isset($acc['pools'][$cur])) {
                    $acc['pools'][$cur] = self::newPoolAcc();
                }
                unset($P);
                $P = &$acc['pools'][$cur];
            }

            if ($c0 === 's') {
                if (strncmp(substr($line, $o, 14), 'server reached', 14) === 0) {
                    if (strpos($line, 'max_children', $o) !== false) {
                        $P['max'][] = $ts;
                    }
                } elseif (strncmp(substr($line, $o, 10), 'seems busy', 10) === 0) {
                    $P['busy'][] = $ts;
                }
                continue;
            }
            // "child N exited with code C after S seconds from start" / "… exited on signal N (SIGx) after S …"
            $x = strpos($line, ' exited ', $o);
            if ($x !== false) {
                $isSig = ($line[$x + 8] ?? '') === 'o';
                if ($isSig) {
                    $P['signals_d7']++;
                }
                if ($ts > $d1) {
                    $P['exits_d1']++;
                    $bm = intdiv($ts, 60);
                    $P['exit_min'][$bm] = ($P['exit_min'][$bm] ?? 0) + 1;
                    if ($ts > $h1) {
                        $P['exits_h1']++;
                    }
                    if ($isSig) {
                        $tail = substr($line, $x + 18, 40);   // بعد " exited on signal "
                        $name = preg_match('/^(\d+)\s*\((SIG[A-Z0-9]+)/', $tail, $mm) ? $mm[2] : self::sigName((int) $tail);
                        $P['signals_d1'][$name] = ($P['signals_d1'][$name] ?? 0) + 1;
                    } elseif ($line[$x + 18] !== '0' || $line[$x + 19] !== ' ') {   // " exited with code " = 18
                        $P['nonzero_d1']++;
                    }
                    $af = strpos($line, ' after ', $x + 18);
                    if ($af !== false) {
                        $P['life'][] = (float) substr($line, $af + 7, 16);
                    }
                }
            } elseif ($ts > $d1 && strpos($line, 'execution timed out', $o) !== false) {
                $P['timeouts_d1']++;
            }
        }
        unset($P);
        $acc['lines'] += $lines;
        if ($first !== null) {
            $acc['first'] = $acc['first'] === null ? $first : min($acc['first'], $first);
        }
    }

    /**
     * واجهة نصية للمسح (للاختبارات): pool → {max[], busy[], …}. now = null → بلا نوافذ زمنية.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function parseFpmErrorLog(string $text, DateTimeZone $tz, ?int $now = null): array
    {
        $fh = fopen('php://memory', 'w+b');
        if ($fh === false) {
            return [];
        }
        fwrite($fh, $text);
        rewind($fh);
        $acc = self::newScanAcc();
        self::scanFpmLog($fh, $tz, $now, $acc);
        fclose($fh);
        return $acc['pools'];
    }

    /**
     * error.log (+ error.log.1 إن لم يكفِ للوصول لـ 7 أيام) — كل ملف حتى MAX_SCAN_BYTES من نهايته.
     *
     * @return array{pools: array<string, array<string, mixed>>, oldest: ?int, truncated: bool, found: bool, size: int, scanned: int, reloads_d1: int}
     */
    private function readFpmErrorLog(string $ver): array
    {
        $acc     = self::newScanAcc();
        $trunc   = false;
        $found   = false;
        $size    = 0;
        $scanned = 0;
        $t0      = microtime(true);
        foreach (['error.log', 'error.log.1'] as $name) {
            $f = $this->p("/opt/cpanel/{$ver}/root/usr/var/log/php-fpm/{$name}");
            if (!@is_file($f) || !@is_readable($f)) {
                continue;
            }
            $fsize = (int) @filesize($f);
            $fh    = @fopen($f, 'rb');
            if ($fh === false) {
                continue;
            }
            $found = true;
            $this->filesRead++;
            if ($name === 'error.log') {
                $size = $fsize;
            }
            $start = max(0, $fsize - $this->maxScanBytes);
            if ($start > 0) {
                fseek($fh, $start);
                fgets($fh);   // السطر الأول مقطوع
                $trunc = true;
            }
            self::scanFpmLog($fh, $this->timezone(), $this->now, $acc);
            $pos = ftell($fh);
            $scanned += max(0, ($pos === false ? $fsize : $pos) - $start);
            fclose($fh);
            if ($start > 0) {
                break;   // اقتُطع: ما قبله (والمدوَّر) أقدم مما قرأناه
            }
            if ($acc['first'] !== null && $acc['first'] <= $this->now - 604800) {
                break;   // الملف الحالي يغطي 7 أيام — لا حاجة للمدوَّر
            }
        }
        $this->scanBytes += $scanned;
        $this->scanMs    += (int) round((microtime(true) - $t0) * 1000);
        if (!$found) {
            $this->note(Lang::t('{0}: لا يوجد سجل أخطاء FPM (…/usr/var/log/php-fpm/error.log)', $ver));
        }
        return ['pools' => $acc['pools'], 'oldest' => $acc['first'], 'truncated' => $trunc, 'found' => $found,
                'size' => $size, 'scanned' => $scanned, 'reloads_d1' => $acc['reloads_d1'], 'last_reload' => $acc['last_reload']];
    }

    // ── صفحة حالة PHP-FPM (pm.status_path عبر FastCGI على socket الـ pool) ──────

    public const FPM_STATUS_MAX_POOLS = 30;
    private const RE_FPM_SOCKET = '~^/opt/cpanel/ea-php\d+/root/usr/var/run/php-fpm/[0-9a-f]{40}\.sock$~';

    /** @param array<int, array<string, mixed>> $domains */
    private function queryFpmStatuses(array &$domains): void
    {
        $asked = 0;
        $t0    = microtime(true);
        foreach ($domains as &$d) {
            if ($d['pool'] === null) {
                continue;
            }
            $d['fpm_status'] = null;
            if (!$this->fpmStatus) {
                $d['fpm_status_reason'] = 'disabled';
                continue;
            }
            if ((int) ($d['live']['procs'] ?? 0) === 0) {
                // ondemand بلا عمليات: طلب الحالة نفسه سيولد عملية — لا نسأل
                $d['fpm_status_reason'] = 'no live processes (not queried: would spawn a child)';
                continue;
            }
            if ($asked >= self::FPM_STATUS_MAX_POOLS) {
                $d['fpm_status_reason'] = 'pool cap reached (' . self::FPM_STATUS_MAX_POOLS . ')';
                continue;
            }
            if ((microtime(true) - $t0) * 1000 > $this->fpmBudgetMs) {
                $d['fpm_status_reason'] = 'time budget exhausted';
                $this->note(Lang::t('تُخطّي سؤال صفحة حالة PHP-FPM لبعض المواقع (تجاوز {0} ms)', $this->fpmBudgetMs));
                continue;
            }
            $listen = (string) ($d['pool']['listen'] ?? '');
            $spath  = (string) ($d['pool']['status_path'] ?? '');
            if ($spath === '' || !preg_match('~^/[A-Za-z0-9_./-]{1,64}$~', $spath)) {
                $d['fpm_status_reason'] = 'pm.status_path not set';
                continue;
            }
            if (!preg_match(self::RE_FPM_SOCKET, $listen)) {
                $d['fpm_status_reason'] = 'listen is not a cPanel FPM socket path';
                continue;
            }
            $sock = $this->fpmSocket !== null ? (string) ($this->fpmSocket)($listen) : $this->p($listen);
            clearstatcache(true, $sock);
            if (!file_exists($sock) || @filetype($sock) !== 'socket') {
                $d['fpm_status_reason'] = 'socket not found';
                continue;
            }
            $asked++;
            $res = FastCgiClient::request($sock, [
                'SCRIPT_NAME'       => $spath,
                'SCRIPT_FILENAME'   => $spath,
                'REQUEST_URI'       => $spath . '?json&full',
                'REQUEST_METHOD'    => 'GET',
                'QUERY_STRING'      => 'json&full',
                'SERVER_PROTOCOL'   => 'HTTP/1.1',
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'SERVER_SOFTWARE'   => 'raad-php-diagnostics',
                'REMOTE_ADDR'       => '127.0.0.1',
            ], 1.0);
            if (!$res['ok']) {
                $d['fpm_status_reason'] = 'fastcgi: ' . $res['error'];
                continue;
            }
            $j = json_decode($res['body'], true);
            if (!is_array($j) || !isset($j['pool'])) {
                $d['fpm_status_reason'] = 'invalid status JSON';
                continue;
            }
            if ((string) $j['pool'] !== (string) $d['pool']['name']) {
                $d['fpm_status_reason'] = 'pool name mismatch';
                continue;
            }
            $st              = self::parseFpmStatus($j, $spath);
            $d['fpm_status'] = $st;
            $d['fpm_status_reason'] = null;
            // «مشغولة» الحقيقية = active processes (ناقص عملية طلب الحالة نفسه)
            $d['live']['busy']        = $st['active'];
            $d['live']['busy_source'] = 'fpm_status';
        }
        unset($d);
    }

    /**
     * يلخّص JSON صفحة حالة FPM (?json&full). العملية التي تخدم طلب الحالة نفسه تُستبعد من الأرقام.
     * request uri يُقصّ عند '?' (قد يحمل رموزاً سرية).
     *
     * @param array<string, mixed> $j
     * @return array<string, mixed>
     */
    public static function parseFpmStatus(array $j, string $statusPath = '/status'): array
    {
        $int   = static fn (string $k): int => (int) ($j[$k] ?? 0);
        $procs = is_array($j['processes'] ?? null) ? $j['processes'] : [];
        $self  = 0;
        $running = $finished = [];
        foreach ($procs as $p) {
            if (!is_array($p)) {
                continue;
            }
            $uri   = (string) ($p['request uri'] ?? '');
            $path  = ($q = strpos($uri, '?')) !== false ? substr($uri, 0, $q) : $uri;
            $state = (string) ($p['state'] ?? '');
            $isRun = $state !== 'Idle';
            if ($isRun && ($path === $statusPath || str_starts_with($uri, $statusPath . '?'))) {
                $self++;
                continue;
            }
            $row = [
                'state'       => mb_substr($state, 0, 20),
                'uri'         => mb_substr($path, 0, 200),
                'method'      => mb_substr((string) ($p['request method'] ?? ''), 0, 10),
                'script'      => mb_substr((string) ($p['script'] ?? ''), 0, 200),
                'duration_ms' => round((float) ($p['request duration'] ?? 0) / 1000, 1),
                'cpu_pct'     => round((float) ($p['last request cpu'] ?? 0), 2),
                'mem_mb'      => round((float) ($p['last request memory'] ?? 0) / 1048576, 1),
                'requests'    => (int) ($p['requests'] ?? 0),
            ];
            if ($isRun) {
                $running[] = $row;
            } elseif ($row['requests'] > 0) {
                $finished[] = $row;
            }
        }
        $cpu = array_column($finished, 'cpu_pct');
        sort($cpu);
        $n   = count($cpu);
        $byDur = static function (array $rows): array {
            usort($rows, static fn (array $a, array $b): int => $b['duration_ms'] <=> $a['duration_ms']);
            return array_map(static fn (array $r): array => array_diff_key($r, ['requests' => 1]), array_slice($rows, 0, 5));
        };
        return [
            'pool'                 => (string) ($j['pool'] ?? ''),
            'process_manager'      => (string) ($j['process manager'] ?? ''),
            'start_time'           => isset($j['start time']) ? date('c', (int) $j['start time']) : null,
            'start_since'          => $int('start since'),
            'accepted_conn'        => $int('accepted conn'),
            'listen_queue'         => $int('listen queue'),
            'max_listen_queue'     => $int('max listen queue'),
            'listen_queue_len'     => $int('listen queue len'),
            'idle'                 => $int('idle processes'),
            'active'               => max(0, $int('active processes') - max(1, $self)),
            'total'                => $int('total processes'),
            'max_active'           => $int('max active processes'),
            'max_children_reached' => $int('max children reached'),
            'slow_requests'        => $int('slow requests'),
            'per_request'          => [
                'samples'         => $n,
                'avg_cpu_pct'     => $n > 0 ? round(array_sum($cpu) / $n, 1) : null,
                'p95_cpu_pct'     => $n > 0 ? $cpu[(int) max(0, ceil(0.95 * $n) - 1)] : null,
                'avg_mem_mb'      => $n > 0 ? round(array_sum(array_column($finished, 'mem_mb')) / $n, 1) : null,
                'avg_duration_ms' => $n > 0 ? round(array_sum(array_column($finished, 'duration_ms')) / $n, 1) : null,
            ],
            'slowest_current'      => $byDur($running),
            'slowest_recent'       => $byDur($finished),
            'process_ages'         => array_values(array_map(static fn ($p): int => (int) ($p['start since'] ?? 0),
                                          array_filter($procs, static fn ($p): bool => is_array($p) && isset($p['start since'])))),
        ];
    }

    /** أقل من هذا منذ بدء/إعادة تحميل FPM = «قيد الإحماء»: لا حكم على churn */
    public const WARMUP_S = 600;

    /**
     * churn: كم مرة تُقتل العمليات وتولد من جديد (كل ولادة = إقلاع PHP كامل).
     *
     * مصدران:
     *  - السجل: أسطر «child N exited» — لا يرى إلا ولادات ondemand ووفيات max_requests. في dynamic يستدعي
     *    FPM ‏fpm_children_make(…, is_debug=1) وقتل الخاملين بمستوى DEBUG → لا شيء عند log_level=notice.
     *    لذا للـ dynamic/static عدد السجل حدّ أدنى فقط (log_blind).
     *  - الأعمار: n عملية حية وسيط أعمارها A. في الحالة المستقرة عمر العملية L وأعمار الحية موزعة على
     *    [0, L] فوسيطها ≈ L/2 → معدل الولادة ≈ n / L = n × 3600 / (2A) في الساعة.
     *    (يطابق قياس السيرفر الحقيقي: 17 pid مختلفاً خلال 120 ث مع ~5 حية وأعمار 2–39 ث ≈ 360/س.)
     *    لا معنى له إن كان A قريباً من عمر الـ pool نفسه (لم تمت عمليات منذ البدء).
     * نافذة السجل تبدأ من آخر بدء/إعادة تحميل (الإعداد الجديد) — لا تخلط churn قبل التعديل بما بعده.
     *
     * @param array<string, mixed>|null $log
     * @param array<string, mixed> $d
     * @return array<string, mixed>|null
     */
    private function churnFor(?array $log, array $d): ?array
    {
        if ($log === null || !$log['found']) {
            return null;
        }
        $poolName = (string) $d['pool']['name'];
        $P        = $log['pools'][$poolName] ?? self::newPoolAcc();
        $fs       = is_array($d['fpm_status'] ?? null) ? $d['fpm_status'] : null;
        $pm       = (string) ($d['pool']['pm'] ?? 'ondemand');

        // بداية الإعداد الحالي: آخر reload في السجل أو start since في صفحة الحالة (الأحدث)
        $starts = [];
        if (is_int($log['last_reload'] ?? null)) {
            $starts[] = $log['last_reload'];
        }
        if ($fs !== null && (int) ($fs['start_since'] ?? 0) > 0) {
            $starts[] = $this->now - (int) $fs['start_since'];
        }
        $poolStart = $starts !== [] ? max($starts) : null;
        $uptime    = $poolStart !== null ? max(0, $this->now - $poolStart) : null;
        $warming   = $uptime !== null && $uptime < self::WARMUP_S;

        // معدل السجل داخل النافذة (منذ البدء، حتى 24 س، ولا أقدم من أول سطر مقروء)
        $from = $this->now - 86400;
        if ($poolStart !== null) {
            $from = max($from, $poolStart);
        }
        if ($log['oldest'] !== null) {
            $from = max($from, (int) $log['oldest']);
        }
        $winH = max(1 / 60, ($this->now - $from) / 3600);
        $cnt  = $cntH1 = 0;
        $fromMin = intdiv($from, 60);
        $h1Min   = intdiv(max($from, $this->now - 3600), 60);
        foreach ($P['exit_min'] as $m => $c) {
            if ($m >= $fromMin) {
                $cnt += $c;
                if ($m >= $h1Min) {
                    $cntH1 += $c;
                }
            }
        }
        $logRate = $cnt / $winH;
        if ($winH >= 1) {
            $logRate = max($logRate, (float) $cntH1);
        }

        // أعمار العمليات الحية: /proc أولاً، وإلا start since لكل عملية في صفحة الحالة
        $live   = is_array($d['live'] ?? null) ? $d['live'] : [];
        $ages   = ['age_n' => (int) ($live['age_n'] ?? 0), 'age_avg_s' => $live['age_avg_s'] ?? null,
                   'age_median_s' => $live['age_median_s'] ?? null, 'age_min_s' => $live['age_min_s'] ?? null];
        $ageSrc = $ages['age_n'] > 0 ? 'proc' : null;
        if ($ages['age_n'] === 0 && $fs !== null && ($fs['process_ages'] ?? []) !== []) {
            $ages   = self::ageStats(array_map('floatval', $fs['process_ages']));
            $ageSrc = 'fpm_status';
        }
        $agesEst = null;
        if ($ages['age_n'] > 0 && (float) $ages['age_median_s'] > 0) {
            $med = (float) $ages['age_median_s'];
            // العمليات حية منذ بدء الـ pool تقريباً → لا دوران مرئي في الأعمار
            if ($uptime === null || $med < 0.8 * $uptime) {
                $agesEst = round($ages['age_n'] * 3600 / (2 * $med), 1);
            }
        }
        $source = ($logRate > 0 && $agesEst !== null) ? 'both' : ($agesEst !== null ? 'ages' : 'log');
        $blind  = $pm === 'dynamic' || $pm === 'static';

        $life = $P['life'];
        sort($life);
        $n      = count($life);
        $median = null;
        if ($n > 0) {
            $median = $n % 2 ? $life[intdiv($n, 2)] : ($life[$n / 2 - 1] + $life[$n / 2]) / 2;
        }
        $signals = $P['signals_d1'];
        arsort($signals);
        return [
            'respawns_1h'       => $P['exits_h1'],
            'respawns_24h'      => $P['exits_d1'],
            'per_hour'          => round(max($logRate, (float) ($agesEst ?? 0)), 1),
            'log_per_hour'      => round($logRate, 1),
            'estimated_per_hour_from_ages' => $agesEst,
            'source'            => $source,
            'log_blind'         => $blind,
            'log_blind_note'    => $blind
                ? Lang::t('في وضع {0} لا يسجّل PHP-FPM ولادة العمليات ولا قتل الخاملة منها عند مستوى notice (يسجّلها بمستوى debug فقط) — عدد السجل حدّ أدنى، والتقدير من أعمار العمليات الحية.', $pm)
                : null,
            'ages_source'       => $ageSrc,
            'age_n'             => $ages['age_n'],
            'age_avg_s'         => $ages['age_avg_s'],
            'age_median_s'      => $ages['age_median_s'],
            'age_min_s'         => $ages['age_min_s'],
            'pool_uptime_s'     => $uptime,
            'pool_start'        => $poolStart !== null ? date('c', $poolStart) : null,
            'warming_up'        => $warming,
            'avg_life_s'        => $n > 0 ? round(array_sum($life) / $n, 1) : null,
            'median_life_s'     => $median !== null ? round($median, 1) : null,
            'nonzero_exits_24h' => $P['nonzero_d1'],
            'signals_24h'       => $signals,
            'signals_24h_total' => array_sum($signals),
            'segfaults_24h'     => $signals['SIGSEGV'] ?? 0,
            'sigkill_24h'       => $signals['SIGKILL'] ?? 0,
            'signals_7d'        => $P['signals_d7'],
            'timeouts_24h'      => $P['timeouts_d1'],
            'covered_hours'     => round($winH, 1),
        ];
    }

    /**
     * @param array<string, mixed>|null $log
     * @return array<string, mixed>|null
     */
    private function saturationFor(?array $log, string $pool): ?array
    {
        if ($log === null || !$log['found']) {
            return null;
        }
        $ev   = $log['pools'][$pool] ?? ['max' => [], 'busy' => []];
        $d1   = $this->now - 86400;
        $d7   = $this->now - 7 * 86400;
        $last = $ev['max'] !== [] ? max($ev['max']) : null;
        return [
            'd1'      => count(array_filter($ev['max'], static fn (int $t): bool => $t > $d1)),
            'd7'      => count(array_filter($ev['max'], static fn (int $t): bool => $t > $d7)),
            'last'    => $last !== null ? date('c', $last) : null,
            'busy_d1' => count(array_filter($ev['busy'], static fn (int $t): bool => $t > $d1)),
            'busy_d7' => count(array_filter($ev['busy'], static fn (int $t): bool => $t > $d7)),
            // اقتُطع السجل وأقدم سطر مقروء أحدث من 7 أيام → عدّ الأسبوع أقل من الحقيقي
            'partial' => $log['truncated'] && $log['oldest'] !== null && $log['oldest'] > $d7,
        ];
    }

    // ── سجل البطء ───────────────────────────────────────────────────────────

    /**
     * @return array{entries: int, d1: int, d7: int, per_day: array<string, int>, top_scripts: array, top_plugins: array, top_functions: array}
     */
    public static function parseSlowlog(string $text, ?string $pool, DateTimeZone $tz, int $now): array
    {
        $entries = [];
        $cur     = null;
        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line, "\r");
            if (preg_match('/^\[(\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2})(?:\.\d+)?\]\s+\[pool ([^\]]+)\]\s+pid\s+(\d+)/', $line, $m)) {
                if ($cur !== null) {
                    $entries[] = $cur;
                }
                $dt  = DateTimeImmutable::createFromFormat('!d-M-Y H:i:s', $m[1], $tz);
                $cur = ['ts' => $dt !== false ? $dt->getTimestamp() : null, 'pool' => $m[2], 'script' => null, 'frames' => []];
                continue;
            }
            if ($cur === null) {
                continue;
            }
            if (preg_match('/^script_filename\s*=\s*(.+)$/', $line, $m)) {
                $cur['script'] = trim($m[1]);
            } elseif (preg_match('/^\[0x[0-9a-fA-F]+\]\s+(.+?\(\))\s+(.*?)(?::(\d+))?\s*$/', $line, $m)) {
                $cur['frames'][] = ['fn' => $m[1], 'file' => $m[2]];
            }
        }
        if ($cur !== null) {
            $entries[] = $cur;
        }

        $scripts = [];
        $plugins = [];
        $funcs   = [];
        $perDay  = [];
        $n = $d1 = $d7 = 0;
        foreach ($entries as $e) {
            if ($pool !== null && $e['pool'] !== $pool) {
                continue;
            }
            $n++;
            if ($e['ts'] !== null) {
                if ($e['ts'] > $now - 86400) {
                    $d1++;
                }
                if ($e['ts'] > $now - 7 * 86400) {
                    $d7++;
                    $day          = (new DateTimeImmutable('@' . $e['ts']))->setTimezone($tz)->format('Y-m-d');
                    $perDay[$day] = ($perDay[$day] ?? 0) + 1;
                }
            }
            if ($e['script'] !== null) {
                $scripts[$e['script']] = ($scripts[$e['script']] ?? 0) + 1;
            }
            if ($e['frames'] !== []) {
                $fn          = $e['frames'][0]['fn'];
                $funcs[$fn]  = ($funcs[$fn] ?? 0) + 1;
            }
            $seen      = [];
            $innermost = null;
            foreach ($e['frames'] as $fr) {
                $pl = self::pluginOf($fr['file']);
                if ($pl === null) {
                    continue;
                }
                $innermost ??= $pl;
                $seen[$pl] = true;
            }
            foreach (array_keys($seen) as $pl) {
                $plugins[$pl] ??= ['count' => 0, 'innermost' => 0];
                $plugins[$pl]['count']++;
            }
            if ($innermost !== null) {
                $plugins[$innermost]['innermost']++;
            }
        }

        arsort($scripts);
        arsort($funcs);
        uksort($plugins, static fn (string $a, string $b): int =>
            [$plugins[$b]['count'], $plugins[$b]['innermost'], $a] <=> [$plugins[$a]['count'], $plugins[$a]['innermost'], $b]);
        ksort($perDay);

        $topPlugins = [];
        foreach (array_slice($plugins, 0, 10, true) as $key => $v) {
            [$type, $name] = explode(':', $key, 2);
            $topPlugins[] = ['type' => $type, 'name' => $name, 'count' => $v['count'], 'innermost' => $v['innermost']];
        }
        return [
            'entries'       => $n,
            'd1'            => $d1,
            'd7'            => $d7,
            'per_day'       => $perDay,
            'top_scripts'   => self::topList($scripts, 10),
            'top_plugins'   => $topPlugins,
            'top_functions' => self::topList($funcs, 10),
        ];
    }

    /** مسار ملف → "plugin:elementor" / "theme:astra" / "mu-plugin:x" أو null */
    public static function pluginOf(string $file): ?string
    {
        if (!preg_match('~/wp-content/(plugins|themes|mu-plugins)/([^/]+)(/)?~', $file, $m)) {
            return null;
        }
        $type = ['plugins' => 'plugin', 'themes' => 'theme', 'mu-plugins' => 'mu-plugin'][$m[1]];
        $name = $m[2];
        if ($type === 'mu-plugin' && !isset($m[3])) {
            $name = preg_replace('/\.php$/', '', $name) ?? $name;   // ملف مباشر داخل mu-plugins
        }
        return $type . ':' . $name;
    }

    /**
     * @param array<string, int> $counts مرتّبة تنازلياً
     * @return array<int, array{name: string, count: int}>
     */
    private static function topList(array $counts, int $n): array
    {
        $out = [];
        foreach (array_slice($counts, 0, $n, true) as $k => $c) {
            $out[] = ['name' => (string) $k, 'count' => $c];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $pool
     * @param array<string, string|null> $cache مسار → نص (سجل مشترك بين عدة pools يُقرأ مرة واحدة)
     * @return array<string, mixed>
     */
    private function slowlogFor(array $pool, array &$cache): array
    {
        $timeout = $pool['slowlog_timeout_s'];
        $path    = is_string($pool['slowlog']) && $pool['slowlog'] !== '' ? $pool['slowlog'] : null;
        $pathSrc = $path !== null ? 'conf' : null;
        if ($path === null && $timeout !== null && $timeout > 0 && is_string($pool['slowlog_default'] ?? null)) {
            $path    = $pool['slowlog_default'];   // المهلة مفعّلة والمسار = افتراضي cPanel (محذوف من الملف)
            $pathSrc = 'cpanel_default';
        }
        $enabled = $timeout !== null && $timeout > 0 && $path !== null;
        $out     = [
            'enabled'       => $enabled,
            'timeout'       => $timeout,
            'path'          => $path,
            'path_source'   => $pathSrc,
            'readable'      => false,
            'entries'       => 0,
            'd1'            => 0,
            'd7'            => 0,
            'per_day'       => [],
            'top_scripts'   => [],
            'top_plugins'   => [],
            'top_functions' => [],
        ];
        // حتى لو عُطّل الآن نقرأ السجل القديم إن وُجد — بياناته ما زالت مفيدة
        if ($path === null || !str_starts_with($path, '/')) {
            return $out;
        }
        if (!array_key_exists($path, $cache)) {
            $cache[$path] = $this->tail($path);
        }
        $txt = $cache[$path];
        if ($txt === null) {
            return $out;
        }
        $out['readable'] = true;
        return array_merge($out, self::parseSlowlog($txt, (string) $pool['name'], $this->timezone(), $this->now));
    }

    // ── ووردبريس ────────────────────────────────────────────────────────────

    /** @return array{0: bool, 1: ?string} [هو ووردبريس؟, المجلد الذي فيه wp-content] */
    private function detectWordpress(string $docroot): array
    {
        if ($docroot === '' || !str_starts_with($docroot, '/') || str_contains($docroot, '..')) {
            return [false, null];
        }
        $docroot = rtrim($docroot, '/');
        if (@is_file($this->p($docroot . '/wp-config.php'))) {
            return [true, $docroot];
        }
        // wp-config.php مسموح به مستوى أعلى من مجلد ووردبريس
        if (@is_file($this->p($docroot . '/wp-settings.php')) && @is_file($this->p(dirname($docroot) . '/wp-config.php'))) {
            return [true, $docroot];
        }
        return [false, null];
    }

    /**
     * يستخرج ثلاثة تعريفات فقط — لا يُعاد أي شيء آخر من الملف (فيه كلمات مرور قاعدة البيانات).
     *
     * @return array{disable_wp_cron: bool, wp_memory_limit: ?string, wp_cache: bool}
     */
    public static function parseWpConfig(string $src): array
    {
        $src = preg_replace('~/\*.*?\*/~s', '', $src) ?? $src;
        $src = preg_replace('~^\s*(?://|#).*$~m', '', $src) ?? $src;
        $bool = static function (string $name) use ($src): bool {
            return (bool) preg_match(
                '/define\s*\(\s*[\'"]' . $name . '[\'"]\s*,\s*(?:true|1|[\'"](?:true|1)[\'"])\s*\)/i', $src);
        };
        $mem = preg_match('/define\s*\(\s*[\'"]WP_MEMORY_LIMIT[\'"]\s*,\s*[\'"]?(\d{1,6}[KMG]?)[\'"]?\s*\)/i', $src, $m)
            ? strtoupper($m[1]) : null;
        return [
            'disable_wp_cron' => $bool('DISABLE_WP_CRON'),
            'wp_memory_limit' => $mem,
            'wp_cache'        => $bool('WP_CACHE'),
        ];
    }

    /** @return array<string, mixed> */
    private function wpSignals(string $wpRoot): array
    {
        $cfg = $this->readSmall($wpRoot . '/wp-config.php', 262144)
            ?? $this->readSmall(dirname($wpRoot) . '/wp-config.php', 262144);
        $sig = $cfg !== null ? self::parseWpConfig($cfg)
            : ['disable_wp_cron' => null, 'wp_memory_limit' => null, 'wp_cache' => null];

        $oc   = $this->readSmall($wpRoot . '/wp-content/object-cache.php', 16384);
        $kind = null;
        if ($oc !== null) {
            $kind = match (true) {
                (bool) preg_match('/redis/i', $oc)            => 'redis',
                (bool) preg_match('/memcache/i', $oc)         => 'memcached',
                (bool) preg_match('/litespeed/i', $oc)        => 'litespeed',
                (bool) preg_match('/apcu/i', $oc)             => 'apcu',
                (bool) preg_match('/W3 Total Cache/i', $oc)   => 'w3tc',
                default                                       => 'unknown',
            };
        }
        return $sig + ['object_cache' => ['present' => $oc !== null, 'kind' => $kind]];
    }

    // ── مزيج الطلبات من سجلات الوصول ─────────────────────────────────────────

    /** UA فارغ أو «-» */
    public const UA_UNKNOWN = 'بلا معرّف';
    /** أدوات سطر أوامر/مكتبات HTTP (ليست متصفحاً ولا زاحفاً معروفاً) */
    public const UA_TOOL    = 'أدوات/سكربتات';

    /**
     * الزواحف المعروفة: token بحروف صغيرة => [الاسم المعروض, النوع].
     * النوع: ai (نماذج لغوية — لا تجلب زواراً) · search · seo · social · scanner.
     * المطابقة على حدّ بداية token وبلا حساسية لحالة الأحرف؛ الأطول أولاً
     * (applebot-extended قبل applebot). بلا حدّ نهاية: CensysInspect/1.1 يجب أن يُطابق censys.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const BOT_MAP = [
        // ai — زواحف نماذج لغوية
        'gptbot'              => ['GPTBot', 'ai'],
        'claudebot'           => ['ClaudeBot', 'ai'],
        'claude-web'          => ['Claude-Web', 'ai'],
        'anthropic-ai'        => ['anthropic-ai', 'ai'],
        'meta-externalagent'  => ['meta-externalagent', 'ai'],
        'meta-webindexer'     => ['meta-webindexer', 'ai'],
        'google-extended'     => ['Google-Extended', 'ai'],
        'bytespider'          => ['Bytespider', 'ai'],
        'ccbot'               => ['CCBot', 'ai'],
        'perplexitybot'       => ['PerplexityBot', 'ai'],
        'amazonbot'           => ['Amazonbot', 'ai'],
        'applebot-extended'   => ['Applebot-Extended', 'ai'],
        'diffbot'             => ['Diffbot', 'ai'],
        'imagesiftbot'        => ['ImagesiftBot', 'ai'],
        'timpibot'            => ['timpibot', 'ai'],
        'awario'              => ['Awario', 'ai'],
        // search — محركات بحث
        'googlebot'           => ['Googlebot', 'search'],
        'bingbot'             => ['bingbot', 'search'],
        'baiduspider'         => ['Baiduspider', 'search'],
        'yandexbot'           => ['YandexBot', 'search'],
        'duckduckbot'         => ['DuckDuckBot', 'search'],
        'petalbot'            => ['PetalBot', 'search'],
        'applebot'            => ['Applebot', 'search'],
        'sogou'               => ['Sogou', 'search'],
        'seekportbot'         => ['SeekportBot', 'search'],
        'seekport'            => ['SeekportBot', 'search'],
        'mojeekbot'           => ['MojeekBot', 'search'],
        'qwantbot'            => ['Qwantbot', 'search'],
        'bravebot'            => ['Bravebot', 'search'],
        'nutch'               => ['Nutch', 'search'],
        'yeti'                => ['Yeti', 'search'],
        // seo — أدوات تحليل روابط/كلمات
        'semrushbot'          => ['SemrushBot', 'seo'],
        'ahrefsbot'           => ['AhrefsBot', 'seo'],
        'mj12bot'             => ['MJ12bot', 'seo'],
        'dotbot'              => ['DotBot', 'seo'],
        'blexbot'             => ['BLEXBot', 'seo'],
        'dataforseobot'       => ['DataForSeoBot', 'seo'],
        'serpstatbot'         => ['serpstatbot', 'seo'],
        'zoominfobot'         => ['ZoominfoBot', 'seo'],
        'dataprovider'        => ['Dataprovider', 'seo'],
        // social — معاينة الروابط في الشبكات
        'facebookexternalhit' => ['facebookexternalhit', 'social'],
        'twitterbot'          => ['Twitterbot', 'social'],
        'linkedinbot'         => ['LinkedInBot', 'social'],
        'discordbot'          => ['Discordbot', 'social'],
        'telegrambot'         => ['TelegramBot', 'social'],
        'whatsapp'            => ['WhatsApp', 'social'],
        'pinterestbot'        => ['Pinterestbot', 'social'],
        // scanner — فحص الشبكة/الثغرات
        'censys'              => ['Censys', 'scanner'],
        'expanse'             => ['Expanse', 'scanner'],
        'internetmeasurement' => ['InternetMeasurement', 'scanner'],
        'masscan'             => ['masscan', 'scanner'],
        'zgrab'               => ['zgrab', 'scanner'],
        'nmap'                => ['Nmap', 'scanner'],
    ];

    /**
     * tokens تنتهي بـ bot لكنها ليست زواحف (متصفحات/منتجات). موثّقة صراحةً:
     * أي token آخر ينتهي بـ bot|crawler|spider|slurp|scraper|fetcher|archiver يُعدّ زاحفاً.
     */
    private const NOT_BOT = ['cabot', 'abbot', 'hubbot'];

    /** token عام لزاحف غير معروف بالاسم */
    private const RE_BOT_TOKEN = '/(?<![a-z0-9])([a-z0-9][a-z0-9._+-]*(?:bot|crawler|spider|slurp|scraper|fetcher|archiver))(?![a-z0-9])/i';

    /** أدوات/مكتبات HTTP — حدّ بداية فقط (GuzzleHttp، PostmanRuntime)، وjava لا تُطابق javascript */
    private const RE_TOOL = '/(?<![a-z0-9])(curl|wget|python-requests|python-urllib|go-http-client|axios|scrapy|okhttp|java(?!script)|libwww-perl|headlesschrome|puppeteer|playwright|phantomjs|node-fetch|http_request2|guzzle|postman)/i';

    /**
     * امتدادات الملفات الثابتة التي يقدّمها Nginx في إعداد «الملفات الثابتة» — نفس القائمة
     * حرفياً في modules/webserver_composer/nginx_sync.php::static_locations(). طلب بهذا الامتداد
     * رُدّ عليه 301/404 = ملف غير موجود على القرص، وهو ما يمنعه الخيار strict من الوصول إلى PHP.
     */
    private const RE_STATIC_EXT = '/\.(?:css|js|mjs|jpe?g|png|gif|webp|avif|ico|svg|svgz|woff2?|ttf|otf|eot|mp4|webm|mp3|pdf)$/';

    /** @var array<string, string|null> ذاكرة UA → اسم (سجلات الوصول تعيد نفس الـ UA آلاف المرات) */
    private static array $uaCache = [];

    /** تعبير واحد لكل الزواحف المعروفة (الأطول أولاً) */
    private static function botRe(): string
    {
        static $re = null;
        if ($re === null) {
            $toks = array_keys(self::BOT_MAP);
            usort($toks, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $re = '/(?<![a-z0-9])(' . implode('|', array_map('preg_quote', $toks)) . ')/i';
        }
        return $re;
    }

    /**
     * تصنيف User-Agent:
     *   null            → متصفح بشري (لا يُسمّى — العنوان في الواجهة «أكثر الزواحف»)
     *   UA_UNKNOWN      → UA فارغ أو «-»
     *   UA_TOOL         → curl/wget/python-requests… (أداة لا زاحف معروف)
     *   غير ذلك        → اسم الزاحف المعروف (أو token الزاحف كما ورد)
     */
    public static function botName(string $ua): ?string
    {
        $ua = trim($ua);
        if ($ua === '' || $ua === '-') {
            return self::UA_UNKNOWN;
        }
        if (array_key_exists($ua, self::$uaCache)) {
            return self::$uaCache[$ua];
        }
        $name = self::classifyUa($ua);
        if (count(self::$uaCache) < 5000) {
            self::$uaCache[$ua] = $name;
        }
        return $name;
    }

    private static function classifyUa(string $ua): ?string
    {
        if (preg_match(self::botRe(), $ua, $m)) {
            return self::BOT_MAP[strtolower($m[1])][0];
        }
        if (preg_match(self::RE_BOT_TOKEN, $ua, $m) && !in_array(strtolower($m[1]), self::NOT_BOT, true)) {
            return substr($m[1], 0, 60);
        }
        if (preg_match(self::RE_TOOL, $ua)) {
            return self::UA_TOOL;
        }
        return null;
    }

    /** نوع الزاحف من اسمه: ai|search|seo|social|scanner|tool|unknown|other */
    public static function botKind(?string $name): string
    {
        if ($name === null) {
            return 'browser';
        }
        if ($name === self::UA_TOOL) {
            return 'tool';
        }
        if ($name === self::UA_UNKNOWN) {
            return 'unknown';
        }
        static $byName = null;
        if ($byName === null) {
            $byName = [];
            foreach (self::BOT_MAP as [$n, $k]) {
                $byName[strtolower($n)] = $k;
            }
        }
        return $byName[strtolower($name)] ?? 'other';
    }

    /**
     * سطر combined log: IP - - [date] "METHOD /path HTTP/x" status bytes "ref" "UA"
     *
     * @param string[] $lines
     * @return array<string, mixed>
     */
    public static function analyzeAccessLog(array $lines): array
    {
        $c     = ['total' => 0, 'dynamic' => 0, 'static_missing' => 0, 'wp_cron' => 0, 'admin_ajax' => 0, 'xmlrpc' => 0, 'wp_login' => 0, 'wp_json' => 0];
        $bots  = [];
        $kinds = [];
        $botT  = 0;
        $brwT  = 0;
        $unkT  = 0;
        foreach ($lines as $line) {
            $q1 = strpos($line, '"');
            if ($q1 === false) {
                continue;
            }
            $q2 = strpos($line, '"', $q1 + 1);
            if ($q2 === false) {
                continue;
            }
            $req   = explode(' ', substr($line, $q1 + 1, $q2 - $q1 - 1));
            $path  = strtolower($req[1] ?? '');
            $c['total']++;

            $bare = ($qp = strpos($path, '?')) !== false ? substr($path, 0, $qp) : $path;
            if (!preg_match('/\.(?:css|js|mjs|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|otf|eot|map|mp4|webm|mp3|pdf|zip|gz|txt)$/', $bare)) {
                $c['dynamic']++;
            }
            // ملف ثابت رُدّ عليه 301/404: غير موجود على القرص، ومع ذلك أقلع PHP كاملاً ليردّ
            $sp = $q2 + 1;
            while (($line[$sp] ?? '') === ' ') {
                $sp++;
            }
            $status = (int) substr($line, $sp, 3);
            if (($status === 301 || $status === 404) && preg_match(self::RE_STATIC_EXT, $bare)) {
                $c['static_missing']++;
            }
            if (str_contains($bare, 'wp-cron.php')) {
                $c['wp_cron']++;
            } elseif (str_contains($bare, 'admin-ajax.php')) {
                $c['admin_ajax']++;
            } elseif (str_contains($bare, 'xmlrpc.php')) {
                $c['xmlrpc']++;
            } elseif (str_contains($bare, 'wp-login.php')) {
                $c['wp_login']++;
            } elseif (str_contains($bare, '/wp-json/') || str_contains($path, 'rest_route=')) {
                $c['wp_json']++;
            }

            // UA = آخر نص بين علامتي تنصيص
            $e    = strrpos($line, '"');
            $s    = $e !== false && $e > $q2 ? strrpos(substr($line, 0, $e), '"') : false;
            $name = $s !== false && $s > $q2 ? self::botName(substr($line, $s + 1, $e - $s - 1)) : self::UA_UNKNOWN;
            if ($name === null) {
                $brwT++;
            } elseif ($name === self::UA_UNKNOWN) {
                $unkT++;
            } else {
                $bots[$name] = ($bots[$name] ?? 0) + 1;
                $botT++;
                $k         = self::botKind($name);
                $kinds[$k] = ($kinds[$k] ?? 0) + 1;
            }
        }
        arsort($bots);
        arsort($kinds);
        $top = [];
        foreach (self::topList($bots, 10) as $b) {
            $top[] = $b + ['kind' => self::botKind($b['name'])];
        }
        return $c + [
            'bots'             => array_slice($bots, 0, 25, true),
            'bot_total'        => $botT,
            'browser_total'    => $brwT,
            'unknown_ua_total' => $unkT,
            'bot_pct'          => $c['total'] > 0 ? round($botT / $c['total'] * 100, 1) : 0.0,
            'static_missing_pct' => $c['total'] > 0 ? round($c['static_missing'] / $c['total'] * 100, 1) : 0.0,
            'bot_kinds'        => $kinds,
            'top_bots'         => $top,
        ];
    }

    /** طابع زمني من سطر combined log ([26/Sep/2026:10:15:02 +0300]) */
    public static function logTs(string $line): ?int
    {
        if (preg_match('/\[(\d{2}\/[A-Za-z]{3}\/\d{4}:\d{2}:\d{2}:\d{2} [+-]\d{4})\]/', $line, $m)) {
            $dt = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $m[1]);
            return $dt !== false ? $dt->getTimestamp() : null;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $d
     * @return array<string, mixed>|null
     */
    private function requestsFor(array $d): ?array
    {
        $names = array_merge([$d['domain']], $d['aliases']);
        $files = [];
        $seen  = [];
        foreach ($names as $n) {
            foreach (self::DOMLOG_DIRS as $dir) {
                foreach (["{$dir}/{$n}-ssl_log", "{$dir}/{$n}", "{$dir}/{$d['user']}/{$n}-ssl_log", "{$dir}/{$d['user']}/{$n}"] as $f) {
                    $real = @realpath($this->p($f));
                    if ($real === false || isset($seen[$real]) || !@is_file($real)) {
                        continue;
                    }
                    $seen[$real] = true;
                    $files[]     = $f;
                }
            }
        }
        if ($files === []) {
            $this->note(Lang::t('{0}: لم يُعثر على سجل وصول (domlogs)', $d['domain']));
            return null;
        }

        $lines  = [];
        $budget = self::MAX_DOMLOG_LINES;
        $used   = [];
        $from   = null;
        $to     = null;
        foreach (array_slice($files, 0, 4) as $f) {
            if ($budget <= 0) {
                break;
            }
            $txt = $this->tail($f);
            if ($txt === null || $txt === '') {
                continue;
            }
            $ls = explode("\n", rtrim($txt, "\n"));
            if (count($ls) > $budget) {
                $ls = array_slice($ls, -$budget);
            }
            $budget -= count($ls);
            $lines   = array_merge($lines, $ls);
            $used[]  = $f;
            // نافذة التحليل: من أقدم أول سطر إلى أحدث آخر سطر (كل ملف مرتّب زمنياً بذاته)
            $a = self::logTs($ls[0]);
            $b = self::logTs($ls[count($ls) - 1]);
            if ($a !== null) {
                $from = $from === null ? $a : min($from, $a);
            }
            if ($b !== null) {
                $to = $to === null ? $b : max($to, $b);
            }
        }
        $res          = self::analyzeAccessLog($lines);
        $res['files'] = $used;
        $res['lines'] = count($lines);
        $res['from']  = $from !== null ? date('c', $from) : null;
        $res['to']    = $to !== null ? date('c', $to) : null;
        $res['hours'] = ($from !== null && $to !== null) ? round(max(0, $to - $from) / 3600, 2) : null;
        // معدّلات/ساعة: كل القواعد تبني عليها لأن النافذة تتغيّر (20k سطر = ساعات على موقع هادئ ودقائق على مزدحم)
        $h = $res['hours'];
        if (is_float($h) && $h >= 0.05) {
            foreach ($res['top_bots'] as $i => $b) {
                $res['top_bots'][$i]['per_hour'] = (int) round($b['count'] / $h);
            }
            $res['bot_per_hour']   = (int) round($res['bot_total'] / $h);
            $res['total_per_hour'] = (int) round($res['total'] / $h);
            $res['static_missing_per_hour'] = (int) round($res['static_missing'] / $h);
        } else {
            $res['bot_per_hour']   = null;
            $res['total_per_hour'] = null;
            $res['static_missing_per_hour'] = null;
        }
        return $res;
    }
}
