<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\Paths;
use Raad\Services\Lang;

/**
 * BotProtectionController — إدارة حماية البوتات والـ AI Crawlers.
 *
 * GET  /api/security/bot-protection  → الحالة الحالية لكل فئة
 * POST /api/security/bot-protection  → تغيير حالة فئة (enable/disable)
 */
class BotProtectionController
{
    private DB $db;
    private CommandRunner $runner;

    /** تعريف الفئات مع بياناتها الوصفية */
    private const CATEGORIES = [
        'chinese' => [
            'key'         => 'bot_chinese',
            'title'       => 'محركات بحث صينية',
            'description' => 'Baiduspider, ByteSpider, Sogou, 360Spider, YandexBot',
            'icon'        => '🇨🇳',
            'risk'        => 'high',
        ],
        'ai_crawlers' => [
            'key'         => 'bot_ai_crawlers',
            'title'       => 'AI Crawlers',
            'description' => 'meta-webindexer, meta-externalagent, GPTBot, ClaudeBot, CCBot, Google-Extended, Bytespider, PerplexityBot, Applebot-Extended (بحث Apple العادي غير محظور)',
            'icon'        => '🤖',
            'risk'        => 'high',
        ],
        'seo' => [
            'key'         => 'bot_seo',
            'title'       => 'SEO Bots عدوانية',
            'description' => 'AhrefsBot, SEMrush, MJ12Bot, DotBot, PetalBot, DataForSEO',
            'icon'        => '📊',
            'risk'        => 'medium',
        ],
        'spam' => [
            'key'         => 'bot_spam',
            'title'       => 'Spam & Scrapers',
            'description' => 'Awario, BrandWatch, CriteoBot, SpBot, YacyBot',
            'icon'        => '🕷️',
            'risk'        => 'medium',
        ],
        'scanners' => [
            'key'         => 'bot_scanners',
            'title'       => 'Vulnerability Scanners',
            'description' => 'Nikto, SQLMap, Nmap, Nuclei, WPScan, Acunetix',
            'icon'        => '🔓',
            'risk'        => 'critical',
        ],
        'empty_ua' => [
            'key'         => 'bot_empty_ua',
            'title'       => 'User-Agent فارغ',
            'description' => 'طلبات بدون تعريف — عادةً أدوات فحص أو سكربتات',
            'icon'        => '🚫',
            'risk'        => 'high',
        ],
        'content_scrapers' => [
            'key'         => 'bot_content_scrapers',
            'title'       => 'أدوات نسخ المحتوى',
            'description' => 'HTTrack, WebCopier, Scrapy, wget --mirror',
            'icon'        => '📥',
            'risk'        => 'medium',
        ],
        'sensitive_files' => [
            'key'         => 'bot_sensitive_files',
            'title'       => 'حماية ملفات حساسة',
            'description' => '.env, .git, .sql, .bak — حظر الوصول المباشر',
            'icon'        => '📁',
            'risk'        => 'critical',
        ],
    ];

    public function __construct()
    {
        $this->db     = DB::getInstance();
        $this->runner = new CommandRunner($this->db);
    }

    /**
     * GET /api/security/bot-protection
     * إرجاع حالة كل فئة (مفعّلة/معطّلة).
     */
    public function getStatus(array $request): array
    {
        $categories = [];

        foreach (self::CATEGORIES as $slug => $meta) {
            $value = $this->db->getConfig($meta['key']);
            $categories[] = [
                'slug'        => $slug,
                'key'         => $meta['key'],
                'title'       => Lang::t($meta['title']),
                'description' => Lang::t($meta['description']),
                'icon'        => $meta['icon'],
                'risk'        => $meta['risk'],
                'enabled'     => ($value === null || $value === '1'), // مفعّل افتراضياً
                // هل حُفظ هذا الاختيار فعلاً؟ المولّد في نمط auto لا يُدرِج الحظر قبل أن
                // يُحفظ صف واحد على الأقل، فلا ينفجر حظر جديد على سيرفر لم يُلمس تبويبه
                'saved'       => $value !== null,
            ];
        }

        return [
            'categories' => $categories,
            'total'      => count($categories),
            'active'     => count(array_filter($categories, fn($c) => $c['enabled'])),
            // الحقيقة: هل هذا الحظر سارٍ في Nginx الآن؟ لا يكفي أنه مولَّد
            'effective'  => $this->effectiveState($categories),
        ];
    }

