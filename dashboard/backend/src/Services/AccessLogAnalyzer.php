<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * AccessLogAnalyzer — تحليل سجلات الوصول (قراءة فقط): من يضرب السيرفر، وأين، وبأي نتيجة.
 *
 * المصادر: سجل Nginx الموحّد لرعد (/var/log/nginx/access.log بصيغة raad التي تحمل الدومين
 * وحالة الكاش وزمن الرد) وسجلات Apache لكل دومين في domlogs (صيغة combined).
 * يُقرأ ذيل الملف فقط (MAX_BYTES) — السجل قد يكون عشرات الغيغابايت.
 *
 * المخرجات: توزيع رموز الحالة، أكثر IPs/روابط/دومينات، أكثر روابط 404 و5xx، أصناف البوتات
 * (محركات بحث، زواحف ذكاء اصطناعي، أدوات SEO، سكربتات)، IPs مشبوهة (wp-login/xmlrpc/مسح ملفات
 * حساسة)، نسبة إصابة الكاش وأبطأ الروابط (Nginx فقط)، وذروة الطلبات في الدقيقة.
 */
final class AccessLogAnalyzer
{
    public const MAX_BYTES   = 33554432;   // 32 MB من نهاية الملف
    public const MAX_LINES   = 400000;
    public const TOP         = 15;
    public const MAX_SOURCES = 500;

    public const NGINX_LOG   = '/var/log/nginx/access.log';
    public const DOMLOG_DIRS = ['/etc/apache2/logs/domlogs', '/usr/local/apache/domlogs'];

    /** أصناف البوتات: [الصنف => regex على User-Agent] — الترتيب مهم (الأول يفوز) */
    public const BOT_CLASSES = [
        'search' => '/googlebot|bingbot|yandex(bot|images)|applebot|duckduckbot|baiduspider|seznambot|google-inspectiontool|storebot-google|facebookexternalhit|twitterbot|linkedinbot|slurp/i',
        'ai'     => '/gptbot|chatgpt-user|oai-searchbot|claudebot|claude-web|anthropic-ai|ccbot|bytespider|perplexitybot|amazonbot|meta-externalagent|google-extended|cohere-ai|diffbot|imagesiftbot|timpibot|omgili/i',
        'seo'    => '/ahrefsbot|semrushbot|mj12bot|dotbot|petalbot|blexbot|dataforseobot|serpstatbot|megaindex|barkrowler|seokicks|linkdexbot/i',
        'script' => '/^(curl|wget|python-requests|python-urllib|go-http-client|libwww-perl|java\/|okhttp|axios|node-fetch|php\/|guzzlehttp|scrapy|httpclient|masscan|zgrab|nuclei|nikto|sqlmap)/i',
        'bot'    => '/bot|crawl|spider|scan|fetch|monitor|uptime|headless/i',
    ];

    /** مسارات تدل على مسح أو هجوم */
    private const PROBE_RE = '~/(\.env|\.git/|\.aws/|\.ssh/|wp-config\.php|phpmyadmin|pma/|adminer|vendor/phpunit|cgi-bin/|\.well-known/security|shell\.php|eval-stdin|xmlrpc\.php|wp-login\.php)~i';

    private string $root;

    public function __construct(string $root = '')
    {
        $this->root = rtrim($root, '/');
    }

    private function p(string $abs): string
    {
        return $this->root . $abs;
    }

