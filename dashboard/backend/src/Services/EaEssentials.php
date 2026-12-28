<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;

/**
 * EaEssentials — إضافات Apache وPHP الأساسية من EasyApache 4 لمن لا يعرف ما المهم منها.
 *
 * يقارن المثبَّت بقائمة موصى بها لكل إصدار PHP مثبَّت، ويشرح كل إضافة بسطر. القراءة هنا والتثبيت
 * في modules/php_manager/ea_essentials.sh: إضافة فقط، لا حذف ولا تبديل MPM أو معالج PHP أو إصدار موقع.
 *
 * imagick وredis ليستا هنا: لا حزمة لهما في مستودع cPanel (تُبنيان بـ PECL).
 */
final class EaEssentials
{
    public const DEFAULT_PROFILE = 'wordpress';
    public const PROFILES = ['wordpress', 'store', 'custom'];
    public const APACHE_PREFIX = 'ea-apache24-';

    /** سطر الحزمة كما يقبله dnf — لا يصل إلى السكربت غيرها */
    public const PKG_RE = '/^ea-(?:apache24-mod_[a-z0-9_]+|php[0-9]{2}-php-[a-z0-9_]+)$/';

    /** @var callable(string[]): ?string */
    private $exec;

    /** @param ?callable(string[]): ?string $exec للاختبارات: نص مخرجات الأمر أو null عند الفشل */
    public function __construct(?callable $exec = null, private readonly ?string $installDir = null)
    {
        $this->exec = $exec ?? static function (array $argv): ?string {
            $out = [];
            $rc  = -1;
            @exec('LC_ALL=C timeout 90 ' . implode(' ', array_map('escapeshellarg', $argv)) . ' 2>/dev/null', $out, $rc);
            return $rc === 0 ? implode("\n", $out) : null;
        };
    }

    /**
     * إضافات PHP: الاسم ⇒ [أقل بروفايل يشملها، الشرح]. extra = في «مخصص» فقط.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function phpCatalog(): array
    {
        return [
            'opcache'  => ['wordpress', Lang::t('يحفظ الكود جاهزًا في الذاكرة. أكبر تسريع لـ PHP بإضافة واحدة')],
            'mysqlnd'  => ['wordpress', Lang::t('الاتصال بقاعدة البيانات. لا يعمل ووردبريس بدونها')],
            'mbstring' => ['wordpress', Lang::t('النصوص العربية وغير اللاتينية')],
            'curl'     => ['wordpress', Lang::t('التحديثات والاتصال بالخدمات الخارجية')],
            'xml'      => ['wordpress', Lang::t('الخلاصات وخرائط الموقع والاستيراد (تشمل dom وSimpleXML)')],
            'gd'       => ['wordpress', Lang::t('تصغير الصور وقصّها')],
            'exif'     => ['wordpress', Lang::t('اتجاه الصور وبياناتها عند الرفع')],
            'fileinfo' => ['wordpress', Lang::t('التحقق من نوع الملف المرفوع')],
            'zip'      => ['wordpress', Lang::t('تثبيت الإضافات والقوالب والنسخ الاحتياطية')],
            'intl'     => ['wordpress', Lang::t('التواريخ والأرقام والترتيب حسب اللغة')],
            'sodium'   => ['wordpress', Lang::t('التشفير الحديث والتحقق من توقيع التحديثات')],
            'iconv'    => ['wordpress', Lang::t('التحويل بين ترميزات النصوص')],
            'bcmath'   => ['store', Lang::t('حسابات دقيقة للأسعار وبوابات الدفع')],
            'soap'     => ['store', Lang::t('بوابات الدفع والشحن التي تستخدم SOAP')],
            'gmp'      => ['store', Lang::t('الأعداد الكبيرة ومكتبات التشفير والتوكنات')],
            'process'  => ['store', Lang::t('العمليات الخلفية وطوابير Laravel (pcntl)')],
            'posix'    => ['store', Lang::t('معلومات العمليات، تحتاجها أوامر artisan وWP-CLI')],
            'sockets'  => ['store', Lang::t('الاتصالات المباشرة وWebSocket')],
            'calendar' => ['extra', Lang::t('التحويل بين التقاويم')],
            'ftp'      => ['extra', Lang::t('الاتصال بخوادم FTP من داخل الموقع')],
            'gettext'  => ['extra', Lang::t('ترجمة التطبيقات بملفات mo. ووردبريس لا يحتاجها')],
            'imap'     => ['extra', Lang::t('قراءة صناديق البريد من داخل الموقع')],
            'ldap'     => ['extra', Lang::t('تسجيل الدخول من خادم حسابات الشركة')],
            'pgsql'    => ['extra', Lang::t('الاتصال بقاعدة PostgreSQL')],
            'tidy'     => ['extra', Lang::t('تنظيف أكواد HTML')],
            'bz2'      => ['extra', Lang::t('ضغط ملفات bz2')],
        ];
    }

    /** @return array<string, string> وحدات Apache: كلها في كل البروفايلات */
    public static function apacheCatalog(): array
    {
        return [
            'mod_ssl'        => Lang::t('تشغيل المواقع على HTTPS'),
            'mod_headers'    => Lang::t('رؤوس الحماية والكاش التي تضبطها إضافات ووردبريس في .htaccess'),
            'mod_expires'    => Lang::t('مدة بقاء الصور والملفات في متصفح الزائر'),
            'mod_deflate'    => Lang::t('ضغط الصفحات قبل إرسالها'),
            'mod_proxy'      => Lang::t('تمرير الطلبات إلى خدمات أخرى'),
            'mod_proxy_http' => Lang::t('تمرير الطلبات إلى تطبيقات HTTP مثل Node.js'),
            'mod_proxy_fcgi' => Lang::t('تشغيل PHP-FPM إن فعّلته لاحقًا'),
            'mod_remoteip'   => Lang::t('عنوان الزائر الحقيقي حين يكون Nginx أو CDN أمام Apache'),
        ];
    }

