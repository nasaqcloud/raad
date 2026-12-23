<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\Paths;
use Raad\Services\Lang;

/**
 * BarqController — برق (Barq): كاش صفحات بالوسوم، دومينًا دومينًا.
 *
 * GET  /api/cache/barq            → حالة المحرك + المفتاح العام + صف لكل دومين
 * POST /api/cache/barq/host       → تفعيل/تعطيل دومين واحد  {domain, enabled}
 * POST /api/cache/barq/install    → تثبيت المحرك (عند أول تفعيل، أو يدويًا)
 * POST /api/cache/barq/kill-switch→ /etc/barq/disabled  {enabled}
 *
 * ما يفعله مفتاح الدومين بالضبط (ولا شيء غيره):
 *   1. يكتب/يحذف صف `barq_host_<domain>` في current_config — **نفس** نمط
 *      `bot_<slug>` القائم، فلا مخزن جديد ولا مخطط جديد.
 *   2. يستدعي `nginx_sync apply` عبر WebServerController::applyOrRestore() نفسه،
 *      فيرجع الإعداد السابق حرفيًا إن فشل `nginx -t`.
 *   3. لا يمسّ أي دومين آخر: كل دومين مفعَّل يأخذ كتلة `server` خاصة به، و
 *      `raad/locations.conf` المشترك لا يُمَس إطلاقًا.
 *
 * الحقيقة المعروضة تأتي من قرار المولّد (barq_decision() في nginx_sync.php) المكتوب
 * في data/webserver_state.json — لا يُعاد حسابها هنا. تكرار المنطق في موضعين هو
 * بالضبط سبب عطب «الحماية مولَّدة ولا تُدرَج».
 */
class BarqController
{
    /** مفتاح السكربت في CommandRunner::ALLOWED_SCRIPTS */
    public const CTL_SCRIPT = 'barq_ctl';

    /** الوسائط الثابتة (ما عدا اسم الدومين الذي يُبنى من قائمة cPanel الفعلية) */
    public const CTL_ARGS = ['status', 'preflight', 'install', 'rotate-secret', 'kill-switch', 'on', 'off', '--domain'];

    /** سكربت تثبيت الإضافة وإزالتها (يُشحن مع رعد) ووسائطه الوحيدة المسموحة */
    public const ADDON_SCRIPT = 'barq_addon';
    public const ADDON_ARGS   = ['install', 'remove', 'status'];

    /** بادئة صفوف التفعيل لكل دومين في current_config */
    public const HOST_PREFIX = 'barq_host_';

    /** أقل إصدار من الإضافة يحمل ما يعتمد عليه هذا الرعد. تحديث رعد لا يحدّث الإضافة */
    public const MIN_ADDON = '0.12.0-beta';

    private DB $db;
    private ?CommandRunner $runner;
    private string $installDir;

    public function __construct(?CommandRunner $runner = null, ?DB $db = null, ?string $installDir = null)
    {
        $this->db         = $db ?? DB::getInstance();
        $this->runner     = $runner;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
    }

    // ── Endpoints ───────────────────────────────────────────────────────────

    /**
     * برق إضافة اختيارية منفصلة عن رعد: الحزمة العامة لا تحمل modules/barq، وتثبيت
     * الإضافة هو ما يضعه. بدونه تُخفى بطاقته وإعداداته، وكل طلب يغيّر شيئًا يُرفض.
     */
    public static function addonInstalled(string $installDir): bool
    {
        return is_file(rtrim($installDir, '/') . '/modules/barq/barq_ctl.sh');
    }

    public static function addonOutdated(?string $version): bool
    {
        return $version === null || !preg_match('/^\d/', $version) || version_compare($version, self::MIN_ADDON, '<');
    }

