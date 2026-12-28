<?php
/**
 * modules/php_manager/cgi_sites.php — المواقع التي تعمل بـ CGI والسيرفر على fcgid أو LSAPI (قراءة فقط).
 * سطر لكل موقع: «الدومين الأمر». لا مخرجات = لا شيء. يستدعيه `raad doctor`.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi') {
    exit(1);
}
$src = dirname(__DIR__, 2) . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

$opts = ['cache_file' => null, 'fpm_status' => false];
if (($root = getenv('RAAD_DIAG_ROOT')) !== false && $root !== '') {
    $opts['root'] = $root;      // للاختبارات: شجرة ملفات وهمية
}
foreach ((new Raad\Services\PhpDiagnostics($opts))->cgiSites() as $s) {
    echo "{$s['domain']} whmapi1 php_set_vhost_versions version={$s['version']} vhost={$s['vhost']}\n";
}
