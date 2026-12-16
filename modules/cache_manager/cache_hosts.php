<?php
/**
 * modules/cache_manager/cache_hosts.php — إعداد الكاش لكل دومين من سطر الأوامر (raad cache).
 *
 *   list                              الإعداد الحالي (domain<TAB>mode<TAB>ttl)
 *   set <domain> default|off|<ttl>    يكتب config/cache_hosts.json فقط (التطبيق في raad)
 *
 * المنطق كله في CacheHosts.php (نفسه الذي تستعمله الواجهة). RAAD_INSTALL_DIR للاختبارات.
 */
declare(strict_types=1);

$base = dirname(__DIR__, 2) . '/dashboard/backend/src/Services';
require_once $base . '/CachePurge.php';
require_once $base . '/CacheHosts.php';

use Raad\Services\CacheHosts;

$dir = getenv('RAAD_INSTALL_DIR') ?: dirname(__DIR__, 2);
$hosts = new CacheHosts(rtrim($dir, '/') . '/config/cache_hosts.json');
$mode = $argv[1] ?? '';

try {
    if ($mode === 'list') {
        foreach ($hosts->all() as $d => $cfg) {
            echo $d, "\t", $cfg['cache'], "\t", $cfg['ttl'] ?? '', "\n";
        }
        exit(0);
    }
    if ($mode === 'set' && isset($argv[2], $argv[3])) {
        $v = strtolower($argv[3]);
        if ($v === 'default' || $v === 'off') {
            $hosts->set($argv[2], $v);
        } elseif (ctype_digit($v)) {
            $hosts->set($argv[2], 'ttl', (int) $v);
        } else {
            throw new InvalidArgumentException('value must be default, off or seconds (' . implode(', ', CacheHosts::TTL_PRESETS) . ')');
        }
        exit(0);
    }
    fwrite(STDERR, "usage: cache_hosts.php list | set <domain> default|off|<seconds>\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
