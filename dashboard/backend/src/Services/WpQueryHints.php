<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * من أين جاء الاستعلام؟ وأي خيار يكتبه؟ — من نص الاستعلام وحده.
 *
 * الناتج إما اسم من القائمة الثابتة أدناه أو اسم جدول، ولا يحوي أي قيمة من الاستعلام: قيم الشروط
 * قد تكون بيانات زائر.
 */
final class WpQueryHints
{
    /** جزء مميز في اسم جدول أو meta_key أو خيار => الإضافة. الأطول أولاً حيث يتداخل اسمان. */
    private const SOURCES = [
        'yoast_'               => 'Yoast SEO',
        '_yoast_wpseo'         => 'Yoast SEO',
        'rank_math'            => 'Rank Math',
        'aioseo_'              => 'All in One SEO',
        'actionscheduler_'     => 'Action Scheduler (WooCommerce)',
        'woocommerce_'         => 'WooCommerce',
        'wc_order'             => 'WooCommerce',
        'wc_product'           => 'WooCommerce',
        '_wc_'                 => 'WooCommerce',
        'elementor'            => 'Elementor',
        'litespeed'            => 'LiteSpeed Cache',
        'jetpack'              => 'Jetpack',
        'wfhits'               => 'Wordfence',
        'wflogins'             => 'Wordfence',
        'wfconfig'             => 'Wordfence',
        'wordfence'            => 'Wordfence',
        'statistics_visit'     => 'WP Statistics',
        'statistics_page'      => 'WP Statistics',
        'post_views'           => 'Post Views Counter',
        'popularpostsdata'     => 'WordPress Popular Posts',
        'popularpostssummary'  => 'WordPress Popular Posts',
        'redirection_'         => 'Redirection',
        'icl_translations'     => 'WPML',
        'icl_strings'          => 'WPML',
        'trp_dictionary'       => 'TranslatePress',
        'wpforms'              => 'WPForms',
        'gf_entry'             => 'Gravity Forms',
        'bp_activity'          => 'BuddyPress',
        'revslider'            => 'Slider Revolution',
        'wprss'                => 'WP RSS Aggregator',
    ];

    /** جداول نواة ووردبريس (بلا بادئة) */
    public const CORE_TABLES = ['options', 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'termmeta',
        'term_taxonomy', 'term_relationships', 'users', 'usermeta', 'links', 'blogs', 'site', 'sitemeta'];

    /** اسم الإضافة المحتملة، أو null. تخمين من الأسماء لا إثبات. */
    public static function source(string $sql): ?string
    {
        $head = strtolower(strlen($sql) > 20000 ? substr($sql, 0, 4000) . substr($sql, -4000) : $sql);
        // الجداول أولاً: دليل أقوى من كلمة داخل شرط
        if (preg_match_all('/\b(?:from|join|update|into)\s+`?(?:[a-z0-9_$]+`?\.`?)?([a-z0-9_$]+)/', $head, $m)) {
            foreach ($m[1] as $table) {
                foreach (self::SOURCES as $needle => $name) {
                    if (str_contains($table, $needle)) {
                        return $name;
                    }
                }
            }
        }
        if (preg_match_all('/\b(?:meta_key|option_name)`?\s*(?:=|in|like)\s*\(?\s*([^)]{1,400})/', $head, $m)) {
            foreach ($m[1] as $cond) {
                foreach (self::SOURCES as $needle => $name) {
                    if (str_contains($cond, $needle)) {
                        return $name;
                    }
                }
            }
        }
        return null;
    }

    /**
     * اسم خيار ووردبريس الذي يكتبه هذا الاستعلام، أو null.
     * أسماء transient تُجمع باسم واحد، والأرقام والبصمات تُخفى: قد تحمل IP زائر.
     */
    public static function optionWritten(string $sql): ?string
    {
        $head = substr($sql, 0, 400);
        if (preg_match('/^\s*UPDATE\s+`?(?:[A-Za-z0-9_$]+`?\.`?)?[A-Za-z0-9_$]*options`?\s+SET\s/i', $head)) {
            // القيمة قد تكون مئات الكيلوبايت: الشرط في آخر الاستعلام
            if (!preg_match('/WHERE\s+`?option_name`?\s*=\s*\'([^\'\\\\]{1,191})\'\s*;?\s*$/i', substr($sql, -400), $m)) {
                return null;
            }
        } elseif (!preg_match('/^\s*(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?(?:[A-Za-z0-9_$]+`?\.`?)?[A-Za-z0-9_$]*options`?\s*\(\s*`?option_name`?[^)]*\)\s*VALUES\s*\(\s*\'([^\'\\\\]{1,191})\'/i', $head, $m)) {
            return null;
        }
        return self::cleanOption($m[1]);
    }

    public static function cleanOption(string $name): ?string
    {
        if (preg_match('/^_(?:site_)?transient_/', $name) === 1) {
            return 'transient';
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{1,191}$/', $name) !== 1) {
            return null;
        }
        return preg_replace(['/\d{1,3}(?:[._-]\d{1,3}){3}/', '/[0-9a-f]{12,}/i', '/\d{4,}/'], '*', $name) ?? null;
    }
}
