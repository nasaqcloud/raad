<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * لغة الواجهة (i18n) — مصدر واحد لـ whm-plugin/index.php (عند عرض الصفحة) وللـ API.
 *
 * الأسلوب gettext: النص العربي هو المفتاح، وlang/<code>.json يحمل الترجمة.
 * العربية لا تحتاج ملفاً: هي لغة المصدر. نص بلا ترجمة يظهر بالعربية كما هو.
 *
 * اللغة المختارة في config/ui.json ({"lang": "en"}). غياب الملف = العربية — سلوك
 * كل تثبيت قائم قبل الميزة لا يتغير.
 */
final class Lang
{
    /** اللغات المتاحة: الرمز → الاسم بلغته (يظهر في زر التبديل) */
    public const SUPPORTED = ['ar' => 'العربية', 'en' => 'English'];
    public const DEFAULT = 'ar';

    /** @var array<string, array<string, string>> */
    private static array $dicts = [];
    private static ?string $current = null;

    public static function installDir(): string
    {
        $d = getenv('RAAD_INSTALL_DIR');
        return ($d === false || $d === '') ? '/opt/raad' : rtrim($d, '/');
    }

    /** ملفات كاش في data/ تحوي نصوص واجهة مُترجمة وقت التوليد */
    public const LANG_BOUND_CACHES = ['php_diag.json', 'db_diag.json', 'security_scan.json', 'cloaking_scan.json'];

    private static function uiFile(): string
    {
        return self::installDir() . '/config/ui.json';
    }

    public static function current(): string
    {
        if (self::$current !== null) {
            return self::$current;
        }
        $raw = @file_get_contents(self::uiFile());
        $cfg = $raw === false ? null : json_decode($raw, true);
        $lang = is_array($cfg) && is_string($cfg['lang'] ?? null) ? $cfg['lang'] : self::DEFAULT;
        return self::$current = isset(self::SUPPORTED[$lang]) ? $lang : self::DEFAULT;
    }

    /** لغة هذه العملية وحدها، بلا حفظ — سطر الأوامر عربي كله مهما كانت لغة الواجهة */
    public static function useOnly(string $lang): void
    {
        self::$current = isset(self::SUPPORTED[$lang]) ? $lang : self::DEFAULT;
    }

