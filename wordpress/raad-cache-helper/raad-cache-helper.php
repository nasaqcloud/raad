<?php
/**
 * Plugin Name:       Raad Cache Helper
 * Plugin URI:        https://nasaqcloud.com/raad/
 * Description:       Purges the Raad (Nginx) page cache the moment a post, page, product, stock level or comment changes. Works as a normal plugin or as a single-file MU-plugin. No settings.
 * Version:           1.0.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Nasaq
 * Author URI:        https://nasaqcloud.com
 * License:           MIT
 * Text Domain:       raad-cache-helper
 *
 * How it works
 * ------------
 * Raad caches pages in Nginx in front of Apache. This plugin collects the URLs that
 * changed during a request and, at the end of the request, drops ONE small JSON file
 * into the server's local purge spool (/var/spool/raad-purge). A root service on the
 * same server picks it up within a second and deletes exactly those cache entries.
 *
 * Security: there is no network endpoint and no token. The kernel records which
 * cPanel user created the file, and Raad only purges domains that user owns.
 * Nothing leaves the server. If Raad is not installed the plugin does nothing.
 *
 * Override the spool path in wp-config.php:  define('RAAD_PURGE_SPOOL', '/path');
 * Disable it without removing it:            define('RAAD_PURGE_DISABLE', true);
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Raad_Cache_Helper')) {

final class Raad_Cache_Helper
{
    const VERSION = '1.0.0';
    const MAX_URLS = 200;

    /** @var array<string, true> */
    private static $urls = array();
    /** @var array<string, true> */
    private static $hosts = array();
    /** @var bool */
    private static $registered = false;
    /** @var string */
    private static $last_error = '';

    public static function boot()
    {
        if (defined('RAAD_PURGE_DISABLE') && RAAD_PURGE_DISABLE) {
            return;
        }

        // Posts, pages and any public custom post type (WooCommerce products included)
        add_action('transition_post_status', array(__CLASS__, 'on_transition'), 10, 3);
        add_action('save_post', array(__CLASS__, 'on_save_post'), 99, 2);
        add_action('deleted_post', array(__CLASS__, 'on_post_id'));
        add_action('trashed_post', array(__CLASS__, 'on_post_id'));

        // Comments: approval, edit, status change
        add_action('wp_insert_comment', array(__CLASS__, 'on_comment'), 10, 2);
        add_action('edit_comment', array(__CLASS__, 'on_comment_id'));
        add_action('transition_comment_status', array(__CLASS__, 'on_comment_status'), 10, 3);

        // WooCommerce stock and price changes (fired outside save_post too, e.g. on checkout)
        add_action('woocommerce_product_set_stock', array(__CLASS__, 'on_wc_product'));
        add_action('woocommerce_variation_set_stock', array(__CLASS__, 'on_wc_product'));
        add_action('woocommerce_product_set_stock_status', array(__CLASS__, 'on_post_id'));
        add_action('woocommerce_variation_set_stock_status', array(__CLASS__, 'on_post_id'));

        // Terms (category/tag renamed or edited)
        add_action('edited_term', array(__CLASS__, 'on_term'), 10, 3);

        // Site-wide changes: theme, menus, widgets, customizer, permalinks → purge the whole site
        foreach (array('switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'update_option_sidebars_widgets',
                       'update_option_permalink_structure', 'update_option_blogname', 'update_option_blogdescription',
                       'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete') as $hook) {
            add_action($hook, array(__CLASS__, 'purge_site'));
        }

        // Admin bar: purge this page / whole site
        add_action('admin_bar_menu', array(__CLASS__, 'admin_bar'), 100);
        add_action('admin_post_raad_purge', array(__CLASS__, 'handle_admin_purge'));
        add_action('admin_notices', array(__CLASS__, 'admin_notice'));

        add_action('shutdown', array(__CLASS__, 'flush'), 0);

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('raad', 'Raad_Cache_Helper_CLI');
        }
    }

    // ── Collectors ──────────────────────────────────────────────────────────

    public static function add_url($url)
    {
        if (!is_string($url) || $url === '' || count(self::$urls) >= self::MAX_URLS) {
            return;
        }
        if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
            return;
        }
        self::$urls[strtok($url, '#')] = true;
    }

    public static function purge_site()
    {
        foreach (array(home_url('/'), site_url('/')) as $u) {
            $h = wp_parse_url($u, PHP_URL_HOST);
            if (is_string($h) && $h !== '') {
                self::$hosts[strtolower($h)] = true;
            }
        }
    }

    public static function on_transition($new, $old, $post)
    {
        if ($new === 'publish' || $old === 'publish') {
            self::collect_post($post);
        }
    }

    public static function on_save_post($post_id, $post)
    {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if ($post instanceof WP_Post && $post->post_status === 'publish') {
            self::collect_post($post);
        }
    }

    public static function on_post_id($post_id)
    {
        $post = get_post($post_id);
        if ($post instanceof WP_Post) {
            self::collect_post($post);
        }
    }

    public static function on_wc_product($product)
    {
        if (is_object($product) && method_exists($product, 'get_id')) {
            self::on_post_id($product->get_id());
            if (method_exists($product, 'get_parent_id') && $product->get_parent_id()) {
                self::on_post_id($product->get_parent_id());
            }
        }
    }

    public static function on_comment($comment_id, $comment)
    {
        if (is_object($comment) && (string) $comment->comment_approved === '1') {
            self::on_post_id($comment->comment_post_ID);
        }
    }

    public static function on_comment_id($comment_id)
    {
        $c = get_comment($comment_id);
        if ($c) {
            self::on_post_id($c->comment_post_ID);
        }
    }

    public static function on_comment_status($new, $old, $comment)
    {
        if (is_object($comment)) {
            self::on_post_id($comment->comment_post_ID);
        }
    }

    public static function on_term($term_id, $tt_id, $taxonomy)
    {
        $link = get_term_link((int) $term_id, $taxonomy);
        if (!is_wp_error($link)) {
            self::add_url($link);
            self::add_url(trailingslashit($link) . 'feed/');
        }
    }

    /**
     * Everything a visitor could see that shows this post: its URL, home, the posts page,
     * feeds, its terms, its author, its post type archive, and (WooCommerce) the shop page.
     */
    public static function collect_post($post)
    {
        if (!$post instanceof WP_Post) {
            return;
        }
        $type = get_post_type_object($post->post_type);
        if (!$type || !$type->public || in_array($post->post_type, array('revision', 'nav_menu_item', 'customize_changeset'), true)) {
            return;
        }

        $link = get_permalink($post);
        if ($link) {
            self::add_url($link);
            // The old permalink of a now-trashed/unpublished post
            if (strpos($link, '__trashed') !== false) {
                self::add_url(str_replace('__trashed', '', $link));
            }
        }
        self::add_url(home_url('/'));
        self::add_url(get_feed_link());
        $page_for_posts = (int) get_option('page_for_posts');
        if ($page_for_posts) {
            self::add_url(get_permalink($page_for_posts));
        }
        $archive = get_post_type_archive_link($post->post_type);
        if ($archive) {
            self::add_url($archive);
        }
        $author = get_author_posts_url((int) $post->post_author);
        if ($author) {
            self::add_url($author);
        }
        foreach (get_object_taxonomies($post->post_type) as $tax) {
            $terms = get_the_terms($post, $tax);
            if (!is_array($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                $tl = get_term_link($term);
                if (!is_wp_error($tl)) {
                    self::add_url($tl);
                }
            }
        }
        if ($post->post_type === 'product' && function_exists('wc_get_page_permalink')) {
            self::add_url(wc_get_page_permalink('shop'));
        }
        if ($post->post_type === 'post') {
            $t = strtotime($post->post_date);
            if ($t) {
                self::add_url(get_year_link((int) gmdate('Y', $t)));
                self::add_url(get_month_link((int) gmdate('Y', $t), (int) gmdate('m', $t)));
            }
        }
    }

    // ── Delivery ────────────────────────────────────────────────────────────

    public static function spool_dir()
    {
        return defined('RAAD_PURGE_SPOOL') ? (string) RAAD_PURGE_SPOOL : '/var/spool/raad-purge';
    }

    /** Is the Raad purge spool reachable from this site? (open_basedir / CageFS can hide it) */
    public static function available()
    {
        $dir = self::spool_dir();
        $ok = @is_dir($dir) && @is_writable($dir);
        if (!$ok) {
            self::$last_error = sprintf('Raad purge spool %s is not reachable from this site.', $dir);
        }
        return $ok;
    }

    /** Write all collected purges as one request file. Called on shutdown. */
    public static function flush()
    {
        if (self::$urls === array() && self::$hosts === array()) {
            return true;
        }
        $payload = array(
            'v'     => 1,
            'site'  => home_url('/'),
            'urls'  => array_slice(array_keys(self::$urls), 0, self::MAX_URLS),
            'hosts' => array_keys(self::$hosts),
        );
        self::$urls = array();
        self::$hosts = array();
        if (!self::available()) {
            return false;
        }
        $dir = self::spool_dir();
        $name = 'wp-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
        $tmp = $dir . '/.' . $name . '.tmp';
        $json = wp_json_encode($payload);
        if (!is_string($json) || @file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)) {
            @unlink($tmp);
            self::$last_error = 'Could not write to the Raad purge spool.';
            return false;
        }
        // Only complete files carry the .json suffix the Raad service reads
        if (!@rename($tmp, $dir . '/' . $name . '.json')) {
            @unlink($tmp);
            self::$last_error = 'Could not queue the purge request.';
            return false;
        }
        return true;
    }

    // ── Admin UI ────────────────────────────────────────────────────────────

    public static function admin_bar($bar)
    {
        if (!current_user_can('edit_others_posts') || !is_admin_bar_showing()) {
            return;
        }
        $bar->add_node(array('id' => 'raad-cache', 'title' => 'Raad Cache'));
        $back = (is_ssl() ? 'https://' : 'http://') . (isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '')
            . (isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/');
        if (!is_admin()) {
            $bar->add_node(array(
                'parent' => 'raad-cache', 'id' => 'raad-cache-page', 'title' => 'Purge this page',
                'href' => wp_nonce_url(admin_url('admin-post.php?action=raad_purge&scope=page&url=' . rawurlencode($back)), 'raad_purge'),
            ));
        }
        $bar->add_node(array(
            'parent' => 'raad-cache', 'id' => 'raad-cache-all', 'title' => 'Purge the whole site',
            'href' => wp_nonce_url(admin_url('admin-post.php?action=raad_purge&scope=site'), 'raad_purge'),
        ));
    }

    public static function handle_admin_purge()
    {
        if (!current_user_can('edit_others_posts')) {
            wp_die('Not allowed', 403);
        }
        check_admin_referer('raad_purge');
        $scope = isset($_GET['scope']) ? sanitize_key(wp_unslash($_GET['scope'])) : 'site';
        $back = admin_url();
        if ($scope === 'page' && isset($_GET['url'])) {
            $url = esc_url_raw(wp_unslash($_GET['url']));
            $home = wp_parse_url(home_url('/'), PHP_URL_HOST);
            // Only this site's own pages
            if ($url && wp_parse_url($url, PHP_URL_HOST) === $home) {
                self::add_url($url);
                $back = $url;
            }
        } else {
            self::purge_site();
        }
        $ok = self::flush();
        set_transient('raad_purge_notice_' . get_current_user_id(), $ok ? 'ok' : self::$last_error, 60);
        wp_safe_redirect($back);
        exit;
    }

    public static function admin_notice()
    {
        if (!current_user_can('edit_others_posts')) {
            return;
        }
        $key = 'raad_purge_notice_' . get_current_user_id();
        $msg = get_transient($key);
        if ($msg !== false) {
            delete_transient($key);
            $ok = $msg === 'ok';
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                $ok ? 'success' : 'error',
                esc_html($ok ? 'Raad: cache purge queued.' : 'Raad: ' . $msg)
            );
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && $screen->id === 'plugins' && !self::available()) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html('Raad Cache Helper: ' . self::$last_error . ' Ask your host to install Raad, or (CloudLinux) to share /var/spool/raad-purge inside CageFS.')
            );
        }
    }
}

