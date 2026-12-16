<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;

/**
 * CachePurge — مسح كاش Nginx لرابط واحد أو لدومين واحد، بلا وحدة ngx_cache_purge.
 *
 * nginx يخزّن كل رد في ملف اسمه md5(مفتاح الكاش) تحت levels=1:2:
 *   <zone>/<آخر محرف>/<المحرفان قبله>/<md5>
 * ويكتب المفتاح نفسه نصًّا في رأس الملف («\nKEY: <المفتاح>\n»). لذلك:
 *   - مسح رابط: نحسب المسار مباشرة من المفتاح (لا مسح للمجلد، O(1)).
 *   - مسح دومين: نمرّ على ملفات الكاش ونقرأ سطر KEY من رأس كل ملف.
 * حذف ملف الكاش أثناء عمل nginx آمن: الطلب التالي يجده مفقودًا فيعامله MISS.
 *
 * مفاتيح رعد (nginx_sync.php):
 *   raad_dynamic: "$raad_mobile$scheme$host$request_uri"  ($raad_mobile = "" أو "m_")
 *   raad_static:  "$scheme$host$request_uri"
 * لا فاصل بين scheme والدومين في المفتاح، فلا نحلّله: نطابق البادئات الأربع الصريحة
 * (""|m_) × (http|https) + الدومين + "/" لكل دومين مطلوب.
 *
 * لا مسار في هذه الفئة يُبنى من مدخلات المستخدم: المسارات من md5 أو من المرور على
 * مجلد الكاش نفسه، والروابط تمر على parseUrl() الصارمة.
 */
final class CachePurge
{
    /** المنطقة ← هل فيها نسخة جوال منفصلة (m_) */
    public const ZONES = ['raad_dynamic' => true, 'raad_static' => false];

    /** أقصى طول لرابط يُقبل للمسح */
    public const MAX_URL = 2048;

    /** ما نقرؤه من رأس ملف الكاش بحثًا عن سطر KEY */
    private const HEADER_BYTES = 16384;

    public function __construct(private readonly string $cacheRoot = '/var/cache/nginx')
    {
    }

