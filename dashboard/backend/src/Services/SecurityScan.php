<?php

declare(strict_types=1);

namespace Raad\Services;

use Throwable;

/**
 * SecurityScan — «فحص الأمان»: هل أحد مواقع هذا السيرفر مخترق أو مكشوف؟ (قراءة فقط)
 *
 * الفحص مبني على ما ثبُت فعلاً في فحص سيرفر حقيقي (تقرير 8-10-2026):
 *   1) سلامة نواة ووردبريس — مقارنة MD5 كل ملف غير wp-content ببصمات api.wordpress.org.
 *      هذا هو الفحص الحاسم: الأبواب الخلفية تُزرع في ملفات النواة لأنها لا تُراجَع،
 *      وصفر اختلاف في آلاف الملفات دليل قاطع أنها لم تُمسّ.
 *   2) ملفات بمالك خاطئ — إضافة ثبَّتها WP Toolkit بصلاحية root لا يستطيع ووردبريس
 *      (الذي يعمل بمستخدم الموقع) حذفها ولا تحديثها. إضافة لا تُحدَّث = ثغرة مستقبلية.
 *   3) ملفات PHP في uploads، وملفات PHP دخيلة في جذر الموقع (هكذا وُجد fix_cats.php:
 *      سكربت صيانة يُحمِّل wp-load.php ويكتب في القاعدة بلا current_user_can ولا nonce).
 *   4) جرد الإضافات والقوالب + تمييز غير المستخدم صراحةً (قالب معطَّل ≠ آمن: ثغرات LFI
 *      تُستغل بطلب ملف القالب مباشرة بلا تفعيله) + ثغرات WP Toolkit المرصودة إن وُجد سجله.
 *   5) مجلدات إضافات مكسورة/خفية — بلا ترويسة Plugin Name فلا يعرضها ووردبريس، وأسماء
 *      ملفات فيها شرطة عكسية حرفية (ZIP أُنشئ على ويندوز وفُكّ على لينكس).
 *   6) ملفات مكشوفة — طلب HTTP فعلي لمسارات شائعة (.env، wp-config.php.bak، .git/config…).
 *   7) وضع التحصين — أي بنود «الحماية الأساسية» سارية لكل موقع وعلى مستوى السيرفر.
 *
 * ما لا يفعله هذا الفحص — ويجب أن تقوله الواجهة بصراحة:
 *   - لا يضمن كشف باب خلفي مكتوب داخل كود إضافة أو قالب (لا بصمات رسمية لها).
 *   - لا ينظّف موقعاً مخترقاً ولا يحذف شيئاً — قراءة فقط.
 *   - لا يغني عن تحديث الإضافات: معظم الاختراقات تدخل من إضافة معروفة الثغرة، لا من
 *     استغلال جديد.
 *   - لا يملك تغذية ثغرات خاصة: إن لم يكن WP Toolkit مثبتاً فلا مصدر لبيانات الثغرات،
 *     ونقول ذلك بدل اختلاق قائمة.
 *
 * هذا الفحص **لا يُجري إطلاقاً** فحص التمويه (CloakingScan): ذاك يحتاج طلبات HTTP متعددة
 * الهويات لكل عنوان وهو أبطأ بكثير، ويُطلب صراحةً أو يُجدوَل — لا يُشغَّل داخل تحميل صفحة.
 *
 * كل المسارات تمرّ عبر بادئة root قابلة للحقن، وكل منفّذ خارجي (HTTP، ملكية الملفات،
 * استعلام SQL) قابل للحقن. أي فشل → null + ملاحظة عربية في notes، بلا استثناءات أبداً.
 * النتيجة الكاملة تُخزَّن في <installDir>/data/security_scan.json (0600).
 */
final class SecurityScan
{
    /** عمر الكاش: الفحص ثقيل (قراءة آلاف الملفات) — لا يُعاد في كل تحميل صفحة */
    public const CACHE_TTL = 900;

    /** أقصى عدد ملفات يُمشى عليها في موقع واحد */
    public const MAX_FILES_PER_SITE = 60000;
    /** أقصى عدد مواقع تُفحص في جلسة واحدة */
    public const MAX_SITES = 60;
    /** مهلة ناعمة كلية (ms): بعدها تُتخطّى المواقع الباقية مع ملاحظة */
    public const BUDGET_MS = 90000;
    /** أقصى مسارات مذكورة لكل نتيجة (الواجهة لا تحتاج أكثر) */
    public const MAX_PATHS = 25;
    /** أقصى ما يُقرأ من ترويسة ملف إضافة/قالب (بايت) */
    public const HEADER_BYTES = 8192;
    /** أقصى ملفات PHP تُقرأ ترويستها في مجلد إضافة واحد */
    public const PLUGIN_HEADER_FILES = 30;
    /** أقصى حجم ملف تُحسب بصمته (بايت) — ملفات النواة كلها أصغر بكثير */
    public const MAX_HASH_BYTES = 8388608;
    /** مهلة كل طلب HTTP (ثانية) */
    public const HTTP_TIMEOUT = 8;
    /** أقصى ما يُقرأ من سجلات WP Toolkit (بايت) */
    public const WPTK_MAX_BYTES = 8388608;
    /** أقصى حجم لملف index.php يُعدّ «حارس مجلد» (بايت) — أكبر من ذلك ليس حارساً */
    public const GUARD_MAX_BYTES = 1024;

    public const CHECKSUM_URL = 'https://api.wordpress.org/core/checksums/1.0/?version=%s&locale=en_US';

    /** سجلات WP Toolkit — مصدر بيانات الثغرات الوحيد الذي نقرؤه (لا نختلق تغذية) */
    public const WPTK_LOG_DIR = '/var/log/wp-toolkit';

    /**
     * مسارات تُطلب فعلاً عبر HTTP: أي 200 عليها = ملف مكشوف للعالم.
     * القائمة من فحص حقيقي — كلها إما تسرّب إعدادات أو أداة إدارة قاعدة بيانات.
     */
    public const EXPOSED_PATHS = [
        '/wp-config.php.bak', '/wp-config.php.save', '/wp-config.php~', '/wp-config.php.old',
        '/wp-config.php.txt', '/.env', '/.git/config', '/.svn/entries',
        '/debug.log', '/wp-content/debug.log', '/error_log',
        '/adminer.php', '/phpinfo.php', '/info.php', '/phpmyadmin/index.php',
        '/backup.sql', '/database.sql', '/dump.sql', '/.user.ini',
    ];

    /**
     * ملفات PHP الرسمية في جذر ووردبريس — تُستخدم فقط عند غياب بصمات النسخة.
     * المصدر الموثوق هو قائمة ملفات checksums نفسها؛ هذه احتياط بلا شبكة.
     */
    public const WP_ROOT_PHP = [
        'index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php',
        'wp-config.php', 'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php',
        'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php',
        'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php',
    ];

    /** مجلدات لا معنى لفحص ملكيتها/محتواها (كاش وأدوات) */
    private const SKIP_DIRS = ['.git', '.svn', 'node_modules', '.well-known', 'cgi-bin'];

    /** امتدادات تُعدّ «قابلة للتنفيذ على السيرفر» */
    private const RE_PHP_EXT = '/\.(?:php[0-9]?|phtml|phps|phar|inc)$/i';

    private string $root;
    private int $now;
    private ?string $cacheFile;
    private ?string $checksumDir;
    private string $wptkDir;
    private int $maxFiles;
    private int $maxSites;
    private int $budgetMs;
    private bool $httpProbe;
    private ?string $installDir;

    /** @var callable|null fn(string $url): ?array{status:int, body:string} */
    private $http;
    /** @var callable|null fn(string $absPath): ?array{uid:int, name:?string} */
    private $statOwner;
    /** @var callable|null fn(string $user): ?int */
    private $uidOf;
    /** @var callable|null fn(string $sql): ?array<int, array<int, ?string>> */
    private $sql;
    /** لا منفّذ محقون ولا تعطيل صريح → يُبنى منفّذ حقيقي عند أول حاجة */
    private bool $sqlAuto = false;
    private ?DbDiagnostics $db = null;
    private bool $dbTried = false;
    /** @var callable|null fn(): array<int, array<string, mixed>> — قائمة المواقع (الاختبارات) */
    private $sites;

    /** @var string[] */
    private array $notes = [];
    private float $started = 0.0;
    private int $filesWalked = 0;
    private int $filesHashed = 0;
    private int $httpRequests = 0;
    private int $bytesRead = 0;
    /** @var array<string, array<string, string>|null> بصمات النسخ المُحمَّلة في هذه الجلسة */
    private array $checksumCache = [];

    /**
     * @param array<string, mixed> $opts
     *   root          بادئة كل المسارات المطلقة ('' في الإنتاج)
     *   now           وقت ثابت (للاختبارات)
     *   cache_file    مسار الكاش (null = بلا كاش)
     *   install_dir   مجلد التثبيت (لقراءة إعدادات الويب سيرفر في وضع التحصين)
     *   checksum_dir  مجلد تخزين بصمات النسخ (null = بلا تخزين)
     *   wptk_log_dir  مجلد سجلات WP Toolkit
     *   max_files / max_sites / budget_ms
     *   http_probe    false لتعطيل طلبات «الملفات المكشوفة» (افتراضي true)
     *   http          callable(string $url): ?array{status:int, body:string}
     *   stat_owner    callable(string $abs): ?array{uid:int, name:?string}
     *   uid_of        callable(string $user): ?int
     *   sql           callable(string $sql): ?array — لتحديد المفعَّل من قاعدة الموقع
     *   sites         callable(): array — قائمة المواقع جاهزة (الاختبارات)
     */
    public function __construct(array $opts = [])
    {
        $this->root        = rtrim((string) ($opts['root'] ?? ''), '/');
        $this->now         = (int) ($opts['now'] ?? time());
        $this->cacheFile   = isset($opts['cache_file']) ? (string) $opts['cache_file'] : null;
        // الافتراضي مسار التثبيت الفعلي، لا null: تركه null كان يجعل «وضع التحصين» يقرأ
        // من لا شيء ثم يُقدّم الجواب كأنه «مطفأ» — قراءة فاشلة تُعرَض كحكم.
        $this->installDir  = array_key_exists('install_dir', $opts)
            ? ($opts['install_dir'] === null ? null : rtrim((string) $opts['install_dir'], '/'))
            : Paths::installDir();
        $this->checksumDir = array_key_exists('checksum_dir', $opts)
            ? ($opts['checksum_dir'] === null ? null : rtrim((string) $opts['checksum_dir'], '/'))
            : null;
        $this->wptkDir     = rtrim((string) ($opts['wptk_log_dir'] ?? self::WPTK_LOG_DIR), '/');
        $this->maxFiles    = max(10, (int) ($opts['max_files'] ?? self::MAX_FILES_PER_SITE));
        $this->maxSites    = max(1, (int) ($opts['max_sites'] ?? self::MAX_SITES));
        $this->budgetMs    = max(1000, (int) ($opts['budget_ms'] ?? self::BUDGET_MS));
        $this->httpProbe   = ($opts['http_probe'] ?? true) !== false;
        $this->http        = isset($opts['http']) && is_callable($opts['http']) ? $opts['http'] : null;
        $this->statOwner   = isset($opts['stat_owner']) && is_callable($opts['stat_owner']) ? $opts['stat_owner'] : null;
        $this->uidOf       = isset($opts['uid_of']) && is_callable($opts['uid_of']) ? $opts['uid_of'] : null;
        // null صريح = تعطيل. الغياب = المنفّذ الحقيقي عبر DbDiagnostics (نفس الاتصال
        // الذي يستخدمه تشخيص قواعد البيانات: PDO/mysqli/عميل mysql مع /root/.my.cnf).
        // كان هذا الخيار بلا افتراضي، فكان «المفعَّل غير محدَّد» على كل سيرفر حقيقي.
        $this->sql         = array_key_exists('sql', $opts)
            ? (is_callable($opts['sql']) ? $opts['sql'] : null)
            : null;
        $this->sqlAuto     = !array_key_exists('sql', $opts);
        $this->sites       = isset($opts['sites']) && is_callable($opts['sites']) ? $opts['sites'] : null;
    }