    /** يحفظ اللغة (ذرّياً). يرمي إن كانت غير مدعومة. */
    public static function set(string $lang): void
    {
        if (!isset(self::SUPPORTED[$lang])) {
            throw new \InvalidArgumentException('unsupported language');
        }
        $file = self::uiFile();
        $raw = @file_get_contents($file);
        $cfg = $raw === false ? [] : (json_decode($raw, true) ?: []);
        $changed = ($cfg['lang'] ?? self::DEFAULT) !== $lang;
        $cfg['lang'] = $lang;
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, json_encode($cfg, JSON_PRETTY_PRINT) . "\n") === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ui.json');
        }
        @chmod($file, 0640);
        self::$current = $lang;
        if ($changed) {
            // النتائج المخزّنة تحمل نصوصاً باللغة السابقة (تشخيص PHP/قواعد البيانات، فحص الأمان)
            // فتُحذف لتُبنى من جديد باللغة الجديدة بدل عرض خليط لغتين حتى انتهاء صلاحيتها
            foreach (self::LANG_BOUND_CACHES as $cache) {
                @unlink(self::installDir() . '/data/' . $cache);
            }
        }
    }

    /** @return array<string, string> القاموس (فارغ للعربية أو لملف مفقود/معطوب) */
    public static function dict(?string $lang = null): array
    {
        $lang ??= self::current();
        if ($lang === self::DEFAULT || !isset(self::SUPPORTED[$lang])) {
            return [];
        }
        if (!isset(self::$dicts[$lang])) {
            $raw = @file_get_contents(self::installDir() . "/lang/{$lang}.json");
            $d = $raw === false ? null : json_decode($raw, true);
            // القيم الفارغة (مفتاح بلا ترجمة بعد) تُسقط كي يظهر العربي بدل نص فارغ
            self::$dicts[$lang] = is_array($d) ? array_filter($d, static fn($v) => is_string($v) && $v !== '') : [];
        }
        return self::$dicts[$lang];
    }

    /** t('آخر توليد {0}', $time) — نفس دلالة t() في الواجهة. */
    public static function t(string $s, mixed ...$args): string
    {
        $out = self::dict()[$s] ?? $s;
        if ($args) {
            $out = preg_replace_callback('/\{(\d+)\}/', static fn($m) => array_key_exists((int) $m[1], $args)
                ? (string) $args[(int) $m[1]] : $m[0], $out) ?? $out;
        }
        return $out;
    }

    /**
     * ترجمة نص جاهز وُلِّد خارج هذا الطلب — مخرجات nginx_sync.php في webserver_state.json.
     *
     * المولّد يبقى عربياً عمداً: تعليقات ملفات الإعداد التي يكتبها تتضمن نفس النصوص، ولغة
     * الواجهة يجب ألا تغيّر بايتاً واحداً في إعداد Nginx (فرق بايت = reload). فتُترجم الحالة
     * عند العرض: مطابقة تامة أولاً، ثم قوالب القاموس ذات {n} (الأكثر نصاً حرفياً أولاً)،
     * وما التُقط في {n} يُترجم بدوره (سبب داخل تحذير). نص بلا مطابقة يبقى كما هو.
     */
    public static function tr(string $s): string
    {
        if (self::current() === self::DEFAULT || !preg_match('/[\x{0600}-\x{06FF}]/u', $s)) {
            return $s;
        }
        $d = self::dict();
        if (isset($d[$s])) {
            return $d[$s];
        }
        foreach (self::patterns() as [$re, $key]) {
            if (preg_match($re, $s, $m)) {
                $args = [];
                foreach ($m as $name => $v) {
                    if (is_string($name)) {
                        // قوائم المولّد تُفصل بالفاصلة العربية «، » — تُستبدل في القيم الملتقطة
                        $args[(int) substr($name, 1)] = self::tr(str_replace('، ', ', ', $v));
                    }
                }
                ksort($args);
                return self::t($key, ...$args);
            }
        }
        return $s;
    }

    /** tr() على كل قيمة نصية في بنية متداخلة (المفاتيح لا تُمس) */
    public static function trDeep(mixed $v): mixed
    {
        if (is_string($v)) {
            return self::tr($v);
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::trDeep($x);
            }
        }
        return $v;
    }

    /** @var array<string, list<array{0:string,1:string}>> */
    private static array $patterns = [];

    /** @return list<array{0:string,1:string}> [regex, المفتاح] لكل مفتاح فيه {n} */
    private static function patterns(): array
    {
        $lang = self::current();
        if (isset(self::$patterns[$lang])) {
            return self::$patterns[$lang];
        }
        $list = [];
        foreach (self::dict() as $key => $_) {
            $key = (string) $key;
            if (!str_contains($key, '{') || !preg_match('/\{\d+\}/', $key)) {
                continue;
            }
            $re = '';
            $seen = [];
            $lit = 0;
            foreach (preg_split('/(\{\d+\})/', $key, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
                if (preg_match('/^\{(\d+)\}$/', $part, $pm)) {
                    $re .= isset($seen[$pm[1]]) ? "\\k<p{$pm[1]}>" : "(?<p{$pm[1]}>.*?)";
                    $seen[$pm[1]] = true;
                } else {
                    $re .= preg_quote($part, '~');
                    $lit += mb_strlen($part);
                }
            }
            $list[] = [$lit, '~^' . $re . '$~su', $key];
        }
        usort($list, static fn($a, $b) => $b[0] <=> $a[0]);
        return self::$patterns[$lang] = array_map(static fn($e) => [$e[1], $e[2]], $list);
    }

    public static function dir(?string $lang = null): string
    {
        return ($lang ?? self::current()) === 'ar' ? 'rtl' : 'ltr';
    }

    /** للاختبارات فقط: يمسح الكاش الداخلي */
    public static function reset(): void
    {
        self::$dicts = [];
        self::$current = null;
    }
}
