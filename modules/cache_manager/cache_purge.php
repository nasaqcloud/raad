<?php
/**
 * modules/cache_manager/cache_purge.php — مسح كاش Nginx لرابط أو دومين، ومعالجة طلبات المواقع.
 * يُستدعى عبر cache_purge.sh فقط (root):
 *
 *   url <url> [<url>...]        مسح روابط بعينها (كل نسخها: http/https، جوال، صيغ الترميز)
 *   domain <domain> [/prefix]   مسح كل كاش الدومين (أو ما يبدأ مساره بـ prefix فقط)
 *   spool                       معالجة طلبات /var/spool/raad-purge (إضافة ووردبريس)
 *
 * السطر الأخير دائمًا: «result: {json}» — تقرؤه الواجهة.
 */
declare(strict_types=1);

$base = dirname(__DIR__, 2) . '/dashboard/backend/src/Services';
require_once $base . '/CachePurge.php';
require_once $base . '/PurgeSpool.php';

use Raad\Services\CachePurge;
use Raad\Services\PurgeSpool;

function envv(string $n, string $d): string
{
    $v = getenv($n);
    return ($v === false || $v === '') ? $d : $v;
}

function finish(array $result, int $code = 0): never
{
    echo 'result: ', json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit($code);
}

$purge = new CachePurge(envv('RAAD_NGINX_CACHE_DIR', '/var/cache/nginx'));
$mode = $argv[1] ?? '';

try {
    switch ($mode) {
        case 'url':
            $urls = array_slice($argv, 2);
            if ($urls === []) {
                throw new InvalidArgumentException('usage: url <url>...');
            }
            $total = ['mode' => 'url', 'deleted' => 0, 'urls' => []];
            foreach ($urls as $u) {
                // «https://a.com/blog/*» ⇒ كل ما تحت /blog/ في هذا الدومين
                if (str_ends_with($u, '*')) {
                    $p = CachePurge::parseUrl(substr($u, 0, -1));
                    $r = $purge->purgeHosts([$p['host']], $p['uri']);
                    echo "purged {$r['deleted']} file(s) under {$p['host']}{$p['uri']} (scanned {$r['scanned']})\n";
                } else {
                    $r = $purge->purgeUrl($u);
                    echo "purged {$r['deleted']} file(s) for {$r['host']}{$r['uri']}\n";
                }
                $total['deleted'] += $r['deleted'];
                $total['urls'][] = $u;
            }
            finish($total);
        case 'domain':
            $domain = strtolower((string) ($argv[2] ?? ''));
            $prefix = (string) ($argv[3] ?? '');
            if (!CachePurge::validHost($domain)) {
                throw new InvalidArgumentException('usage: domain <domain> [/path-prefix]');
            }
            $hosts = str_starts_with($domain, 'www.') ? [$domain] : [$domain, 'www.' . $domain];
            $r = $purge->purgeHosts($hosts, $prefix);
            echo "purged {$r['deleted']} file(s) for " . implode(', ', $hosts) . " (scanned {$r['scanned']})\n";
            finish(['mode' => 'domain', 'domain' => $domain, 'prefix' => $prefix] + $r);
        case 'spool':
            $spool = new PurgeSpool(
                $purge,
                envv('RAAD_PURGE_SPOOL', '/var/spool/raad-purge'),
                envv('RAAD_USERDATADOMAINS', '/etc/userdatadomains'),
                envv('RAAD_PURGE_STATE', '/run/raad-purge'),
                envv('RAAD_PASSWD', '/etc/passwd'),
            );
            // الإضافة تكتب ملفًا مؤقتًا ثم تعيد تسميته: إن بقي شيء ننتظر ثانية ونعيد (حتى 5 مرات)،
            // فلا يخرج المعالج والطلب في طريقه، ولا تدور وحدة systemd أسرع من مرة كل 5 ثوانٍ.
            $count = 0;
            for ($pass = 0; $pass < 5; $pass++) {
                $done = $spool->process();
                $count += count($done);
                foreach ($done as $d) {
                    echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
                }
                if (!$spool->pending()) {
                    break;
                }
                sleep(1);
            }
            finish(['mode' => 'spool', 'requests' => $count]);
        default:
            throw new InvalidArgumentException('usage: cache_purge.php url <url>... | domain <domain> [/prefix] | spool');
    }
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    finish(['error' => $e->getMessage()], 2);
}
