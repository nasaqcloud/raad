<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;
use Raad\ApiException;
use Throwable;

/**
 * OptimizePlan — معالج «حسّن كل شيء» (المرحلة 4).
 *
 * فحص واحد يجمع حالة السيرفر من خدمات رعد نفسها، ثم يبني خطة من خطوات:
 *   todo   — تحسين متاح، يُنفَّذ بضغطة (كل خطوة = مهمة مستقلة بسجل حي وصف في سجل التغييرات)
 *   ok     — مضبوط أصلاً، يُعرض كي يرى المدير ما فُحص
 *   manual — يحتاج قراراً لا يتخذه معالج (تعارض، خطر ذاكرة، إعادة تشغيل MariaDB) مع رابط للتبويب
 *
 * القاعدة الأمنية: أوامر كل خطوة يبنيها الخادم من القوائم البيضاء للخدمات الأصلية
 * (SysctlProfile::args، DbTuning::args، SecurityBaseline::args…) وتُحفظ في الخطة على القرص (0600).
 * التنفيذ يقبل معرّف خطوة فقط — لا وسيط من المتصفح يصل إلى أي سكربت — ويرفض خطوة بدأت من قبل
 * أو خطة أقدم من 15 دقيقة.
 */
final class OptimizePlan
{
    public const TTL = 900;

    /** السكربتات التي يُسمح للمعالج بتشغيلها (كلها في CommandRunner::ALLOWED_SCRIPTS) */
    public const SCRIPTS = ['sysctl_tune', 'disk_cleanup', 'db_tune', 'apply_pattern_nginx_apache',
                            'set_cache_level', 'apply_baseline', 'autossl_run'];

    /** أهداف التنظيف التي يقترحها المعالج (نسخ رعد مستثناة: حذفها يُسقط إمكانية التراجع) */
    public const DISK_TARGETS = ['journal', 'pkg_cache', 'rotated_logs', 'tmp', 'core_dumps'];
    /** أقل حجم يستحق خطوة تنظيف */
    public const DISK_MIN_BYTES = 52428800;

    /** أقل مدة تشغيل لـ MariaDB قبل أن يطبّق المعالج قيماً مبنية على قياسها (يوم من الحمل الحقيقي) */
    public const DB_MIN_UPTIME = 86400;

