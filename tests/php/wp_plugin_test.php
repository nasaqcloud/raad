<?php
/**
 * tests/php/wp_plugin_test.php — إضافة Raad Cache Helper على ووردبريس وهمي (دوال بديلة)،
 * ثم الطابور نفسه يُعالَج بـ PurgeSpool الحقيقي: من «نُشر مقال» إلى «حُذف ملف الكاش».
 * يطبع «PASS <الاسم>» أو «FAIL <الاسم>» لكل تأكيد — يقرؤه tests/test_modules.sh.
 */
declare(strict_types=1);

$repo = dirname(__DIR__, 2);
require $repo . '/dashboard/backend/src/Services/CachePurge.php';
require $repo . '/dashboard/backend/src/Services/PurgeSpool.php';

use Raad\Services\CachePurge;
use Raad\Services\PurgeSpool;

function ok(bool $c, string $n): void { echo ($c ? 'PASS ' : 'FAIL ') . $n . "\n"; }

$tmp = sys_get_temp_dir() . '/raad-wp-' . getmypid();
@mkdir("$tmp/spool", 0777, true);
register_shutdown_function(static function () use ($tmp): void { exec('rm -rf ' . escapeshellarg($tmp)); });

// ── ووردبريس وهمي ───────────────────────────────────────────────────────────
define('ABSPATH', $tmp . '/');
define('RAAD_PURGE_SPOOL', "$tmp/spool");
$GLOBALS['hooks'] = [];
final class WP_Post
{
    public int $ID = 7;
    public string $post_type = 'post';
    public string $post_status = 'publish';
    public string $post_date = '2026-03-05 10:00:00';
    public int $post_author = 3;
}
function add_action(string $h, $cb, int $p = 10, int $n = 1): void { $GLOBALS['hooks'][$h][] = $cb; }
function add_filter(string $h, $cb, int $p = 10, int $n = 1): void { $GLOBALS['hooks'][$h][] = $cb; }
function home_url(string $p = ''): string { return 'https://shop.test' . $p; }
function site_url(string $p = ''): string { return 'https://shop.test' . $p; }
function wp_parse_url(string $u, int $c = -1) { return parse_url($u, $c); }
function get_post_type_object(string $t) { return $t === 'secret' ? (object) ['public' => false] : (object) ['public' => true]; }
function get_permalink($p) { return is_object($p) ? "https://shop.test/hello-{$p->ID}/" : "https://shop.test/blog/"; }
function get_feed_link(): string { return 'https://shop.test/feed/'; }
function get_option(string $k) { return $k === 'page_for_posts' ? 12 : false; }
function get_post_type_archive_link(string $t) { return $t === 'product' ? 'https://shop.test/products/' : false; }
function get_author_posts_url(int $id): string { return "https://shop.test/author/u{$id}/"; }
function get_object_taxonomies(string $t): array { return ['category']; }
function get_the_terms($p, string $tax) { return [(object) ['slug' => 'news']]; }
function get_term_link($t, string $tax = '') { return 'https://shop.test/category/news/'; }
function is_wp_error($x): bool { return false; }
function get_year_link(int $y): string { return "https://shop.test/$y/"; }
function get_month_link(int $y, int $m): string { return sprintf('https://shop.test/%d/%02d/', $y, $m); }
function wp_json_encode($d) { return json_encode($d); }
function wp_is_post_revision($id): bool { return false; }
function wp_is_post_autosave($id): bool { return false; }
function get_post($id) { $p = new WP_Post(); $p->ID = (int) $id; if ((int) $id === 50) { $p->post_type = 'product'; } return $p; }
function wc_get_page_permalink(string $p): string { return 'https://shop.test/shop/'; }
function trailingslashit(string $s): string { return rtrim($s, '/') . '/'; }

require $repo . '/wordpress/raad-cache-helper/raad-cache-helper.php';

/** @return array<string, mixed>|null آخر طلب في الطابور (ويُحذف) */
function take_request(string $spool): ?array
{
    $files = glob("$spool/*.json") ?: [];
    if ($files === []) {
        return null;
    }
    $j = json_decode((string) file_get_contents($files[0]), true);
    array_map('unlink', $files);
    return is_array($j) ? $j : null;
}

// ── 1) الخطافات ─────────────────────────────────────────────────────────────
$h = array_keys($GLOBALS['hooks']);
foreach (['transition_post_status', 'save_post', 'transition_comment_status', 'woocommerce_product_set_stock', 'woocommerce_product_set_stock_status', 'shutdown'] as $need) {
    ok(in_array($need, $h, true), "الإضافة تسجّل الخطاف: $need");
}

// ── 2) نشر مقال ⇒ طلب واحد فيه كل ما يعرض المقال ───────────────────────────
Raad_Cache_Helper::flush();
ok(take_request("$tmp/spool") === null, 'طلب بلا تغييرات لا يكتب شيئًا في الطابور');
$post = new WP_Post();
Raad_Cache_Helper::on_transition('publish', 'draft', $post);
Raad_Cache_Helper::on_save_post(7, $post);
ok(Raad_Cache_Helper::flush() === true, 'flush ينجح حين الطابور قابل للكتابة');
$files = glob("$tmp/spool/*.json") ?: [];
ok(count($files) === 1 && preg_match('#/wp-\d{14}-[0-9a-f]{16}\.json$#', $files[0]) === 1, 'ملف واحد لكل طلب باسم wp-<وقت>-<عشوائي>.json');
ok((glob("$tmp/spool/.*.tmp") ?: []) === [], 'لا ملف مؤقت يبقى (كتابة ثم rename)');
$req = take_request("$tmp/spool");
$urls = $req['urls'] ?? [];
foreach ([
    'رابط المقال' => 'https://shop.test/hello-7/',
    'الرئيسية' => 'https://shop.test/',
    'الخلاصة (feed)' => 'https://shop.test/feed/',
    'صفحة المقالات' => 'https://shop.test/blog/',
    'صفحة الكاتب' => 'https://shop.test/author/u3/',
    'التصنيف' => 'https://shop.test/category/news/',
    'أرشيف الشهر' => 'https://shop.test/2026/03/',
] as $name => $u) {
    ok(in_array($u, $urls, true), "نشر مقال يمسح: $name");
}
ok(count($urls) === count(array_unique($urls)) && ($req['v'] ?? 0) === 1 && ($req['hosts'] ?? null) === [], 'الروابط بلا تكرار، ولا مسح للدومين كله عند تعديل مقال');