    /**
     * رابط http(s) كامل ← [host, uri]. الدومين بأحرف صغيرة بلا منفذ 80/443، والـ uri كما
     * سيرسله المتصفح (مسار + استعلام، بلا #). أي شيء آخر InvalidArgumentException.
     *
     * @return array{host: string, uri: string}
     */
    public static function parseUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url)) {
            throw new InvalidArgumentException('invalid url');
        }
        if (!preg_match('#^https?://([^/?\#]+)([^\#]*)#i', $url, $m)) {
            throw new InvalidArgumentException('url must start with http:// or https://');
        }
        $host = strtolower($m[1]);
        if (str_contains($host, '@')) {
            throw new InvalidArgumentException('url must not contain credentials');
        }
        $host = preg_replace('/:(80|443)$/', '', $host) ?? $host;
        if (!self::validHost($host)) {
            throw new InvalidArgumentException('invalid host in url');
        }
        $uri = $m[2] === '' ? '/' : $m[2];
        if ($uri[0] !== '/') {
            // «http://a.com?x» ⇒ المتصفح يرسل «/?x»
            $uri = '/' . $uri;
        }
        return ['host' => $host, 'uri' => $uri];
    }

    /** اسم دومين صالح بنقطة واحدة على الأقل (punycode للأسماء غير اللاتينية)، بلا حرف بدل */
    public static function validHost(string $host): bool
    {
        return strlen($host) <= 253
            && (bool) preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $host);
    }

    /**
     * صيغ الـ URI التي قد يكون المتصفح أرسلها: الترميز بالنسبة المئوية قد يأتي بحروف
     * صغيرة (روابط ووردبريس: %d9%85) أو كبيرة (المتصفح حين يكتب الزائر الرابط العربي).
     * كل صيغة مفتاح كاش مختلف.
     *
     * @return list<string>
     */
    public static function uriVariants(string $uri): array
    {
        $lower = preg_replace_callback('/%[0-9A-Fa-f]{2}/', static fn(array $m): string => strtolower($m[0]), $uri) ?? $uri;
        $upper = preg_replace_callback('/%[0-9A-Fa-f]{2}/', static fn(array $m): string => strtoupper($m[0]), $uri) ?? $uri;
        return array_values(array_unique([$uri, $lower, $upper]));
    }

    /**
     * كل مفاتيح الكاش الممكنة لرابط في منطقة واحدة.
     *
     * @return list<string>
     */
    public static function keysFor(string $host, string $uri, bool $mobile): array
    {
        $keys = [];
        foreach ($mobile ? ['', 'm_'] : [''] as $m) {
            foreach (['http', 'https'] as $scheme) {
                foreach (self::uriVariants($uri) as $u) {
                    $keys[] = $m . $scheme . $host . $u;
                }
            }
        }
        return $keys;
    }

    /** مسار ملف الكاش لمفتاح في منطقة بـ levels=1:2 (كما يحسبه nginx) */
    public static function cachePath(string $zoneDir, string $key): string
    {
        $md5 = md5($key);
        return rtrim($zoneDir, '/') . '/' . substr($md5, -1) . '/' . substr($md5, -3, 2) . '/' . $md5;
    }

    /**
     * مسح رابط واحد (كل نسخه: http/https، جوال/حاسوب، صيغ الترميز) من كل مناطق رعد.
     *
     * @return array{deleted: int, checked: int, host: string, uri: string}
     */
    public function purgeUrl(string $url): array
    {
        ['host' => $host, 'uri' => $uri] = self::parseUrl($url);
        $deleted = 0;
        $checked = 0;
        foreach (self::ZONES as $zone => $mobile) {
            $dir = $this->zoneDir($zone);
            if ($dir === null) {
                continue;
            }
            foreach (self::keysFor($host, $uri, $mobile) as $key) {
                $checked++;
                if ($this->unlinkCacheFile(self::cachePath($dir, $key))) {
                    $deleted++;
                }
            }
        }
        return ['deleted' => $deleted, 'checked' => $checked, 'host' => $host, 'uri' => $uri];
    }

    /**
     * مسح كل ما يخص دومينات بعينها (اختياريًا: ما يبدأ مساره بـ $pathPrefix فقط).
     * يمر على ملفات المنطقة ويقرأ سطر KEY من رأس كل ملف.
     *
     * @param list<string> $hosts
     * @return array{deleted: int, scanned: int}
     */
    public function purgeHosts(array $hosts, string $pathPrefix = ''): array
    {
        $prefixes = self::hostPrefixes($hosts, $pathPrefix);
        $deleted = 0;
        $scanned = 0;
        if ($prefixes === []) {
            return ['deleted' => 0, 'scanned' => 0];
        }
        foreach (array_keys(self::ZONES) as $zone) {
            $dir = $this->zoneDir($zone);
            if ($dir === null) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isLink() || !$file->isFile()) {
                    continue;
                }
                $scanned++;
                $key = self::readKey($file->getPathname());
                if ($key !== null && self::keyMatches($key, $prefixes) && $this->unlinkCacheFile($file->getPathname())) {
                    $deleted++;
                }
            }
        }
        return ['deleted' => $deleted, 'scanned' => $scanned];
    }

    /**
     * البادئات الصريحة لمطابقة المفاتيح: (""|m_) × (http|https) × الدومين + المسار.
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    public static function hostPrefixes(array $hosts, string $pathPrefix = ''): array
    {
        if ($pathPrefix !== '' && $pathPrefix[0] !== '/') {
            throw new InvalidArgumentException('path prefix must start with /');
        }
        $path = $pathPrefix === '' ? '/' : $pathPrefix;
        $out = [];
        foreach ($hosts as $h) {
            $h = strtolower(trim($h));
            if (!self::validHost($h)) {
                throw new InvalidArgumentException('invalid host');
            }
            foreach (['', 'm_'] as $m) {
                foreach (['http', 'https'] as $scheme) {
                    $out[] = $m . $scheme . $h . $path;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** @param list<string> $prefixes */
    public static function keyMatches(string $key, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (str_starts_with($key, $p)) {
                return true;
            }
        }
        return false;
    }

    /** سطر KEY من رأس ملف كاش nginx، أو null إن لم يوجد */
    public static function readKey(string $path): ?string
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $head = (string) fread($fh, self::HEADER_BYTES);
        fclose($fh);
        $p = strpos($head, "\nKEY: ");
        if ($p === false) {
            return null;
        }
        $p += 6;
        $e = strpos($head, "\n", $p);
        return $e === false ? null : substr($head, $p, $e - $p);
    }

    private function zoneDir(string $zone): ?string
    {
        $dir = rtrim($this->cacheRoot, '/') . '/' . $zone;
        return (is_dir($dir) && !is_link($dir)) ? $dir : null;
    }

    private function unlinkCacheFile(string $path): bool
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path)) {
            return false;
        }
        return @unlink($path);
    }
}
