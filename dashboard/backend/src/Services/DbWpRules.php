<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * توصيات تقرير ووردبريس (DbWpReport). كل قاعدة تشرح ما قيس وماذا يفيد، والتنظيف اختياري: زر في سطر
 * العنصر نفسه لا يعمل إلا بضغطة المستخدم، ولا يدخل في أي ضبط تلقائي.
 *
 * زر السطر = `action` فيه كل ما سيُنفَّذ. الواجهة تعيده كما هو، وDbDiagnosticsController::itemArgs لا يقبل
 * إلا ما يطابق عنصراً ظهر في فحص جديد.
 */
final class DbWpRules
{
    /** منتهٍ منذ أكثر من يوم: ووردبريس ينظف يومياً، فما انتهى اليوم تراكم طبيعي */
    public const OVERDUE_MIN   = 200;
    public const OEMBED_MIN    = 500;
    public const BIG_TERM      = 20000;
    /** استعلامات في الطلب الواحد (الوسيط): فوقها الصفحة نفسها تحتاج مراجعة */
    public const PER_REQUEST   = 100;
    public const REPEATED      = 20;
    public const XMLRPC_HOUR   = 30;
    public const MIN_REQUESTS  = 5;
    /** الوسيطات التي يقرؤها كل إجراء من action، بترتيب وسائط السكربت */
    public const ACTION_FIELDS = [
        'drop_index'      => ['database', 'table', 'index'],
        'clean_transients' => ['database', 'table'],
        'clean_oembed'    => ['database', 'table'],
        'autoload_off'    => ['database', 'table', 'option'],
        'autoload_on'     => ['database', 'table', 'option'],
        'cron_real'       => ['domain'],
        'cron_undo'       => ['domain'],
    ];

    /**
     * @param array<string, mixed> $diag
     * @param array<int, array<string, mixed>> $recs
     */
    public static function evaluate(array $diag, array &$recs): void
    {
        $r = is_array($diag['wp_report'] ?? null) ? $diag['wp_report'] : [];
        if (($r['available'] ?? false) !== true) {
            return;
        }
        $live = array_values(array_filter($r['sites'], static fn (array $s): bool => !$s['old_copy']));
        self::duplicateIndexes($r, $recs);
        self::transients($live, $recs);
        self::oembed($live, $recs);
        self::bigOptions($live, $recs);
        self::cron($live, $recs);
        self::objectCache($live, $recs);
        self::optionWrites($r, $recs);
        self::queriesPerRequest($r, $recs);
        self::metaValueSort($diag, $r, $recs);
        self::bigTerms($live, $recs);
        self::litespeed($live, $recs);
        self::xmlrpc($live, $recs);
        self::oldCopies($r, $recs);
        self::undo($r, $recs);
    }

    /** @param array<string, mixed> $evidence @param array<int, array<string, mixed>> $items */
    private static function add(array &$recs, string $id, string $sev, string $title, string $detail, array $evidence, array $items = [],
                                string $verdict = 'review', string $category = 'performance'): void
    {
        $recs[] = ['id' => $id, 'severity' => $sev, 'category' => $category, 'title' => $title, 'detail' => $detail,
                   'evidence' => $evidence, 'suggest' => [], 'verdict' => $verdict, 'items' => $items, 'actions' => [], 'fix' => null];
    }

    /** اسم الموقع للعرض: الدومين إن عُرف وإلا القاعدة */
    private static function siteName(array $s): string
    {
        return (string) ($s['domain'] ?? $s['database']);
    }