// مسودة تُحفظ: لا شيء
$draft = new WP_Post();
$draft->post_status = 'draft';
Raad_Cache_Helper::on_transition('draft', 'auto-draft', $draft);
Raad_Cache_Helper::on_save_post(8, $draft);
Raad_Cache_Helper::flush();
ok(take_request("$tmp/spool") === null, 'حفظ مسودة لا يمسح شيئًا');
// نوع غير عام
$sec = new WP_Post();
$sec->post_type = 'secret';
Raad_Cache_Helper::on_transition('publish', 'draft', $sec);
Raad_Cache_Helper::flush();
ok(take_request("$tmp/spool") === null, 'نوع محتوى غير عام لا يمسح شيئًا');

// ── 3) مخزون منتج وتعليق ───────────────────────────────────────────────────
$product = new class {
    public function get_id(): int { return 50; }
    public function get_parent_id(): int { return 0; }
};
Raad_Cache_Helper::on_wc_product($product);
Raad_Cache_Helper::flush();
$req = take_request("$tmp/spool");
ok(in_array('https://shop.test/hello-50/', $req['urls'] ?? [], true) && in_array('https://shop.test/shop/', $req['urls'] ?? [], true)
    && in_array('https://shop.test/products/', $req['urls'] ?? [], true), 'تغيّر مخزون منتج يمسح صفحته والمتجر وأرشيف المنتجات');
Raad_Cache_Helper::on_comment(1, (object) ['comment_approved' => '0', 'comment_post_ID' => 7]);
Raad_Cache_Helper::flush();
ok(take_request("$tmp/spool") === null, 'تعليق بانتظار الموافقة لا يمسح شيئًا');
Raad_Cache_Helper::on_comment_status('approved', 'unapproved', (object) ['comment_post_ID' => 7]);
Raad_Cache_Helper::flush();
ok(in_array('https://shop.test/hello-7/', take_request("$tmp/spool")['urls'] ?? [], true), 'الموافقة على تعليق تمسح صفحة مقاله');

// ── 4) مسح الموقع كله + روابط غير صالحة ───────────────────────────────────
Raad_Cache_Helper::purge_site();
Raad_Cache_Helper::add_url('javascript:alert(1)');
Raad_Cache_Helper::add_url('https://shop.test/a/#frag');
Raad_Cache_Helper::flush();
$req = take_request("$tmp/spool");
ok(($req['hosts'] ?? []) === ['shop.test'] && ($req['urls'] ?? []) === ['https://shop.test/a/'], 'مسح الموقع = دومينه فقط؛ الروابط http(s) وحدها وبلا #');

// ── 5) من الإضافة إلى الكاش: الطلب نفسه يعالجه PurgeSpool الحقيقي ────────────
$cache = "$tmp/cache";
$put = static function (string $key) use ($cache): string {
    $p = CachePurge::cachePath("$cache/raad_dynamic", $key);
    @mkdir(dirname($p), 0700, true);
    file_put_contents($p, str_repeat("\0", 40) . "\nKEY: {$key}\n");
    return $p;
};
$c1 = $put('httpsshop.test/hello-7/');
$c2 = $put('m_httpsshop.test/');
$c3 = $put('httpsshop.test/untouched/');
$c4 = $put('httpsother.test/hello-7/');
$me = function_exists('posix_getuid') ? posix_getuid() : 0;
file_put_contents("$tmp/passwd", "root:x:0:0::/root:/bin/sh\n" . ($me !== 0 ? "owner:x:{$me}:{$me}::/home/owner:/bin/sh\n" : ''));
file_put_contents("$tmp/ud", "shop.test: " . ($me !== 0 ? 'owner' : 'root') . "==root==main==shop.test==/home/owner/public_html==1.2.3.4:80====\n");
Raad_Cache_Helper::on_transition('publish', 'publish', $post);
Raad_Cache_Helper::flush();
$out = (new PurgeSpool(new CachePurge($cache), "$tmp/spool", "$tmp/ud", "$tmp/state", "$tmp/passwd"))->process();
ok(!is_file($c1) && !is_file($c2), 'نشر مقال في ووردبريس ⇒ صفحته والرئيسية (نسخة الجوال أيضًا) حُذفتا من كاش Nginx');
ok(is_file($c3) && is_file($c4), 'صفحة لم تتغير ودومين آخر: بقيا في الكاش');
ok(count($out) === 1 && !isset($out[0]['error']) && (glob("$tmp/spool/*.json") ?: []) === [], 'الطلب عولج بلا خطأ وحُذف من الطابور');

// ── 6) الطابور غير موجود: لا خطأ قاتل ───────────────────────────────────────
exec('rm -rf ' . escapeshellarg("$tmp/spool"));
Raad_Cache_Helper::add_url('https://shop.test/x/');
ok(Raad_Cache_Helper::flush() === false && Raad_Cache_Helper::available() === false, 'بلا طابور (رعد غير مثبّت): flush يعيد false بلا استثناء');