    private function requireAddon(): void
    {
        if (!self::addonInstalled($this->installDir)) {
            throw new InvalidArgumentException(Lang::t('برق إضافة اختيارية غير مثبَّتة على هذا السيرفر.'));
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function getStatus(array $request): array
    {
        if (!self::addonInstalled($this->installDir)) {
            // غير مثبَّت: الواجهة تعرض «برق — إضافة اختيارية» بزر تثبيت، ولا شيء غيره
            return ['addon' => false, 'installable' => true];
        }

        $state  = $this->readState();
        $d      = is_array($state['barq'] ?? null) ? $state['barq'] : null;
        $saved  = $this->savedHosts();
        $active = is_array($d['active'] ?? null) ? $d['active'] : [];

        $hosts = [];
        foreach ($this->domains() as $domain) {
            $hosts[] = [
                'domain'    => $domain,
                'enabled'   => ($saved[$domain] ?? '0') === '1',
                // «مُفعَّل» ≠ «سارٍ»: المفتاح العام قد يكون مطفأً، أو الدومين قد يكون
                // غير موجود في إعداد Apache، فلا يُصدر له المولّد شيئًا.
                'applied'   => in_array($domain, $active, true),
                'wordpress' => null,
            ];
        }

        return [
            'addon'     => true,
            'version'   => $this->addonVersion(),
            'removable' => !in_array('1', $saved, true) && $active === [],
            'master'    => $this->masterEnabled(),
            'engine'    => $this->engineStatus(),
            'hosts'     => $hosts,
            'decision'  => $d,
            'unknown'   => is_array($d['unknown'] ?? null) ? $d['unknown'] : [],
            'generated_at' => is_string($state['generated_at'] ?? null) ? $state['generated_at'] : null,
            'pattern'   => $this->currentPattern(),
            // تُقال في الواجهة حرفيًا — لا تُخفَّف
            'notes'     => [
                ...(self::addonOutdated($this->addonVersion()) ? [
                    Lang::t('إضافة برق المثبَّتة أقدم من هذا الإصدار من رعد، وإصلاحاتها لا تصل بتحديث رعد وحده. حدّثها بالأمر: raad barq install'),
                ] : []),
                Lang::t('برق جديد وغير مُجرَّب تحت حمل على هذا السيرفر. ابدأ بدومين واحد وراقب.'),
                Lang::t('سقوط المحرك لا يُسقط أي موقع: Nginx يحوّل الطلب إلى Apache مباشرةً بمنفذه الصحيح (HTTPS إلى المنفذ الآمن)، والتحويل يحدث في أقل من ميلي ثانية.'),
                Lang::t('التحديث الفوري عند تعديل المحتوى يحتاج إضافة «كاش نسق» على الموقع. بدونها تتحدث الصفحات بانتهاء مدتها: دقيقة للرئيسية، ودقيقتان للتصنيفات، وحتى 6 ساعات للمقالات.'),
                Lang::t('إضافة كاش صفحات أخرى على الموقع (WP Rocket وLiteSpeed Cache وW3 Total Cache…) لا تتعارض مع برق لكن مسحها لكاشها لا يصل إليه. عطّلها واستعمل «كاش نسق».'),
                Lang::t('للجوال نسخته المستقلة (بتصنيف wp_is_mobile نفسه)، فالقوالب التي تعرض صفحة مختلفة للجوال تعمل كما هي.'),
                Lang::t('برق كاش صفحات ولا يشترط ووردبريس: موقع PHP عادي يُكاش كذلك. غير القابل للكاش (تسجيل دخول، سلة، لوحة إدارة، جلسات PHP وLaravel وJoomla وغيرها، وأي صفحة تُرسل Set-Cookie أو Cache-Control: private) يُمرَّر دائمًا.'),
                Lang::t('للإيقاف الفوري لكل المواقع بلا انتظار توليد ولا إعادة تحميل: مفتاح الطوارئ أدناه (/etc/barq/disabled).'),
            ],
        ];
    }

    /**
     * POST /api/cache/barq/host — {domain: "example.com", enabled: true}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function toggleHost(array $request): array
    {
        $this->requireAddon();
        $body    = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $domain  = is_string($body['domain'] ?? null) ? strtolower(trim($body['domain'])) : '';
        $enabled = self::parseBool($body['enabled'] ?? null);

        if ($enabled === null) {
            throw new InvalidArgumentException(Lang::t('يجب تحديد \'enabled\' (true/false).'));
        }
        // الدومين يُطابَق حرفيًا مع قائمة دومينات cPanel الفعلية — لا نص حر يصل
        // إلى اسم ملف ولا إلى server_name ولا إلى سطر SetEnvIf في Apache.
        $domains = $this->domains();
        if ($domain === '' || !in_array($domain, $domains, true)) {
            throw new InvalidArgumentException(
                Lang::t('دومين غير معروف على هذا السيرفر: {0}', self::clip($domain))
            );
        }

        $key      = self::HOST_PREFIX . $domain;
        $previous = $this->db->getConfig($key);
        $notes    = [];

        if ($enabled) {
            // فحص قبلي: وحدتا Apache والسرّ. ناقصة ⇒ رفض صريح لا تعطيل صامت —
            // بدونهما لا يعمل الإبطال بالوسوم إطلاقًا والمستخدم يظن أنه يعمل.
            $pre = $this->runner()->run(
                scriptKey:   self::CTL_SCRIPT,
                allowedArgs: array_merge(self::CTL_ARGS, $domains),
                userArgs:    ['preflight', '--domain', $domain]
            );
            if (($pre['success'] ?? false) !== true) {
                return [
                    'success' => false,
                    'applied' => false,
                    'domain'  => $domain,
                    'enabled' => false,
                    'error'   => Lang::t("تعذّر تفعيل برق على {0}:\n{1}", $domain, self::tail((string) ($pre['output'] ?? ''))),
                ];
            }
            $notes = self::notes((string) ($pre['output'] ?? ''));
        }

        // السكربت لا يكتب في القاعدة: نكتب هنا ثم نُطبّق، ونعيد القيمة السابقة
        // إن فشل التطبيق (لا تبقى القاعدة تقول «مفعَّل» وNginx لا يعرف شيئًا)
        if ($enabled) {
            $this->db->setConfig($key, '1');
        } else {
            $this->db->deleteConfig($key);
        }
        $logId = $this->db->insertChangeLog(
            module: 'barq',
            action: $enabled ? 'enable_host' : 'disable_host',
            oldValue: $previous,
            newValue: $enabled ? '1' : null,
            reason: 'user_triggered',
            appliedBy: 'user'
        );

        $result = (new WebServerController($this->runner, $this->installDir))->reapply();

        if (($result['applied'] ?? false) !== true && ($result['pattern'] ?? '') === WebServerController::ACTIVE_PATTERN) {
            // فشل nginx -t: المولّد أعاد آخر إعداد سليم، ونحن نعيد صف القاعدة كذلك
            if ($previous === null) {
                $this->db->deleteConfig($key);
            } else {
                $this->db->setConfig($key, $previous);
            }
            $this->db->rollbackChange($logId, 'apply_failed');
            return array_merge($result, [
                'success' => false,
                'domain'  => $domain,
                'enabled' => $previous === '1',
                'error'   => Lang::t('{0} — أُعيد الدومين إلى حالته السابقة', ($result['error'] ?? Lang::t('فشل تطبيق إعداد Nginx'))),
            ]);
        }

        return array_merge($result, [
            'success'  => true,
            'domain'   => $domain,
            'enabled'  => $enabled,
            'warnings' => $notes,
        ]);
    }

    /**
     * ملاحظات preflight التي لا تمنع التفعيل (@@BARQ_NOTE@@ <code> [وسيط]) — أكواد ثابتة
     * تُترجم هنا، والواجهة تعرضها بعد التفعيل. كود غير معروف يُتجاهل (لا نص حر من السكربت).
     *
     * @return list<string>
     */
    public static function notes(string $output): array
    {
        $out = [];
        foreach (explode("\n", $output) as $line) {
            if (!preg_match('/^@@BARQ_NOTE@@ ([a-z_]+)(?: (.{1,64}))?$/', trim($line), $m)) {
                continue;
            }
            $arg = preg_replace('/[^A-Za-z0-9 ._-]/', '', $m[2] ?? '');
            $msg = match ($m[1]) {
                'not_wordpress' => Lang::t('الموقع ليس ووردبريس: برق صُمِّم لووردبريس، وفي غيره لا تُتخطّى إلا صفحات تُرسل Set-Cookie أو Cache-Control: private أو تحمل كوكي جلسة معروفًا. راقب الموقع بعد التفعيل.'),
                'no_nasaq'      => Lang::t('إضافة «كاش نسق» غير مثبّتة: لن تتحدث الصفحات فور التعديل، بل بعد انتهاء مدتها (دقيقة للرئيسية وحتى 6 ساعات للمقالات). ثبّتها للتحديث الفوري.'),
                'other_cache'   => Lang::t('إضافة كاش صفحات أخرى مفعّلة ({0}): مسحها لكاشها لا يصل إلى برق، فيتأخر ظهور التعديلات. عطّلها واستعمل «كاش نسق» بدلًا منها.', $arg !== '' ? $arg : 'advanced-cache.php'),
                default         => null,
            };
            if ($msg !== null && !in_array($msg, $out, true)) {
                $out[] = $msg;
            }
        }
        return $out;
    }

    /**
     * POST /api/cache/barq/install
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function install(array $request): array
    {
        $this->requireAddon();
        if (\Raad\Services\JobRunner::isAsyncRequest($request)) {
            $jobRunner = new \Raad\Services\JobRunner($this->runner(), $this->db);
            $job       = $jobRunner->startSequence(
                label: Lang::t('تثبيت / تحديث محرك برق (Barq)'),
                steps: [[
                    'script_key'   => self::CTL_SCRIPT,
                    'allowed_args' => self::CTL_ARGS,
                    'args'         => ['install'],
                    'label'        => Lang::t('تشغيل barq_ctl.sh install (Redis/Valkey + YAML + systemd)'),
                ]]
            );
            return [
                'async'   => true,
                'success' => true,
                'job'     => $job,
            ];
        }

        $result = $this->runner()->run(self::CTL_SCRIPT, self::CTL_ARGS, ['install']);
        return array_merge($result, ['engine' => $this->engineStatus()]);
    }

    /**
     * POST /api/cache/barq/addon — {action: "install"|"remove", async: true}
     *
     * تثبيت إضافة برق (تنزيل الحزمة من nasaqcloud.com والتحقق من SHA-256 ثم وضع modules/barq)
     * أو إزالتها. لا يمرّ أي موقع على برق بالتثبيت وحده. الإزالة تُرفض ما دام دومين مفعَّلًا
     * لبرق — هنا من صفوف barq_host_ مباشرةً، وفي السكربت من قرار المولّد.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function addon(array $request): array
    {
        $body   = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        if (!in_array($action, ['install', 'remove'], true)) {
            throw new InvalidArgumentException(Lang::t('الإجراء يجب أن يكون install أو remove.'));
        }
        if ($action === 'remove') {
            if (!self::addonInstalled($this->installDir)) {
                throw new InvalidArgumentException(Lang::t('برق إضافة اختيارية غير مثبَّتة على هذا السيرفر.'));
            }
            $on = array_keys(array_filter($this->savedHosts(), static fn ($v) => $v === '1'));
            if ($on !== []) {
                throw new InvalidArgumentException(Lang::t('عطّل برق لهذه الدومينات أولًا: {0}', implode(', ', $on)));
            }
        }

        $label = $action === 'install'
            ? Lang::t('تثبيت إضافة برق (Barq)')
            : Lang::t('إزالة إضافة برق (Barq)');
        if (\Raad\Services\JobRunner::isAsyncRequest($request)) {
            $jobRunner = new \Raad\Services\JobRunner($this->runner(), $this->db);
            $job       = $jobRunner->startSequence(
                label: $label,
                steps: [[
                    'script_key'   => self::ADDON_SCRIPT,
                    'allowed_args' => self::ADDON_ARGS,
                    'args'         => [$action],
                    'label'        => $label,
                ]]
            );
            return ['async' => true, 'success' => true, 'job' => $job];
        }

        return $this->runner()->run(self::ADDON_SCRIPT, self::ADDON_ARGS, [$action]);
    }

    /**
     * POST /api/cache/barq/kill-switch — {enabled: true} ⇒ إيقاف فوري لكل الكاش
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function killSwitch(array $request): array
    {
        $this->requireAddon();
        $body    = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $enabled = self::parseBool($body['enabled'] ?? null);
        if ($enabled === null) {
            throw new InvalidArgumentException(Lang::t('يجب تحديد \'enabled\' (true/false).'));
        }
        $result = $this->runner()->run(
            self::CTL_SCRIPT,
            self::CTL_ARGS,
            ['kill-switch', $enabled ? 'on' : 'off']
        );
        return array_merge($result, ['kill_switch' => $enabled, 'engine' => $this->engineStatus()]);
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /** إصدار الإضافة المثبَّتة من modules/barq/VERSION (يكتبه barq_addon.sh) */
    private function addonVersion(): ?string
    {
        $v = @file_get_contents($this->installDir . '/modules/barq/VERSION');
        $v = is_string($v) ? trim($v) : '';
        return preg_match('/^[0-9A-Za-z.+-]{1,40}$/', $v) ? $v : null;
    }

    /** @return array<string, string> domain → '1'|'0' (الصفوف المحفوظة فعلًا) */
    private function savedHosts(): array
    {
        $out = [];
        foreach ($this->db->listConfigByPrefix(self::HOST_PREFIX) as $key => $value) {
            $out[substr($key, strlen(self::HOST_PREFIX))] = $value;
        }
        return $out;
    }

    /**
     * قائمة دومينات cPanel النشطة — مصدر الحقيقة الوحيد لأي اسم يصل الإعداد.
     * نفس الحقل الذي يقرؤه cpanel_list_active_domains في common.sh.
     *
     * @return list<string>
     */
    public function domains(): array
    {
        $file = getenv('RAAD_USERDATADOMAINS');
        $file = (is_string($file) && $file !== '') ? $file : '/etc/userdatadomains';
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $p = strpos($line, ':');
            if ($p === false) {
                continue;
            }
            $domain = strtolower(trim(substr($line, 0, $p)));
            $f      = explode('==', substr($line, $p + 1));
            if (count($f) < 5 || !in_array(trim($f[2] ?? ''), ['main', 'addon', 'sub'], true)) {
                continue;
            }
            if (trim($f[4] ?? '') === '' || $domain === '' || str_starts_with($domain, '*')
                || str_starts_with($domain, 'localhost')) {
                continue;
            }
            if (preg_match('/^(?:cpanel|cpcalendars|cpcontacts|webdisk|webmail|whm|autodiscover|autoconfig)\./', $domain)) {
                continue;
            }
            $out[$domain] = true;
        }
        $list = array_keys($out);
        sort($list);
        return $list;
    }

    /** @return array<string, mixed> */
    private function engineStatus(): array
    {
        try {
            $r = $this->runner()->run(self::CTL_SCRIPT, self::CTL_ARGS, ['status']);
        } catch (\Throwable $e) {
            return ['available' => false, 'error' => $e->getMessage()];
        }
        $j = json_decode(trim((string) ($r['output'] ?? '')), true);
        if (!is_array($j)) {
            return ['available' => false, 'error' => self::tail((string) ($r['output'] ?? ''))];
        }
        return array_merge(['available' => true], $j);
    }

    private function masterEnabled(): bool
    {
        $file = $this->installDir . '/config/webserver.json';
        if (!is_file($file)) {
            return false;   // الافتراضي في المخطط: مطفأ
        }
        $j = json_decode((string) @file_get_contents($file), true);
        return is_array($j) && ($j['barq'] ?? false) === true;
    }

    /** @return array<string, mixed> */
    private function readState(): array
    {
        $f = $this->installDir . '/data/webserver_state.json';
        if (!is_file($f) || !is_readable($f)) {
            return [];
        }
        $j = json_decode((string) @file_get_contents($f), true);
        if (is_array($j) && is_array($j['barq'] ?? null)) {
            unset($j['barq']['apache_secrets']);   // ملف حالة من إصدار أقدم كان يحمل السرّ المشترك
        }
        return is_array($j) ? Lang::trDeep($j) : [];   // نصوص المولّد العربية تُترجم عند العرض
    }

    private function currentPattern(): string
    {
        $f = $this->installDir . '/data/current_pattern';
        if (is_file($f)) {
            $p = trim((string) @file_get_contents($f));
            if ($p !== '') {
                return $p;
            }
        }
        return 'unknown';
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner($this->db);
    }

    private static function parseBool(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) || is_string($v)) {
            return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        return null;
    }

    private static function tail(string $output, int $lines = 6): string
    {
        $kept = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $l): bool => $l !== ''));
        return implode("\n", array_slice($kept, -$lines));
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
