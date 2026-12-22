<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;

/**
 * SecurityBaseline — منطق «الحماية الأساسية» (بلا تنفيذ): البنود وافتراضاتها وسببها،
 * قراءة الحالة الحالية، بناء «الحالي ← الجديد» لكل بند، وبوابة الخطر.
 * التنفيذ نفسه في modules/security_hardener/apply_baseline.sh عبر CommandRunner::run().
 *
 * قرار كل افتراضي مكتوب هنا صراحةً مع سببه، لأن الافتراضي الخاطئ يكسر مواقع الناس:
 *   - المستوى الافتراضي wp-safe لا strict: هذه مواقع ووردبريس، وstrict يحجب eval وassert
 *     وphpinfo فتتعطل إضافات شرعية. من يريد strict يختاره بوعي بعد قراءة ما يحجبه.
 *   - DISALLOW_FILE_EDIT افتراضي نعم: لا يؤثر على تشغيل أي موقع، ويقطع أسهل طريق لزرع
 *     كود بعد سرقة حساب مدير.
 *   - DISALLOW_FILE_MODS افتراضي لا: يمنع تحديث الإضافات من اللوحة — وإضافة لا تُحدَّث
 *     هي ثغرة مستقبلية، فالمنع الكامل قد يضر أكثر مما ينفع.
 *   - تحصين طبقة Nginx افتراضي نعم: منع تنفيذ PHP في uploads وحجب ملفات لا يطلبها
 *     زائر سليم أبداً.
 *   - حظر xmlrpc ومنع تعداد المستخدمين افتراضي لا: الأول يعطّل Jetpack وتطبيق الجوال،
 *     والثاني يعطّل صفحات الكُتّاب ومسار المستخدمين في REST على مواقع تستخدمهما فعلاً.
 */
final class SecurityBaseline
{
    public const SCRIPT = 'apply_baseline';
    public const MODES  = ['report', 'apply'];
    public const LEVELS = ['strict', 'balanced', 'wp-safe'];
    public const DEFAULT_LEVEL = 'wp-safe';