if (defined('WP_CLI') && WP_CLI && !class_exists('Raad_Cache_Helper_CLI')) {
    /**
     * Purge the Raad (Nginx) page cache.
     */
    class Raad_Cache_Helper_CLI
    {
        /**
         * Purge one URL, several URLs, or the whole site.
         *
         * ## OPTIONS
         *
         * [<url>...]
         * : URLs to purge. Without URLs the whole site is purged.
         *
         * ## EXAMPLES
         *
         *     wp raad purge
         *     wp raad purge https://example.com/hello-world/
         *
         * @param array<int, string> $args
         */
        public function purge($args)
        {
            if ($args === array()) {
                Raad_Cache_Helper::purge_site();
            }
            foreach ($args as $u) {
                Raad_Cache_Helper::add_url($u);
            }
            if (Raad_Cache_Helper::flush()) {
                WP_CLI::success('Purge queued.');
            } else {
                WP_CLI::error('Raad purge spool is not reachable from this site.');
            }
        }

        /** Show whether Raad is reachable from this site. */
        public function status()
        {
            if (Raad_Cache_Helper::available()) {
                WP_CLI::success('Raad purge spool reachable: ' . Raad_Cache_Helper::spool_dir());
            } else {
                WP_CLI::warning('Raad purge spool not reachable: ' . Raad_Cache_Helper::spool_dir());
            }
        }
    }
}

Raad_Cache_Helper::boot();

}
