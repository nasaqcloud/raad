<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * CloakingScan — «فحص التمويه وتسميم الخريطة»: هل يُخدَم موقعك محتوى مختلفاً حسب الهوية؟
 *
 * هذا هو الفرق الجوهري لرعد. عائلة البرمجيات الخبيثة التي تصيب مواقع الأخبار العربية:
 *   - تزرع مقالات سبام فيها روابط لمتاجر صينية؛
 *   - **تُموِّه**: تخدم السبام لـ Googlebot فيُفهرَس، وتُظهر لصاحب الموقع موقعاً نظيفاً تماماً؛
 *   - **تُحوِّل زوّار الجوال فقط**، فلا يرى المالك شيئاً على سطح المكتب أبداً؛
 *   - تُسمِّم sitemap.xml بعناوين سبام؛
 *   - تُدمِّر ترتيب الموقع في جوجل، ويُكتشف الأمر بعد أشهر من هبوط الترتيب لا من أي فحص.
 *
 * لا إضافة ووردبريس تكشف هذا بثبات، لأن البرمجية تعمل **داخل نفس الطلب الذي تخدعه**
 * وتعرف المدير المسجَّل. ورعد يجلس في طبقة Nginx أمام كل شيء، فيستطيع طلب نفس العنوان
 * بهويات مختلفة ويقارن — وهذا بعينه ما يهزم التمويه.
 *
 * ملاحظة صدق: نرسل User-Agent الخاص بـ Googlebot بأنفسنا. التحقق الحقيقي من أن زائراً
 * *هو* Googlebot يتطلب DNS عكسياً — لكننا نحن السيرفر، والهدف هنا أن نرى ما يراه Googlebot
 * لا أن نتحقق من هويته. برمجية التمويه تصدّق الـ UA لأنها هي أيضاً لا تتحقق منه.
 *
 * منفصل عن فحص الملفات (SecurityScan) لأنه يحتاج طلبات HTTP حيّة متعددة وهو أبطأ بكثير:
 * **يُطلب صراحةً أو يُجدوَل، ولا يُشغَّل أبداً داخل تحميل صفحة سلبي.**
 *
 * **الافتراضي تنبيه فقط — لا حظر تلقائي.** كاشف جديد له إنذارات كاذبة بالضرورة، وحجب
 * صفحات المالك نفسه أسوأ من الإصابة. الحظر إعداد منفصل يُفعَّل صراحةً.
 */
final class CloakingScan
{
    /** الهويات التي يُطلب بها كل عنوان — الترتيب ثابت والمقارنة تتخذ desktop مرجعاً */
    public const IDENTITIES = [
        'desktop' => [
            'label' => 'متصفح سطح مكتب',
            'ua'    => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        ],
        'googlebot' => [
            'label' => 'Googlebot',
            'ua'    => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        ],
        'mobile' => [
            'label' => 'متصفح جوال',
            'ua'    => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1',
        ],
        'none' => [
            'label' => 'بلا User-Agent',
            'ua'    => null,
        ],
    ];

    public const BASELINE = 'desktop';

    /** أقصى عدد عناوين مقالات تُفحص لكل موقع (زيادة = طلبات أكثر بلا فائدة تشخيصية) */
    public const MAX_URLS = 5;
    /** مهلة ناعمة كلية (ms) */
    public const BUDGET_MS = 120000;
    /** فرق طول الجسم المعتبر دلالة تمويه: نسبة + حد أدنى بالبايت (كي لا ينبّه طابع زمني) */
    public const LEN_DIFF_RATIO = 0.25;
    public const LEN_DIFF_MIN   = 512;
    /** أقصى عدد مضيفين خارجيين معروضين */
    public const MAX_HOSTS = 15;
    /** أقصى ما يُقرأ من sitemap.xml (بايت) */
    public const SITEMAP_MAX_BYTES = 4194304;
    /** زيادة عدد عناوين الخريطة التي تُعدّ قفزة مفاجئة (نسبة أو عدد مطلق) */
    public const SITEMAP_JUMP_RATIO = 0.25;
    public const SITEMAP_JUMP_MIN   = 50;
    /** أقصى ذيل يُقرأ من سجل وصول الدومين لاستخراج عناوين فعلية (بايت) */
    public const DOMLOG_MAX_BYTES = 1048576;