    /**
     * POST /api/security/bot-protection
     * تغيير حالة فئة: { "category": "chinese", "enabled": false }
     */
    public function toggle(array $request): array
    {
        $body     = $request['_body'] ?? [];
        $category = $body['category'] ?? '';
        $enabled  = self::parseBool($body['enabled'] ?? null);

        if (!is_string($category) || !isset(self::CATEGORIES[$category])) {
            throw new \InvalidArgumentException(
                Lang::t('فئة غير معروفة: \'{0}\'. المتاحة: {1}', $category, implode(', ', array_keys(self::CATEGORIES)))
            );
        }

        if ($enabled === null) {
            throw new \InvalidArgumentException(Lang::t('يجب تحديد \'enabled\' (true/false).'));
        }

        $meta   = self::CATEGORIES[$category];
        $action = $enabled ? 'enable' : 'disable';

        // السكربت نفسه يكتب الإعداد في DB قبل توليد الملف — نحفظ القيمة القديمة
        // لنعيدها إن فشل التطبيق (لا تبقى DB تقول "مفعّل" بينما الـ conf لم يتغيّر)
        $previous = [$meta['key'] => $this->db->getConfig($meta['key'])];

        $result = $this->runner->run(
            scriptKey:   'apply_bot_protection',
            allowedArgs: ['--category', ...array_keys(self::CATEGORIES), '--action', 'enable', 'disable'],
            userArgs:    ['--category', $category, '--action', $action]
        );

        if ($result['success']) {
            $this->db->setConfig($meta['key'], $enabled ? '1' : '0');
        } else {
            $this->restoreConfig($previous);
        }

        return [
            'success'  => $result['success'],
            'category' => $category,
            'enabled'  => $enabled,
            'title'    => Lang::t($meta['title']),
            'applied'  => $result['success'],
            'output'   => $result['output'],
        ];
    }