    /**
     * المصادر المتاحة: nginx + ملف لكل دومين في domlogs (بلا bytes_log وftp وملفات الإزاحة).
     *
     * @return array<int, array{id: string, label: string, kind: string, size: int}>
     */
    public function sources(): array
    {
        $out = [];
        $ng  = $this->p(self::NGINX_LOG);
        if (@is_file($ng)) {
            $out[] = ['id' => 'nginx', 'label' => 'Nginx (' . Lang::t('كل الدومينات') . ')', 'kind' => 'nginx', 'size' => (int) @filesize($ng)];
        }
        foreach (self::DOMLOG_DIRS as $dir) {
            $d = $this->p($dir);
            if (!@is_dir($d) || is_link($d)) {
                continue;
            }
            $files = @scandir($d) ?: [];
            foreach ($files as $f) {
                if (!self::validDomlog($f) || !@is_file("{$d}/{$f}")) {
                    continue;
                }
                $out[] = ['id' => 'dom:' . $f, 'label' => $f, 'kind' => 'apache', 'size' => (int) @filesize("{$d}/{$f}")];
                if (count($out) >= self::MAX_SOURCES) {
                    break 2;
                }
            }
            break;   // أول مجلد موجود فقط (الثاني رابط رمزي للأول على cPanel)
        }
        usort($out, static fn (array $a, array $b): int => [$a['kind'] !== 'nginx', -$a['size']] <=> [$b['kind'] !== 'nginx', -$b['size']]);
        return $out;
    }

