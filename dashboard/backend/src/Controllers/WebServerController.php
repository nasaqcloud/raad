<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use RuntimeException;
use Raad\Services\CommandRunner;
use Raad\Services\Paths;
use Throwable;
use Raad\Services\Lang;

/**
 * WebServerController — إعدادات الويب سيرفر (Nginx أمام Apache).
 *
 * مصدر الحقيقة للإعدادات: config/webserver.schema.json (الأنواع، الحدود، الافتراضي).
 * ما يغيّره المدير يُحفظ في config/webserver.json (المفاتيح المختلفة عن الافتراضي فقط)،
 * والمولّد modules/webserver_composer/nginx_sync.sh يدمجه مع الافتراضي عند التوليد
 * ويكتب النتيجة في data/webserver_state.json (نقرؤها فقط هنا).
 *
 * GET  /api/webserver/settings        → {schema, values, effective, state, pattern}
 * POST /api/webserver/settings        → حفظ + تطبيق (إن كان نمط nginx_apache فعّالاً)
 * POST /api/webserver/settings/reset  → العودة للافتراضي + تطبيق
 * POST /api/webserver/purge-cache     → مسح كاش Nginx
 * GET  /api/webserver/status          → {state, pattern, nginx_running, nginx_version}
 *
 * العقد الأهم: الإعدادات المحفوظة = الإعدادات العاملة. إن فشل التطبيق (nginx -t مثلاً)
 * يُستعاد webserver.json السابق كما كان بالضبط، ويُعاد success:false مع ذيل المخرجات.
 */
class WebServerController
{
    /** مفتاح السكربت في CommandRunner::ALLOWED_SCRIPTS */
    public const SYNC_SCRIPT = 'nginx_sync';

    /** الوسائط المسموحة — قائمة ثابتة، لا تُبنى أبداً من مدخلات المستخدم */
    public const SYNC_ARGS = ['apply', 'purge', 'status'];

    /** النمط الوحيد الذي يستخدم هذه الإعدادات حالياً */
    public const ACTIVE_PATTERN = 'nginx_apache';

    public const NOT_ACTIVE_REASON = 'الإعدادات تُطبَّق عند تفعيل نمط Nginx + Apache';

    private const FILE_MODE = 0640;

    /** مفاتيح المخطط الخاصة بإضافة برق الاختيارية */
    private const BARQ_KEYS = ['barq', 'barq_engine_addr'];

    private ?CommandRunner $runner;
    private string $installDir;

    /** @var array<string, mixed>|null */
    private ?array $schema = null;

    /**
     * @param CommandRunner|null $runner     للاختبارات: runner وهمي. الافتراضي يُنشأ عند أول حاجة
     *                                       (كي لا يفتح إنشاءُ الـ controller قاعدةَ البيانات).
     * @param string|null        $installDir للاختبارات: الافتراضي Paths::installDir()
     */
    public function __construct(?CommandRunner $runner = null, ?string $installDir = null)
    {
        $this->runner     = $runner;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
    }

    // ── Endpoints ───────────────────────────────────────────────────────────

    /**
     * GET /api/webserver/settings
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function getSettings(array $request): array
    {
        $state = $this->readState();
        return [
            'schema'    => $this->publicSchema(),
            'values'    => $this->mergedValues(),
            'effective' => self::effectiveFrom($state),
            'state'     => $state,
            'pattern'   => $this->currentPattern(),
        ];
    }

    /**
     * POST /api/webserver/settings
     * Body: {"values": {"client_max_body_mb": 512, "hsts": false, "cache_size_mb": "auto", ...}}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function saveSettings(array $request): array
    {
        $body  = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $clean = $this->validateValues($body['values'] ?? null);

        return $this->withLock(function () use ($clean): array {
            $previous = $this->snapshotSaved();

            // دمج فوق المحفوظ سابقاً (يسمح بتحديث جزئي) ثم حذف ما يساوي الافتراضي
            $merged = array_merge($this->readSaved(), $clean);
            $this->writeSaved($this->onlyChanged($merged));

            return $this->applyOrRestore($previous);
        });
    }

    /**
     * POST /api/webserver/settings/reset — حذف webserver.json (كل القيم للافتراضي) ثم التطبيق.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function resetSettings(array $request): array
    {
        return $this->withLock(function (): array {
            $previous = $this->snapshotSaved();

            $file = $this->settingsFile();
            if (is_file($file) && !@unlink($file)) {
                throw new RuntimeException(Lang::t('تعذّر حذف ملف الإعدادات webserver.json'));
            }

            return $this->applyOrRestore($previous);
        });
    }

    /**
     * إعادة تطبيق الإعداد الحالي كما هو (لا تغيير في webserver.json).
     *
     * يستعمله موديول برق بعد كتابة/حذف صف barq_host_<domain>: نفس applyOrRestore()
     * نفسه، فيعود الإعداد السابق حرفيًا إن فشل `nginx -t` — ولا مسار تطبيق ثانٍ
     * بقواعد تراجع مختلفة (مسارَان = مسار واحد غير مُختبَر).
     *
     * @return array<string, mixed>
     */
    public function reapply(): array
    {
        return $this->withLock(fn (): array => $this->applyOrRestore($this->snapshotSaved()));
    }