    /**
     * الدوال التي يحجبها كل مستوى — نفس القوائم في apply_disable_functions.sh بالحرف.
     * الواجهة تعرضها كما هي: المستخدم يرى بالضبط ما سيُحجَب وما قد يتعطل.
     */
    public const LEVEL_FUNCS = [
        'strict' => ['exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'pcntl_exec',
            'pcntl_fork', 'pcntl_signal', 'pcntl_waitpid', 'show_source', 'phpinfo', 'eval', 'assert',
            'create_function', 'dl', 'link', 'symlink', 'readlink'],
        'balanced' => ['exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'pcntl_exec',
            'pcntl_fork', 'show_source', 'dl'],
        'wp-safe' => ['exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'pcntl_exec'],
    ];

    public const LEVEL_BREAKS = [
        'strict'   => 'يحجب eval وassert وphpinfo وsymlink/readlink. إضافات تستخدم eval (أدوات تحسين،'
            . ' بعض مولّدات القوالب) وأدوات تشخيص تتوقف. لا تختره إلا بعد تجربة على موقع واحد.',
        'balanced' => 'يحجب dl وshow_source مع دوال تنفيذ الأوامر. آمن لمعظم المواقع، لكن بعض الإضافات'
            . ' التي تستدعي أدوات سطر أوامر (نسخ احتياطية، تحويل صور) تحتاج استثناءً.',
        'wp-safe'  => 'يحجب دوال تنفيذ الأوامر فقط. مُختبَر مع WooCommerce وElementor. بعض إضافات النسخ'
            . ' الاحتياطي تستخدم exec لـ mysqldump وستعود للطريقة البطيئة بدلاً منه.',
    ];

    /**
     * البنود: key → [label, default, risky, reason, breaks]
     *   default = يُفعَّل تلقائياً في النموذج
     *   risky   = يحتاج تأكيداً صريحاً لأنه قد يغيّر سلوك موقع عامل
     */
    public const ITEMS = [
        'disable_functions' => [
            'label'   => 'تعطيل الدوال الخطيرة في PHP',
            'default' => true,
            'risky'   => false,
            'reason'  => 'بلا هذا البند يستطيع أي ملف PHP مزروع تنفيذ أوامر على السيرفر. هذا أول ما يفعله'
                . ' المهاجم بعد رفع ملف واحد.',
            'breaks'  => 'يعتمد على المستوى — انظر وصف المستوى.',
        ],
        'wp_config' => [
            'label'   => 'DISALLOW_FILE_EDIT لكل موقع ووردبريس',
            'default' => true,
            'risky'   => false,
            'reason'  => 'محرِّر الملفات في لوحة ووردبريس يجعل زرع كود مسألة لصق بعد سرقة حساب مدير واحد.',
            'breaks'  => 'لا شيء: يُخفي تبويب «محرّر الملفات» فقط. التحديثات والتثبيت تعمل كما هي.',
        ],
        'wp_config_file_mods' => [
            'label'   => 'DISALLOW_FILE_MODS (منع التثبيت والتحديث من اللوحة)',
            'default' => false,
            'risky'   => true,
            'reason'  => 'يُغلق كل مسارات الكتابة من اللوحة، فلا تُثبَّت إضافة ولا قالب من داخل ووردبريس.',
            'breaks'  => 'يمنع تحديث الإضافات من اللوحة أيضاً — وإضافة لا تُحدَّث هي ثغرة مستقبلية.'
                . ' لا تفعّله إلا إن كنت تحدّث عبر طريقة أخرى (WP Toolkit، أمر CLI، نشر من مستودع).',
        ],
        'nginx_hardening' => [
            'label'   => 'منع تنفيذ PHP في uploads + حجب الملفات الحساسة (طبقة Nginx)',
            'default' => true,
            'risky'   => false,
            'reason'  => 'wp-content/uploads هو الموضع الأشهر للأبواب الخلفية، وملفات مثل wp-config.php.bak'
                . ' و*.sql و.user.ini تُقرأ من الإنترنت مباشرة إن لم تُحجب.',
            'breaks'  => 'لا شيء في موقع سليم: هذه ملفات لا يُفترض أن يطلبها زائر أبداً.'
                . ' (zip وtar مستثناة عمداً لأن مواقع كثيرة تقدّمها للتحميل.)',
        ],
        'block_xmlrpc' => [
            'label'   => 'حظر xmlrpc.php',
            'default' => false,
            'risky'   => true,
            'reason'  => 'يوقف هجمات تخمين كلمات المرور المضخَّمة عبر xmlrpc (طلب واحد يحمل مئات المحاولات).',
            'breaks'  => 'يعطّل Jetpack وتطبيق ووردبريس للجوال وبعض أدوات النشر الخارجية.',
        ],
        'block_user_enumeration' => [
            'label'   => 'منع تعداد المستخدمين (?author=N و /wp-json/wp/v2/users)',
            'default' => false,
            'risky'   => true,
            'reason'  => 'يحجب أبسط طريقة لجمع أسماء المستخدمين قبل هجوم تخمين.',
            'breaks'  => 'يعطّل صفحات الكُتّاب ومسار المستخدمين في REST — بعض المواقع والقوالب تحتاجهما فعلاً.',
        ],
        'apache_hardening' => [
            'label'   => 'نفس الحماية في Apache عبر مجلد include المدعوم من cPanel',
            'default' => true,
            'risky'   => false,
            'reason'  => 'في نمط Apache وحده لا يوجد Nginx يطبّق البنود. يُكتب الإعداد في'
                . ' /etc/apache2/conf.d/userdata/{std,ssl}/2_4/<user>/<domain>/ ثم /scripts/rebuildhttpdconf —'
                . ' الطريق الوحيد الذي يحترمه cPanel عبر التحديثات. لا يُلمس httpd.conf ولا /var/cpanel/userdata.',
            'breaks'  => 'لا شيء: نفس قواعد Nginx بصيغة Apache. يُتخطّى تلقائياً حين يكون نمط Nginx مفعَّلاً.',
        ],
    ];

    /** @return string[] */
    public static function defaultItems(): array
    {
        return array_keys(array_filter(self::ITEMS, static fn (array $i): bool => $i['default'] === true));
    }

    /**
     * تحقق صارم من جسم الطلب → [level, items[]] (بالقيم من القوائم الثابتة، لا نص المستخدم).
     *
     * @param array<string, mixed> $body
     * @return array{0: string, 1: string[]}
     */
    public static function validate(array $body): array
    {
        $level = $body['level'] ?? self::DEFAULT_LEVEL;
        if (!is_string($level) || !in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException(Lang::t('level يجب أن يكون strict أو balanced أو wp-safe'));
        }
        $level = self::LEVELS[array_search($level, self::LEVELS, true)];

        $items = $body['items'] ?? null;
        if ($items === null) {
            return [$level, self::defaultItems()];
        }
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            throw new InvalidArgumentException(Lang::t('items يجب أن يكون قائمة غير فارغة من أسماء البنود'));
        }
        $keys = array_keys(self::ITEMS);
        $out  = [];
        foreach ($items as $it) {
            if (!is_string($it) || !in_array($it, $keys, true)) {
                throw new InvalidArgumentException(Lang::t('بند غير معروف: {0}', self::clip(is_string($it) ? $it : gettype($it))));
            }
            $out[$keys[array_search($it, $keys, true)]] = true;
        }
        // ترتيب ثابت بترتيب ITEMS — الوسيط المُمرَّر للسكربت لا يعتمد على ترتيب المستخدم
        $sorted = [];
        foreach ($keys as $k) {
            if (isset($out[$k])) {
                $sorted[] = $k;
            }
        }
        return [$level, $sorted];
    }