    private const DOMLOG_DIRS = ['/etc/apache2/logs/domlogs', '/usr/local/apache/domlogs'];

    /** محارف صينية/يابانية/كورية — إشارة قوية ورخيصة على موقع عربي/لاتيني */
    private const RE_CJK = '/[\x{3040}-\x{30FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}]/u';

    private string $root;
    private int $now;
    private ?string $cacheFile;
    private ?string $stateFile;
    private int $maxUrls;
    private int $budgetMs;
    private bool $blockEnabled;

    /** @var callable|null fn(string $url, ?string $ua): ?array{status:int, body:string, location:?string} */
    private $probe;
    /** @var callable|null */
    private $sites;

    /** @var string[] */
    private array $notes = [];
    private float $started = 0.0;
    private int $requests = 0;
    private int $bytesRead = 0;

    /**
     * @param array<string, mixed> $opts
     *   root, now
     *   cache_file   نتيجة آخر فحص تمويه (للعرض بلا إعادة تشغيل)
     *   state_file   بصمات sitemap المحفوظة للمقارنة بين الجلسات
     *   max_urls, budget_ms
     *   block        true لتفعيل الحظر التلقائي (الافتراضي false = تنبيه فقط)
     *   probe        callable(string $url, ?string $ua): ?array{status, body, location}
     *   sites        callable(): array — قائمة المواقع (الاختبارات)
     */
    public function __construct(array $opts = [])
    {
        $this->root         = rtrim((string) ($opts['root'] ?? ''), '/');
        $this->now          = (int) ($opts['now'] ?? time());
        $this->cacheFile    = isset($opts['cache_file']) ? (string) $opts['cache_file'] : null;
        $this->stateFile    = isset($opts['state_file']) ? (string) $opts['state_file'] : null;
        $this->maxUrls      = max(1, (int) ($opts['max_urls'] ?? self::MAX_URLS));
        $this->budgetMs     = max(2000, (int) ($opts['budget_ms'] ?? self::BUDGET_MS));
        $this->blockEnabled = ($opts['block'] ?? false) === true;
        $this->probe        = isset($opts['probe']) && is_callable($opts['probe']) ? $opts['probe'] : null;
        $this->sites        = isset($opts['sites']) && is_callable($opts['sites']) ? $opts['sites'] : null;
    }

    /** آخر نتيجة محفوظة بلا تشغيل أي طلب HTTP — هذا ما تعرضه الصفحة عند التحميل */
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