    /** @param array<string, mixed> $r */
    private static function duplicateIndexes(array $r, array &$recs): void
    {
        $d = $r['dup_indexes'];
        if ($d['items'] === []) {
            return;
        }
        $items = [];
        foreach ($d['items'] as $i) {
            $items[] = [
                'database' => $i['database'], 'table' => $i['table'], 'index' => "{$i['index']} ({$i['columns']})",
                'size'     => DbDiagnostics::humanBytes($i['bytes']) ?? '—',
                'covered_by' => "{$i['covered_by']} ({$i['covered_columns']})",
                'match'    => $i['exact'] ? Lang::t('مطابق تماماً') : Lang::t('بداية فهرس أطول'),
                'action'   => ['action' => 'drop_index', 'database' => $i['database'], 'table' => $i['table'], 'index' => $i['index']],
            ];
        }
        $bytes = array_sum(array_column($d['items'], 'bytes'));
        self::add($recs, 'dup_indexes', 'info', Lang::t('فهارس مكررة لا تضيف فائدة ({0})', count($items)),
            Lang::t('كل فهرس هنا أعمدته موجودة بالترتيب نفسه في فهرس آخر على الجدول نفسه. القراءة لا تحتاجه، لكن كل إضافة وتعديل يكتبانه، ويشغل مكاناً في buffer pool. «مطابق تماماً»: حذفه بلا أثر على القراءة. «بداية فهرس أطول»: الفهرس الأطول يخدم البحث نفسه، وقد يبطؤ استعلام يرتّب حسب رقم الصف؛ احذفه ثم راقب الموقع. فهارس ووردبريس الأصلية وفهارس UNIQUE والمفاتيح الأجنبية لا تظهر هنا. أمر إعادة الفهرس يُحفظ قبل الحذف.'),
            ['count' => count($items), 'size_h' => DbDiagnostics::humanBytes((int) $bytes), 'small_skipped' => $d['small'] ?: null], $items);
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function transients(array $sites, array &$recs): void
    {
        $items = [];
        foreach ($sites as $s) {
            if ($s['overdue_transients'] >= self::OVERDUE_MIN) {
                $t = $s['prefix'] . 'options';
                $items[] = ['site' => self::siteName($s), 'database' => $s['database'], 'table' => $t, 'count' => $s['expired_transients'],
                            'action' => ['action' => 'clean_transients', 'database' => $s['database'], 'table' => $t]];
            }
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_expired_transients', 'info', Lang::t('قيم مؤقتة منتهية باقية في جدول options'),
            Lang::t('تخزّن الإضافات قيماً مؤقتة (transients) في جدول options. ووردبريس يحذف المنتهي منها مرة يومياً عبر wp-cron، وهنا قيم مضى على انتهائها أكثر من يوم، فالتنظيف اليومي لا يعمل كما يجب. الزر يحذف المنتهي فقط بشرط ووردبريس نفسه، ولا يحتاج نسخة: القيمة المنتهية لا تُقرأ أصلاً.'),
            ['count' => array_sum(array_column($items, 'count'))], $items);
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function oembed(array $sites, array &$recs): void
    {
        $items = [];
        foreach ($sites as $s) {
            if ($s['oembed']['count'] >= self::OEMBED_MIN) {
                $t = $s['prefix'] . 'posts';
                $items[] = ['site' => self::siteName($s), 'database' => $s['database'], 'table' => $t, 'count' => $s['oembed']['count'],
                            'size' => DbDiagnostics::humanBytes($s['oembed']['bytes']),
                            'action' => ['action' => 'clean_oembed', 'database' => $s['database'], 'table' => $t]];
            }
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_oembed_cache', 'info', Lang::t('آلاف صفوف oembed_cache في جدول المقالات'),
            Lang::t('حين يضمّن مقال تغريدة أو فيديو، يحفظ ووردبريس كود التضمين كصف في جدول posts ولا يحذفه أبداً. حذفها يصغّر الجدول الذي تقرؤه كل صفحة. يعيد ووردبريس طلب الكود من الموقع الأصلي عند الحاجة، فقد لا يعود تضمين حُذف مصدره. تُؤخذ نسخة كاملة من الصفوف قبل الحذف مع أمر استعادتها.'),
            ['count' => array_sum(array_column($items, 'count'))], $items);
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function bigOptions(array $sites, array &$recs): void
    {
        $items = [];
        $redis = false;
        foreach ($sites as $s) {
            foreach ($s['big_options'] as $o) {
                if (!$o['can_disable']) {
                    continue;
                }
                $t = $s['prefix'] . 'options';
                $redis = $redis || ($s['files']['object_cache'] ?? false);
                $items[] = ['site' => self::siteName($s), 'option' => $o['option'], 'size' => DbDiagnostics::humanBytes($o['bytes']),
                            'source' => $o['hint'],
                            'action' => ['action' => 'autoload_off', 'database' => $s['database'], 'table' => $t, 'option' => $o['option']]];
            }
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_big_options', 'info', Lang::t('خيارات كبيرة تُحمَّل في كل طلب'),
            Lang::t('كل خيار هنا أكبر من {0} ويقرؤه ووردبريس في كل طلب حتى لو لم تحتجه الصفحة. إيقاف التحميل التلقائي لا يحذف الخيار ولا يغيّر قيمته: تُقرأ عند طلبها فقط. اختر ما تعرف أنه لا يُستعمل في كل صفحة: خيار تطلبه كل الصفحات سيكلّف استعلاماً إضافياً في كل طلب. زر الإعادة يظهر بعد التنفيذ.', DbDiagnostics::humanBytes(DbWpReport::BIG_OPTION_BYTES))
            . ($redis ? ' ' . Lang::t('في موقع عليه كاش كائنات يظهر الأثر بعد تفريغ ذلك الكاش.') : ''),
            ['count' => count($items)], $items);
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function cron(array $sites, array &$recs): void
    {
        $offer = $dead = $done = [];
        $seen  = [];
        foreach ($sites as $s) {
            $f = $s['files'];
            if ($f === null || isset($seen[$f['domain']])) {
                continue;
            }
            $seen[$f['domain']] = true;
            if ($f['raad_cron']) {
                $done[] = ['site' => $f['domain'], 'action' => ['action' => 'cron_undo', 'domain' => $f['domain']]];
            } elseif ($f['cron_off'] === true) {
                if (!$f['real_cron']) {
                    $dead[] = ['site' => $f['domain']];
                }
            } elseif ($f['cron_off'] === false) {
                $row = ['site' => $f['domain'], 'real_cron' => $f['real_cron']];
                // شبكة مواقع: wp-cron.php يخدم الموقع الرئيسي وحده. وتعريف صريح في الملف قرار صاحبه
                if (!$f['multisite'] && !$f['cron_fixed']) {
                    $row['action'] = ['action' => 'cron_real', 'domain' => $f['domain']];
                }
                $offer[] = $row;
            }
        }
        if ($dead !== []) {
            self::add($recs, 'wp_cron_dead', 'warning', Lang::t('مهام ووردبريس المجدولة متوقفة'),
                Lang::t('wp-config.php يوقف wp-cron (DISABLE_WP_CRON) ولم نجد مهمة cron على السيرفر تشغّله بدلاً منه. النتيجة: المقالات المجدولة لا تُنشر، والتحديثات والتنظيف اليومي لا تعمل. إن كانت خدمة خارجية تطلب wp-cron.php فتجاهل هذا. وإلا أضف من cPanel » Cron Jobs مهمة كل 5 دقائق تشغّل wp-cron.php بـ PHP الموقع.'),
                ['count' => count($dead)], $dead, 'review', 'resilience');
        }
        if ($offer !== []) {
            self::add($recs, 'wp_cron_visitors', 'info', Lang::t('مهام ووردبريس تعمل على حساب الزوار'),
                Lang::t('يفحص ووردبريس مهامه المجدولة مع زيارات الموقع، فيكتب في جدول options ويفتح طلب PHP إضافياً وقت الزحمة، ويتأخر النشر المجدول وقت الهدوء. الأفضل مهمة cron حقيقية كل 5 دقائق. الزر يضيف المهمة أولاً ويشغّلها مرة للتأكد، ثم يوقف القديم بسطر في wp-config.php (بنسخة احتياطية). إن فشل التشغيل لا يتغير شيء.'),
                ['count' => count($offer)], $offer);
        }
        if ($done !== []) {
            self::add($recs, 'wp_cron_raad', 'ok', Lang::t('مهام ووردبريس تعمل بـ cron حقيقي أضافه رعد'),
                Lang::t('كل 5 دقائق بحساب صاحب الموقع. زر التراجع يعيد wp-cron المعتاد ويحذف المهمة.'),
                ['count' => count($done)], $done, 'keep');
        }
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function objectCache(array $sites, array &$recs): void
    {
        $items = [];
        foreach ($sites as $s) {
            if ($s['files'] !== null && !$s['files']['object_cache'] && !$s['subsite']) {
                $items[] = ['site' => $s['files']['domain']];
            }
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_no_object_cache', 'info', Lang::t('مواقع ووردبريس بلا كاش كائنات'),
            Lang::t('بلا كاش كائنات (Redis مثلاً) يعيد كل طلب PHP الاستعلامات نفسها: الخيارات والقوائم والتصنيفات. كاش الصفحات يخفي هذا عن الزائر العادي، لكنه لا يفيد لوحة التحكم ولا الأعضاء ولا الصفحات غير المخزّنة. فعّله بإضافة ووردبريس تدعم Redis، وببادئة مفاتيح مختلفة لكل موقع.'),
            ['count' => count($items)], $items);
    }

    /** @param array<string, mixed> $r */
    private static function optionWrites(array $r, array &$recs): void
    {
        $items  = [];
        $domain = static fn (string $db): string => implode(', ', $r['domains'][$db] ?? [$db]);
        foreach ($r['sample']['databases'] ?? [] as $d) {
            foreach ($d['option_writes'] ?? [] as $opt => $n) {
                if ($d['requests'] >= self::MIN_REQUESTS && $n >= 3 && $n >= 0.1 * $d['requests']) {
                    $items[] = ['site' => $domain($d['database']), 'option' => (string) $opt,
                                'seen' => Lang::t('كُتب في {0} من {1} طلباً في العيّنة', $n, $d['requests'])];
                }
            }
        }
        foreach (is_array($r['slow_writes']) ? $r['slow_writes'] : [] as $db => $opts) {
            foreach ($opts as $opt => $n) {
                $items[] = ['site' => $domain((string) $db), 'option' => (string) $opt, 'seen' => Lang::t('{0} كتابة بطيئة في سجل البطء', $n)];
            }
        }
        if ($r['deadlock'] !== null) {
            $items[] = ['site' => $domain($r['deadlock']['database']), 'option' => implode(', ', $r['deadlock']['options']) ?: '—',
                        'seen' => Lang::t('آخر تعارض أقفال (deadlock) كان على {0}', $r['deadlock']['table'])];
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_option_writes', 'warning', Lang::t('خيار ووردبريس يُكتب مع الزيارات'),
            Lang::t('كتابة خيار في كل زيارة تجعل الزوار ينتظرون بعضهم على الصف نفسه في جدول options، وتلغي فائدة كاش الكائنات. السبب عادة قالب أو إضافة تعدّ المشاهدات أو تحفظ «شوهد مؤخراً» في خيار واحد. الإصلاح في القالب أو الإضافة: عدّاد في جدول مستقل أو في Redis، أو إيقاف الميزة. اسم الخيار يدلّ غالباً على صاحبه.'),
            ['count' => count($items)], array_slice($items, 0, 20));
    }

    /** @param array<string, mixed> $r */
    private static function queriesPerRequest(array $r, array &$recs): void
    {
        $heavy = $rep = [];
        foreach ($r['sample']['databases'] ?? [] as $d) {
            if ($d['requests'] < self::MIN_REQUESTS) {
                continue;
            }
            $site = implode(', ', $r['domains'][$d['database']] ?? [$d['database']]);
            if ($d['median'] >= self::PER_REQUEST || $d['p95'] >= 3 * self::PER_REQUEST) {
                $heavy[] = ['site' => $site, 'requests' => $d['requests'], 'median' => $d['median'], 'p95' => $d['p95'], 'max' => $d['max']];
            }
            foreach ($d['repeated'] as $p) {
                if ($p['per_request'] >= self::REPEATED && $p['requests'] >= 3) {
                    $rep[] = ['site' => $site, 'per_request' => $p['per_request'], 'requests' => $p['requests'], 'source' => $p['hint'], 'line' => $p['pattern']];
                }
            }
        }
        if ($heavy !== []) {
            self::add($recs, 'queries_per_request', 'warning', Lang::t('عدد استعلامات كبير في الطلب الواحد'),
                Lang::t('من آخر عيّنة: نصف الطلبات على الأقل تشغّل هذا العدد من الاستعلامات. كل استعلام قد يكون سريعاً فلا يظهر في سجل البطء، لكن مجموعها هو زمن الصفحة. ابدأ بالاستعلامات المتكررة داخل الطلب، ثم كاش الكائنات.'),
                ['count' => count($heavy)], $heavy);
        }
        if ($rep !== []) {
            usort($rep, static fn (array $a, array $b): int => $b['per_request'] <=> $a['per_request']);
            self::add($recs, 'repeated_queries', 'info', Lang::t('الاستعلام نفسه يتكرر داخل الطلب الواحد'),
                Lang::t('هذه الاستعلامات تُنفَّذ مرة لكل عنصر في الصفحة بدل مرة واحدة لكل العناصر. الإصلاح في كود القالب أو الإضافة: جلب البيانات دفعة واحدة قبل الحلقة (في ووردبريس مثلاً update_meta_cache).'),
                ['count' => count($rep)], array_slice($rep, 0, 10));
        }
    }

    /** ترتيب أو بحث حسب meta_value في سجل البطء أو العيّنة */
    private static function metaValueSort(array $diag, array $r, array &$recs): void
    {
        $items = [];
        $check = static function (string $db, array $p) use (&$items, $r): void {
            if (preg_match('/ORDER BY\s[^()]*meta_value|ORDER BY\s+CAST\s*\([^)]*meta_value/i', $p['pattern'])) {
                $items[md5($db . $p['pattern'])] ??= ['site' => implode(', ', $r['domains'][$db] ?? [$db]), 'count' => $p['count'],
                                                      'source' => $p['hint'] ?? null, 'line' => $p['pattern']];
            }
        };
        foreach ($diag['slowlog']['parsed']['by_site'] ?? [] as $s) {
            foreach ($s['top'] as $p) {
                $check((string) $s['database'], $p);
            }
        }
        foreach ($r['sample']['databases'] ?? [] as $d) {
            foreach ($d['top'] as $p) {
                $check((string) $d['database'], $p);
            }
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_meta_sort', 'info', Lang::t('ترتيب المقالات حسب meta_value'),
            Lang::t('عمود meta_value نص طويل بلا فهرس، فيقرأ الخادم كل الصفوف المطابقة ثم يرتبها في كل مرة («الأكثر مشاهدة» مثلاً). الإصلاح في القالب أو الإضافة: حفظ نتيجة القائمة دقائق، أو جدول مستقل بعمود رقمي مفهرس.'),
            ['count' => count($items)], array_slice(array_values($items), 0, 10));
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function bigTerms(array $sites, array &$recs): void
    {
        $items = [];
        foreach ($sites as $s) {
            if (($s['biggest_term'] ?? 0) >= self::BIG_TERM) {
                $items[] = ['site' => self::siteName($s), 'biggest_term' => $s['biggest_term']];
            }
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_big_terms', 'info', Lang::t('تصنيف واحد فيه عشرات آلاف المقالات'),
            Lang::t('صفحة هذا التصنيف تجمع كل مقالاته وترتبها لتعرض أول عشرة. فهرس إضافي لا يحل هذا: جرّبناه ولم يستعمله الخادم. ما يفيد: كاش الصفحات، وno_found_rows في قوائم القالب التي لا تحتاج أرقام صفحات، وتقسيم التصنيف الكبير.'),
            ['count' => count($items)], $items);
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function litespeed(array $sites, array &$recs): void
    {
        $items = [];
        foreach ($sites as $s) {
            $f = $s['files'];
            if ($f === null || $s['subsite'] || (!$f['barq'] && ($f['hits']['vary'] ?? 0) === 0) || $f['litespeed'] === []) {
                continue;
            }
            $items[] = ['site' => $f['domain'], 'files' => implode(', ', $f['litespeed']), 'vary_hits' => $f['hits']['vary'] ?? null];
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_litespeed_leftovers', 'info', Lang::t('بقايا LiteSpeed Cache على موقع لا يعمل بـ LiteSpeed'),
            Lang::t('كاش صفحات LiteSpeed لا يعمل إلا على خادم LiteSpeed. هنا تبقى ملفاته بلا فائدة، وقد تطلب كل صفحة guest.vary.php فتفتح طلب PHP مع كل زيارة وتضيع فائدة كاش الصفحات. أوقف الإضافة واحذفها من لوحة ووردبريس، ثم احذف ما بقي من الملفات.'),
            ['count' => count($items)], $items);
    }

    /** @param array<int, array<string, mixed>> $sites */
    private static function xmlrpc(array $sites, array &$recs): void
    {
        $items = [];
        foreach ($sites as $s) {
            $h = $s['files']['hits'] ?? null;
            if ($h === null || $s['subsite'] || $h['xmlrpc'] < self::XMLRPC_HOUR || $h['hours'] === null
                || $h['xmlrpc'] / max(1.0, $h['hours']) < self::XMLRPC_HOUR) {
                continue;
            }
            $items[] = ['site' => $s['files']['domain'], 'xmlrpc' => $h['xmlrpc'], 'answered' => $h['xmlrpc_ok'], 'hours' => $h['hours']];
        }
        if ($items === []) {
            return;
        }
        self::add($recs, 'wp_xmlrpc', 'warning', Lang::t('طلبات كثيرة على xmlrpc.php'),
            Lang::t('معظمها محاولات تخمين كلمات سر، وكل طلب يشغّل ووردبريس وقاعدته كاملين. إن لم تستعمل تطبيق ووردبريس للجوال ولا Jetpack فاحجبه من «الحماية الأساسية» في رعد (حجب xmlrpc).'),
            ['count' => count($items)], $items, 'review', 'security');
    }

    /** @param array<string, mixed> $r */
    private static function oldCopies(array $r, array &$recs): void
    {
        if ($r['old_copies'] === []) {
            return;
        }
        $items = [];
        foreach ($r['old_copies'] as $c) {
            $items[] = ['database' => $c['database'], 'copy_of' => $c['copy_of'], 'size' => DbDiagnostics::humanBytes((int) $c['bytes']),
                        'last_write' => $c['last_write'] ?? Lang::t('لا كتابة منذ إقلاع الخادم')];
        }
        self::add($recs, 'old_db_copies', 'info', Lang::t('قواعد تبدو نسخاً قديمة'),
            Lang::t('جداولها هي جداول قاعدة أخرى تعمل، ولا يشير إليها أي wp-config.php قرأناه. تشغل القرص وتطيل كل نسخة احتياطية. رعد لا يحذف قواعد: تأكد أن لا تطبيق يستعملها، خذ نسخة، ثم احذفها من cPanel » MySQL Databases.')
            . ($r['unread_configs'] > 0 ? ' ' . Lang::t('تنبيه: {0} موقع لم نستطع معرفة قاعدته.', $r['unread_configs']) : ''),
            ['count' => count($items), 'size_h' => DbDiagnostics::humanBytes((int) array_sum(array_column($r['old_copies'], 'bytes')))], $items,
            'review', 'resilience');
    }

    /** @param array<string, mixed> $r */
    private static function undo(array $r, array &$recs): void
    {
        $o = $r['undo']['options'];
        if ($o !== []) {
            self::add($recs, 'wp_options_off', 'ok', Lang::t('خيارات أوقف رعد تحميلها التلقائي'),
                Lang::t('قيمها كما هي. إن لاحظت بطئاً أو سلوكاً غريباً بعد الإيقاف فأعدها بضغطة.'), ['count' => count($o)],
                array_map(static fn (array $x): array => ['database' => $x['database'], 'option' => $x['option'], 'size' => DbDiagnostics::humanBytes($x['bytes']),
                    'at' => date('Y-m-d H:i', $x['at']),
                    'action' => ['action' => 'autoload_on', 'database' => $x['database'], 'table' => $x['table'], 'option' => $x['option']]], $o), 'keep');
        }
        $i = $r['undo']['indexes'];
        if ($i !== []) {
            self::add($recs, 'dropped_indexes', 'ok', Lang::t('فهارس حذفها رعد وأوامر إعادتها'),
                Lang::t('إن أبطأ استعلام بعد الحذف فنفّذ الأمر من mysql بحساب root، والموقع يعمل أثناءه.'), ['count' => count($i)],
                array_map(static fn (array $x): array => ['at' => date('Y-m-d H:i', $x['at']), 'line' => $x['line']], $i), 'keep');
        }
    }
}