    public const NGINX_PATTERNS = ['nginx_only', 'nginx_apache', 'nginx_litespeed', 'full_hybrid', 'adaptive_mesh'];
    public const GOOD_CACHE = ['medium', 'high', 'maxturbo'];

    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Paths::installDir() . '/data/optimize_plan.json';
    }

    // ── بناء الخطة (دالة نقية — تُختبر بحقائق وهمية) ───────────────────────────

    /**
     * @param array<string, mixed> $f الحقائق من collect()
     * @return array<string, mixed>
     */
    public static function build(array $f, ?int $now = null): array
    {
        $steps = [];
        // القرص آخراً: تثبيت Nginx في خطوة الويب سيرفر يعيد ملء كاش dnf
        foreach (['sysctl', 'db', 'webserver', 'cache', 'security', 'ssl', 'disk'] as $area) {
            try {
                $fn = 'area' . ucfirst($area);
                foreach (self::$fn($f) as $s) {
                    $steps[] = $s + ['area' => $area];
                }
            } catch (Throwable $e) {
                $steps[] = self::manual($area . '_error', $area, Lang::t('تعذّر فحص هذا الجزء'), $e->getMessage(), null);
            }
        }
        $counts = ['todo' => 0, 'ok' => 0, 'manual' => 0];
        foreach ($steps as &$s) {
            $counts[$s['status']]++;
            $s['commands'] = array_map(static fn (array $c): string => $c[0] . ($c[1] !== [] ? ' ' . implode(' ', $c[1]) : ''), $s['calls']);
        }
        unset($s);
        return ['generated_at' => $now ?? time(), 'ttl' => self::TTL, 'counts' => $counts, 'steps' => $steps];
    }

    /** @param list<array{0: string, 1: string[], 2: string}> $calls */
    private static function todo(string $id, string $area, string $title, string $current, string $proposed,
                                 string $why, string $risk, bool $default, array $calls, string $undo, array $post = []): array
    {
        foreach ($calls as $c) {
            if (!in_array($c[0], self::SCRIPTS, true)) {
                throw new InvalidArgumentException("script not allowed in wizard: {$c[0]}");
            }
        }
        return ['id' => $id, 'area' => $area, 'status' => 'todo', 'title' => $title, 'current' => $current,
                'proposed' => $proposed, 'why' => $why, 'risk' => $risk, 'default' => $default,
                'calls' => $calls, 'post_config' => $post, 'undo' => $undo, 'link' => null, 'needs' => null];
    }

    private static function ok(string $id, string $area, string $title, string $current): array
    {
        return ['id' => $id, 'area' => $area, 'status' => 'ok', 'title' => $title, 'current' => $current,
                'proposed' => null, 'why' => null, 'risk' => null, 'default' => false, 'calls' => [],
                'post_config' => [], 'undo' => null, 'link' => null];
    }

    private static function manual(string $id, string $area, string $title, string $why, ?string $link): array
    {
        return ['id' => $id, 'area' => $area, 'status' => 'manual', 'title' => $title, 'current' => null,
                'proposed' => null, 'why' => $why, 'risk' => null, 'default' => false, 'calls' => [],
                'post_config' => [], 'undo' => null, 'link' => $link];
    }

    /** @return list<array<string, mixed>> */
    private static function areaSysctl(array $f): array
    {
        $s = $f['sysctl'] ?? null;
        if (!is_array($s)) {
            return [];
        }
        $changes = is_array($s['changes'] ?? null) ? $s['changes'] : [];
        if ($changes === []) {
            return [self::ok('sysctl', 'sysctl', Lang::t('ضبط النواة للشبكة والذاكرة'), Lang::t('كل القيم مناسبة لسيرفر ويب'))];
        }
        $cur = [];
        foreach ($s['keys'] ?? [] as $k) {
            if (!empty($k['change'])) {
                $cur[] = $k['key'] . ' ' . $k['current'] . ' → ' . $k['recommended'];
            }
        }
        return [self::todo('sysctl', 'sysctl', Lang::t('ضبط النواة للشبكة والذاكرة'),
            Lang::t('{0} قيمة مصمّمة لجهاز مكتبي', count($changes)), implode(' · ', $cur),
            Lang::t('طوابير اتصال أكبر تحت الذروة، منافذ لا تنفد بين Nginx وApache، وذاكرة MySQL وPHP لا تُنقل إلى swap. يسري فوراً بلا إعادة تشغيل.')
                . (($s['writable'] ?? true) === false ? ' ' . Lang::t('يبدو أن هذا VPS حاوية لا تسمح بتغيير النواة — بعض القيم قد تُرفض.') : ''),
            'safe', true, [['sysctl_tune', SysctlProfile::args($changes), Lang::t('ضبط النواة')]],
            Lang::t('الصيانة ← ضبط النواة ← تراجع (القيم السابقة محفوظة)'))];
    }

    /** @return list<array<string, mixed>> */
    private static function areaDisk(array $f): array
    {
        $d = $f['disk'] ?? null;
        if (!is_array($d)) {
            return [];
        }
        $calls = [];
        $total = 0;
        foreach (self::DISK_TARGETS as $t) {
            $b = (int) ($d['targets'][$t]['bytes'] ?? 0);
            if (($d['targets'][$t]['available'] ?? true) !== false && $b >= self::DISK_MIN_BYTES) {
                $calls[] = ['disk_cleanup', [$t], Lang::t('تنظيف القرص: {0}', $t)];
                $total  += $b;
            }
        }
        $full = [];
        foreach ($d['mounts'] ?? [] as $m) {
            if (($m['used_pct'] ?? 0) >= 85) {
                $full[] = $m['mount'] . ' ' . $m['used_pct'] . '%';
            }
        }
        $fullTxt = $full !== [] ? ' ' . Lang::t('أقسام شبه ممتلئة: {0}.', implode(', ', $full)) : '';
        if ($calls === []) {
            return [self::ok('disk', 'disk', Lang::t('تنظيف القرص'), Lang::t('لا شيء يستحق الحذف (أقل من 50 MB في كل هدف).') . $fullTxt)];
        }
        return [self::todo('disk', 'disk', Lang::t('تنظيف القرص'),
            Lang::t('{0} قابلة للاسترداد بأمان', self::mb($total)) . $fullTxt,
            implode(', ', array_map(static fn (array $c): string => $c[1][0], $calls)),
            Lang::t('سجلات مدوّرة قديمة، journal فوق 200 MB، كاش الحزم، ملفات مؤقتة غير مستعملة وتفريغات انهيار. لا يُلمس /home ولا السجلات الحالية ولا نسخ رعد الاحتياطية.'),
            'safe', true, $calls, Lang::t('لا تراجع — المحذوف سجلات قديمة وكاش يُعاد إنشاؤه'))];
    }

    /** @return list<array<string, mixed>> */
    private static function areaDb(array $f): array
    {
        $db = $f['db'] ?? null;
        if (!is_array($db)) {
            return [];
        }
        $title = Lang::t('ضبط MariaDB/MySQL');
        if (($db['running'] ?? false) !== true) {
            return [self::manual('db', 'db', $title, Lang::t('MariaDB/MySQL غير متاح — لا ضبط بلا أرقام حيّة.'), 'db')];
        }
        $out = [];
        $sug   = is_array($db['suggest'] ?? null) ? $db['suggest'] : [];
        // split يعيد أسماء المفاتيح فقط؛ القيم في apply
        $apply = is_array($sug['apply'] ?? null) ? $sug['apply'] : [];
        $dyn   = array_intersect_key($apply, array_flip(is_array($sug['split']['dynamic'] ?? null) ? $sug['split']['dynamic'] : []));
        $sta   = array_intersect_key($apply, array_flip(is_array($sug['split']['static'] ?? null) ? $sug['split']['static'] : []));
        $memOk = array_key_exists('dyn_memory_ok', $db) ? $db['dyn_memory_ok'] === true : ($sug['risk']['memory_ok'] ?? true) === true;
        $cur   = is_array($sug['current'] ?? null) ? $sug['current'] : [];
        // المعالج لا يخفّض max_connections أبداً: قياس هادئ يبدو كأن 30 اتصالاً تكفي، ثم يأتي الحمل
        $curMax = (int) ($cur['max_connections']['value'] ?? 0);
        $lowerConn = isset($dyn['max_connections']) && $curMax > 0 && (int) $dyn['max_connections'] < $curMax;
        if ($lowerConn) {
            unset($dyn['max_connections']);
        }
        $uptime = $db['uptime_s'] ?? null;
        $young  = is_numeric($uptime) && (int) $uptime < self::DB_MIN_UPTIME;
        if ($dyn !== [] && $young) {
            $out[] = self::manual('db_tune', 'db', $title,
                Lang::t('MariaDB يعمل منذ {0} ساعة فقط — القياس لا يمثّل الحمل الحقيقي. المعالج يقترح بعد 24 ساعة تشغيل على الأقل، أو راجع القيم بنفسك من تبويب قواعد البيانات.', round((int) $uptime / 3600, 1)), 'db');
            $dyn = [];
        }
        if ($lowerConn) {
            $out[] = self::manual('db_conn', 'db', Lang::t('تخفيض max_connections'),
                Lang::t('الفحص يقترح تخفيض max_connections من {0}. المعالج لا يخفّضه لأن ذروة غير مقيسة ترفض الاتصالات — قرّر من تبويب قواعد البيانات.', $curMax), 'db');
        }
        if ($dyn !== [] && $memOk) {
            $pairs = [];
            foreach ($dyn as $k => $v) {
                $pairs[] = $k . ' ' . ($cur[$k]['value'] ?? '?') . ' → ' . $v;
            }
            $out[] = self::todo('db_tune', 'db', $title, Lang::t('{0} إعداد لا يناسب الأحمال المقيسة', count($dyn)),
                implode(' · ', $pairs),
                Lang::t('كل قيمة مبنية على قياس حيّ من تبويب قواعد البيانات، وتُطبَّق فوراً (SET GLOBAL) وتُكتب في ملف رعد لتبقى بعد إعادة التشغيل. لا تُعاد تشغيل MariaDB.'),
                'safe', true, [['db_tune', DbTuning::args($dyn), Lang::t('ضبط قاعدة البيانات')]],
                Lang::t('قواعد البيانات ← ضبط الإعدادات ← إرجاع الافتراضي، أو من سجل التغييرات'));
        } elseif ($dyn !== []) {
            $out[] = self::manual('db_tune', 'db', $title,
                Lang::t('القيم المقترحة تتجاوز ميزانية الذاكرة الآمنة — راجعها وقرّر من تبويب قواعد البيانات.') . ' ' . implode(' ', $db['dyn_messages'] ?? $sug['risk']['messages'] ?? []), 'db');
        }
        if ($sta !== []) {
            $out[] = self::manual('db_restart', 'db', Lang::t('إعدادات MariaDB تحتاج إعادة تشغيل'),
                Lang::t('{0} لا تسري إلا بإعادة تشغيل MariaDB، والمعالج لا يعيد تشغيلها أبداً. طبّقها من تبويب قواعد البيانات في وقت هادئ.', implode(', ', array_keys($sta))), 'db');
        }
        $score = $db['score']['score'] ?? null;
        $crit  = (int) ($db['score']['counts']['critical'] ?? 0);
        if (is_numeric($score) && ($crit > 0 || $score < 75)) {
            $out[] = self::manual('db_audit', 'db', Lang::t('الفحص الشامل لقاعدة البيانات: {0}/100', (int) $score),
                Lang::t('{0} مشكلة حرجة. بعضها يُصلح بضغطة (جداول مجزّأة، MyISAM، مستخدمون مجهولون) لكنه يمسّ بيانات، فيبقى قرارك من تبويب قواعد البيانات.', $crit), 'db');
        }
        $tuneIds = array_column($out, 'id');
        if (!in_array('db_tune', $tuneIds, true) && !in_array('db_conn', $tuneIds, true)) {
            array_unshift($out, self::ok('db', 'db', $title, is_numeric($score) ? Lang::t('الإعدادات مضبوطة — درجة الصحة {0}/100', (int) $score) : Lang::t('مضبوطة')));
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function areaWebserver(array $f): array
    {
        $pattern = (string) ($f['pattern'] ?? 'unknown');
        $title   = Lang::t('Nginx أمام Apache مع كاش');
        if (in_array($pattern, self::NGINX_PATTERNS, true)) {
            return [self::ok('webserver', 'webserver', $title, Lang::t('مفعَّل (النمط {0})', $pattern))];
        }
        $blocks = array_values(array_filter($f['compat']['conflicts'] ?? [], static fn ($c): bool => is_array($c) && ($c['severity'] ?? '') === 'block'));
        if ($blocks !== []) {
            return [self::manual('webserver', 'webserver', $title,
                Lang::t('لا يمكن: {0}', implode(' · ', array_map(static fn (array $c): string => (string) $c['title'] . ' — ' . (string) $c['detail'], $blocks))), 'webserver')];
        }
        return [self::todo('webserver', 'webserver', $title,
            $pattern === 'apache_only' ? Lang::t('Apache وحده على 80/443') : Lang::t('غير معروف (لم يُطبَّق نمط من رعد)'),
            Lang::t('Nginx على 80/443 يخدم الملفات الثابتة والكاش، وApache خلفه لـ PHP و.htaccess'),
            Lang::t('أكبر مكسب منفرد: الملفات الثابتة والصفحات المخزّنة لا تمر بـ Apache، فيتحمّل السيرفر أضعاف الزوار. السكربت يفحص كل الدومينات بعد التبديل ويعيد Apache كما كان تلقائياً إن فشل أي منها.'),
            'ports', true, [['apply_pattern_nginx_apache', [], Lang::t('تطبيق النمط: {0}', 'nginx_apache')]],
            Lang::t('الويب سيرفر ← Apache فقط'), ['webserver_pattern' => 'nginx_apache'])];
    }

    /** @return list<array<string, mixed>> */
    private static function areaCache(array $f): array
    {
        $level = $f['cache_level'] ?? null;
        $title = Lang::t('مستوى الكاش');
        // FastCGI Cache يحتاج Nginx: إن لم يكن Nginx مفعّلاً ولن يُفعَّل في هذه الخطة → OPcache فقط
        $pattern  = (string) ($f['pattern'] ?? 'unknown');
        $nginxOn  = in_array($pattern, self::NGINX_PATTERNS, true);
        $blocked  = array_filter($f['compat']['conflicts'] ?? [], static fn ($c): bool => is_array($c) && ($c['severity'] ?? '') === 'block') !== [];
        if (is_string($level) && in_array($level, self::GOOD_CACHE, true)) {
            if ($nginxOn) {
                return [self::ok('cache', 'cache', $title, Lang::t('المستوى {0}', $level))];
            }
            // المستوى محفوظ لكن كاش الصفحات لا يعمل بلا Nginx (مثلاً بعد التراجع إلى Apache وحده).
            // لا خطوة هنا: إعادة تطبيق المستوى لا تفيد — خطوة الويب سيرفر هي التي تُعيده.
            $why = $blocked
                ? Lang::t('كاش صفحات Nginx غير متاح على هذا السيرفر (تعارض)؛ يعمل OPcache وحده.')
                : Lang::t('كاش صفحات Nginx لا يعمل بلا Nginx أمام Apache. فعّل خطوة «Nginx أمام Apache» ليعود تلقائياً.');
            return [self::manual('cache_inactive', 'cache', Lang::t('كاش الصفحات غير فعّال'),
                Lang::t('المستوى {0} محفوظ، لكن النمط الحالي {1}.', $level, $pattern) . ' ' . $why,
                $blocked ? 'cache' : 'webserver')];
        }
        $target   = ($nginxOn || !$blocked) ? 'medium' : 'light';
        if ($level === $target) {
            return [self::ok('cache', 'cache', $title, Lang::t('المستوى {0}', $level))];
        }
        $needs = ($target === 'medium' && !$nginxOn) ? 'webserver' : null;
        return [['needs' => $needs] + self::todo('cache', 'cache', $title,
            is_string($level) ? Lang::t('المستوى {0}', $level) : Lang::t('لم يُضبط من رعد'),
            $target === 'medium' ? Lang::t('medium: OPcache 256 MB + كاش صفحات Nginx (FastCGI)') : Lang::t('light: OPcache 128 MB'),
            $target === 'medium'
                ? Lang::t('PHP لا يعيد ترجمة الكود في كل طلب، والصفحات العامة تُخدم من كاش Nginx بلا PHP ولا قاعدة بيانات. صفحات المسجّلين والسلة والدفع مستثناة.')
                : Lang::t('PHP لا يعيد ترجمة الكود في كل طلب. كاش الصفحات يحتاج Nginx، وهو غير متاح هنا.'),
            'reload', true, [['set_cache_level', [$target], Lang::t('تطبيق مستوى الكاش: {0}', $target)]],
            Lang::t('الكاش ← اختر مستوى آخر، أو من سجل التغييرات'), ['cache_level' => $target])];
    }

    /** @return list<array<string, mixed>> */
    private static function areaSecurity(array $f): array
    {
        $sec = $f['security'] ?? null;
        if (!is_array($sec) || !is_array($sec['report'] ?? null)) {
            return [];
        }
        $title = Lang::t('التحصين الأساسي للمواقع');
        $rows  = array_values(array_filter($sec['report']['items'] ?? [], static fn ($r): bool => is_array($r) && !empty($r['selected'])));
        $needs = array_values(array_filter($rows, static fn (array $r): bool => ($r['state'] ?? '') === 'needs_change'));
        $applied = is_string($sec['applied_level'] ?? null) && $sec['applied_level'] !== '';
        if ($needs === [] && $applied) {
            return [self::ok('security', 'security', $title, Lang::t('مطبَّق (المستوى {0})', (string) $sec['applied_level']))];
        }
        $level = SecurityBaseline::DEFAULT_LEVEL;
        $items = SecurityBaseline::defaultItems();
        $labels = array_map(static fn (array $r): string => (string) $r['label'], $needs !== [] ? $needs : $rows);
        return [self::todo('security', 'security', $title,
            $needs !== [] ? Lang::t('{0} بند غير مطبَّق', count($needs)) : Lang::t('لم يُطبَّق من رعد بعد'),
            implode(', ', $labels),
            Lang::t('حجب دوال PHP الخطرة على كل إصدارات PHP ({0})، منع تعديل الملفات من لوحة ووردبريس، وتحصين Nginx. غير مختار افتراضياً: إضافات النسخ الاحتياطي وضغط الصور وWP-CLI قد تحتاج proc_open أو exec — اختره إن كنت تعرف أن مواقعك لا تحتاجها.', implode(', ', SecurityBaseline::LEVEL_FUNCS[$level])),
            'reload', false,
            [['apply_baseline', SecurityBaseline::args('apply', $level, $items), Lang::t('التحصين الأساسي')]],
            Lang::t('الحماية ← الحماية الأساسية، أو من سجل التغييرات (كل ملف له نسخة احتياطية)'),
            ['security_baseline_level' => $level, 'security_baseline_items' => implode(',', $items)])];
    }

    /** @return list<array<string, mixed>> */
    private static function areaSsl(array $f): array
    {
        $s = $f['ssl'] ?? null;
        if (!is_array($s)) {
            return [];
        }
        $c = is_array($s['counts'] ?? null) ? $s['counts'] : [];
        $title = Lang::t('شهادات SSL');
        $bad   = (int) ($c['expired'] ?? 0) + (int) ($c['critical'] ?? 0) + (int) ($c['warning'] ?? 0) + (int) ($c['mismatch'] ?? 0);
        $unsec = (int) ($c['unsecured'] ?? 0);
        if ($bad === 0 && $unsec === 0) {
            return [self::ok('ssl', 'ssl', $title, Lang::t('{0} شهادة سليمة', (int) ($c['total'] ?? 0)))];
        }
        $cur = Lang::t('{0} منتهية أو قريبة الانتهاء أو لا تغطي الدومين، {1} دومين بلا SSL', $bad, $unsec);
        if (($s['autossl'] ?? false) !== true) {
            return [self::manual('ssl', 'ssl', $title, $cur . ' — ' . Lang::t('AutoSSL غير متاح على هذا السيرفر.'), 'maint')];
        }
        return [self::todo('ssl', 'ssl', $title, $cur, Lang::t('تشغيل AutoSSL لكل المستخدمين الآن'),
            Lang::t('يجدّد القريب من الانتهاء ويصدر شهادات للدومينات بلا SSL إن كان DNS يشير إلى هذا السيرفر. الدومين الذي لا يشير إليه يبقى كما هو.'),
            'safe', true, [['autossl_run', [], Lang::t('تشغيل AutoSSL')]],
            Lang::t('لا حاجة — الشهادات الجديدة لا تُلغي شيئاً'))];
    }

    private static function mb(int $b): string
    {
        return $b >= 1073741824 ? round($b / 1073741824, 1) . ' GB' : round($b / 1048576) . ' MB';
    }

    // ── جمع الحقائق من خدمات رعد (كل جزء مستقل: فشل واحد لا يُسقط الخطة) ─────────

    /** @return array<string, mixed> */
    public static function collect(DB $db, string $installDir): array
    {
        $f = [];
        $try = static function (callable $fn) {
            try {
                return $fn();
            } catch (Throwable) {
                return null;
            }
        };
        $f['compat'] = $try(static fn () => (new Compatibility())->detect()) ?? ['conflicts' => []];
        $f['pattern'] = $try(static function () use ($db, $installDir): string {
            $file = $installDir . '/data/current_pattern';
            return is_file($file) ? trim((string) file_get_contents($file)) : ($db->getConfig('webserver_pattern') ?? 'unknown');
        }) ?? 'unknown';
        $f['cache_level'] = $try(static fn () => $db->getConfig('cache_level'));
        $f['sysctl'] = $try(static fn () => (new SysctlProfile())->status());
        $f['disk']   = $try(static fn () => (new DiskReport())->report());
        $f['ssl']    = $try(static fn () => (new SslInventory())->inventory());
        $f['db']     = $try(static function () use ($installDir): array {
            $diag = (new DbDiagnostics([
                'cache_file'     => $installDir . '/data/db_diag.json',
                'php_cache_file' => $installDir . '/data/php_diag.json',
            ]))->get(true);
            $running = ($diag['server']['running'] ?? false) === true;
            $sug     = $running ? DbTuning::suggest($diag) : null;
            // بوابة الذاكرة على ما سيطبّقه المعالج فعلاً (الحيّ فقط)، لا على المقترح كله
            $dyn     = $sug !== null ? array_intersect_key($sug['apply'], array_flip($sug['split']['dynamic'])) : [];
            $dynRisk = $dyn !== [] ? DbTuning::risk($diag, $dyn) : null;
            return ['running' => $running, 'suggest' => $sug, 'score' => $diag['score'] ?? null,
                    'uptime_s' => $diag['server']['uptime_s'] ?? null,
                    'dyn_memory_ok' => $dynRisk === null ? true : ($dynRisk['memory_ok'] ?? false) === true,
                    'dyn_messages'  => $dynRisk['messages'] ?? []];
        });
        $f['security'] = $try(static function () use ($db, $installDir): array {
            $scan = new SecurityScan([
                'cache_file'   => $installDir . '/data/security_scan.json',
                'checksum_dir' => $installDir . '/data',
                'install_dir'  => $installDir,
            ]);
            $cached = $scan->cached();
            $sites  = is_array($cached['sites'] ?? null) ? $cached['sites'] : [];
            return [
                'report'        => SecurityBaseline::report($scan->serverPosture(), $sites, SecurityBaseline::DEFAULT_LEVEL, SecurityBaseline::defaultItems()),
                'applied_level' => $db->getConfig('security_baseline_level'),
            ];
        });
        return $f;
    }

    // ── التخزين: الخطة على القرص، والتنفيذ يقرأ منها فقط ─────────────────────────

    /** @param array<string, mixed> $plan */
    public function save(array $plan): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $this->file . '.tmp';
        if (file_put_contents($tmp, json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
            throw new \RuntimeException('cannot write optimize plan');
        }
        @chmod($tmp, 0600);
        rename($tmp, $this->file);
    }

    /** @return array<string, mixed>|null الخطة إن كانت أحدث من TTL */
    public function load(?int $now = null): ?array
    {
        $raw = @file_get_contents($this->file);
        $p   = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($p) || !is_array($p['steps'] ?? null) || ($now ?? time()) - (int) ($p['generated_at'] ?? 0) > self::TTL) {
            return null;
        }
        return $p;
    }

    /**
     * يحجز خطوة للتنفيذ: يجب أن تكون todo ولم تبدأ، والخطة طازجة. يُعلَّم started_at قبل الإرجاع
     * فضغطة مزدوجة أو تبويبان مفتوحان لا يشغّلان الخطوة مرتين.
     *
     * @return array<string, mixed>
     */
    public function claim(mixed $id, ?int $now = null): array
    {
        if (!is_string($id) || preg_match('/^[a-z_]{2,32}$/', $id) !== 1) {
            throw new InvalidArgumentException(Lang::t('معرّف خطوة غير صالح'));
        }
        $fp = fopen($this->file . '.lock', 'c');
        if ($fp === false || !flock($fp, LOCK_EX)) {
            throw new \RuntimeException('cannot lock optimize plan');
        }
        try {
            $plan = $this->load($now);
            if ($plan === null) {
                throw new ApiException(Lang::t('انتهت صلاحية الفحص (15 دقيقة) — أعد الفحص ثم نفّذ'), 409);
            }
            foreach ($plan['steps'] as $i => $s) {
                if (($s['id'] ?? null) !== $id) {
                    continue;
                }
                if (($s['status'] ?? '') !== 'todo') {
                    throw new ApiException(Lang::t('هذه الخطوة ليست تحسيناً قابلاً للتنفيذ في آخر فحص — إن تغيّر السيرفر منذ الفحص فأعد الفحص'), 409);
                }
                if (!empty($s['started_at'])) {
                    throw new ApiException(Lang::t('بدأت هذه الخطوة من قبل — أعد الفحص لرؤية الحالة الجديدة'), 409);
                }
                $plan['steps'][$i]['started_at'] = $now ?? time();
                $this->save($plan);
                return $s;
            }
            throw new ApiException(Lang::t('خطوة غير موجودة في الفحص الحالي'), 404);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * يحوّل خطوة محجوزة إلى خطوات JobRunner (الوسائط هي نفسها القائمة المسموحة: بناها الخادم).
     *
     * @param array<string, mixed> $step
     * @return list<array<string, mixed>>
     */
    public static function jobSteps(array $step): array
    {
        $out = [];
        foreach ($step['calls'] ?? [] as $c) {
            if (!is_array($c) || !in_array($c[0] ?? null, self::SCRIPTS, true) || !is_array($c[1] ?? null)) {
                throw new InvalidArgumentException('invalid wizard call');
            }
            $args  = array_values(array_map('strval', $c[1]));
            $out[] = ['script_key' => $c[0], 'allowed_args' => $args, 'args' => $args, 'label' => (string) ($c[2] ?? $c[0])];
        }
        if ($out === []) {
            throw new InvalidArgumentException('empty wizard step');
        }
        return $out;
    }
}