    /**
     * الفحص الحيّ — يُستدعى من POST /api/security/cloaking أو من cron فقط.
     *
     * @param string|null $only دومين واحد بعينه (null = كل مواقع ووردبريس)
     * @return array<string, mixed>
     */
    public function run(?string $only = null): array
    {
        $this->started   = microtime(true);
        $this->notes     = [];
        $this->requests  = 0;
        $this->bytesRead = 0;

        // siteRoots() يعيد كل مرشَّح ومعه skip_reason — نفحص الصالح فقط، ونسجّل المستبعد
        // في ملاحظة بسببه بدل إسقاطه بصمت (نفس درس فحص الملفات).
        $all   = $this->siteList();
        $sites = [];
        foreach ($all as $c) {
            if ($only !== null && ($c['domain'] ?? null) !== $only) {
                continue;
            }
            $skip = $c['skip_reason'] ?? null;
            if (is_string($skip) && $skip !== '') {
                $this->note(Lang::t('{0}: لم يُفحص للتمويه — {1}', ($c['domain'] ?? '?'), $skip));
                continue;
            }
            if (empty($c['is_wordpress'])) {
                if ($only !== null) {
                    $this->note(Lang::t('{0}: ليس موقع ووردبريس — فحص التمويه خاص بووردبريس', ($c['domain'] ?? '?')));
                }
                continue;
            }
            $sites[] = $c;
        }
        if ($sites === []) {
            $this->note($only !== null
                ? Lang::t('لا موقع ووردبريس بالدومين «{0}»', $only)
                : Lang::t('لا مواقع ووردبريس على هذا السيرفر — لا شيء نفحصه'));
        }

        $state   = $this->loadState();
        $results = [];
        foreach ($sites as $s) {
            if ($this->elapsedMs() > $this->budgetMs) {
                $this->note(Lang::t('نفدت مهلة فحص التمويه — بعض المواقع لم تُفحص'));
                break;
            }
            $results[] = $this->scanSite($s, $state);
        }
        $this->saveState($state);

        $findings = $this->findings($results);
        $data = [
            'generated_at' => date('c', $this->now),
            'duration_ms'  => $this->elapsedMs(),
            // الافتراضي تنبيه فقط — تقوله الواجهة بالحرف ولا تخفيه
            'mode'          => $this->blockEnabled ? 'block' : 'alert_only',
            'alert_only'    => !$this->blockEnabled,
            'actions_taken' => [],
            'identities'   => array_map(
                static fn (array $i): array => ['label' => Lang::t($i['label']), 'ua' => $i['ua']],
                self::IDENTITIES
            ),
            'sites'        => $results,
            'findings'     => $findings,
            'disclaimer'   => Lang::t('نرسل User-Agent الخاص بـ Googlebot بأنفسنا. التحقق الحقيقي من أن الزائر هو Googlebot يحتاج DNS عكسياً — لكن المقصود هنا أن نرى ما يراه Googlebot، وبرمجية التمويه نفسها تصدّق الـ UA بلا تحقق.'),
            'notes'        => $this->notes,
            'stats'        => ['sites' => count($results), 'http_requests' => $this->requests, 'bytes_read' => $this->bytesRead],
        ];
        $this->writeCache($data);
        return $data + ['cached' => false, 'cache_age_s' => 0];
    }

    // ── موقع واحد ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function scanSite(array $site, array &$state): array
    {
        $domain = (string) ($site['domain'] ?? '');
        $sitemap = $this->sitemap($domain, $state);
        $urls    = $this->pickUrls($domain, $sitemap['urls'], $site);

        $pages = [];
        foreach ($urls as $u) {
            if ($this->elapsedMs() > $this->budgetMs) {
                break;
            }
            $pages[] = $this->probeUrl($domain, $u);
        }

        return [
            'domain'  => $domain,
            'urls'    => array_column($pages, 'url'),
            'pages'   => $pages,
            'sitemap' => $sitemap['report'],
        ];
    }

    /**
     * عناوين الفحص: الصفحة الرئيسية دائماً، ثم عيّنة من الخريطة وإلا من سجل الوصول.
     *
     * @param string[] $sitemapUrls
     * @param array<string, mixed> $site
     * @return string[]
     */
    private function pickUrls(string $domain, array $sitemapUrls, array $site): array
    {
        $urls = ['/'];
        foreach ($sitemapUrls as $u) {
            $path = self::pathOf($u, $domain);
            if ($path !== null && $path !== '/' && !in_array($path, $urls, true)) {
                $urls[] = $path;
            }
            if (count($urls) > $this->maxUrls) {
                break;
            }
        }
        if (count($urls) === 1) {
            foreach ($this->domlogPaths($domain) as $path) {
                if (!in_array($path, $urls, true)) {
                    $urls[] = $path;
                }
                if (count($urls) > $this->maxUrls) {
                    break;
                }
            }
        }
        if (count($urls) === 1) {
            $this->note(Lang::t('{0}: لم يُعثر على عناوين مقالات (لا خريطة ولا سجل وصول) — فُحصت الصفحة الرئيسية فقط', $domain));
        }
        return array_slice($urls, 0, $this->maxUrls + 1);
    }

