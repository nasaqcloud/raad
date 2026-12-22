<?php
/**
 * modules/cache_manager/cache_purge.php — مسح كاش Nginx لرابط أو دومين، ومعالجة طلبات المواقع.
 * يُستدعى عبر cache_purge.sh فقط (root):
 *
 *   url <url> [<url>...]        مسح روابط بعينها (كل نسخها: http/https، جوال، صيغ الترميز)
 *   domain <domain> [/prefix]   مسح كل كاش الدومين (أو ما يبدأ مساره بـ prefix فقط)
 *   barq                        مسح كل كاش محرك برق (إن كان مثبَّتًا)
 *   spool                       معالجة طلبات /var/spool/raad-purge (إضافة ووردبريس)
 *
 * السطر الأخير دائمًا: «result: {json}» — تقرؤه الواجهة.
 */
declare(strict_types=1);

$base = dirname(__DIR__, 2) . '/dashboard/backend/src/Services';
require_once $base . '/CachePurge.php';
require_once $base . '/BarqPurge.php';
require_once $base . '/PurgeSpool.php';

use Raad\Services\BarqPurge;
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
$barq = new BarqPurge(
    envv('RAAD_BARQ_YAML', '/etc/barq/barq.yaml'),
    envv('RAAD_WS_STATE', dirname(__DIR__, 2) . '/data/webserver_state.json'),
);
$mode = $argv[1] ?? '';

/** مسح Nginx تمّ والمحرك لم يستجب: خروج 1 كي لا تقول الواجهة «نجح» والزائر يرى صفحة قديمة */
function barq_code(string $r): int
{
    if ($r === BarqPurge::FAILED) {
        fwrite(STDERR, "برق: محرك الكاش لم يستجب لطلب المسح — صفحاته القديمة باقية حتى تنتهي مدتها (systemctl status barq-engine)\n");
        return 1;
    }
    return 0;
}

try {
    switch ($mode) {
        case 'url':
            $urls = array_slice($argv, 2);
            if ($urls === []) {
                throw new InvalidArgumentException('usage: url <url>...');
            }
            $total = ['mode' => 'url', 'deleted' => 0, 'urls' => []];
            $exact = [];
            $under = [];
            foreach ($urls as $u) {
                // «https://a.com/blog/*» ⇒ كل ما تحت /blog/ في هذا الدومين
                if (str_ends_with($u, '*')) {
                    $p = CachePurge::parseUrl(substr($u, 0, -1));
                    $r = $purge->purgeHosts([$p['host']], $p['uri']);
                    $under[] = $p['host'];
                    echo "purged {$r['deleted']} file(s) under {$p['host']}{$p['uri']} (scanned {$r['scanned']})\n";
                } else {
                    $r = $purge->purgeUrl($u);
                    $exact[] = $u;
                    echo "purged {$r['deleted']} file(s) for {$r['host']}{$r['uri']}\n";
                }
                $total['deleted'] += $r['deleted'];
                $total['urls'][] = $u;
            }
            $b = [];
            if ($exact !== []) {
                $b[] = $barq->urls($exact);
            }
            if ($under !== []) {
                $b[] = $barq->hosts(array_values(array_unique($under)));
            }
            $total['barq'] = in_array(BarqPurge::FAILED, $b, true) ? BarqPurge::FAILED : $b[0];
            finish($total, barq_code($total['barq']));
        case 'domain':
            $domain = strtolower((string) ($argv[2] ?? ''));
            $prefix = (string) ($argv[3] ?? '');
            if (!CachePurge::validHost($domain)) {
                throw new InvalidArgumentException('usage: domain <domain> [/path-prefix]');
            }
            $hosts = str_starts_with($domain, 'www.') ? [$domain] : [$domain, 'www.' . $domain];
            $r = $purge->purgeHosts($hosts, $prefix);
            echo "purged {$r['deleted']} file(s) for " . implode(', ', $hosts) . " (scanned {$r['scanned']})\n";
            $b = $barq->hosts($hosts);
            finish(['mode' => 'domain', 'domain' => $domain, 'prefix' => $prefix, 'barq' => $b] + $r, barq_code($b));
        case 'barq':
            $b = $barq->all();
            echo "barq: {$b}\n";
            finish(['mode' => 'barq', 'barq' => $b], barq_code($b));
        case 'spool':
            $spool = new PurgeSpool(
                $purge,
                envv('RAAD_PURGE_SPOOL', '/var/spool/raad-purge'),
                envv('RAAD_USERDATADOMAINS', '/etc/userdatadomains'),
                envv('RAAD_PURGE_STATE', '/run/raad-purge'),
                envv('RAAD_PASSWD', '/etc/passwd'),
                barq: $barq,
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
            throw new InvalidArgumentException('usage: cache_purge.php url <url>... | domain <domain> [/prefix] | barq | spool');
    }
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    finish(['error' => $e->getMessage()], 2);
}
