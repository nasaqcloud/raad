<?php
/**
 * tests/php/php_cgi_test.php — كشف موقع بقي على CGI والسيرفر على fcgid/LSAPI.
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
 */
declare(strict_types=1);

$repo = dirname(__DIR__, 2);
$src  = $repo . '/dashboard/backend/src';
spl_autoload_register(static function (string $c) use ($src): void {
    $f = $src . '/' . str_replace(['Raad\\', '\\'], ['', '/'], $c) . '.php';
    if (is_file($f)) {
        require $f;
    }
});

use Raad\Services\PhpDiagnostics as PD;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }

$old  = "# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END\n";
$fcgi = "<IfModule fcgid_module>\n    <IfModule mime_module>\n        AddHandler fcgid-script .php .php8 .phtml\n        FcgidWrapper /usr/local/cpanel/cgi-sys/ea-php83 .php\n    </IfModule>\n</IfModule>\n";
$H    = 'application/x-httpd-ea-php83';

// ══ قراءة .htaccess ══
ok(PD::htaccessPhpHandler($old) === $H, 'سطر cPanel القديم يُقرأ');
ok(PD::htaccessPhpHandler($fcgi) === 'fcgid-script', 'سطر fcgid يُقرأ');
ok(PD::htaccessPhpHandler($old . $fcgi) === 'fcgid-script' && PD::htaccessPhpHandler($fcgi . $old) === $H, 'السطر الأخير يغلب');
ok(PD::htaccessPhpHandler("# AddHandler $H .php\nRewriteEngine On\n") === null, 'سطر معلَّق ليس معالجاً');
ok(PD::htaccessPhpHandler("AddHandler $H .php5 .phtml\n") === null, 'امتداد غير .php لا يهم');
ok(PD::htaccessPhpHandler("<IfModule lsapi_module>\nAddHandler $H .php\n</IfModule>\n<IfModule !fcgid_module>\nAddHandler $H .php\n</IfModule>\n") === null, 'كتلة لوحدة أخرى أو منفية تُتجاهل');
ok(PD::htaccessPhpHandler("<FilesMatch \"\\.(php|phtml)$\">\r\n  SetHandler $H\r\n</FilesMatch>\r\n") === $H, 'SetHandler داخل FilesMatch لـ php');
ok(PD::htaccessPhpHandler("<FilesMatch \"\\.(css|js)$\">\nSetHandler $H\n</FilesMatch>\nSetHandler x\n") === null, 'SetHandler لملفات أخرى لا يهم');

// ══ شجرة سيرفر وهمية ══
$root = sys_get_temp_dir() . '/raad-cgi-' . getmypid();
$put  = static function (string $p, string $c) use ($root): void {
    @mkdir(dirname($root . $p), 0700, true);
    file_put_contents($root . $p, $c);
};
$line = static fn (string $d, string $u, string $type, string $parent, string $dir, string $php): string =>
    "$d: $u==root==$type==$parent==$dir==192.0.2.1:80==192.0.2.1:443====0==$php\n";
$put('/etc/userdatadomains',
    $line('old.example.com', 'aa', 'main', 'old.example.com', '/home/aa/public_html', 'ea-php83')
    . $line('good.example.com', 'bb', 'main', 'good.example.com', '/home/bb/public_html', 'ea-php83')
    . $line('fpm.example.com', 'cc', 'main', 'fpm.example.com', '/home/cc/public_html', 'ea-php83')
    . $line('none.example.com', 'dd', 'main', 'none.example.com', '/home/dd/public_html', 'ea-php83')
    . $line('cgi.example.com', 'ee', 'main', 'cgi.example.com', '/home/ee/public_html', 'ea-php84')
    . $line('extra.example.net', 'aa', 'addon', 'extra.old.example.com', '/home/aa/public_html/extra', 'ea-php83')
    . $line('own.example.net', 'aa', 'addon', 'own.old.example.com', '/home/aa/public_html/own', 'ea-php83'));
$put('/etc/cpanel/ea4/php.conf', "---\ndefault: ea-php83\nea-php83: fcgi\nea-php84: cgi\n");
$put('/home/aa/public_html/.htaccess', $old);
$put('/home/aa/public_html/extra/index.php', '');
$put('/home/aa/public_html/own/.htaccess', $fcgi);
$put('/home/bb/public_html/.htaccess', $fcgi);
$put('/home/cc/public_html/.htaccess', $old);
$put('/opt/cpanel/ea-php83/root/etc/php-fpm.d/fpm.example.com.conf', "[fpm_example_com]\nuser = \"cc\"\npm = ondemand\npm.max_children = 5\n");
$put('/home/dd/public_html/index.php', '');
$put('/home/ee/public_html/.htaccess', str_replace('php83', 'php84', $old));

$opts = ['root' => $root, 'cache_file' => null, 'fpm_status' => false, 'sample_ms' => 0];
$got  = array_column((new PD($opts))->cgiSites(), null, 'domain');
ok(isset($got['old.example.com']) && $got['old.example.com']['version'] === 'ea-php83', 'موقع بسطر قديم والسيرفر fcgid: يُكشف');
ok(($got['extra.example.net']['vhost'] ?? '') === 'extra.old.example.com' && $got['extra.example.net']['file'] === '/home/aa/public_html/.htaccess',
    'دومين إضافي يرث من المجلد الأعلى، والأمر باسم vhost الصحيح');
ok(!isset($got['own.example.net']), 'مجلد فيه سطر fcgid يغلب ما فوقه');
ok(!isset($got['good.example.com']) && !isset($got['none.example.com']), 'fcgid أو بلا معالج: لا تنبيه');
ok(!isset($got['fpm.example.com']), 'موقع على PHP-FPM لا يتأثر بـ .htaccess');
ok(!isset($got['cgi.example.com']), 'السيرفر نفسه على CGI: اختيار صاحبه، لا تنبيه');

$d    = (new PD($opts))->collect();
$recs = array_values(array_filter($d['recommendations'], static fn (array $r): bool => $r['id'] === 'php_cgi_mode'));
ok(count($recs) === 2 && $recs[0]['severity'] === 'warning', 'التوصية تظهر للموقعين في تشخيص PHP');
ok(in_array('whmapi1 php_set_vhost_versions version=ea-php83 vhost=old.example.com', array_column(array_column($recs, 'evidence'), 'command'), true), 'التوصية فيها الأمر المكافئ');

$out = (string) shell_exec('RAAD_DIAG_ROOT=' . escapeshellarg($root) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/modules/php_manager/cgi_sites.php') . ' 2>&1');
ok(substr_count($out, "\n") === 2 && str_contains($out, "old.example.com whmapi1 php_set_vhost_versions version=ea-php83 vhost=old.example.com\n"), 'cgi_sites.php: سطر لكل موقع بلا ضجيج');

// ══ LSAPI، وملف إعداد مفقود ══
$put('/etc/cpanel/ea4/php.conf', "default: ea-php83\nea-php83: lsapi\n");
ok(count((new PD($opts))->cgiSites()) === 2, 'السيرفر على LSAPI: يُكشف أيضاً');
unlink($root . '/etc/cpanel/ea4/php.conf');
ok((new PD($opts))->cgiSites() === [], 'نوع تشغيل مجهول: لا تخمين');
shell_exec('rm -rf ' . escapeshellarg($root));