    /** المسار المحلي لعنوان من الخريطة إن كان على نفس الموقع */
    public static function pathOf(string $url, string $domain): ?string
    {
        $p = @parse_url($url);
        if (!is_array($p)) {
            return null;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host !== '' && $host !== strtolower($domain) && $host !== 'www.' . strtolower($domain)) {
            return null;
        }
        $path = (string) ($p['path'] ?? '/');
        if ($path === '' || $path[0] !== '/' || strlen($path) > 512) {
            return null;
        }
        return $path . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /** عناوين صفحات فعلية من ذيل سجل وصول الدومين (ردود 200 لصفحات لا ملفات) @return string[] */
    private function domlogPaths(string $domain): array
    {
        $raw = null;
        foreach (self::DOMLOG_DIRS as $d) {
            $f = $this->root . $d . '/' . $domain;
            if (@is_file($f) && @is_readable($f)) {
                $size = (int) (@filesize($f) ?: 0);
                $fh   = @fopen($f, 'rb');
                if ($fh === false) {
                    continue;
                }
                if ($size > self::DOMLOG_MAX_BYTES) {
                    @fseek($fh, $size - self::DOMLOG_MAX_BYTES);
                    @fgets($fh);
                }
                $raw = (string) @stream_get_contents($fh);
                @fclose($fh);
                $this->bytesRead += strlen($raw);
                break;
            }
        }
        if ($raw === null) {
            return [];
        }
        $counts = [];
        foreach (explode("\n", $raw) as $line) {
            if (!preg_match('/"GET (\S+) HTTP\/[0-9.]+" 200 /', $line, $m)) {
                continue;
            }
            $path = $m[1];
            if (strlen($path) > 300 || preg_match('~\.(?:css|js|png|jpe?g|gif|webp|svg|ico|woff2?|ttf|mp4|pdf|xml|txt)(?:\?|$)~i', $path)
                || str_starts_with($path, '/wp-admin') || str_starts_with($path, '/wp-json')
                || str_starts_with($path, '/wp-login') || $path === '/') {
                continue;
            }
            $counts[$path] = ($counts[$path] ?? 0) + 1;
        }
        arsort($counts);
        return array_slice(array_keys($counts), 0, $this->maxUrls);
    }

    // ── طلب عنوان واحد بكل الهويات ومقارنتها ────────────────────────────────

    /** @return array<string, mixed> */
    private function probeUrl(string $domain, string $path): array
    {
        $ids = [];
        foreach (self::IDENTITIES as $key => $id) {
            $res = $this->fetch('http://' . $domain . $path, $id['ua']);
            $ids[$key] = $res === null
                ? ['ok' => false, 'reason' => Lang::t('فشل الطلب')]
                : self::describe($res, $domain);
        }
        return ['url' => $path, 'identities' => $ids, 'flags' => self::compare($ids, $domain)];
    }

    /**
     * وصف الرد: الحالة، التحويل، الطول، العنوان، وجود CJK، والمضيفون الخارجيون.
     *
     * @param array{status:int, body:string, location:?string} $res
     * @return array<string, mixed>
     */
    public static function describe(array $res, string $domain): array
    {
        $body  = (string) $res['body'];
        $title = preg_match('~<title[^>]*>(.*?)</title>~is', $body, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null;
        $loc   = $res['location'] ?? null;
        $extRedirect = null;
        if (is_string($loc) && $loc !== '') {
            $h = strtolower((string) (@parse_url($loc, PHP_URL_HOST) ?: ''));
            if ($h !== '' && $h !== strtolower($domain) && $h !== 'www.' . strtolower($domain)) {
                $extRedirect = $h;
            }
        }
        return [
            'ok'            => true,
            'status'        => (int) $res['status'],
            'location'      => is_string($loc) && $loc !== '' ? substr($loc, 0, 512) : null,
            'external_redirect' => $extRedirect,
            'bytes'         => strlen($body),
            'title'         => $title !== null ? (mb_strlen($title) > 160 ? mb_substr($title, 0, 160) . '…' : $title) : null,
            'cjk'           => (bool) preg_match(self::RE_CJK, $body),
            'cjk_samples'   => self::cjkSamples($body),
            'external_hosts' => self::externalHosts($body, $domain),
        ];
    }

    /** @return string[] */
    public static function cjkSamples(string $body): array
    {
        if (!preg_match_all('/[\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}]{2,}/u', $body, $m)) {
            return [];
        }
        return array_slice(array_values(array_unique($m[0])), 0, 5);
    }

    /**
     * مضيفو الروابط الخارجة مع عدد الروابط لكل مضيف — مُجمَّعة كي يبرز نطاق سبام جديد.
     *
     * @return array<int, array{host: string, count: int}>
     */
    public static function externalHosts(string $body, string $domain): array
    {
        if (!preg_match_all('~\bhref\s*=\s*["\']?(https?://[^"\'>\s]{4,512})~i', $body, $m)) {
            return [];
        }
        $self   = strtolower($domain);
        $counts = [];
        foreach ($m[1] as $href) {
            $h = strtolower((string) (@parse_url($href, PHP_URL_HOST) ?: ''));
            if ($h === '' || $h === $self || $h === 'www.' . $self || str_ends_with($h, '.' . $self)) {
                continue;
            }
            $counts[$h] = ($counts[$h] ?? 0) + 1;
        }
        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, self::MAX_HOSTS, true) as $h => $n) {
            $out[] = ['host' => $h, 'count' => $n];
        }
        return $out;
    }