    /** اسم ملف domlog مقبول: دومين، اختيارياً -ssl_log، بلا مسارات ولا ملفات مساعدة */
    public static function validDomlog(string $f): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9.-]{0,252}\.[a-z0-9-]{2,63}(-ssl_log)?$/i', $f) === 1
            && !str_contains($f, '..')
            // ليست سجلات دومين: bytes_log، سجلات FTP وإزاحاتها، vhost الخاص بـ proxy-subdomains، النسخ
            && !preg_match('/(bytes_log|^ftp\.|ftpxferlog|\.offset|ftpsep$|^proxy-subdomains-vhost|\.localhost$|\.bkup$)/i', $f);
    }

    /** المسار المطلق لمعرّف مصدر — null لأي معرّف غير معروف (لا مسار من المستخدم أبداً) */
    public function pathFor(string $id): ?string
    {
        if ($id === 'nginx') {
            return self::NGINX_LOG;
        }
        if (str_starts_with($id, 'dom:')) {
            $f = substr($id, 4);
            if (!self::validDomlog($f)) {
                return null;
            }
            foreach (self::DOMLOG_DIRS as $dir) {
                if (@is_file($this->p("{$dir}/{$f}"))) {
                    return "{$dir}/{$f}";
                }
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function analyze(string $id): array
    {
        $path = $this->pathFor($id);
        if ($path === null) {
            throw new \InvalidArgumentException(Lang::t('مصدر سجل غير معروف'));
        }
        $abs  = $this->p($path);
        $size = (int) @filesize($abs);
        $fh   = @fopen($abs, 'rb');
        if ($fh === false) {
            throw new \RuntimeException(Lang::t('تعذّرت قراءة {0}', $path));
        }
        $start = max(0, $size - self::MAX_BYTES);
        if ($start > 0) {
            fseek($fh, $start);
            fgets($fh);   // سطر مقطوع
        }
        $r = self::analyzeStream($fh, $id === 'nginx' ? 'nginx' : 'apache');
        fclose($fh);
        return ['source' => $id, 'file' => $path, 'size_bytes' => $size, 'partial' => $start > 0,
                'read_bytes' => $size - $start] + $r;
    }

    /**
     * سطر سجل → حقول. يقبل صيغة raad (الطلب فيه scheme://host/uri) وcombined.
     *
     * @return array<string, mixed>|null
     */
    public static function parseLine(string $line): ?array
    {
        if (!preg_match('~^(\S+) \S+(?: \S+)? \[([^\]]+)\] "(\S+) (\S+)(?: [^"]*)?" (\d{3}) (\d+|-)(?: "((?:[^"\\\\]|\\\\.)*)" "((?:[^"\\\\]|\\\\.)*)")?(.*)$~', $line, $m)) {
            return null;
        }
        $url  = $m[4];
        $host = null;
        if (preg_match('~^https?://([^/]+)(/.*)?$~i', $url, $u)) {
            $host = strtolower($u[1]);
            $url  = $u[2] ?? '/';
        }
        $tail  = $m[9] ?? '';
        $cache = preg_match('/cache=(\S+)/', $tail, $c) ? $c[1] : null;
        $rt    = preg_match('/rt=([\d.]+)/', $tail, $t) ? (float) $t[1] : null;
        return [
            'ip' => $m[1], 'time' => $m[2], 'method' => $m[3], 'path' => $url, 'host' => $host,
            'status' => (int) $m[5], 'bytes' => $m[6] === '-' ? 0 : (int) $m[6],
            'ua' => $m[8] ?? '', 'cache' => ($cache === '-' ? null : $cache), 'rt' => $rt,
        ];
    }

    public static function botClass(string $ua): ?string
    {
        if (trim($ua) === '' || $ua === '-') {
            return 'empty';
        }
        foreach (self::BOT_CLASSES as $cls => $re) {
            if (preg_match($re, $ua) === 1) {
                return $cls;
            }
        }
        return null;
    }

    /**
     * @param resource $fh
     * @return array<string, mixed>
     */
    public static function analyzeStream($fh, string $kind): array
    {
        $n = 0; $bad = 0; $bytes = 0;
        $status = []; $ips = []; $paths = []; $hosts = []; $nf = []; $err = []; $uas = [];
        $bots = ['human' => 0, 'search' => 0, 'ai' => 0, 'seo' => 0, 'script' => 0, 'bot' => 0, 'empty' => 0];
        $probe = []; $login = []; $xmlrpc = [];
        $cacheHit = 0; $cacheAll = 0; $slow = [];
        $perMin = []; $first = null; $last = null;
        while (($line = fgets($fh)) !== false) {
            if ($n >= self::MAX_LINES) {
                break;
            }
            $f = self::parseLine(rtrim($line, "\r\n"));
            if ($f === null) {
                $bad++;
                continue;
            }
            $n++;
            $bytes += $f['bytes'];
            $s = $f['status'];
            $cls = intdiv($s, 100) . 'xx';
            $status[$cls] = ($status[$cls] ?? 0) + 1;
            $ips[$f['ip']] = ($ips[$f['ip']] ?? 0) + 1;
            $path = strtok($f['path'], '?') ?: '/';
            $key  = ($f['host'] !== null ? $f['host'] : '') . $path;
            $paths[$key] = ($paths[$key] ?? 0) + 1;
            if ($f['host'] !== null) {
                $hosts[$f['host']] = ($hosts[$f['host']] ?? 0) + 1;
            }
            if ($s === 404) {
                $nf[$key] = ($nf[$key] ?? 0) + 1;
            } elseif ($s >= 500) {
                $err[$key . ' [' . $s . ']'] = ($err[$key . ' [' . $s . ']'] ?? 0) + 1;
            }
            $bc = self::botClass($f['ua']);
            $bots[$bc ?? 'human']++;
            if ($bc !== null && $bc !== 'empty') {
                $name = self::uaName($f['ua']);
                $uas[$name] = ($uas[$name] ?? 0) + 1;
            }
            if (preg_match(self::PROBE_RE, $path, $pm)) {
                $what = strtolower($pm[1]);
                if ($what === 'wp-login.php' && $f['method'] === 'POST') {
                    $login[$f['ip']] = ($login[$f['ip']] ?? 0) + 1;
                } elseif ($what === 'xmlrpc.php' && $f['method'] === 'POST') {
                    $xmlrpc[$f['ip']] = ($xmlrpc[$f['ip']] ?? 0) + 1;
                } elseif ($what !== 'wp-login.php' && $what !== 'xmlrpc.php' && $s >= 400) {
                    $probe[$f['ip']] = ($probe[$f['ip']] ?? 0) + 1;
                }
            }
            if ($f['cache'] !== null) {
                $cacheAll++;
                if (in_array(strtoupper($f['cache']), ['HIT', 'STALE', 'UPDATING', 'REVALIDATED'], true)) {
                    $cacheHit++;
                }
            }
            if ($f['rt'] !== null && $f['rt'] > 0) {
                $sl = &$slow[$key];
                $sl ??= ['n' => 0, 't' => 0.0, 'max' => 0.0];
                $sl['n']++;
                $sl['t'] += $f['rt'];
                $sl['max'] = max($sl['max'], $f['rt']);
                unset($sl);
            }
            $min = substr($f['time'], 0, 17);   // 10/Dec/2026:10:00
            $perMin[$min] = ($perMin[$min] ?? 0) + 1;
            $first ??= $f['time'];
            $last = $f['time'];
        }
        $top = static function (array $a, int $k = self::TOP): array {
            arsort($a);
            $o = [];
            foreach (array_slice($a, 0, $k, true) as $name => $cnt) {
                $o[] = ['name' => (string) $name, 'count' => $cnt];
            }
            return $o;
        };
        $slowList = [];
        foreach ($slow as $k => $v) {
            if ($v['n'] >= 3) {
                $slowList[] = ['name' => (string) $k, 'count' => $v['n'], 'avg_s' => round($v['t'] / $v['n'], 3), 'max_s' => round($v['max'], 3)];
            }
        }
        usort($slowList, static fn (array $a, array $b): int => $b['avg_s'] <=> $a['avg_s']);
        $suspicious = [];
        foreach ([[$login, 'wp_login'], [$xmlrpc, 'xmlrpc'], [$probe, 'probe']] as [$set, $why]) {
            foreach ($set as $ip => $c) {
                if ($c >= ($why === 'probe' ? 5 : 20)) {
                    $suspicious[$ip] ??= ['ip' => (string) $ip, 'wp_login' => 0, 'xmlrpc' => 0, 'probe' => 0, 'total' => $ips[$ip] ?? 0];
                    $suspicious[$ip][$why] = $c;
                }
            }
        }
        $suspicious = array_values($suspicious);
        usort($suspicious, static fn (array $a, array $b): int =>
            ($b['wp_login'] + $b['xmlrpc'] + $b['probe']) <=> ($a['wp_login'] + $a['xmlrpc'] + $a['probe']));
        $peak = $perMin === [] ? 0 : max($perMin);
        $peakAt = $peak > 0 ? (string) array_search($peak, $perMin, true) : null;
        ksort($status);
        return [
            'kind'          => $kind,
            'requests'      => $n,
            'unparsed'      => $bad,
            'bytes'         => $bytes,
            'first'         => $first,
            'last'          => $last,
            'status'        => $status,
            'error_pct'     => $n > 0 ? round((($status['5xx'] ?? 0)) / $n * 100, 2) : null,
            'top_ips'       => $top($ips),
            'top_paths'     => $top($paths),
            'top_hosts'     => $top($hosts),
            'top_404'       => $top($nf),
            'top_5xx'       => $top($err),
            'bots'          => $bots,
            'bot_pct'       => $n > 0 ? round(($n - $bots['human']) / $n * 100, 1) : null,
            'top_bots'      => $top($uas),
            'suspicious'    => array_slice($suspicious, 0, self::TOP),
            'cache_hit_pct' => $cacheAll > 0 ? round($cacheHit / $cacheAll * 100, 1) : null,
            'slowest'       => array_slice($slowList, 0, self::TOP),
            'peak_per_min'  => $peak,
            'peak_at'       => $peakAt,
        ];
    }

    /** اسم مختصر للوكيل: أول كلمة تحتوي bot/crawler أو اسم الأداة */
    public static function uaName(string $ua): string
    {
        if (preg_match('~([A-Za-z][\w.-]*(?:bot|crawler|spider|agent|fetcher|extended|user|web|ai))\b~i', $ua, $m)) {
            return $m[1];
        }
        if (preg_match('~^([\w.-]+)~', $ua, $m)) {
            return $m[1];
        }
        return mb_strimwidth($ua, 0, 40, '…', 'UTF-8');
    }
}