    /**
     * كتابة ملف إعداد آخر يقرؤه المولّد (الكاش لكل دومين: config/cache_hosts.json) ثم
     * التطبيق — تحت القفل نفسه وبقواعد التراجع نفسها: فشل `nginx -t` أو استثناء ⇒
     * $restore() يعيد الملف كما كان حرفيًا، فالمحفوظ = العامل دائمًا.
     *
     * @param callable(): void $write
     * @param callable(): void $restore
     * @return array<string, mixed>
     */
    public function reapplyWith(callable $write, callable $restore): array
    {
        return $this->withLock(function () use ($write, $restore): array {
            $write();
            try {
                $result = $this->applyOrRestore($this->snapshotSaved());
            } catch (Throwable $e) {
                $restore();
                throw $e;
            }
            if (($result['success'] ?? null) === false) {
                $restore();
            }
            return $result;
        });
    }

    /**
     * POST /api/webserver/purge-cache
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function purgeCache(array $request): array
    {
        return $this->runner()->run(self::SYNC_SCRIPT, self::SYNC_ARGS, ['purge']);
    }

    /**
     * GET /api/webserver/status
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function status(array $request): array
    {
        $state = $this->readState();
        return [
            'state'         => $state,
            'pattern'       => $this->currentPattern(),
            'nginx_running' => $this->nginxRunning(),
            'nginx_version' => is_string($state['nginx_version'] ?? null) ? $state['nginx_version'] : null,
        ];
    }

    // ── Validation ──────────────────────────────────────────────────────────

    /**
     * تحقق صارم من كل مفتاح مقابل المخطط. أي خطأ → InvalidArgumentException (422 عبر الـ Router).
     *
     * @param mixed $values
     * @return array<string, bool|int|string>
     */
    public function validateValues(mixed $values): array
    {
        if (!is_array($values) || $values === [] || array_is_list($values)) {
            throw new InvalidArgumentException(Lang::t('values يجب أن يكون كائناً {key: value} غير فارغ'));
        }

        $settings = $this->loadSchema()['settings'];
        $clean    = [];

        foreach ($values as $key => $value) {
            $key = (string) $key;
            if (!isset($settings[$key])) {
                throw new InvalidArgumentException(Lang::t('إعداد غير معروف: {0}', self::clip($key)));
            }
            $clean[$key] = self::validateOne($key, $settings[$key], $value);
            if (in_array($key, self::BARQ_KEYS, true) && $clean[$key] !== $settings[$key]['default']
                && !BarqController::addonInstalled($this->installDir)) {
                throw new InvalidArgumentException(Lang::t('برق إضافة اختيارية غير مثبَّتة على هذا السيرفر.'));
            }
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $def
     */
    private static function validateOne(string $key, array $def, mixed $value): bool|int|string
    {
        if ($def['type'] === 'bool') {
            // JSON true/false فقط — لا "0"/"1" ولا 0/1
            if (!is_bool($value)) {
                throw new InvalidArgumentException(Lang::t('{0}: القيمة يجب أن تكون true أو false', $key));
            }
            return $value;
        }

        if ($def['type'] === 'enum') {
            $allowed = array_column(is_array($def['options'] ?? null) ? $def['options'] : [], 'value');
            if (!is_string($value) || !in_array($value, $allowed, true)) {
                throw new InvalidArgumentException(Lang::t('{0}: القيمة يجب أن تكون إحدى: {1}', $key, implode(' | ', $allowed)));
            }
            return $value;
        }

        // string: لا يُقبل إلا بنمط صارم في المخطط. القيمة تُكتب حرفيًا في إعداد
        // Nginx (عنوان upstream مثلًا)، فأي محرف غير مُتحقَّق منه هو حقن إعداد.
        if ($def['type'] === 'string') {
            $pattern = is_string($def['pattern'] ?? null) ? $def['pattern'] : null;
            if ($pattern === null) {
                throw new RuntimeException(Lang::t('{0}: إعداد نصي بلا pattern في المخطط', $key));
            }
            if (!is_string($value)) {
                throw new InvalidArgumentException(Lang::t('{0}: القيمة يجب أن تكون نصاً', $key));
            }
            $maxlen = (int) ($def['maxlen'] ?? 128);
            if (strlen($value) > $maxlen) {
                throw new InvalidArgumentException(Lang::t('{0}: القيمة أطول من {1} محرفاً', $key, $maxlen));
            }
            if (!preg_match('/^(?:' . $pattern . ')$/D', $value)) {
                throw new InvalidArgumentException(Lang::t('{0}: القيمة لا تطابق الصيغة المطلوبة', $key));
            }
            return $value;
        }

        // type === 'int'
        if (is_string($value) && $value === 'auto') {
            if (empty($def['auto'])) {
                throw new InvalidArgumentException(Lang::t('{0}: لا يقبل القيمة auto', $key));
            }
            return 'auto';
        }

        if (!is_int($value)) {
            $hint = empty($def['auto']) ? Lang::t('عدداً صحيحاً') : Lang::t('عدداً صحيحاً أو "auto"');
            throw new InvalidArgumentException(Lang::t('{0}: القيمة يجب أن تكون {1}', $key, $hint));
        }

        $min = (int) $def['min'];
        $max = (int) $def['max'];
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentException(Lang::t('{0}: القيمة {1} خارج المدى [{2} – {3}]', $key, $value, $min, $max));
        }

        return $value;
    }

    /**
     * قراءة المخطط والتحقق من بنيته (خطأ في المخطط = خطأ تثبيت → 500).
     *
     * @return array{version: mixed, groups: array<int, array<string, mixed>>, settings: array<string, array<string, mixed>>}
     */
    public function loadSchema(): array
    {
        if ($this->schema !== null) {
            return $this->schema;
        }

        $raw = null;
        foreach ($this->schemaCandidates() as $path) {
            if (is_file($path) && is_readable($path)) {
                $raw = file_get_contents($path);
                break;
            }
        }
        if (!is_string($raw)) {
            throw new RuntimeException(Lang::t('ملف المخطط webserver.schema.json غير موجود'));
        }

        try {
            $schema = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException(Lang::t('ملف المخطط webserver.schema.json غير صالح: {0}', $e->getMessage()));
        }

        if (!is_array($schema) || !is_array($schema['settings'] ?? null) || !is_array($schema['groups'] ?? null)) {
            throw new RuntimeException(Lang::t('ملف المخطط webserver.schema.json ناقص (groups/settings)'));
        }

        foreach ($schema['settings'] as $key => $def) {
            $type = is_array($def) ? ($def['type'] ?? null) : null;
            $ok   = ($type === 'bool')
                || ($type === 'int' && is_int($def['min'] ?? null) && is_int($def['max'] ?? null))
                // إعداد نصي بلا pattern خطأ تثبيت لا خطأ مستخدم: لا تحقق ⇒ حقن إعداد
                || ($type === 'string' && is_string($def['pattern'] ?? null) && $def['pattern'] !== '')
                || ($type === 'enum' && is_array($def['options'] ?? null) && $def['options'] !== []
                    && array_column($def['options'], 'value') !== []);
            if (!is_string($key) || !$ok || !array_key_exists('default', $def)) {
                throw new RuntimeException(Lang::t('تعريف غير صالح في webserver.schema.json: {0}', self::clip((string) $key)));
            }
        }

        return $this->schema = [
            'version'  => $schema['version'] ?? 1,
            'groups'   => array_values($schema['groups']),
            'settings' => $schema['settings'],
        ];
    }

    // ── Save / apply / restore ──────────────────────────────────────────────

    /**
     * إن كان نمط nginx_apache فعّالاً: شغّل nginx_sync apply.
     * عند الفشل (أو استثناء) أعِد webserver.json السابق كما كان حرفياً.
     *
     * @param array{exists: bool, raw: string|null} $previous
     * @return array<string, mixed>
     */
    private function applyOrRestore(array $previous): array
    {
        $pattern = $this->currentPattern();

        if ($pattern !== self::ACTIVE_PATTERN) {
            return [
                'applied' => false,
                'reason'  => Lang::t(self::NOT_ACTIVE_REASON),
                'pattern' => $pattern,
                'values'  => $this->mergedValues(),
            ];
        }

        try {
            $result = $this->runner()->run(self::SYNC_SCRIPT, self::SYNC_ARGS, ['apply']);
        } catch (Throwable $e) {
            $this->restoreSaved($previous);
            throw $e;
        }

        if (($result['success'] ?? false) !== true) {
            $this->restoreSaved($previous);
            $tail = self::outputTail((string) ($result['output'] ?? ''));
            return array_merge($result, [
                'success'  => false,
                'applied'  => false,
                'restored' => true,
                'error'    => Lang::t('فشل تطبيق الإعدادات على Nginx — أُعيدت الإعدادات السابقة{0}', ($tail !== '' ? ":\n" . $tail : '')),
                'pattern'  => $pattern,
            ]);
        }

        $state = $this->readState();
        return array_merge($result, [
            'applied'   => true,
            'pattern'   => $pattern,
            'values'    => $this->mergedValues(),
            'effective' => self::effectiveFrom($state),
            'state'     => $state,
        ]);
    }

    /**
     * @return array{exists: bool, raw: string|null}
     */
    private function snapshotSaved(): array
    {
        $file = $this->settingsFile();
        if (!is_file($file)) {
            return ['exists' => false, 'raw' => null];
        }
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new RuntimeException(Lang::t('تعذّر قراءة webserver.json الحالي'));
        }
        return ['exists' => true, 'raw' => $raw];
    }