    /**
     * المقارنة بين الهويات — كل راية نص عربي + الهوية المسؤولة + الدليل.
     *
     * @param array<string, array<string, mixed>> $ids
     * @return array<int, array<string, mixed>>
     */
    public static function compare(array $ids, string $domain): array
    {
        $flags = [];
        $base  = ($ids[self::BASELINE]['ok'] ?? false) === true ? $ids[self::BASELINE] : null;

        foreach ($ids as $key => $d) {
            if (($d['ok'] ?? false) !== true || $key === self::BASELINE) {
                continue;
            }
            $label = Lang::t(self::IDENTITIES[$key]['label'] ?? $key);

            // تحويل إلى مضيف خارجي لهوية واحدة فقط = تحويل زوّار الجوال الشهير
            if ($d['external_redirect'] !== null && ($base === null || $base['external_redirect'] === null)) {
                $flags[] = ['id' => 'external_redirect', 'severity' => 'critical', 'identity' => $key,
                    'title' => Lang::t('تحويل إلى مضيف خارجي يظهر لـ«{0}» وحده', $label),
                    'evidence' => [Lang::t('المضيف') => (string) $d['external_redirect'], Lang::t('الحالة') => (int) $d['status'],
                        Lang::t('الوجهة') => (string) $d['location']]];
            }
            if ($base !== null && (int) $d['status'] !== (int) $base['status']) {
                $flags[] = ['id' => 'status_mismatch', 'severity' => 'warning', 'identity' => $key,
                    'title' => Lang::t('رمز استجابة مختلف لـ«{0}»', $label),
                    'evidence' => [Lang::t('سطح المكتب') => (int) $base['status'], $label => (int) $d['status']]];
            }
            if ($base !== null && $base['title'] !== null && $d['title'] !== null && $d['title'] !== $base['title']) {
                $flags[] = ['id' => 'title_mismatch', 'severity' => 'critical', 'identity' => $key,
                    'title' => Lang::t('عنوان الصفحة (title) مختلف لـ«{0}» — بصمة التمويه', $label),
                    'evidence' => [Lang::t('سطح المكتب') => (string) $base['title'], $label => (string) $d['title']]];
            }
            if ($base !== null && (int) $base['bytes'] > 0) {
                $diff = abs((int) $d['bytes'] - (int) $base['bytes']);
                if ($diff >= self::LEN_DIFF_MIN && $diff / max(1, (int) $base['bytes']) >= self::LEN_DIFF_RATIO) {
                    $flags[] = ['id' => 'length_mismatch', 'severity' => 'warning', 'identity' => $key,
                        'title' => Lang::t('حجم الصفحة يختلف جوهرياً لـ«{0}»', $label),
                        'evidence' => [Lang::t('سطح المكتب بايت') => (int) $base['bytes'], Lang::t('{0} بايت', $label) => (int) $d['bytes'],
                            Lang::t('الفرق %') => (int) round(100 * $diff / max(1, (int) $base['bytes']))]];
                }
            }
        }

        // CJK: إشارة قوية على موقع عربي/لاتيني — نذكر الهوية التي ظهرت لها
        foreach ($ids as $key => $d) {
            if (($d['ok'] ?? false) !== true || ($d['cjk'] ?? false) !== true) {
                continue;
            }
            $label = Lang::t(self::IDENTITIES[$key]['label'] ?? $key);
            $only  = ($base === null || ($base['cjk'] ?? false) !== true) && $key !== self::BASELINE;
            $flags[] = ['id' => 'cjk_content', 'severity' => 'critical', 'identity' => $key,
                'title' => $only
                    ? Lang::t('محارف صينية/يابانية/كورية تظهر لـ«{0}» وحده على موقع عربي', $label)
                    : Lang::t('محارف صينية/يابانية/كورية في محتوى الموقع'),
                'evidence' => [Lang::t('الهوية') => $label, Lang::t('أمثلة') => implode(' · ', (array) ($d['cjk_samples'] ?? []))]];
        }

        // مضيف خارجي يظهر لهوية ولا يظهر لسطح المكتب = روابط سبام مموَّهة
        if ($base !== null) {
            $baseHosts = array_column((array) $base['external_hosts'], 'host');
            foreach ($ids as $key => $d) {
                if (($d['ok'] ?? false) !== true || $key === self::BASELINE) {
                    continue;
                }
                $extra = array_values(array_diff(array_column((array) $d['external_hosts'], 'host'), $baseHosts));
                if ($extra === []) {
                    continue;
                }
                $label = Lang::t(self::IDENTITIES[$key]['label'] ?? $key);
                $flags[] = ['id' => 'hidden_outbound_links', 'severity' => 'critical', 'identity' => $key,
                    'title' => Lang::t('روابط خارجة تظهر لـ«{0}» ولا تظهر لسطح المكتب', $label),
                    'evidence' => [Lang::t('العدد') => count($extra), Lang::t('المضيفون') => implode(', ', array_slice($extra, 0, 8))]];
            }
        }
        return $flags;
    }