    /** @return array<string, array{name: string, desc: string}> */
    public static function profiles(): array
    {
        return [
            'wordpress' => ['name' => Lang::t('ووردبريس'), 'desc' => Lang::t('ما يحتاجه ووردبريس وأغلب المواقع')],
            'store'     => ['name' => Lang::t('متجر وتطبيقات'), 'desc' => Lang::t('السابق مع ما يحتاجه WooCommerce وLaravel')],
            'custom'    => ['name' => Lang::t('مخصص'), 'desc' => Lang::t('اختر الإضافات بنفسك')],
        ];
    }

    /**
     * @param string[] $custom
     * @return string[] أسماء إضافات PHP للبروفايل
     */
    public static function extensions(string $profile, array $custom = []): array
    {
        if (!in_array($profile, self::PROFILES, true)) {
            throw new InvalidArgumentException(Lang::t('بروفايل غير معروف'));
        }
        $all = self::phpCatalog();
        if ($profile === 'custom') {
            foreach ($custom as $c) {
                if (!is_string($c) || !isset($all[$c])) {
                    throw new InvalidArgumentException(Lang::t('إضافة غير معروفة'));
                }
            }
            return array_values(array_intersect(array_keys($all), $custom));
        }
        $in = $profile === 'store' ? ['wordpress', 'store'] : ['wordpress'];
        return array_keys(array_filter($all, static fn (array $e): bool => in_array($e[0], $in, true)));
    }