    /**
     * @param array{exists: bool, raw: string|null} $previous
     */
    private function restoreSaved(array $previous): void
    {
        $file = $this->settingsFile();
        try {
            if ($previous['exists']) {
                $this->writeAtomic($file, (string) $previous['raw']);
            } elseif (is_file($file)) {
                @unlink($file);
            }
        } catch (Throwable $e) {
            // لا نُخفي خطأ التطبيق الأصلي — نسجّل فشل الاستعادة فقط
            error_log('[Raad] webserver.json restore failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, bool|int|string> $values
     */
    private function writeSaved(array $values): void
    {
        $json = json_encode(
            (object) $values,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $this->writeAtomic($this->settingsFile(), $json . "\n");
    }

    /**
     * كتابة ذرّية: ملف مؤقت في نفس المجلد ثم rename (لا يرى المولّد ملفاً نصف مكتوب أبداً).
     */
    private function writeAtomic(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(Lang::t('تعذّر إنشاء المجلد: {0}', $dir));
        }

        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content) !== strlen($content)) {
            @unlink($tmp);
            throw new RuntimeException(Lang::t('تعذّر كتابة ملف الإعدادات المؤقت'));
        }
        @chmod($tmp, self::FILE_MODE);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException(Lang::t('تعذّر استبدال ملف الإعدادات webserver.json'));
        }
    }