    // ── sitemap.xml: بصمة تُقارَن بين الجلسات ────────────────────────────────

    /**
     * يجلب الخريطة، يبصمها (عدد العناوين + hash)، ويقارنها بآخر بصمة محفوظة.
     *
     * @param array<string, mixed> $state
     * @return array{urls: string[], report: array<string, mixed>}
     */
    private function sitemap(string $domain, array &$state): array
    {
        $res = $this->fetch('http://' . $domain . '/sitemap.xml', self::IDENTITIES['googlebot']['ua']);
        if ($res === null || $res['status'] !== 200 || $res['body'] === '') {
            return ['urls' => [], 'report' => ['available' => false, 'status' => $res['status'] ?? null,
                'reason' => Lang::t('لا sitemap.xml يرد 200 على هذا الدومين (أو الخريطة باسم آخر)')]];
        }
        $locs = self::parseSitemap($res['body']);
        $ext  = [];
        foreach ($locs as $u) {
            $h = strtolower((string) (@parse_url($u, PHP_URL_HOST) ?: ''));
            if ($h !== '' && $h !== strtolower($domain) && $h !== 'www.' . strtolower($domain)
                && !str_ends_with($h, '.' . strtolower($domain))) {
                $ext[$h] = ($ext[$h] ?? 0) + 1;
            }
        }
        arsort($ext);
        $sorted = $locs;
        sort($sorted);
        $hash = sha1(implode("\n", $sorted));
        $prev = is_array($state[$domain] ?? null) ? $state[$domain] : null;

        $jump = null;
        if ($prev !== null && is_int($prev['count'] ?? null)) {
            $delta = count($locs) - (int) $prev['count'];
            if ($delta >= self::SITEMAP_JUMP_MIN
                || ($prev['count'] > 0 && $delta / max(1, (int) $prev['count']) >= self::SITEMAP_JUMP_RATIO && $delta > 0)) {
                $jump = $delta;
            }
        }
        $report = [
            'available'      => true,
            'status'         => 200,
            'url_count'      => count($locs),
            'hash'           => $hash,
            'external_hosts' => array_map(static fn (string $h, int $n): array => ['host' => $h, 'count' => $n],
                array_slice(array_keys($ext), 0, self::MAX_HOSTS), array_slice(array_values($ext), 0, self::MAX_HOSTS)),
            'previous'       => $prev === null ? null : ['count' => (int) $prev['count'], 'hash' => (string) ($prev['hash'] ?? ''),
                'at' => (int) ($prev['at'] ?? 0)],
            'changed'        => $prev !== null && ($prev['hash'] ?? null) !== $hash,
            'count_jump'     => $jump,
            'first_run'      => $prev === null,
        ];
        $state[$domain] = ['count' => count($locs), 'hash' => $hash, 'at' => $this->now];
        return ['urls' => $locs, 'report' => $report];
    }