    // ── الكاش ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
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

    /** آخر نتيجة مخزَّنة بلا إعادة فحص أبداً (لعرض «آخر فحص» بعد cron) */
    public function cached(): ?array
    {
        if ($this->cacheFile === null || !is_file($this->cacheFile)) {
            return null;
        }
        $raw = @file_get_contents($this->cacheFile);
        $c   = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($c) || !is_array($c['data'] ?? null) || !is_int($c['at'] ?? null)) {
            return null;
        }
        return $c['data'] + ['cached' => true, 'cache_age_s' => max(0, time() - $c['at'])];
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
        $tmp = $dir . '/.security_scan.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $this->cacheFile)) {
                @unlink($tmp);
            }
        }
    }

    // ── الجمع ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function collect(): array
    {
        $this->started      = microtime(true);
        $this->notes        = [];
        $this->filesWalked  = 0;
        $this->filesHashed  = 0;
        $this->httpRequests = 0;
        $this->bytesRead    = 0;

        $all    = $this->siteList();
        $vulns  = $this->wpToolkitVulns();
        $server = $this->serverPosture();

        // كل مرشَّح يظهر في المخرجات: إمّا مفحوص، أو بصف scanned=false وسبب عربي صريح.
        // لا إسقاط صامت أبداً — موقع غائب بلا سبب يقرؤه المشغّل على أنه «سليم».
        $sites    = [];
        $scanned  = 0;
        foreach ($all as $cand) {
            $reason = $this->whyNotScanned($cand, $scanned);
            if ($reason !== null) {
                $sites[] = self::unscanned($cand, $reason[0], $reason[1]);
                continue;
            }
            $sites[] = $this->scanSite($cand, $vulns, $server);
            $scanned++;
        }

        $findings = $this->findings($sites, $server);
        $wpCount  = count(array_filter($all, static fn (array $s): bool => !empty($s['is_wordpress'])));
        return [
            'generated_at' => date('c', $this->now),
            'duration_ms'  => $this->elapsedMs(),
            'server'       => $server,
            'sites'        => $sites,
            'findings'     => $findings,
            'summary'      => self::summarize($sites, $findings),
            'limits'       => [
                'cache_ttl_s'    => self::CACHE_TTL,
                'max_files_site' => $this->maxFiles,
                'max_sites'      => $this->maxSites,
                'budget_ms'      => $this->budgetMs,
            ],
            'notes'        => $this->notes,
            'stats'        => [
                'sites_total'     => count($all),
                'sites_wordpress' => $wpCount,
                'sites_scanned'   => $scanned,
                'sites_unscanned' => count($all) - $scanned,
                'files_walked'    => $this->filesWalked,
                'files_hashed'    => $this->filesHashed,
                'http_requests'   => $this->httpRequests,
                'bytes_read'      => $this->bytesRead,
                'vuln_source'     => $vulns['source'],
                'db_method'       => $this->dbMethod(),
            ],
        ];
    }

    /**
     * سبب عدم فحص مرشَّح، أو null إن كان يُفحص. المصفوفة: [السبب، الخطورة].
     *
     * «ليس ووردبريس» و«نفس الجذر» ليسا فشلاً (للعلم)، أما نفاد المهلة أو جذر مفقود
     * أو صفّ ناقص فهي أسباب تحذير: المشغّل يجب أن يعرف أن موقعاً لم يُفحص فعلاً.
     *
     * @param array<string, mixed> $c
     * @return array{0: string, 1: string}|null
     */
    private function whyNotScanned(array $c, int $scannedSoFar): ?array
    {
        $skip = $c['skip_reason'] ?? null;
        if (is_string($skip) && $skip !== '') {
            // تخطٍّ متوقَّع (لا تحذير): نفس الجذر، دومين متوقف، حرف بدل — بالرمز لا بالنص المترجَم
            $soft = in_array($c['skip_kind'] ?? null, ['same_root', 'parked', 'wildcard'], true);
            return [$skip, $soft ? 'info' : 'warning'];
        }
        if (($c['is_wordpress'] ?? false) !== true) {
            return [Lang::t('ليس موقع ووردبريس (لا wp-config.php ولا نواة في الجذر) — هذا الفحص خاص بووردبريس'), 'info'];
        }
        if ($scannedSoFar >= $this->maxSites) {
            return [Lang::t('تجاوز حدّ المواقع لكل جلسة ({0}) — ارفع الحدّ أو افحص هذا الموقع وحده', $this->maxSites), 'warning'];
        }
        if ($this->elapsedMs() > $this->budgetMs) {
            return [Lang::t('نفدت مهلة الفحص قبل الوصول إليه — أعد الفحص أو ارفع المهلة'), 'warning'];
        }
        return null;
    }

    /**
     * صف موقع لم يُفحص — بنفس مفاتيح الصف المفحوص كي لا تنكسر الواجهة ولا تُقرأ قيمة
     * غائبة كأنها «سليم». كل حقل نتيجة هنا null صريح لا صفر.
     *
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    private static function unscanned(array $c, string $reason, string $severity): array
    {
        return [
            'domain'        => (string) ($c['domain'] ?? ''),
            'user'          => (string) ($c['user'] ?? ''),
            'docroot'       => (string) ($c['docroot'] ?? ''),
            'wp_root'       => $c['wp_root'] ?? null,
            'wp_version'    => null,
            'php_version'   => $c['php_version'] ?? null,
            'is_wordpress'  => ($c['is_wordpress'] ?? false) === true,
            'wp_detect'     => $c['wp_detect'] ?? null,
            'discovered_in' => (string) ($c['source'] ?? 'userdatadomains'),
            'scanned'       => false,
            'skip_reason'   => $reason,
            'skip_severity' => $severity,
            'core'          => null,
            'ownership'     => null,
            'uploads_php'   => null,
            'webroot_php'   => null,
            'backslash'     => null,
            'plugins'       => null,
            'themes'        => null,
            'hidden_dirs'   => null,
            'active_source' => null,
            'active_reason' => null,
            'exposed'       => null,
            'hardening'     => null,
            'walk'          => null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function siteList(): array
    {
        if ($this->sites !== null) {
            $out = ($this->sites)();
            return is_array($out) ? array_values(array_filter($out, 'is_array')) : [];
        }
        $diag = new PhpDiagnostics(['root' => $this->root, 'now' => $this->now, 'cache_file' => null, 'fpm_status' => false]);
        $list = $diag->siteRoots();
        foreach ($diag->notes() as $n) {
            $this->note($n);
        }
        return $list;
    }

    private function elapsedMs(): int
    {
        return (int) round((microtime(true) - $this->started) * 1000);
    }

    private function note(string $n): void
    {
        if (!in_array($n, $this->notes, true)) {
            $this->notes[] = $n;
        }
    }

    private function p(string $abs): string
    {
        return $this->root . $abs;
    }

    /** قراءة ملف صغير كامل (ملف عادي فقط) بحدّ أقصى */
    private function readSmall(string $abs, int $max = 262144): ?string
    {
        $f = $this->p($abs);
        if (!@is_file($f) || @is_link($f) || !@is_readable($f)) {
            return null;
        }
        $s = @file_get_contents($f, false, null, 0, $max);
        if (!is_string($s)) {
            return null;
        }
        $this->bytesRead += strlen($s);
        return $s;
    }

    /**
     * JSON من ملف قد لا يوجد — بحراسة is_file/is_readable لا بـ @ وحدها:
     * معالج الأخطاء المخصَّص يُستدعى حتى مع @ في PHP 8، فالملف الغائب يصير «تحذيراً».
     *
     * @return array<string, mixed>|null
     */
    private static function readJson(string $abs): ?array
    {
        if (!@is_file($abs) || !@is_readable($abs)) {
            return null;
        }
        $raw = @file_get_contents($abs);
        $j   = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($j) ? $j : null;
    }

    /** @param string[] $paths @return string[] */
    private static function clipPaths(array $paths): array
    {
        return array_slice(array_values(array_unique($paths)), 0, self::MAX_PATHS);
    }

    // ── فحص موقع واحد ───────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $vulns
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function scanSite(array $site, array $vulns, array $server): array
    {
        $domain = (string) ($site['domain'] ?? '');
        $user   = (string) ($site['user'] ?? '');
        $isWp   = ($site['is_wordpress'] ?? false) === true;
        // جذر ووردبريس المُعتمَد هو ما قاله الكشف، لا docroot احتياطياً: السقوط إلى docroot
        // كان يجعل فحص النواة يعمل على موقع يقول عنه نفس الصف إنه ليس ووردبريس.
        $wpRoot = $isWp ? (string) ($site['wp_root'] ?? '') : (string) ($site['docroot'] ?? '');

        $version = $isWp ? $this->wpVersion($wpRoot) : null;
        $sums    = $version !== null ? $this->checksums($version) : null;
        $walk    = $this->walkSite($wpRoot, $user);
        $core    = $this->coreIntegrity($wpRoot, $version, $sums, $isWp);
        $inv     = $this->inventory($wpRoot, $vulns);
        [$active, $activeReason] = $this->activeFromDb($wpRoot);

        // «غير مستخدم» يحتاج معرفة المفعَّل؛ بلا قاعدة بيانات نقولها بصراحة ولا نخمّن
        foreach (['plugins', 'themes'] as $kind) {
            foreach ($inv[$kind] as $i => $item) {
                $inv[$kind][$i]['active'] = $active === null ? null
                    : in_array($item['slug'], $active[$kind], true);
            }
        }

        return [
            'domain'        => $domain,
            'user'          => $user,
            'docroot'       => (string) ($site['docroot'] ?? ''),
            'wp_root'       => $isWp ? $wpRoot : null,
            'wp_version'    => $version,
            'php_version'   => $site['php_version'] ?? null,
            // ووردبريس: قيمة صريحة وكيف عُرِف — لا حقل غائب يُقرأ null
            'is_wordpress'  => $isWp,
            'wp_detect'     => $site['wp_detect'] ?? null,
            'discovered_in' => (string) ($site['source'] ?? 'userdatadomains'),
            'scanned'       => true,
            'skip_reason'   => null,
            'skip_severity' => null,
            'core'          => $core,
            'ownership'     => $walk['ownership'],
            'uploads_php'   => $walk['uploads_php'],
            'webroot_php'   => $this->foreignRootPhp($wpRoot, $sums),
            'backslash'     => $walk['backslash'],
            'plugins'       => $inv['plugins'],
            'themes'        => $inv['themes'],
            'hidden_dirs'   => $inv['hidden'],
            'active_source' => $active === null ? null : 'db',
            'active_reason' => $activeReason,
            'exposed'       => $this->exposedFiles($domain),
            'hardening'     => $this->sitePosture($wpRoot, $server),
            'walk'          => ['files' => $walk['files'], 'truncated' => $walk['truncated']],
        ];
    }

    /** إصدار النواة من wp-includes/version.php */
    public function wpVersion(string $wpRoot): ?string
    {
        $src = $this->readSmall($wpRoot . '/wp-includes/version.php', 65536);
        if ($src === null) {
            return null;
        }
        return preg_match('/\$wp_version\s*=\s*[\'"]([0-9][0-9A-Za-z._-]{0,31})[\'"]/', $src, $m) ? $m[1] : null;
    }

    // ── 1) سلامة النواة ─────────────────────────────────────────────────────

    /**
     * بصمات نسخة ووردبريس: من ملف مخزَّن إن وُجد، وإلا من api.wordpress.org ثم تُخزَّن.
     *
     * @return array<string, string>|null path → md5
     */
    public function checksums(string $version): ?array
    {
        if (array_key_exists($version, $this->checksumCache)) {
            return $this->checksumCache[$version];
        }
        if (!preg_match('/^[0-9][0-9A-Za-z._-]{0,31}$/', $version)) {
            return $this->checksumCache[$version] = null;
        }

        $file = $this->checksumDir !== null ? $this->checksumDir . '/wp_checksums_' . $version . '.json' : null;
        if ($file !== null && is_file($file)) {
            $raw = @file_get_contents($file);
            $sum = self::parseChecksums(is_string($raw) ? $raw : '');
            if ($sum !== null) {
                return $this->checksumCache[$version] = $sum;
            }
        }

        $res = $this->httpGet(sprintf(self::CHECKSUM_URL, rawurlencode($version)));
        if ($res === null || $res['status'] !== 200) {
            $this->note(Lang::t('تعذّر تحميل بصمات ووردبريس {0} من api.wordpress.org — فحص سلامة النواة غير متاح (لا شبكة أو حُجب الطلب). هذا ليس دليل سلامة ولا دليل اختراق.', $version));
            return $this->checksumCache[$version] = null;
        }
        $sum = self::parseChecksums($res['body']);
        if ($sum === null) {
            $this->note(Lang::t('رد api.wordpress.org لبصمات {0} بصيغة غير متوقعة — فحص سلامة النواة غير متاح', $version));
            return $this->checksumCache[$version] = null;
        }
        if ($file !== null && is_dir(dirname($file)) && is_writable(dirname($file))) {
            $tmp = $file . '.' . bin2hex(random_bytes(3));
            if (@file_put_contents($tmp, $res['body']) !== false) {
                @chmod($tmp, 0600);
                if (!@rename($tmp, $file)) {
                    @unlink($tmp);
                }
            }
        }
        return $this->checksumCache[$version] = $sum;
    }

    /** @return array<string, string>|null */
    public static function parseChecksums(string $raw): ?array
    {
        $j = json_decode($raw, true);
        if (!is_array($j) || !is_array($j['checksums'] ?? null)) {
            return null;
        }
        $c = $j['checksums'];
        // بعض الردود: checksums → {locale → {path → md5}}
        $first = reset($c);
        if (is_array($first)) {
            $c = $first;
        }
        $out = [];
        foreach ($c as $path => $md5) {
            if (is_string($path) && is_string($md5) && preg_match('/^[0-9a-f]{32}$/', $md5)) {
                $out[$path] = $md5;
            }
        }
        return $out === [] ? null : $out;
    }

    /**
     * مقارنة MD5 كل ملف نواة (غير wp-content) ببصمته الرسمية.
     *
     * @param array<string, string>|null $sums
     * @return array<string, mixed>
     */
    private function coreIntegrity(string $wpRoot, ?string $version, ?array $sums, bool $isWordpress): array
    {
        // لا تُقارَن بصمات نواة على موقع لا نعتبره ووردبريس: «ليس ووردبريس» و«3337 ملف نواة
        // سليم» لا يصحّان معاً، والتناقض يُفقد الثقة في كل المخرجات.
        if (!$isWordpress) {
            return ['version' => null, 'available' => false, 'checked' => 0, 'modified' => [], 'missing' => [],
                'modified_count' => 0, 'missing_count' => 0,
                'reason' => Lang::t('الموقع ليس ووردبريس بحسب الكشف — لا بصمات نواة تُقارَن')];
        }
        if ($version === null) {
            return ['version' => null, 'available' => false, 'checked' => 0, 'modified' => [], 'missing' => [],
                'modified_count' => 0, 'missing_count' => 0,
                'reason' => Lang::t('لم يُقرأ إصدار ووردبريس من wp-includes/version.php')];
        }
        if ($sums === null) {
            return ['version' => $version, 'available' => false, 'checked' => 0, 'modified' => [], 'missing' => [],
                'modified_count' => 0, 'missing_count' => 0,
                'reason' => Lang::t('بصمات هذه النسخة غير متاحة (لا شبكة أو لم تُخزَّن) — الفحص لم يُجرَ')];
        }
        $modified = [];
        $missing  = [];
        $checked  = 0;
        foreach ($sums as $rel => $md5) {
            if (str_starts_with($rel, 'wp-content/')) {
                continue;  // محتوى الموقع: لا بصمات رسمية له
            }
            // wp-config-sample.php يُحذف عادة بعد التثبيت — غيابه ليس نقصاً في النواة
            $abs = $this->p($wpRoot . '/' . $rel);
            if (!@is_file($abs)) {
                if ($rel !== 'wp-config-sample.php' && $rel !== 'readme.html' && $rel !== 'license.txt') {
                    $missing[] = $rel;
                }
                continue;
            }
            $size = @filesize($abs);
            if ($size === false || $size > self::MAX_HASH_BYTES) {
                continue;
            }
            $h = @md5_file($abs);
            $this->filesHashed++;
            $this->bytesRead += (int) $size;
            $checked++;
            if (is_string($h) && $h !== $md5) {
                $modified[] = $rel;
            }
        }
        return [
            'version'   => $version,
            'available' => true,
            'checked'   => $checked,
            'modified'  => self::clipPaths($modified),
            'missing'   => self::clipPaths($missing),
            'modified_count' => count($modified),
            'missing_count'  => count($missing),
            'reason'    => null,
        ];
    }

    // ── 2,3,5) مشية واحدة على الموقع: الملكية + PHP في uploads + الشرطة العكسية ──

    /**
     * @return array{ownership: array<string, mixed>, uploads_php: string[], backslash: string[],
     *               files: int, truncated: bool}
     */
    private function walkSite(string $wpRoot, string $user): array
    {
        $expected = $this->expectedUid($user);
        $byOwner  = [];   // اسم المالك → ['count' => n, 'paths' => []]
        $uploads  = [];
        $backslash = [];
        $files    = 0;
        $truncated = false;
        $base     = $this->p($wpRoot);

        if (!@is_dir($base)) {
            return ['ownership' => ['expected_user' => $user, 'expected_uid' => $expected, 'available' => false,
                'anomalies' => [], 'total' => 0, 'reason' => Lang::t('جذر الموقع غير موجود أو غير مقروء')],
                'uploads_php' => [], 'backslash' => [], 'files' => 0, 'truncated' => false];
        }

        $stack = [''];
        while ($stack !== []) {
            $rel = array_pop($stack);
            $dh  = @opendir($base . $rel);
            if ($dh === false) {
                continue;
            }
            while (($e = readdir($dh)) !== false) {
                if ($e === '.' || $e === '..') {
                    continue;
                }
                if ($files >= $this->maxFiles) {
                    $truncated = true;
                    break;
                }
                $childRel = $rel . '/' . $e;
                $abs      = $base . $childRel;
                $files++;
                $this->filesWalked++;

                // شرطة عكسية حرفية في اسم الملف = ZIP ويندوز فُكّ على لينكس
                if (str_contains($e, '\\')) {
                    $backslash[] = ltrim($childRel, '/');
                }

                $isLink = @is_link($abs);
                $isDir  = !$isLink && @is_dir($abs);

                // الملكية: الملفات والمجلدات معاً (مجلد بمالك root يمنع الحذف أيضاً)
                if ($expected !== null) {
                    $o = $this->ownerOf($abs);
                    if ($o !== null && $o['uid'] !== $expected) {
                        $key = $o['name'] ?? ('uid:' . $o['uid']);
                        $byOwner[$key] ??= ['owner' => $key, 'uid' => $o['uid'], 'count' => 0, 'paths' => []];
                        $byOwner[$key]['count']++;
                        if (count($byOwner[$key]['paths']) < self::MAX_PATHS) {
                            $byOwner[$key]['paths'][] = ltrim($childRel, '/');
                        }
                    }
                }

                if ($isDir) {
                    if (!in_array($e, self::SKIP_DIRS, true)) {
                        $stack[] = $childRel;
                    }
                    continue;
                }
                if ($isLink) {
                    continue;  // لا نتبع الروابط الرمزية أبداً
                }
                // PHP في uploads: الموضع الأشهر للأبواب الخلفية
                if (preg_match(self::RE_PHP_EXT, $e)
                    && preg_match('~^/wp-content/(?:uploads|blogs\.dir)(?:/|$)~', $childRel)) {
                    $uploads[] = $this->classifyUploadPhp(ltrim($childRel, '/'), $abs, $e);
                }
            }
            closedir($dh);
            if ($files >= $this->maxFiles) {
                $truncated = true;
                break;
            }
        }
        if ($truncated) {
            $this->note(Lang::t('الموقع {0}: توقّف المسح عند {1} ملف — النتائج جزئية لهذا الموقع', $wpRoot, $this->maxFiles));
        }

        // الأكبر أولاً — هكذا تظهر الإضافة المثبَّتة بصلاحية root في الصدارة
        usort($byOwner, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $total = 0;
        foreach ($byOwner as $g) {
            $total += $g['count'];
        }

        // الحارس المعتاد لا يُخلط مع باب خلفي: الأول موجود على نصف مواقع ووردبريس،
        // والصياح بـ«حرج» عليه يُعلِّم المالك تجاهل الفاحص — وذلك أغلى من الفحص كله.
        usort($uploads, static fn (array $a, array $b): int
            => [$a['benign'], $a['path']] <=> [$b['benign'], $b['path']]);

        return [
            'ownership' => [
                'expected_user' => $user,
                'expected_uid'  => $expected,
                'available'     => $expected !== null,
                'anomalies'     => array_slice($byOwner, 0, 10),
                'total'         => $total,
                'reason'        => $expected === null
                    ? Lang::t('تعذّر معرفة uid للمستخدم «{0}» — فحص الملكية لم يُجرَ', $user) : null,
            ],
            'uploads_php' => array_slice($uploads, 0, self::MAX_PATHS),
            'backslash'   => self::clipPaths($backslash),
            'files'       => $files,
            'truncated'   => $truncated,
        ];
    }

    /**
     * ملف PHP في مجلد الرفع: باب خلفي محتمل، أم حارس مجلد معتاد؟
     *
     * «حارس المجلد» هو index.php فارغ (أو فيه تعليق «Silence is golden.» وحده) تضعه
     * ووردبريس وإضافات كثيرة — Yoast مثلاً في wp-content/uploads/wpseo-redirects/ —
     * لمنع سرد محتويات المجلد. وُجد على سيرفر حقيقي وأُبلِغ عنه «حرج»، وهو إنذار كاذب
     * بامتياز. الحكم هنا على **المحتوى** لا الاسم: نحذف الوسوم والتعليقات، وإن لم يتبقَّ
     * شيء قابل للتنفيذ فهو حارس. أي سطر كود فعلي → يبقى حرجاً.
     *
     * @return array{path: string, bytes: int, benign: bool, reason: ?string}
     */
    private function classifyUploadPhp(string $rel, string $abs, string $basename): array
    {
        $size = (int) (@filesize($abs) ?: 0);
        $row  = ['path' => $rel, 'bytes' => $size, 'benign' => false, 'reason' => null];
        // اسم غير index.php = لا حارس مهما كان محتواه (shell.php فارغ اليوم يُكتَب غداً)
        if (!preg_match('/^index\.(?:php[0-9]?|phtml)$/i', $basename)) {
            return $row;
        }
        if ($size === 0) {
            return ['path' => $rel, 'bytes' => 0, 'benign' => true, 'reason' => Lang::t('حارس مجلد معتاد (ملف فارغ)')];
        }
        if ($size > self::GUARD_MAX_BYTES) {
            return $row;
        }
        $src = $this->readSmall($this->unp($abs), self::GUARD_MAX_BYTES);
        if ($src === null) {
            return $row;
        }
        if (self::isDirectoryGuard($src)) {
            return ['path' => $rel, 'bytes' => $size, 'benign' => true,
                'reason' => Lang::t('حارس مجلد معتاد (لا كود قابل للتنفيذ — تعليق فقط)')];
        }
        return $row;
    }

    /** مسار داخل شجرة root (عكس p()) */
    private function unp(string $abs): string
    {
        return $this->root !== '' && str_starts_with($abs, $this->root)
            ? substr($abs, strlen($this->root)) : $abs;
    }

    /**
     * هل الملف خالٍ من أي كود قابل للتنفيذ؟ (تعليقات ووسوم PHP وفراغ فقط)
     * لا يُنفَّذ شيء ولا يُفسَّر: إزالة نصية للتعليقات ثم فحص ما تبقّى.
     */
    public static function isDirectoryGuard(string $src): bool
    {
        if (strlen($src) > self::GUARD_MAX_BYTES) {
            return false;
        }
        $t = preg_replace('~/\*.*?\*/~s', '', $src) ?? $src;      // تعليقات الكتل
        $t = preg_replace('~(?://|\#)[^\n]*~', '', $t) ?? $t;      // تعليقات السطر
        $t = str_ireplace(['<?php', '<?=', '<?', '?>'], '', $t);   // وسوم PHP
        $t = trim(str_replace([';', "\r", "\n", "\t", ' '], '', $t));
        return $t === '';
    }

    private function expectedUid(string $user): ?int
    {
        if ($this->uidOf !== null) {
            $v = ($this->uidOf)($user);
            return is_int($v) ? $v : null;
        }
        if ($user === '' || !function_exists('posix_getpwnam')) {
            return null;
        }
        $pw = @posix_getpwnam($user);
        return is_array($pw) && isset($pw['uid']) ? (int) $pw['uid'] : null;
    }

    /** @return array{uid:int, name:?string}|null */
    private function ownerOf(string $abs): ?array
    {
        if ($this->statOwner !== null) {
            $v = ($this->statOwner)($abs);
            return is_array($v) && isset($v['uid']) ? ['uid' => (int) $v['uid'], 'name' => $v['name'] ?? null] : null;
        }
        $uid = @fileowner($abs);
        if ($uid === false) {
            return null;
        }
        $name = null;
        if (function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid($uid);
            $name = is_array($pw) && isset($pw['name']) ? (string) $pw['name'] : null;
        }
        return ['uid' => (int) $uid, 'name' => $name];
    }

    // ── 3) ملفات PHP دخيلة في جذر الموقع ────────────────────────────────────

    /**
     * ملفات .php في جذر الموقع ليست من قائمة ملفات ووردبريس الرسمية.
     * هكذا وُجد fix_cats.php: سكربت صيانة منسي يرد 200 للعالم ويكتب في القاعدة.
     *
     * @param array<string, string>|null $sums
     * @return array<string, mixed>
     */
    private function foreignRootPhp(string $wpRoot, ?array $sums): array
    {
        $official = self::WP_ROOT_PHP;
        $source   = Lang::t('قائمة احتياطية مدمجة');
        if ($sums !== null) {
            $official = [];
            foreach (array_keys($sums) as $rel) {
                if (!str_contains($rel, '/') && str_ends_with($rel, '.php')) {
                    $official[] = $rel;
                }
            }
            $official[] = 'wp-config.php';  // ليس في checksums (يُنشأ عند التثبيت)
            $source = Lang::t('قائمة ملفات النسخة الرسمية');
        }
        $found = [];
        $dh = @opendir($this->p($wpRoot));
        if ($dh === false) {
            return ['files' => [], 'source' => $source, 'available' => false];
        }
        while (($e = readdir($dh)) !== false) {
            if ($e === '.' || $e === '..' || !preg_match(self::RE_PHP_EXT, $e)) {
                continue;
            }
            $abs = $this->p($wpRoot . '/' . $e);
            if (!@is_file($abs) || @is_link($abs)) {
                continue;
            }
            if (in_array($e, $official, true)) {
                continue;
            }
            $found[] = ['file' => $e, 'size' => (int) (@filesize($abs) ?: 0), 'mtime' => (int) (@filemtime($abs) ?: 0),
                'loads_wp' => $this->loadsWordpress($wpRoot . '/' . $e)];
        }
        closedir($dh);
        usort($found, static fn (array $a, array $b): int => strcmp((string) $a['file'], (string) $b['file']));
        return ['files' => array_slice($found, 0, self::MAX_PATHS), 'source' => $source, 'available' => true];
    }

    /**
     * هل الملف يُحمِّل ووردبريس كاملاً بلا أي تحقق هوية؟ (fix_cats.php بالحرف)
     * نكشف require wp-load/wp-config ثم غياب current_user_can/wp_verify_nonce/is_user_logged_in.
     * هذا كشف نصي صريح — لا يدّعي كشف باب خلفي مُعتَّم.
     */
    private function loadsWordpress(string $rel): ?bool
    {
        $src = $this->readSmall($rel, 262144);
        if ($src === null) {
            return null;
        }
        if (!preg_match('/(?:require|include)(?:_once)?\s*\(?\s*[\'"][^\'"]*wp-(?:load|config|blog-header)\.php/i', $src)) {
            return false;
        }
        return !preg_match('/current_user_can|wp_verify_nonce|check_admin_referer|is_user_logged_in|DOING_AJAX/i', $src);
    }

    // ── 4,5) جرد الإضافات والقوالب + المجلدات الخفية ─────────────────────────

    /**
     * @param array<string, mixed> $vulns
     * @return array{plugins: array<int, array<string, mixed>>, themes: array<int, array<string, mixed>>,
     *               hidden: array<int, array<string, mixed>>}
     */
    private function inventory(string $wpRoot, array $vulns): array
    {
        $plugins = [];
        $themes  = [];
        $hidden  = [];

        foreach ($this->dirsIn($wpRoot . '/wp-content/plugins') as $slug) {
            $dir  = $wpRoot . '/wp-content/plugins/' . $slug;
            $meta = $this->pluginHeader($dir);
            $row  = [
                'slug'    => $slug,
                'kind'    => 'plugin',
                'name'    => $meta['name'],
                'version' => $meta['version'],
                'mtime'   => (int) (@filemtime($this->p($dir)) ?: 0),
                'php_files' => $meta['php_files'],
                'active'  => null,
                'vulns'   => self::vulnsFor($vulns, 'plugin', $slug, $meta['name'], $meta['version']),
            ];
            if ($meta['name'] === null) {
                // ووردبريس لا يُدرِج مجلداً بلا ترويسة Plugin Name — فهو خفيّ، وملفاته
                // مع ذلك قابلة للاستدعاء مباشرة من الإنترنت بلا تحميل ووردبريس
                $hidden[] = $row + ['reason' => Lang::t('لا ترويسة «Plugin Name:» في أي ملف PHP بالمستوى الأعلى — ووردبريس لا يعرضه إضافةً')];
                continue;
            }
            $plugins[] = $row;
        }

        foreach ($this->dirsIn($wpRoot . '/wp-content/themes') as $slug) {
            $dir  = $wpRoot . '/wp-content/themes/' . $slug;
            $meta = $this->themeHeader($dir);
            $themes[] = [
                'slug'    => $slug,
                'kind'    => 'theme',
                'name'    => $meta['name'],
                'version' => $meta['version'],
                'mtime'   => (int) (@filemtime($this->p($dir)) ?: 0),
                'php_files' => $meta['php_files'],
                'active'  => null,
                'vulns'   => self::vulnsFor($vulns, 'theme', $slug, $meta['name'], $meta['version']),
            ];
        }

        usort($plugins, static fn (array $a, array $b): int => strcmp((string) $a['slug'], (string) $b['slug']));
        usort($themes, static fn (array $a, array $b): int => strcmp((string) $a['slug'], (string) $b['slug']));
        return ['plugins' => $plugins, 'themes' => $themes, 'hidden' => $hidden];
    }

    /** @return string[] */
    private function dirsIn(string $rel): array
    {
        $out = [];
        $dir = $this->p($rel);
        if (!@is_dir($dir)) {
            return [];
        }
        $dh = @opendir($dir);
        if ($dh === false) {
            return [];
        }
        while (($e = readdir($dh)) !== false) {
            if ($e === '.' || $e === '..' || $e === '.DS_Store') {
                continue;
            }
            $abs = $this->p($rel . '/' . $e);
            if (@is_dir($abs) && !@is_link($abs)) {
                $out[] = $e;
            }
        }
        closedir($dh);
        sort($out);
        return $out;
    }

    /** @return array{name: ?string, version: ?string, php_files: int} */
    private function pluginHeader(string $dir): array
    {
        $php = [];
        $dh  = @opendir($this->p($dir));
        if ($dh === false) {
            return ['name' => null, 'version' => null, 'php_files' => 0];
        }
        while (($e = readdir($dh)) !== false) {
            if (preg_match('/\.php$/i', $e) && @is_file($this->p($dir . '/' . $e))) {
                $php[] = $e;
            }
        }
        closedir($dh);
        sort($php);
        foreach (array_slice($php, 0, self::PLUGIN_HEADER_FILES) as $f) {
            $src = $this->readSmall($dir . '/' . $f, self::HEADER_BYTES);
            if ($src === null) {
                continue;
            }
            if (preg_match('/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $src, $m)) {
                $ver = preg_match('/^[ \t\/*#@]*Version:\s*(.+)$/mi', $src, $v) ? trim($v[1]) : null;
                return ['name' => self::clipText(trim($m[1])), 'version' => $ver !== null ? self::clipText($ver, 32) : null,
                    'php_files' => count($php)];
            }
        }
        return ['name' => null, 'version' => null, 'php_files' => count($php)];
    }

    /** @return array{name: ?string, version: ?string, php_files: int} */
    private function themeHeader(string $dir): array
    {
        $css = $this->readSmall($dir . '/style.css', self::HEADER_BYTES);
        $name = null;
        $ver  = null;
        if ($css !== null && preg_match('/^[ \t\/*#@]*Theme Name:\s*(.+)$/mi', $css, $m)) {
            $name = self::clipText(trim($m[1]));
            if (preg_match('/^[ \t\/*#@]*Version:\s*(.+)$/mi', $css, $v)) {
                $ver = self::clipText(trim($v[1]), 32);
            }
        }
        $n  = 0;
        $dh = @opendir($this->p($dir));
        if ($dh !== false) {
            while (($e = readdir($dh)) !== false) {
                if (preg_match('/\.php$/i', $e)) {
                    $n++;
                }
            }
            closedir($dh);
        }
        return ['name' => $name, 'version' => $ver, 'php_files' => $n];
    }

    private static function clipText(string $s, int $max = 120): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? $s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
    }

    // ── ثغرات WP Toolkit (مصدر البيانات الوحيد — لا تغذية مُختلقة) ───────────

    /**
     * يقرأ أسطر VulnerabilityFound من سجلات WP Toolkit إن كان مثبتاً.
     *
     * @return array{source: ?string, items: array<int, array{kind: string, slug: string, title: string, version: ?string}>}
     */
    public function wpToolkitVulns(): array
    {
        $dir = $this->p($this->wptkDir);
        if (!@is_dir($dir)) {
            $this->note(Lang::t('WP Toolkit غير مثبت (لا مجلد سجلات) — لا مصدر لبيانات الثغرات المنشورة. رعد لا يختلق تغذية ثغرات: حدِّث الإضافات والقوالب واحذف غير المستخدم.'));
            return ['source' => null, 'items' => []];
        }
        $files = @glob($dir . '/*') ?: [];
        $items = [];
        $read  = 0;
        foreach ($files as $f) {
            if (!@is_file($f) || @is_link($f) || $read >= self::WPTK_MAX_BYTES) {
                continue;
            }
            $size = (int) (@filesize($f) ?: 0);
            $cap  = min($size, self::WPTK_MAX_BYTES - $read);
            if ($cap <= 0) {
                continue;
            }
            $fh = @fopen($f, 'rb');
            if ($fh === false) {
                continue;
            }
            if ($size > $cap) {
                @fseek($fh, $size - $cap);
                @fgets($fh);
            }
            while (($line = @fgets($fh)) !== false) {
                $read += strlen($line);
                $this->bytesRead += strlen($line);
                if (!str_contains($line, 'VulnerabilityFound')) {
                    continue;
                }
                $v = self::parseVulnLine($line);
                if ($v !== null) {
                    $items[$v['kind'] . '/' . $v['slug'] . '/' . $v['title']] = $v;
                }
            }
            @fclose($fh);
        }
        return ['source' => count($files) > 0 ? 'wp-toolkit' : null, 'items' => array_values($items)];
    }

    /**
     * سطر VulnerabilityFound — صيغته غير موثّقة، فالتحليل متسامح: نوع (plugin|theme|core)،
     * المُعرِّف (slug)، عنوان الثغرة، والإصدار المتأثر إن ذُكر. ما لا يُفهم يُتجاهل بصمت.
     *
     * @return array{kind: string, slug: string, title: string, version: ?string}|null
     */
    public static function parseVulnLine(string $line): ?array
    {
        $kind = null;
        foreach (['plugin' => '/\b(?:plugin|إضافة)\b/i', 'theme' => '/\b(?:theme|قالب)\b/i', 'core' => '/\bcore|wordpress\b/i'] as $k => $re) {
            if (preg_match($re, $line)) {
                $kind = $k;
                break;
            }
        }
        // slug: أول ما يشبه معرّف إضافة/قالب بعد كلمة النوع، أو داخل اقتباس
        $slug = null;
        if (preg_match('/(?:plugin|theme)[^A-Za-z0-9_-]{0,8}["\']?([a-z0-9][a-z0-9._-]{1,62})["\']?/i', $line, $m)) {
            $slug = strtolower($m[1]);
        } elseif (preg_match('/["\']([a-z0-9][a-z0-9._-]{2,62})["\']/', $line, $m)) {
            $slug = strtolower($m[1]);
        }
        if ($slug === null) {
            return null;
        }
        $title = null;
        if (preg_match('/title["\']?\s*[:=]\s*["\']([^"\']{3,200})["\']/i', $line, $m)) {
            $title = $m[1];
        } elseif (preg_match('/VulnerabilityFound[^A-Za-z0-9]{0,4}(.{3,200})$/', rtrim($line), $m)) {
            $title = $m[1];
        }
        $ver = preg_match('/version["\']?\s*[:=]\s*["\']?([0-9][0-9A-Za-z._-]{0,31})/i', $line, $m) ? $m[1] : null;
        return ['kind' => $kind ?? 'plugin', 'slug' => $slug, 'title' => self::clipText((string) $title, 200), 'version' => $ver];
    }

    /**
     * ثغرات تُنسب لهذا المكوَّن — نطابق المعرّف أو الاسم، والإصدار إن ذُكر.
     *
     * @param array<string, mixed> $vulns
     * @return array<int, array<string, mixed>>
     */
    private static function vulnsFor(array $vulns, string $kind, string $slug, ?string $name, ?string $version): array
    {
        $out = [];
        foreach ($vulns['items'] as $v) {
            if ($v['kind'] !== $kind && $v['kind'] !== 'core') {
                continue;
            }
            $hit = $v['slug'] === strtolower($slug)
                || ($name !== null && $v['slug'] === strtolower(str_replace(' ', '-', $name)));
            if (!$hit) {
                continue;
            }
            $out[] = ['title' => $v['title'], 'reported_version' => $v['version'],
                'matches_installed' => $v['version'] === null || $version === null ? null : $v['version'] === $version];
        }
        return $out;
    }

    // ── المفعَّل من قاعدة بيانات الموقع (اختياري — يتدهور بصدق) ───────────────

    /**
     * الإضافات والقوالب المفعَّلة من قاعدة بيانات الموقع — ومعها **سبب** الفشل إن فشل.
     *
     * الاتصال كما يفعل تشخيص قواعد البيانات (DbDiagnostics): PDO/mysqli/عميل mysql مع
     * /root/.my.cnf عبر socket — بصلاحية root، فلا تُقرأ كلمة مرور الموقع إطلاقاً. من
     * wp-config.php لا يُقرأ إلا DB_NAME و$table_prefix.
     *
     * «غير محدَّد» وحدها لا تكفي للمشغّل: الرسالة تقول هل العلّة لا اتصال، أم اسم قاعدة
     * لم يُقرأ، أم استعلام رفضه الخادم.
     *
     * @return array{0: array{plugins: string[], themes: string[]}|null, 1: ?string}
     */
    private function activeFromDb(string $wpRoot): array
    {
        $exec = $this->sqlExecutor();
        if ($exec === null) {
            $why = Lang::t('لا اتصال بقاعدة البيانات{0} — تعذّر تحديد المفعَّل، ولا يُخمَّن', ($this->dbError() !== null ? ' (' . $this->dbError() . ')' : ''));
            $this->note($why);
            return [null, $why];
        }
        $cfg = $this->readSmall($wpRoot . '/wp-config.php', 262144)
            ?? $this->readSmall(dirname($wpRoot) . '/wp-config.php', 262144);
        if ($cfg === null) {
            $why = Lang::t('wp-config.php غير مقروء — لا اسم قاعدة ولا بادئة جداول');
            return [null, $why];
        }
        [$db, $prefix] = self::parseDbIdentity($cfg);
        if ($db === null) {
            $why = Lang::t('لم يُقرأ DB_NAME من wp-config.php (تعريف غير معتاد؟) — تعذّر تحديد المفعَّل');
            $this->note($why);
            return [null, $why];
        }
        $sql = sprintf(
            "SELECT option_name, option_value FROM `%s`.`%soptions`"
            . " WHERE option_name IN ('active_plugins','template','stylesheet')",
            str_replace('`', '', $db), str_replace('`', '', $prefix)
        );
        try {
            $rows = $exec($sql);
        } catch (Throwable $e) {
            $rows = null;
        }
        if (!is_array($rows)) {
            $why = Lang::t('فشل الاستعلام على قاعدة {0} (جدول {1}options غير موجود أو لا صلاحية) — تعذّر تحديد المفعَّل', $db, $prefix);
            $this->note($why);
            return [null, $why];
        }
        $plugins = [];
        $themes  = [];
        foreach ($rows as $r) {
            $k = (string) ($r[0] ?? '');
            $v = (string) ($r[1] ?? '');
            if ($k === 'active_plugins') {
                foreach (self::unserializeList($v) as $entry) {
                    $plugins[] = strtolower(explode('/', $entry)[0]);
                }
            } elseif ($k === 'template' || $k === 'stylesheet') {
                $themes[] = strtolower($v);
            }
        }
        if ($rows === []) {
            $why = Lang::t('جدول {0}options في {1} لا يحوي active_plugins — تعذّر تحديد المفعَّل', $prefix, $db);
            return [null, $why];
        }
        return [['plugins' => array_values(array_unique($plugins)),
                 'themes'  => array_values(array_unique($themes))], null];
    }

    /**
     * المنفّذ الفعلي للاستعلام: المحقون، أو المبني على DbDiagnostics، أو null.
     *
     * @return callable|null
     */
    private function sqlExecutor(): ?callable
    {
        if ($this->sql !== null) {
            return $this->sql;
        }
        if (!$this->sqlAuto) {
            return null;   // تعطيل صريح (sql => null)
        }
        if (!$this->dbTried) {
            $this->dbTried = true;
            try {
                $this->db = new DbDiagnostics(['root' => $this->root, 'now' => $this->now,
                    'cache_file' => null, 'php_cache_file' => null]);
                if (($this->db->connectionInfo()['method'] ?? null) === null) {
                    $this->db = null;
                }
            } catch (Throwable $e) {
                $this->db = null;
            }
        }
        $db = $this->db;
        return $db === null ? null : static fn (string $q): ?array => $db->query($q);
    }

    private function dbMethod(): ?string
    {
        $this->sqlExecutor();
        if ($this->sql !== null) {
            return 'injected';
        }
        return $this->db === null ? null : (string) ($this->db->connectionInfo()['method'] ?? '');
    }

    private function dbError(): ?string
    {
        if (!$this->dbTried || $this->db !== null) {
            return null;
        }
        try {
            $probe = new DbDiagnostics(['root' => $this->root, 'cache_file' => null, 'php_cache_file' => null]);
            $err   = $probe->connectionInfo()['error'] ?? null;
            return is_string($err) && $err !== '' ? $err : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * اسم القاعدة وبادئة الجداول فقط — لا كلمة مرور ولا مستخدم يُقرأ من wp-config.php.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function parseDbIdentity(string $src): array
    {
        $db = preg_match('/define\s*\(\s*[\'"]DB_NAME[\'"]\s*,\s*[\'"]([A-Za-z0-9_$-]{1,64})[\'"]\s*\)/', $src, $m)
            ? $m[1] : null;
        $prefix = preg_match('/\$table_prefix\s*=\s*[\'"]([A-Za-z0-9_]{0,32})[\'"]/', $src, $p) ? $p[1] : 'wp_';
        return [$db, $prefix];
    }

    /** قراءة قائمة PHP مُسلسَلة بلا unserialize() (لا نُفكّ كائنات من بيانات موقع) @return string[] */
    public static function unserializeList(string $s): array
    {
        $out = [];
        if (preg_match_all('/s:\d+:"([^"]{1,255})"/', $s, $m)) {
            foreach ($m[1] as $v) {
                if (str_ends_with(strtolower($v), '.php')) {
                    $out[] = $v;
                }
            }
        }
        return $out;
    }

    // ── 6) ملفات مكشوفة عبر HTTP ─────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function exposedFiles(string $domain): array
    {
        if (!$this->httpProbe) {
            return ['available' => false, 'checked' => 0, 'found' => [],
                'reason' => Lang::t('طلبات الفحص عبر HTTP مُعطَّلة في هذه الجلسة')];
        }
        if ($domain === '' || !preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/i', $domain)) {
            return ['available' => false, 'checked' => 0, 'found' => [], 'reason' => Lang::t('اسم دومين غير صالح')];
        }
        $found   = [];
        $checked = 0;
        $failed  = 0;
        foreach (self::EXPOSED_PATHS as $path) {
            if ($this->elapsedMs() > $this->budgetMs) {
                break;
            }
            // ?cache-buster: الملف المحذوف يظل يُخدَم من كاش Nginx — طلب بمعامل جديد يتجاوزه
            $res = $this->httpGet('http://' . $domain . $path . '?raad=' . bin2hex(random_bytes(4)));
            $checked++;
            if ($res === null) {
                $failed++;
                continue;
            }
            if ($res['status'] === 200 && $res['body'] !== '') {
                $found[] = ['path' => $path, 'status' => $res['status'], 'bytes' => strlen($res['body'])];
            }
        }
        return [
            'available' => $checked > $failed,
            'checked'   => $checked,
            'failed'    => $failed,
            'found'     => $found,
            'reason'    => $checked === $failed && $checked > 0 ? Lang::t('كل طلبات الفحص فشلت (لا وصول HTTP من السيرفر لنفسه؟)') : null,
        ];
    }

    /**
     * طلب HTTP بسيط — curl إن توفّر وإلا stream context. لا يتبع إعادة التوجيه هنا:
     * «مكشوف» يعني 200 على نفس العنوان، لا 200 بعد تحويل إلى الصفحة الرئيسية.
     *
     * @return array{status: int, body: string}|null
     */
    private function httpGet(string $url): ?array
    {
        $this->httpRequests++;
        if ($this->http !== null) {
            $r = ($this->http)($url);
            if (!is_array($r) || !isset($r['status'])) {
                return null;
            }
            $body = (string) ($r['body'] ?? '');
            $this->bytesRead += strlen($body);
            return ['status' => (int) $r['status'], 'body' => $body];
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT        => self::HTTP_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Raad-SecurityScan/1.0 (+https://nasaqcloud.com/raad/)',
                CURLOPT_MAXREDIRS      => 0,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if (!is_string($body) || $code === 0) {
                return null;
            }
            $this->bytesRead += strlen($body);
            return ['status' => $code, 'body' => $body];
        }
        $ctx  = stream_context_create(['http' => ['timeout' => self::HTTP_TIMEOUT, 'follow_location' => 0,
            'ignore_errors' => true, 'user_agent' => 'Raad-SecurityScan/1.0'],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $body = @file_get_contents($url, false, $ctx);
        if (!is_string($body)) {
            return null;
        }
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $code = (int) $m[1];
            }
        }
        $this->bytesRead += strlen($body);
        return $code === 0 ? null : ['status' => $code, 'body' => $body];
    }

    // ── 7) وضع التحصين ───────────────────────────────────────────────────────

    /**
     * ما هو سارٍ على مستوى السيرفر: disable_functions لكل إصدار PHP، وبنود طبقة Nginx.
     *
     * @return array<string, mixed>
     */
    public function serverPosture(): array
    {
        $php = [];
        foreach (@glob($this->p('/opt/cpanel') . '/ea-php*/root/etc/php.d') ?: [] as $d) {
            if (!preg_match('~/(ea-php\d{2,3})/root/etc/php\.d$~', $d, $m)) {
                continue;
            }
            $ver = $m[1];
            $ini = $this->readSmall("/opt/cpanel/{$ver}/root/etc/php.d/zz-raad-security.ini", 65536);
            $funcs = null;
            $level = null;
            if ($ini !== null) {
                if (preg_match('/^\s*disable_functions\s*=\s*(.+)$/m', $ini, $f)) {
                    $funcs = array_values(array_filter(array_map('trim', explode(',', trim($f[1])))));
                }
                if (preg_match('/Security Level:\s*(strict|balanced|wp-safe)/', $ini, $l)) {
                    $level = $l[1];
                }
            }
            $php[$ver] = [
                'version'       => $ver,
                'label'         => PhpDiagnostics::versionLabel($ver),
                'raad_ini'      => $ini !== null,
                'level'         => $level,
                'disabled'      => $funcs,
                'disabled_count' => $funcs === null ? 0 : count($funcs),
            ];
        }
        ksort($php);

        $ws = $this->webserverSettings();
        return [
            'php'              => array_values($php),
            'php_versions'     => count($php),
            'disable_functions_level' => self::commonLevel($php),
            // available=false يعني «تعذّر التحقق» لا «مطفأ»: قراءة فاشلة لا تُقدَّم حكماً
            'webserver_available' => $ws['available'],
            'webserver'        => $ws['values'],
            'webserver_source' => $ws['source'],
            'install_dir'      => $this->installDir,
            'nginx_active'     => $ws['nginx_active'],
            'nginx_result'     => $ws['nginx_result'],
        ];
    }

    /**
     * المستوى الموحَّد — null إن كان إصدار واحد بلا تحصين أو بمستوى مختلف.
     * «محصَّن بمستوى wp-safe» لا يجوز أن تُقال وإصدار على السيرفر بلا أي تحصين: موقع
     * يعمل على ذلك الإصدار مكشوف تماماً، والرقم الموحَّد يخفي ذلك.
     *
     * @param array<string, array<string, mixed>> $php
     */
    private static function commonLevel(array $php): ?string
    {
        if ($php === []) {
            return null;
        }
        $levels = [];
        foreach ($php as $p) {
            if (($p['raad_ini'] ?? null) !== true || $p['level'] === null) {
                return null;
            }
            $levels[(string) $p['level']] = true;
        }
        return count($levels) === 1 ? (string) array_key_first($levels) : null;
    }

    /**
     * قيم إعدادات الويب سيرفر الفعلية: الافتراضية من المخطط ثم المحفوظة ثم ما طُبِّق فعلاً.
     * (ما طُبِّق فعلاً هو الحقيقة: إعداد محفوظ لم يُولَّد بعد ليس سارياً.)
     *
     * @return array{available: bool, values: array<string, mixed>, source: string,
     *               nginx_active: ?bool, nginx_result: ?string}
     */
    private function webserverSettings(): array
    {
        $dir = $this->installDir;
        if ($dir === null) {
            $this->note(Lang::t('وضع التحصين: مجلد التثبيت مُعطَّل في هذه الجلسة — تعذّر التحقق من بنود طبقة Nginx'));
            return ['available' => false, 'values' => [], 'source' => Lang::t('تعذّر التحقق (مجلد التثبيت مُعطَّل)'),
                'nginx_active' => null, 'nginx_result' => null];
        }
        $values = [];
        $schema = self::readJson($dir . '/config/webserver.schema.json');
        if (!is_array($schema['settings'] ?? null)) {
            // بلا المخطط لا نعرف حتى الافتراضيات — فلا نقول «مطفأ» ولا «مُفعَّل»
            $this->note(Lang::t('وضع التحصين: لم يُقرأ {0}/config/webserver.schema.json — تعذّر التحقق من بنود طبقة Nginx', $dir));
            return ['available' => false, 'values' => [], 'source' => Lang::t('تعذّر التحقق (المخطط غير مقروء)'),
                'nginx_active' => null, 'nginx_result' => null];
        }
        foreach ($schema['settings'] as $k => $def) {
            $values[(string) $k] = $def['default'] ?? null;
        }
        $source = Lang::t('الافتراضية');
        $saved  = self::readJson($dir . '/config/webserver.json');
        if (is_array($saved)) {
            foreach ($saved as $k => $v) {
                if (array_key_exists((string) $k, $values)) {
                    $values[(string) $k] = $v;
                }
            }
            $source = Lang::t('المحفوظة (webserver.json)');
        }
        $state  = self::readJson($dir . '/data/webserver_state.json');
        $active = null;
        $result = null;
        if (is_array($state)) {
            $active = is_bool($state['pattern_active'] ?? null) ? $state['pattern_active'] : null;
            $result = is_string($state['result'] ?? null) ? $state['result'] : null;
            if (is_array($state['effective'] ?? null)) {
                foreach ($state['effective'] as $k => $v) {
                    if (array_key_exists((string) $k, $values)) {
                        $values[(string) $k] = $v;
                    }
                }
                $source = Lang::t('الفعلية (آخر توليد ناجح)');
            }
        }
        return ['available' => true, 'values' => $values, 'source' => $source,
            'nginx_active' => $active, 'nginx_result' => $result];
    }

    /**
     * بنود التحصين لهذا الموقع.
     *
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function sitePosture(string $wpRoot, array $server): array
    {
        $cfg = $this->readSmall($wpRoot . '/wp-config.php', 262144)
            ?? $this->readSmall(dirname($wpRoot) . '/wp-config.php', 262144);
        $flag = static function (string $name) use ($cfg): ?bool {
            if ($cfg === null) {
                return null;
            }
            $clean = preg_replace('~/\*.*?\*/~s', '', $cfg) ?? $cfg;
            $clean = preg_replace('~^\s*(?://|#).*$~m', '', $clean) ?? $clean;
            return (bool) preg_match(
                '/define\s*\(\s*[\'"]' . $name . '[\'"]\s*,\s*(?:true|1|[\'"](?:true|1)[\'"])\s*\)/i', $clean);
        };
        $wsOk = ($server['webserver_available'] ?? null) === true;
        $ws   = $wsOk && is_array($server['webserver'] ?? null) ? $server['webserver'] : [];
        return [
            'posture_available'   => $wsOk,
            'wp_config_readable'  => $cfg !== null,
            'disallow_file_edit'  => $flag('DISALLOW_FILE_EDIT'),
            'disallow_file_mods'  => $flag('DISALLOW_FILE_MODS'),
            // بنود طبقة Nginx تسري على كل المواقع معاً (المولّد يكتب ملفاً واحداً)
            'uploads_php_blocked' => ($ws['wp_hardening'] ?? null) === true ? true : (($ws['wp_hardening'] ?? null) === false ? false : null),
            'sensitive_denied'    => ($ws['wp_hardening'] ?? null) === true ? true : (($ws['wp_hardening'] ?? null) === false ? false : null),
            'xmlrpc_blocked'      => is_bool($ws['block_xmlrpc'] ?? null) ? $ws['block_xmlrpc'] : null,
            'user_enum_blocked'   => is_bool($ws['block_user_enumeration'] ?? null) ? $ws['block_user_enumeration'] : null,
            'login_rate_limit'    => is_bool($ws['login_rate_limit'] ?? null) ? $ws['login_rate_limit'] : null,
        ];
    }

    // ── قواعد النتائج: كل قاعدة نص عربي + خطورة + أرقام الدليل ───────────────

    /**
     * @param array<int, array<string, mixed>> $sites
     * @param array<string, mixed> $server
     * @return array<int, array<string, mixed>>
     */
    private function findings(array $sites, array $server): array
    {
        $out = [];
        // كل نتيجة تحمل domain صريحاً و scope يفرّق «موقع بعينه» عن «على مستوى السيرفر».
        // الحقل الفارغ على سيرفر فيه عدة مواقع يجعل المخرجات بلا قيمة: لا يعرف المشغّل
        // أي موقع يُصلح.
        $add = static function (array $f) use (&$out): void {
            $out[] = $f + ['domain' => null, 'scope' => 'server', 'evidence' => [], 'advice' => null];
        };

        // ── على مستوى السيرفر ──
        $lvl = $server['disable_functions_level'] ?? null;
        $noIni = array_values(array_filter($server['php'], static fn (array $p): bool => $p['raad_ini'] !== true));
        if ($server['php_versions'] > 0 && count($noIni) === (int) $server['php_versions']) {
            $add(['id' => 'disable_functions_missing', 'severity' => 'warning',
                'title' => Lang::t('الدوال الخطيرة غير معطَّلة في أي إصدار PHP'),
                'detail' => Lang::t('بلا disable_functions يستطيع أي ملف PHP مزروع تنفيذ أوامر على السيرفر (exec، shell_exec، system…). طبّق «الحماية الأساسية» بمستوى wp-safe على الأقل.'),
                'evidence' => [Lang::t('إصدارات PHP') => (int) $server['php_versions'], Lang::t('بلا ملف رعد') => count($noIni)]]);
        } elseif (count($noIni) > 0) {
            $add(['id' => 'disable_functions_partial', 'severity' => 'info',
                'title' => Lang::t('الدوال الخطيرة معطَّلة في بعض إصدارات PHP لا كلها'),
                'detail' => Lang::t('موقع يعمل على إصدار غير محصَّن يبقى مكشوفاً حتى لو حُصِّنت باقي الإصدارات.'),
                'evidence' => [Lang::t('بلا ملف رعد') => implode(', ', array_column($noIni, 'label'))]]);
        } elseif ($lvl !== null) {
            $add(['id' => 'disable_functions_ok', 'severity' => 'ok',
                'title' => Lang::t('الدوال الخطيرة معطَّلة في كل إصدارات PHP (المستوى: {0})', $lvl),
                'detail' => Lang::t('لا يمنع هذا باباً خلفياً لا يحتاج تنفيذ أوامر (كاتب ملفات، منشئ مستخدم مدير) — لكنه يقطع أشهر الطرق.'),
                'evidence' => [Lang::t('إصدارات') => (int) $server['php_versions']]]);
        }

        $ws = is_array($server['webserver'] ?? null) ? $server['webserver'] : [];
        if (($server['webserver_available'] ?? null) !== true) {
            $add(['id' => 'posture_unknown', 'severity' => 'info',
                'title' => Lang::t('تعذّر التحقق من بنود التحصين في طبقة Nginx'),
                'detail' => Lang::t('لم تُقرأ إعدادات الويب سيرفر، فلا يُقال إن البنود مُفعَّلة ولا إنها مطفأة. افتح «الحماية الأساسية» لرؤية الحالة، أو تحقق من مسار التثبيت.'),
                'evidence' => [Lang::t('مجلد التثبيت') => (string) ($server['install_dir'] ?? '—'),
                    Lang::t('الحالة') => (string) ($server['webserver_source'] ?? '—')]]);
        } elseif (($ws['wp_hardening'] ?? null) !== true) {
            $add(['id' => 'nginx_wp_hardening_off', 'severity' => 'warning',
                'title' => Lang::t('تحصين ووردبريس في طبقة Nginx غير مُفعَّل'),
                'detail' => Lang::t('بلا هذا البند يمكن استدعاء أي ملف PHP مزروع في wp-content/uploads، وتُقرأ ملفات مثل wp-config.php.bak و*.sql من الإنترنت مباشرة.'),
                'evidence' => [Lang::t('مصدر القيم') => (string) ($server['webserver_source'] ?? '—')]]);
        }
        if (($server['nginx_active'] ?? null) === false) {
            $add(['id' => 'nginx_not_active', 'severity' => 'info',
                'title' => Lang::t('نمط Nginx أمام Apache غير مفعَّل — بنود طبقة Nginx لا تسري'),
                'detail' => Lang::t('بنود التحصين المكتوبة في إعداد Nginx لا تُطبَّق إلا في هذا النمط. في نمط Apache وحده يكتب رعد الحماية في مجلد userdata المدعوم من cPanel بدلاً منها.')]);
        }

        // ── لكل موقع ──
        foreach ($sites as $s) {
            $d = (string) $s['domain'];
            if (($s['scanned'] ?? true) !== true) {
                $sev = (string) ($s['skip_severity'] ?? 'warning');
                $add(['id' => 'site_not_scanned', 'severity' => $sev === 'info' ? 'info' : 'warning',
                    'domain' => $d, 'scope' => 'site',
                    'title' => $sev === 'info'
                        ? Lang::t('لم يُفحص: {0} (خارج نطاق الفحص)', $d)
                        : Lang::t('⚠ لم يُفحص: {0} — لا تقرأ غيابه على أنه سليم', $d),
                    'detail' => (string) ($s['skip_reason'] ?? Lang::t('بلا سبب مسجَّل')),
                    'evidence' => [Lang::t('الجذر') => (string) ($s['docroot'] ?? '—'),
                        Lang::t('المستخدم') => (string) ($s['user'] ?? '—'),
                        Lang::t('مصدر الاكتشاف') => (string) ($s['discovered_in'] ?? '—')],
                    'advice' => $sev === 'info' ? null
                        : Lang::t('موقع لم يُفحص ليس موقعاً سليماً. أصلِح السبب أعلاه ثم أعد الفحص.')]);
                continue;
            }
            $core = $s['core'];
            if ($core['available'] === true && ((int) $core['modified_count'] > 0 || (int) $core['missing_count'] > 0)) {
                $add(['id' => 'core_modified', 'severity' => 'critical', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('ملفات نواة ووردبريس لا تطابق البصمات الرسمية'),
                    'detail' => Lang::t('أي حرف مُغيَّر في ملف نواة يعني تدخّلاً: الأبواب الخلفية تُزرع هنا لأن أحداً لا يراجعها. قارن الملفات المذكورة بنسخة نظيفة من نفس الإصدار، واستبدل النواة كاملةً عند الشك.'),
                    'evidence' => [Lang::t('الإصدار') => (string) $core['version'], Lang::t('ملفات مفحوصة') => (int) $core['checked'],
                        Lang::t('معدَّلة') => (int) $core['modified_count'], Lang::t('مفقودة') => (int) $core['missing_count'],
                        Lang::t('أمثلة') => implode(', ', array_slice(array_merge($core['modified'], $core['missing']), 0, 8))],
                    'advice' => Lang::t('بعد أي حذف أو استبدال: فرّغ كاش Nginx ثم تحقق بطلب جديد — الملف المحذوف يظل يُخدَم من الكاش.')]);
            } elseif ($core['available'] === true) {
                $add(['id' => 'core_clean', 'severity' => 'ok', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('نواة ووردبريس سليمة 100% مقابل البصمات الرسمية'),
                    'detail' => Lang::t('هذا دليل قاطع أن النواة لم تُمسّ. لا يقول شيئاً عن ملفات الإضافات والقوالب: لا بصمات رسمية لها.'),
                    'evidence' => [Lang::t('الإصدار') => (string) $core['version'], Lang::t('ملفات مفحوصة') => (int) $core['checked'],
                        Lang::t('معدَّلة') => 0, Lang::t('مفقودة') => 0]]);
            } else {
                $add(['id' => 'core_unknown', 'severity' => 'info', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('فحص سلامة النواة لم يُجرَ'),
                    'detail' => Lang::t('{0} — غياب النتيجة ليس دليل سلامة.', (string) $core['reason'])]);
            }

            $own = $s['ownership'];
            if ($own['available'] === true && (int) $own['total'] > 0) {
                $top = $own['anomalies'][0] ?? null;
                $add(['id' => 'ownership_anomaly', 'severity' => 'warning', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('ملفات في الموقع بمالك غير مستخدم الموقع'),
                    'detail' => Lang::t('ووردبريس يعمل بصلاحية مستخدم الموقع عبر PHP-FPM، فلا يستطيع حذف ولا تحديث ملفٍ يملكه غيره. إضافة لا تُحدَّث هي ثغرة مستقبلية. والملكية الخاطئة نفسها إشارة تدخّل (أداة تعمل بصلاحية root ثبَّتت شيئاً خارج ووردبريس).'),
                    'evidence' => [Lang::t('المستخدم المتوقَّع') => (string) $own['expected_user'],
                        Lang::t('عدد الملفات') => (int) $own['total'],
                        Lang::t('أكبر مالك دخيل') => $top !== null ? (string) $top['owner'] . ' (' . (int) $top['count'] . ')' : '—',
                        Lang::t('أمثلة') => $top !== null ? implode(', ', array_slice($top['paths'], 0, 5)) : '—'],
                    'advice' => Lang::t('العلاج الصحيح تصحيح الملكية لا الحذف: chown -R <user>:<user> على المسارات المذكورة. حذف إضافة يحتاجها الموقع يكسره.')]);
            }

            $upAll    = is_array($s['uploads_php']) ? $s['uploads_php'] : [];
            $upReal   = array_values(array_filter($upAll, static fn (array $f): bool => $f['benign'] !== true));
            $upGuards = array_values(array_filter($upAll, static fn (array $f): bool => $f['benign'] === true));
            if ($upReal !== []) {
                $add(['id' => 'uploads_php', 'severity' => 'critical', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('ملفات PHP فيها كود داخل wp-content/uploads'),
                    'detail' => Lang::t('مجلد الرفع هو الموضع الأشهر للأبواب الخلفية: المهاجم يرفع ملفاً ثم يستدعيه مباشرة. حوارس المجلدات الفارغة مستبعدة من هذه النتيجة — ما هنا فيه كود فعلاً. بعض الإضافات الشرعية تضع ملفاً واحداً هناك، فافحص كل مسار قبل الحذف.'),
                    'evidence' => [Lang::t('العدد') => count($upReal),
                        Lang::t('المسارات') => implode(', ', array_slice(array_column($upReal, 'path'), 0, 6))],
                    'advice' => Lang::t('فعّل منع تنفيذ PHP في uploads من «الحماية الأساسية»: يوقف الاستدعاء فوراً دون حذف شيء.')]);
            }
            if ($upGuards !== []) {
                // Yoast وغيرها تضع index.php فارغاً لمنع سرد المجلد. الصياح عليه بـ«حرج»
                // يُعلِّم المالك تجاهل الفاحص، وذلك أغلى من أي فائدة.
                $add(['id' => 'uploads_php_guards', 'severity' => 'info', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('حوارس مجلدات معتادة في uploads (ليست أبواباً خلفية)'),
                    'detail' => Lang::t('ملفات index.php فارغة أو فيها تعليق فقط، تضعها ووردبريس وإضافات مثل Yoast لمنع سرد محتويات المجلد. لا كود قابل للتنفيذ فيها، ولا إجراء مطلوب.'),
                    'evidence' => [Lang::t('العدد') => count($upGuards),
                        Lang::t('المسارات') => implode(', ', array_slice(array_column($upGuards, 'path'), 0, 6))]]);
            }

            $wr = $s['webroot_php'];
            if (($wr['files'] ?? []) !== []) {
                $loaders = array_values(array_filter($wr['files'], static fn (array $f): bool => $f['loads_wp'] === true));
                $add(['id' => 'webroot_foreign_php', 'severity' => $loaders !== [] ? 'critical' : 'warning', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('ملفات PHP في جذر الموقع ليست من ووردبريس'),
                    'detail' => $loaders !== []
                        ? Lang::t('أحد هذه الملفات يُحمِّل ووردبريس كاملاً (wp-load.php) بلا current_user_can ولا nonce: أي زائر على الإنترنت ينفّذه بكامل صلاحيات ووردبريس. هذا بابٌ مفتوح وإن لم يكن خبيثاً.')
                        : Lang::t('سكربتات «أداة لمرة واحدة» تُنسى في الجذر. كل واحد منها سطح هجوم بلا مقابل.'),
                    'evidence' => [Lang::t('العدد') => count($wr['files']), Lang::t('المصدر') => (string) $wr['source'],
                        Lang::t('الملفات') => implode(', ', array_column($wr['files'], 'file')),
                        Lang::t('يُحمِّل ووردبريس بلا تحقق') => $loaders !== [] ? implode(', ', array_column($loaders, 'file')) : Lang::t('لا')],
                    'advice' => Lang::t('انقله خارج الجذر العام أو احذفه، ثم فرّغ الكاش وتحقق أن الطلب يرد 404.')]);
            }

            if ($s['backslash'] !== []) {
                $add(['id' => 'backslash_files', 'severity' => 'warning', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('أسماء ملفات فيها شرطة عكسية — رفع إضافة مكسور'),
                    'detail' => Lang::t('ZIP أُنشئ على ويندوز وفُكّ على لينكس: صارت «\\» جزءاً من اسم الملف لا فاصل مجلدات. النتيجة ملفات PHP مكشوفة للاستدعاء المباشر في مجلد لا يعرضه ووردبريس إطلاقاً.'),
                    'evidence' => [Lang::t('العدد') => count($s['backslash']), Lang::t('أمثلة') => implode(' | ', array_slice($s['backslash'], 0, 4))],
                    'advice' => Lang::t('بعد أي رفع يدوي تحقق أن المجلد ظهر في قائمة الإضافات. إن لم يظهر فالرفع مكسور — احذفه وأعد الرفع.')]);
            }

            if ($s['hidden_dirs'] !== []) {
                $add(['id' => 'hidden_plugin_dirs', 'severity' => 'warning', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('مجلدات في wp-content/plugins لا يعرضها ووردبريس'),
                    'detail' => Lang::t('بلا ترويسة «Plugin Name:» لا يراها ووردبريس إضافةً فلا تُحدَّث ولا تُحذف من اللوحة، لكن ملفات PHP فيها تبقى قابلة للاستدعاء مباشرة من الإنترنت خارج ووردبريس.'),
                    'evidence' => [Lang::t('العدد') => count($s['hidden_dirs']),
                        Lang::t('المجلدات') => implode(', ', array_column($s['hidden_dirs'], 'slug')),
                        Lang::t('ملفات PHP') => array_sum(array_column($s['hidden_dirs'], 'php_files'))]]);
            }

            // غير المستخدم — فقط حين نعرف المفعَّل يقيناً
            if ($s['active_source'] === null) {
                $add(['id' => 'active_unknown', 'severity' => 'info', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('تحديد الإضافات والقوالب المفعَّلة غير متاح'),
                    'detail' => Lang::t('المفعَّل يُقرأ من قاعدة بيانات الموقع. بلا ذلك لا نستطيع تمييز «غير المستخدم»، ولا نخمّنه: الجرد أدناه كل ما على القرص.'),
                    'evidence' => [Lang::t('السبب') => (string) ($s['active_reason'] ?? Lang::t('غير مسجَّل'))]]);
            } else {
                $unused = [];
                foreach (array_merge($s['plugins'], $s['themes']) as $it) {
                    if ($it['active'] === false) {
                        $unused[] = ($it['kind'] === 'theme' ? Lang::t('قالب ') : Lang::t('إضافة ')) . $it['slug']
                            . ($it['version'] !== null ? ' ' . $it['version'] : '');
                    }
                }
                if ($unused !== []) {
                    $add(['id' => 'unused_components', 'severity' => 'warning', 'domain' => $d, 'scope' => 'site',
                        'title' => Lang::t('إضافات/قوالب مثبَّتة وغير مستخدمة'),
                        'detail' => Lang::t('معطَّل ≠ آمن. ثغرات تضمين الملفات (LFI) في القوالب تُستغل بطلب ملف القالب مباشرةً بلا حاجة لتفعيله — وجود الملفات على القرص هو الخطر لا تفعيلها. كل مكوَّن غير مستخدم سطح هجوم بلا مقابل.'),
                        'evidence' => [Lang::t('العدد') => count($unused), Lang::t('القائمة') => implode(' · ', array_slice($unused, 0, 10))],
                        'advice' => Lang::t('احذف ما لا تستخدم بدل تعطيله، بعد نسخة احتياطية.')]);
                }
            }

            $vulnItems = [];
            foreach (array_merge($s['plugins'], $s['themes']) as $it) {
                foreach ($it['vulns'] as $v) {
                    $vulnItems[] = $it['slug'] . ($it['version'] !== null ? " {$it['version']}" : '') . ': ' . $v['title'];
                }
            }
            if ($vulnItems !== []) {
                $add(['id' => 'known_vulns', 'severity' => 'critical', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('ثغرات منشورة رصدها WP Toolkit على مكوَّنات مثبَّتة'),
                    'detail' => Lang::t('هذه ثغرات معروفة ومنشورة، لا تخمين. معظم الاختراقات تدخل من هنا بالضبط: إضافة أو قالب معروف الثغرة ولم يُحدَّث.'),
                    'evidence' => [Lang::t('العدد') => count($vulnItems), Lang::t('القائمة') => implode(' · ', array_slice($vulnItems, 0, 8))],
                    'advice' => Lang::t('حدِّث المكوَّن، أو احذفه إن لم تستخدمه. إن تعذّر التحديث من ووردبريس فافحص ملكية الملفات.')]);
            }

            $ex = $s['exposed'];
            if (($ex['found'] ?? []) !== []) {
                $add(['id' => 'exposed_files', 'severity' => 'critical', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('ملفات حساسة تردّ 200 على الإنترنت'),
                    'detail' => Lang::t('طُلبت هذه المسارات فعلاً من خارج الموقع وردّت محتوى. نسخة wp-config أو .env تعني كلمة مرور قاعدة البيانات في يد أي زائر.'),
                    'evidence' => [Lang::t('العدد') => count($ex['found']),
                        Lang::t('المسارات') => implode(', ', array_column($ex['found'], 'path'))],
                    'advice' => Lang::t('احذف الملف أو انقله خارج الجذر، ثم فرّغ الكاش وأعد الطلب — حذف الملف وحده لا يكفي خلف كاش.')]);
            }

            $h = $s['hardening'];
            if ($h['disallow_file_edit'] === false) {
                $add(['id' => 'file_edit_allowed', 'severity' => 'warning', 'domain' => $d, 'scope' => 'site',
                    'title' => Lang::t('محرِّر الملفات في لوحة ووردبريس مفتوح'),
                    'detail' => Lang::t('بعد سرقة حساب مدير واحد يصبح زرع كود مسألة لصق في المحرِّر. DISALLOW_FILE_EDIT يقطع أسهل طريق لذلك ولا يؤثر على تشغيل الموقع.'),
                    'evidence' => ['DISALLOW_FILE_EDIT' => Lang::t('غير معرَّف')]]);
            }
        }

        // الترتيب: الأخطر أولاً، ثم ثبات الترتيب بالمعرّف والموقع
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];
        usort($out, static function (array $a, array $b) use ($rank): int {
            return [$rank[$a['severity']] ?? 9, (string) $a['id'], (string) ($a['domain'] ?? '')]
                <=> [$rank[$b['severity']] ?? 9, (string) $b['id'], (string) ($b['domain'] ?? '')];
        });
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $sites
     * @param array<int, array<string, mixed>> $findings
     * @return array<string, mixed>
     */
    public static function summarize(array $sites, array $findings): array
    {
        $bySev = ['critical' => 0, 'warning' => 0, 'info' => 0, 'ok' => 0];
        foreach ($findings as $f) {
            $s = (string) ($f['severity'] ?? '');
            if (isset($bySev[$s])) {
                $bySev[$s]++;
            }
        }
        $coreClean = 0;
        $coreBad   = 0;
        $scanned   = 0;
        $unscanned = 0;
        foreach ($sites as $s) {
            if (($s['scanned'] ?? true) === true) {
                $scanned++;
            } else {
                $unscanned++;
            }
            if (!is_array($s['core'] ?? null) || ($s['core']['available'] ?? false) !== true) {
                continue;
            }
            if ((int) ($s['core']['modified_count'] ?? 0) + (int) ($s['core']['missing_count'] ?? 0) > 0) {
                $coreBad++;
            } else {
                $coreClean++;
            }
        }
        return [
            'by_severity'  => $bySev,
            'sites'        => count($sites),
            'sites_scanned'   => $scanned,
            'sites_unscanned' => $unscanned,
            'core_clean'   => $coreClean,
            'core_flagged' => $coreBad,
            // الصدق في الواجهة: هذه حدود الأداة لا تفاصيل تُجمَّل
            'cannot'       => [
                Lang::t('لا يضمن كشف باب خلفي مكتوب داخل كود إضافة أو قالب — لا بصمات رسمية لها.'),
                Lang::t('لا ينظّف موقعاً مخترقاً ولا يحذف شيئاً: الفحص قراءة فقط.'),
                Lang::t('لا يغني عن تحديث الإضافات — معظم الاختراقات تدخل من إضافة معروفة الثغرة.'),
                Lang::t('بعد أي حذف أو تصحيح: فرّغ الكاش ثم تحقق بطلب جديد، وإلا بقي المحتوى الخطر يُخدَم.'),
                Lang::t('موقع لم يُفحص (بسبب مذكور في جدول المواقع) ليس موقعاً سليماً — راجع كل صف فيه «لم يُفحص».'),
            ],
        ];
    }
}