    /**
     * قفل حصري حول (حفظ → تطبيق → استعادة) كي لا يتداخل طلبان متزامنان.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withLock(callable $fn): mixed
    {
        $dir = $this->installDir . '/config';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(Lang::t('تعذّر إنشاء المجلد: {0}', $dir));
        }

        $fh = @fopen($dir . '/.webserver.lock', 'c');
        if ($fh === false) {
            throw new RuntimeException(Lang::t('تعذّر فتح قفل إعدادات الويب سيرفر'));
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                throw new RuntimeException(Lang::t('تعذّر الحصول على قفل إعدادات الويب سيرفر'));
            }
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /**
     * القيم المحفوظة الصالحة فقط (أي مفتاح غير معروف أو قيمة غير صالحة في الملف تُتجاهل).
     *
     * @return array<string, bool|int|string>
     */
    private function readSaved(): array
    {
        $file = $this->settingsFile();
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) {
            return [];
        }

        $settings = $this->loadSchema()['settings'];
        $valid    = [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if (!isset($settings[$key])) {
                continue;
            }
            try {
                $valid[$key] = self::validateOne($key, $settings[$key], $value);
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        return $valid;
    }

    /**
     * كل مفاتيح المخطط: المحفوظ فوق الافتراضي، بترتيب المخطط.
     *
     * @return array<string, mixed>
     */
    private function mergedValues(): array
    {
        $saved  = $this->readSaved();
        $values = [];
        foreach ($this->loadSchema()['settings'] as $key => $def) {
            $values[$key] = array_key_exists($key, $saved) ? $saved[$key] : $def['default'];
        }
        return $values;
    }

    /**
     * يُبقي فقط ما يختلف عن الافتراضي، بترتيب المخطط.
     *
     * @param array<string, bool|int|string> $values
     * @return array<string, bool|int|string>
     */
    private function onlyChanged(array $values): array
    {
        $out = [];
        foreach ($this->loadSchema()['settings'] as $key => $def) {
            if (array_key_exists($key, $values) && $values[$key] !== $def['default']) {
                $out[$key] = $values[$key];
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readState(): ?array
    {
        $file = $this->installDir . '/data/webserver_state.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        // المولّد يكتب نصوصه بالعربية دائماً — تُترجم هنا عند العرض (انظر Lang::tr)
        if (is_array($data) && is_array($data['barq'] ?? null)) {
            unset($data['barq']['apache_secrets']);   // ملف حالة من إصدار أقدم كان يحمل السرّ المشترك
        }
        return (is_array($data) && !array_is_list($data)) ? Lang::trDeep($data) : null;
    }

    /**
     * @param array<string, mixed>|null $state
     * @return array<string, mixed>|null
     */
    private static function effectiveFrom(?array $state): ?array
    {
        $eff = $state['effective'] ?? null;
        return (is_array($eff) && ($eff === [] || !array_is_list($eff))) ? $eff : null;
    }

    private function currentPattern(): string
    {
        $file = $this->installDir . '/data/current_pattern';
        if (is_file($file)) {
            $pattern = trim((string) @file_get_contents($file));
            if ($pattern !== '') {
                return $pattern;
            }
        }
        return 'unknown';
    }

    /**
     * المخطط كما يُرسل للواجهة (بدون _comment).
     *
     * @return array<string, mixed>
     */
    private function publicSchema(): array
    {
        $schema   = $this->loadSchema();
        $settings = $schema['settings'];
        if (!BarqController::addonInstalled($this->installDir)) {
            // برق إضافة اختيارية: بدونها لا تظهر مفاتيحه في الواجهة
            foreach (self::BARQ_KEYS as $k) {
                unset($settings[$k]);
            }
        }
        return [
            'version'  => $schema['version'],
            'groups'   => $schema['groups'],
            'settings' => $settings,
        ];
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function settingsFile(): string
    {
        return $this->installDir . '/config/webserver.json';
    }

    /**
     * @return string[]
     */
    private function schemaCandidates(): array
    {
        return [
            $this->installDir . '/config/webserver.schema.json',
            // نسخة المستودع/التثبيت نسبةً لهذا الملف (dashboard/backend/src/Controllers → الجذر)
            dirname(__DIR__, 4) . '/config/webserver.schema.json',
        ];
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner();
    }

    /** قابل للتجاوز في الاختبارات */
    protected function nginxRunning(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $output   = [];
        $exitCode = 1;
        // سلسلة ثابتة — لا مدخلات مستخدم
        exec('systemctl is-active --quiet nginx 2>/dev/null', $output, $exitCode);
        return $exitCode === 0;
    }

    private static function outputTail(string $output, int $lines = 8): string
    {
        $kept = array_values(array_filter(
            array_map('trim', explode("\n", $output)),
            static fn (string $l): bool => $l !== ''
        ));
        $tail = implode("\n", array_slice($kept, -$lines));
        return strlen($tail) > 1200 ? '…' . substr($tail, -1200) : $tail;
    }

    private static function clip(string $s): string
    {
        // قصّ بالبايت آمن: sendResponse يستبدل أي UTF-8 مكسور (JSON_INVALID_UTF8_SUBSTITUTE)
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