    /**
     * وسائط السكربت — القيم كلها من قوائم ثابتة بعد التحقق.
     *
     * @param string[] $items
     * @return string[]
     */
    public static function args(string $mode, string $level, array $items): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException(Lang::t('mode يجب أن يكون report أو apply'));
        }
        return [$mode, '--level', $level, '--items', implode(',', $items)];
    }

    /**
     * بوابة الخطر: أي بند مُعلَّم risky أو المستوى strict يحتاج تأكيداً صريحاً بالأرقام والأسباب.
     *
     * @param string[] $items
     * @return array<string, mixed>
     */
    public static function risk(string $level, array $items): array
    {
        $msgs = [];
        if ($level === 'strict') {
            $msgs[] = Lang::t('المستوى strict: {0}', Lang::t(self::LEVEL_BREAKS['strict']));
        }
        foreach ($items as $k) {
            if ((self::ITEMS[$k]['risky'] ?? false) === true) {
                $msgs[] = Lang::t(self::ITEMS[$k]['label']) . ' — ' . Lang::t(self::ITEMS[$k]['breaks']);
            }
        }
        return [
            'level'         => $level,
            'risky_items'   => array_values(array_filter($items, static fn (string $k): bool => (self::ITEMS[$k]['risky'] ?? false) === true)),
            'needs_confirm' => $msgs !== [],
            'messages'      => $msgs,
        ];
    }

    /**
     * التقرير: لكل بند «الحالي ← الجديد» وسببه، من نفس وضع التحصين الذي يقرؤه الفحص.
     *
     * @param array<string, mixed> $posture نتيجة SecurityScan::serverPosture()
     * @param array<int, array<string, mixed>> $sites مواقع الفحص (hardening لكل موقع)
     * @param string[] $items
     * @return array<string, mixed>
     */
    public static function report(array $posture, array $sites, string $level, array $items): array
    {
        $wsOk     = ($posture['webserver_available'] ?? null) === true;
        $ws       = is_array($posture['webserver'] ?? null) ? $posture['webserver'] : [];
        $php      = is_array($posture['php'] ?? null) ? $posture['php'] : [];
        $nginxOn  = $posture['nginx_active'] ?? null;
        $noIni    = array_values(array_filter($php, static fn (array $p): bool => ($p['raad_ini'] ?? null) !== true));
        $wrongLvl = array_values(array_filter($php, static fn (array $p): bool =>
            ($p['raad_ini'] ?? null) === true && ($p['level'] ?? null) !== $level));

        // المواقع غير المفحوصة (ليست ووردبريس، أو استُبعدت بسبب مُعلَن) لا تُحسب هنا:
        // صفّها بلا hardening، وعدّها ضمن «غير معرَّف» كان يضخّم الرقم ويطلب تغييراً على
        // مواقع لا شأن لها بووردبريس.
        $assessed = array_values(array_filter($sites, static fn (array $s): bool
            => ($s['scanned'] ?? true) === true && is_array($s['hardening'] ?? null)));
        $notAssessed = count($sites) - count($assessed);
        $noEdit = 0;
        $noMods = 0;
        foreach ($assessed as $s) {
            $h = $s['hardening'];
            if (($h['disallow_file_edit'] ?? null) !== true) {
                $noEdit++;
            }
            if (($h['disallow_file_mods'] ?? null) !== true) {
                $noMods++;
            }
        }
        $siteCount = count($assessed);
        $unassessedNote = $notAssessed > 0
            ? Lang::t('{0} موقعاً لم يُقيَّم (غير مفحوص أو ليس ووردبريس) — انظر جدول المواقع', $notAssessed) : null;

        $rows = [];
        foreach (array_keys(self::ITEMS) as $key) {
            $meta     = self::ITEMS[$key];
            $selected = in_array($key, $items, true);
            [$cur, $new, $state, $detail] = match ($key) {
                'disable_functions' => [
                    $php === [] ? Lang::t('لا إصدار PHP مكتشف')
                        : (count($noIni) > 0 ? Lang::t('{0} إصدار بلا تحصين', count($noIni)) : Lang::t('المستوى {0}', (string) ($posture['disable_functions_level'] ?? '—'))),
                    Lang::t('المستوى {0} على {1} إصدار', $level, count($php)),
                    $php === [] ? 'unknown' : (count($noIni) === 0 && count($wrongLvl) === 0 ? 'ok' : 'needs_change'),
                    Lang::t('الدوال المحجوبة: {0}. {1}', implode(', ', self::LEVEL_FUNCS[$level]), Lang::t(self::LEVEL_BREAKS[$level])),
                ],
                'wp_config' => [
                    $siteCount === 0 ? Lang::t('لا موقع مُقيَّم')
                        : ($noEdit === 0 ? Lang::t('معرَّف في كل المواقع ({0})', $siteCount) : Lang::t('غير معرَّف في {0} من {1} موقعاً', $noEdit, $siteCount)),
                    Lang::t('معرَّف في كل مواقع ووردبريس ({0})', $siteCount),
                    $siteCount === 0 ? 'unknown' : ($noEdit === 0 ? 'ok' : 'needs_change'),
                    $unassessedNote,
                ],
                'wp_config_file_mods' => [
                    $siteCount === 0 ? Lang::t('لا موقع مُقيَّم')
                        : ($noMods === 0 ? Lang::t('معرَّف في كل المواقع ({0})', $siteCount) : Lang::t('غير معرَّف في {0} من {1} موقعاً', $noMods, $siteCount)),
                    Lang::t('معرَّف في كل مواقع ووردبريس ({0})', $siteCount),
                    $siteCount === 0 ? 'unknown' : ($noMods === 0 ? 'ok' : 'needs_change'),
                    $unassessedNote,
                ],
                'nginx_hardening' => [
                    $wsOk ? self::boolText($ws['wp_hardening'] ?? null) : Lang::t('تعذّر التحقق'),
                    Lang::t('مُفعَّل'),
                    !$wsOk ? 'unknown' : (($ws['wp_hardening'] ?? null) === true ? 'ok' : 'needs_change'),
                    $nginxOn === false ? Lang::t('نمط Nginx غير مفعَّل: الإعداد يُحفَظ ويسري عند تفعيله — وبند Apache يغطّي الآن.')
                        : (!$wsOk ? Lang::t('لم تُقرأ إعدادات الويب سيرفر — لا يُقال مُفعَّل ولا مطفأ. شغّل التطبيق ليضبطها صراحةً.') : null),
                ],
                'block_xmlrpc' => [
                    $wsOk ? self::boolText($ws['block_xmlrpc'] ?? null) : Lang::t('تعذّر التحقق'), Lang::t('مُفعَّل'),
                    !$wsOk ? 'unknown' : (($ws['block_xmlrpc'] ?? null) === true ? 'ok' : 'needs_change'), null,
                ],
                'block_user_enumeration' => [
                    $wsOk ? self::boolText($ws['block_user_enumeration'] ?? null) : Lang::t('تعذّر التحقق'), Lang::t('مُفعَّل'),
                    !$wsOk ? 'unknown' : (($ws['block_user_enumeration'] ?? null) === true ? 'ok' : 'needs_change'), null,
                ],
                'apache_hardening' => [
                    $nginxOn === true ? Lang::t('غير منطبق (نمط Nginx مفعَّل)') : Lang::t('يُفحَص عند التطبيق'),
                    $nginxOn === true ? Lang::t('غير منطبق') : Lang::t('ملف include لكل موقع (std و ssl)'),
                    $nginxOn === true ? 'skipped' : 'unknown',
                    Lang::t('يُكتب في /etc/apache2/conf.d/userdata/{std,ssl}/2_4/<user>/<domain>/raad-hardening.conf ثم /scripts/rebuildhttpdconf. لا يُلمس httpd.conf: cPanel يُعيد توليده.'),
                ],
                default => ['—', '—', 'unknown', null],
            };
            $rows[] = [
                'key'      => $key,
                'label'    => Lang::t($meta['label']),
                'selected' => $selected,
                'default'  => $meta['default'],
                'risky'    => $meta['risky'],
                'current'  => $cur,
                'new'      => $new,
                'state'    => $state,
                'reason'   => Lang::t($meta['reason']),
                'breaks'   => Lang::t($meta['breaks']),
                'detail'   => $detail,
            ];
        }

        $needs = array_values(array_filter($rows, static fn (array $r): bool => $r['selected'] && $r['state'] === 'needs_change'));
        return [
            'level'          => $level,
            'levels'         => array_map(static fn (string $l): array => [
                'id' => $l, 'funcs' => self::LEVEL_FUNCS[$l], 'breaks' => Lang::t(self::LEVEL_BREAKS[$l]),
                'default' => $l === self::DEFAULT_LEVEL,
            ], self::LEVELS),
            'items'          => $rows,
            'selected'       => $items,
            'changes'        => count($needs),
            'risk'           => self::risk($level, $items),
            'nginx_active'   => $nginxOn,
            'reversible'     => Lang::t('كل ملف يُعدَّل تُؤخَذ له نسخة احتياطية. ويمكن التراجع من سجل التغييرات، إلا إن شمل الإجراء wp-config.php: يُستعاد يدوياً من نسخته.'),
            'cache_warning'  => Lang::t('بعد أي إجراء أمني: فرّغ كاش Nginx ثم تحقق بطلب جديد — الملف المحذوف أو المحجوب يظل يُخدَم من الكاش وأنت تظنه زال.'),
            'not_protected'  => [
                Lang::t('لا يكشف باباً خلفياً مكتوباً داخل كود إضافة أو قالب.'),
                Lang::t('لا يحدّث الإضافات — ومعظم الاختراقات تدخل من إضافة معروفة الثغرة لم تُحدَّث.'),
                Lang::t('لا ينظّف موقعاً مصاباً: التحصين يمنع الدخول القادم، لا يزيل ما دخل سابقاً.'),
            ],
        ];
    }

    private static function boolText(?bool $v): string
    {
        return $v === true ? Lang::t('مُفعَّل') : ($v === false ? Lang::t('مطفأ') : Lang::t('غير معروف'));
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