    /**
     * الحالة الفعلية: هل سطر include لملف الحظر موجود في إعداد Nginx العامل؟
     *
     * الحقيقة تعيش في قرار المولّد (bot_decision() في nginx_sync.php) المكتوب في
     * data/webserver_state.json عند كل توليد. لا نعيد حساب القرار هنا ولا نخمّنه:
     * تكرار المنطق في مكانين هو بالضبط سبب العطب الذي نُصلحه (مفتاحان منفصلان
     * لميزة واحدة: الفئات مُفعّلة، والحظر مولَّد، وnginx لا يُدرِجه إطلاقاً).
     *
     * ترتيب الأولوية المطبَّق في المولّد (نفسه في وصف bot_protection في المخطط):
     *   1. الملف مفقود/فارغ/بلا قواعد ← لا إدراج أبداً
     *   2. bot_protection = off ← لا إدراج (تجاوز يغلب الفئات)
     *   3. bot_protection = on  ← إدراج
     *   4. auto (افتراضي) ← إدراج إن كانت أي فئة محفوظة ومُفعّلة
     *
     * @param array<int, array<string, mixed>> $categories
     * @return array<string, mixed>
     */
    private function effectiveState(array $categories): array
    {
        $anyOn  = $categories !== [] && array_filter($categories, static fn (array $c): bool => (bool) $c['enabled'] && (bool) $c['saved']) !== [];
        $state  = $this->readWebserverState();
        $d      = is_array($state['bot_protection'] ?? null) ? $state['bot_protection'] : null;
        $pattern = ($state['pattern_active'] ?? null) === true;

        if ($d === null) {
            // لم يُولَّد إعداد Nginx بعد (أو النمط ليس nginx_apache): لا ندّعي شيئاً
            return [
                'applied'  => null,
                'mode'     => null,
                'label'    => $anyOn
                    ? Lang::t('مولَّد — لم تُقرأ حالة Nginx بعد (لم يُولَّد الإعداد، أو النمط الحالي ليس «Nginx أمام Apache»)')
                    : Lang::t('غير مُفعّل'),
                'reason'   => Lang::t('لا قرار مولّد في data/webserver_state.json'),
                'hint'     => Lang::t('افتح «إعدادات الويب سيرفر» واضغط «تطبيق» ليُولَّد الإعداد، أو تأكد أن النمط «Nginx أمام Apache» مفعّل.'),
                'conf_file' => null,
                'conf_rules' => null,
                'categories_enabled' => count(array_filter($categories, static fn (array $c): bool => (bool) $c['enabled'] && (bool) $c['saved'])),
                'pattern_active' => $pattern,
            ];
        }

        $applied = (bool) ($d['include'] ?? false);
        $mode    = is_string($d['mode'] ?? null) ? $d['mode'] : 'auto';
        $rules   = is_int($d['conf_rules'] ?? null) ? $d['conf_rules'] : null;

        if ($applied) {
            $label = Lang::t('مُفعّل وسارٍ في Nginx');
            $hint  = $mode === 'on'
                ? Lang::t('الإعداد العام «مُفعّل دائماً» في إعدادات الويب سيرفر يتجاوز الفئات — الحظر سارٍ مهما أطفأتَ منها.')
                : Lang::t('الفئات المُفعّلة هنا هي ما يحكم، وسطر include موجود في إعداد Nginx العامل.');
        } elseif ($mode === 'off') {
            $label = Lang::t('مولَّد لكن غير سارٍ — الإعداد العام مطفأ');
            $hint  = Lang::t('المفتاح «حظر الزواحف المستنزفة وزواحف الذكاء الاصطناعي» في «إعدادات الويب سيرفر» على «مطفأ دائماً»، وهو تجاوز يغلب كل الفئات هنا. حوّله إلى «تابع تبويب حماية البوتات» ليسري ما تراه في هذه الصفحة.');
        } elseif (($d['conf_exists'] ?? true) === false || $rules === 0) {
            $label = Lang::t('غير سارٍ — ملف الحظر مفقود أو بلا أي قاعدة');
            $hint  = Lang::t('لم يُدرَج الملف حمايةً للسيرفر: include لملف مفقود يمنع Nginx من الإقلاع أصلاً. اضغط «تفعيل الكل» أو فعّل فئة واحدة لإعادة توليد الملف.');
        } elseif ($anyOn) {
            $label = Lang::t('مولَّد لكن غير سارٍ');
            $hint  = Lang::t('لم يُدرَج سطر include في إعداد Nginx. راجع تفاصيل السبب أدناه.');
        } else {
            $label = Lang::t('غير مُفعّل — لا فئة محفوظة ومُفعّلة');
            $hint  = Lang::t('فعّل فئة واحدة على الأقل واحفظها ليُدرَج الحظر (المفتاح العام على «تابع تبويب حماية البوتات»).');
        }

        return [
            'applied'    => $applied,
            'mode'       => $mode,
            'label'      => $label,
            'reason'     => is_string($d['reason'] ?? null) ? $d['reason'] : '',
            'hint'       => $hint,
            'conf_file'  => is_string($d['conf_file'] ?? null) ? $d['conf_file'] : null,
            'conf_rules' => $rules,
            'categories_enabled' => is_int($d['categories_enabled'] ?? null) ? $d['categories_enabled'] : null,
            'pattern_active'     => $pattern,
            'generated_at'       => is_string($state['generated_at'] ?? null) ? $state['generated_at'] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function readWebserverState(): array
    {
        $f = Paths::installDir() . '/data/webserver_state.json';
        if (!is_file($f) || !is_readable($f)) {
            return [];
        }
        $j = json_decode((string) @file_get_contents($f), true);
        return is_array($j) ? Lang::trDeep($j) : [];   // نصوص المولّد العربية تُترجم عند العرض
    }

    /**
     * POST /api/security/bot-protection/bulk
     * تحديث كل الفئات دفعة واحدة: { "categories": { "chinese": true, "ai_crawlers": false, ... } }
     */
    public function bulkUpdate(array $request): array
    {
        $body       = $request['_body'] ?? [];
        $categories = $body['categories'] ?? [];
        $results    = [];
        $previous   = [];

        if (!is_array($categories)) {
            throw new \InvalidArgumentException(Lang::t('\'categories\' يجب أن يكون object.'));
        }

        // التحقق أولاً — لا كتابة جزئية عند قيمة غير صالحة
        foreach ($categories as $slug => $enabled) {
            if (!isset(self::CATEGORIES[$slug])) {
                continue;
            }
            $bool = self::parseBool($enabled);
            if ($bool === null) {
                throw new \InvalidArgumentException(Lang::t('قيمة غير صالحة لـ \'{0}\' — المتوقع true/false.', $slug));
            }
            $results[$slug] = $bool;
        }

        // السكربت (بدون معاملات) يقرأ كل الفئات من DB — لذا يجب الكتابة قبله،
        // مع حفظ القيم القديمة لاسترجاعها إن فشل التطبيق
        foreach ($results as $slug => $bool) {
            $key            = self::CATEGORIES[$slug]['key'];
            $previous[$key] = $this->db->getConfig($key);
            $this->db->setConfig($key, $bool ? '1' : '0');
        }

        $result = $this->runner->run(
            scriptKey:   'apply_bot_protection',
            allowedArgs: [],
            userArgs:    []
        );

        if (!$result['success']) {
            $this->restoreConfig($previous);
        }

        return [
            'success'  => $result['success'],
            'updated'  => $results,
            'applied'  => $result['success'],
            'output'   => $result['output'],
        ];
    }

    /**
     * "false" / "0" / "off" كنص كانت تُعامَل كـ true (أي string غير فارغ) — تحويل صارم.
     */
    private static function parseBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        return null;
    }

    /**
     * @param array<string, string|null> $previous key → القيمة القديمة (null = لم تكن مضبوطة)
     */
    private function restoreConfig(array $previous): void
    {
        foreach ($previous as $key => $value) {
            if ($value === null) {
                $this->db->deleteConfig($key);
            } else {
                $this->db->setConfig($key, $value);
            }
        }
    }
}