    /** عناوين <loc> من خريطة أو فهرس خرائط (بلا محلّل XML: نص فقط، لا كيانات خارجية) @return string[] */
    public static function parseSitemap(string $xml): array
    {
        if (strlen($xml) > self::SITEMAP_MAX_BYTES) {
            $xml = substr($xml, 0, self::SITEMAP_MAX_BYTES);
        }
        if (!preg_match_all('~<loc>\s*([^<\s]{4,2048})\s*</loc>~i', $xml, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $u) {
            $u = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('~^https?://~i', $u)) {
                $out[$u] = true;
            }
        }
        return array_keys($out);
    }

    /** @return array<string, mixed> */
    private function loadState(): array
    {
        if ($this->stateFile === null || !is_file($this->stateFile)) {
            return [];
        }
        $raw = @file_get_contents($this->stateFile);
        $j   = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($j) ? $j : [];
    }

    /** @param array<string, mixed> $state */
    private function saveState(array $state): void
    {
        if ($this->stateFile === null) {
            return;
        }
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return;
        }
        $tmp = $dir . '/.sitemap_state.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $this->stateFile)) {
                @unlink($tmp);
            }
        }
    }

    // ── النتائج ─────────────────────────────────────────────────────────────

    /**
     * @param array<int, array<string, mixed>> $sites
     * @return array<int, array<string, mixed>>
     */
    private function findings(array $sites): array
    {
        $out = [];
        foreach ($sites as $s) {
            $domain = (string) $s['domain'];
            $seen   = [];
            foreach ($s['pages'] as $page) {
                foreach ($page['flags'] as $f) {
                    $out[] = $f + ['domain' => $domain, 'scope' => 'site', 'url' => (string) $page['url'],
                        'advice' => Lang::t('لا تحجب تلقائياً قبل التحقق: افتح العنوان نفسه بمتصفح ثم بأداة «عرض كما يرى Googlebot». إن ثبُتت الإصابة فالعلاج في الموقع لا في طبقة الحظر.')];
                    $seen[$f['id']] = true;
                }
            }
            $sm = $s['sitemap'];
            if (($sm['available'] ?? false) === true) {
                if (($sm['external_hosts'] ?? []) !== []) {
                    $out[] = ['id' => 'sitemap_external_hosts', 'severity' => 'critical', 'domain' => $domain, 'scope' => 'site', 'url' => '/sitemap.xml',
                        'identity' => 'googlebot',
                        'title' => Lang::t('sitemap.xml يحتوي عناوين على مضيفين خارجيين'),
                        'evidence' => [Lang::t('العدد') => count($sm['external_hosts']),
                            Lang::t('المضيفون') => implode(', ', array_column($sm['external_hosts'], 'host')),
                            Lang::t('عدد عناوين الخريطة') => (int) $sm['url_count']],
                        'advice' => Lang::t('خريطة سليمة لا تذكر إلا عناوين موقعك. أي مضيف آخر فيها تسميم مباشر لفهرسة جوجل.')];
                }
                if (($sm['count_jump'] ?? null) !== null) {
                    $out[] = ['id' => 'sitemap_jump', 'severity' => 'warning', 'domain' => $domain, 'scope' => 'site', 'url' => '/sitemap.xml',
                        'identity' => 'googlebot',
                        'title' => Lang::t('قفزة مفاجئة في عدد عناوين sitemap.xml'),
                        'evidence' => [Lang::t('الآن') => (int) $sm['url_count'],
                            Lang::t('سابقاً') => (int) ($sm['previous']['count'] ?? 0), Lang::t('الزيادة') => (int) $sm['count_jump']],
                        'advice' => Lang::t('إن لم تنشر هذا العدد من المقالات فعلاً، فالعناوين الزائدة مزروعة.')];
                } elseif (($sm['first_run'] ?? false) === true) {
                    $out[] = ['id' => 'sitemap_baseline', 'severity' => 'info', 'domain' => $domain, 'scope' => 'site', 'url' => '/sitemap.xml',
                        'identity' => 'googlebot',
                        'title' => Lang::t('سُجِّلت بصمة sitemap.xml المرجعية'),
                        'evidence' => [Lang::t('عدد العناوين') => (int) $sm['url_count'], Lang::t('البصمة') => substr((string) $sm['hash'], 0, 12)],
                        'advice' => Lang::t('المقارنة تبدأ من الفحص القادم: تُرصد القفزات والمضيفون الخارجيون الجدد.')];
                }
            }
            if ($seen === [] && ($sm['available'] ?? false) !== true) {
                continue;
            }
            if ($seen === []) {
                $out[] = ['id' => 'no_cloaking', 'severity' => 'ok', 'domain' => $domain, 'scope' => 'site', 'url' => '/',
                    'identity' => null,
                    'title' => Lang::t('لا فرق بين الهويات الأربع على العناوين المفحوصة'),
                    'evidence' => [Lang::t('عناوين مفحوصة') => count($s['pages']), Lang::t('هويات') => count(self::IDENTITIES)],
                    'advice' => Lang::t('هذا ليس ضماناً: التمويه قد يستهدف عناوين غير مفحوصة أو يعمل بفواصل زمنية.')];
            }
        }
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];
        usort($out, static fn (array $a, array $b): int =>
            [$rank[$a['severity']] ?? 9, (string) $a['domain'], (string) $a['id']]
            <=> [$rank[$b['severity']] ?? 9, (string) $b['domain'], (string) $b['id']]);
        return $out;
    }

    // ── أدوات ───────────────────────────────────────────────────────────────

    /**
     * طلب واحد بهوية واحدة. لا يتبع إعادة التوجيه: التحويل نفسه هو الدليل المطلوب.
     *
     * @return array{status:int, body:string, location:?string}|null
     */
    private function fetch(string $url, ?string $ua): ?array
    {
        $this->requests++;
        if ($this->probe !== null) {
            $r = ($this->probe)($url, $ua);
            if (!is_array($r) || !isset($r['status'])) {
                return null;
            }
            $body = (string) ($r['body'] ?? '');
            $this->bytesRead += strlen($body);
            return ['status' => (int) $r['status'], 'body' => $body,
                'location' => isset($r['location']) && is_string($r['location']) ? $r['location'] : null];
        }
        if (!function_exists('curl_init')) {
            $this->note(Lang::t('إضافة curl غير متاحة في PHP — فحص التمويه يحتاجها'));
            return null;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $headers = ['Accept: text/html,application/xhtml+xml'];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => $headers,
            // «بلا User-Agent» تعني فعلاً بلا الترويسة، لا UA فارغاً
            CURLOPT_USERAGENT      => $ua ?? '',
        ]);
        if ($ua === null) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, ['User-Agent;']));
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hlen = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        if (!is_string($raw) || $code === 0) {
            return null;
        }
        $head = substr($raw, 0, $hlen);
        $body = substr($raw, $hlen);
        $loc  = preg_match('/^location:\s*(\S+)/im', $head, $m) ? $m[1] : null;
        $this->bytesRead += strlen($raw);
        return ['status' => $code, 'body' => $body, 'location' => $loc];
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
        $tmp = $dir . '/.cloaking_scan.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $this->cacheFile)) {
                @unlink($tmp);
            }
        }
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

    /** @return string[] */
    public function notes(): array
    {
        return $this->notes;
    }
}