    /**
     * @param string[] $custom إضافات «مخصص»
     * @return array<string, mixed>
     */
    public function scan(string $profile = self::DEFAULT_PROFILE, array $custom = []): array
    {
        $want = self::extensions($profile, $custom);
        $out  = [
            'available' => false, 'reason' => null, 'profile' => $profile,
            'php' => [], 'apache' => [], 'missing' => [], 'unavailable' => [],
            'last' => $this->state(),
        ];
        $have = self::names(($this->exec)(['rpm', '-qa', '--qf', '%{NAME}\n', 'ea-*']));
        if (!isset($have['ea-apache24'])) {
            $out['reason'] = Lang::t('EasyApache 4 غير مثبّت على هذا السيرفر');
            return $out;
        }
        // -C أولًا: كاش dnf المحلي يكفي عادة ولا ينتظر الشبكة
        $query = ['repoquery', '--available', '--qf', '%{name}\n', 'ea-php*-php-*', 'ea-apache24-mod*'];
        $repo  = self::names(($this->exec)(['dnf', '-q', '-C', ...$query])) ?: self::names(($this->exec)(['dnf', '-q', ...$query]));
        if ($repo === []) {
            $out['reason'] = Lang::t('تعذّر قراءة مستودع EasyApache 4. جرّب: dnf makecache');
            return $out;
        }

        $item = static function (string $id, string $pkg, string $why) use ($have, $repo, &$out): array {
            $state = isset($have[$pkg]) ? 'installed' : (isset($repo[$pkg]) ? 'missing' : 'unavailable');
            if ($state !== 'installed') {
                $out[$state][] = $pkg;
            }
            return ['id' => $id, 'pkg' => $pkg, 'state' => $state, 'why' => $why];
        };
        foreach (self::apacheCatalog() as $mod => $why) {
            $out['apache'][] = $item($mod, self::APACHE_PREFIX . $mod, $why);
        }
        $catalog = self::phpCatalog();
        foreach (self::phpVersions($have) as $nn) {
            $items = [];
            foreach ($want as $ext) {
                $items[] = $item($ext, "ea-php{$nn}-php-{$ext}", $catalog[$ext][1]);
            }
            $out['php'][] = ['version' => $nn[0] . '.' . $nn[1], 'items' => $items];
        }
        $out['available'] = true;
        return $out;
    }

    /**
     * بروفايل بصيغة EasyApache 4 من المثبَّت فعلًا، يظهر في WHM ⇐ EasyApache 4.
     * من المثبَّت لا من القائمة: تطبيق بروفايل ناقص من WHM يزيل ما ليس فيه.
     *
     * @return array<string, mixed>
     */
    public function ea4Profile(): array
    {
        $have = self::names(($this->exec)(['rpm', '-qa', '--qf', '%{NAME}\n', 'ea-*']));
        unset($have['ea-profiles-cpanel']);
        $tags = ['Raad', 'Apache 2.4'];
        foreach (self::phpVersions($have) as $nn) {
            $tags[] = 'PHP ' . $nn[0] . '.' . $nn[1];
        }
        $pkgs = array_keys($have);
        sort($pkgs);
        return [
            'name'    => 'Raad essentials',
            'desc'    => 'Everything installed on this server, including the essential Apache modules and PHP extensions added by Raad.',
            'version' => '1.0',
            'tags'    => $tags,
            'pkgs'    => $pkgs,
        ];
    }

    /** آخر تثبيت قام به رعد وما زال قابلًا للتراجع. @return array<string, mixed>|null */
    public function state(): ?array
    {
        $s = json_decode((string) @file_get_contents(($this->installDir ?? Paths::installDir()) . '/data/ea_essentials.json'), true);
        if (!is_array($s) || !is_array($s['added'] ?? null) || $s['added'] === []) {
            return null;
        }
        return ['at' => (string) ($s['at'] ?? ''), 'profile' => (string) ($s['profile'] ?? ''), 'added' => array_values($s['added'])];
    }

    /**
     * @param array<string, true> $have
     * @return string[] مثل ['83', '84']
     */
    private static function phpVersions(array $have): array
    {
        $v = [];
        foreach (array_keys($have) as $p) {
            if (preg_match('/^ea-php([0-9]{2})-php-common$/', (string) $p, $m)) {
                $v[] = $m[1];
            }
        }
        sort($v);
        return $v;
    }

    /** @return array<string, true> */
    private static function names(?string $raw): array
    {
        $names = array_filter(array_map('trim', explode("\n", (string) $raw)), static fn (string $l): bool => $l !== '');
        return array_fill_keys($names, true);
    }
}
