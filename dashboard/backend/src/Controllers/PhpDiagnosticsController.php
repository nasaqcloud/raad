<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\ApiException;
use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\OpcacheProbe;
use Raad\Services\Paths;
use Raad\Services\PhpDiagnostics;
use Raad\Services\PhpPoolTuning;
use Raad\Services\Lang;

/**
 * PhpDiagnosticsController — «تشخيص PHP» (تبويب PHP).
 *
 * GET  /api/php/diagnostics[?refresh=1] → نتيجة PhpDiagnostics (قراءة فقط، كاش 30 ثانية)
 * GET  /api/php/pool/suggest?domain=  → القيم الحالية ومصادرها + المقترحة مع السبب + أرقام الخطر
 * POST /api/php/pool {domain, settings:{…}} | {domain, reset:true} [, confirm_risk:true]
 *      → modules/php_manager/php_pool_tune.sh عبر run() — بوابة خطر ذاكرة/معالج (422 بالأرقام)
 * POST /api/php/opcache/measure {version?} → قياس OPcache الحقيقي عبر socket الـ pool (يُسجَّل في change_log)
 * POST /api/php/slowlog {domain, action: on|off, seconds: 3|5|10}
 *      → modules/php_manager/php_slowlog.sh عبر CommandRunner::run() (يُسجَّل في change_log)
 *
 * الأمان: الدومين يُطابَق حرفياً مع قائمة دومينات PHP-FPM الفعلية (userdatadomains + ملفات الـ pools)
 * والقيمة الممرَّرة للسكربت هي المفتاح من تلك القائمة؛ العملية والثواني من قوائم ثابتة.
 * أي مدخل آخر → InvalidArgumentException (422) قبل الوصول إلى الـ runner.
 */
class PhpDiagnosticsController
{
    public const SLOWLOG_SCRIPT  = 'php_slowlog';
    public const SLOWLOG_ACTIONS = ['on', 'off'];
    public const SLOWLOG_SECONDS = ['3', '5', '10'];

    private ?CommandRunner $runner;
    private ?PhpDiagnostics $diag;
    private string $installDir;
    private ?DB $db;
    private ?OpcacheProbe $probe;

    public function __construct(?CommandRunner $runner = null, ?PhpDiagnostics $diag = null,
        ?string $installDir = null, ?DB $db = null, ?OpcacheProbe $probe = null)
    {
        $this->runner     = $runner;
        $this->diag       = $diag;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
        $this->db         = $db;
        $this->probe      = $probe;
    }

    /** سجل التدقيق للفحص: لا يغيّر إعداداً لكنه ينفّذ كوداً — فيُسجَّل */
    public const OPCACHE_MODULE = 'php_manager';
    public const OPCACHE_ACTION = 'opcache_probe';

    /**
     * POST /api/php/opcache/measure   Body: {"version": "ea-php83"} أو {} لكل الإصدارات ذات الـ pools
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function opcacheMeasure(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        // تشخيص طازج: اختيار الـ pool الممثّل يعتمد على عدد العمليات الحيّة (حتى لا نوقظ ondemand نائماً)
        $diag = $this->diag()->get(true);

        $known = [];
        foreach (is_array($diag['versions'] ?? null) ? $diag['versions'] : [] as $v) {
            if (is_array($v) && is_string($v['version'] ?? null) && preg_match('/^ea-php\d{2,3}$/', $v['version'])) {
                $known[$v['version']] = (int) ($v['pools'] ?? 0);
            }
        }

        $want = $body['version'] ?? null;
        if ($want !== null) {
            if (!is_string($want) || !array_key_exists($want, $known)) {
                throw new InvalidArgumentException(Lang::t('إصدار PHP غير معروف على هذا السيرفر: {0}', self::clip(is_string($want) ? $want : gettype($want))));
            }
            // القيمة الممرَّرة هي المفتاح من القائمة الفعلية، لا نص المستخدم
            $targets = [];
            foreach (array_keys($known) as $k) {
                if ($k === $want) {
                    $targets[] = $k;
                }
            }
        } else {
            $targets = array_keys(array_filter($known, static fn (int $n): bool => $n > 0));
            if ($targets === []) {
                throw new InvalidArgumentException(Lang::t('لا يوجد أي إصدار PHP له pools من PHP-FPM — لا شيء نفحصه'));
            }
        }

        // سجل التدقيق قبل التنفيذ (مثل CommandRunner::run): كل فحص يترك أثراً
        $changeLogId = $this->db()->insertChangeLog(
            module: self::OPCACHE_MODULE,
            action: self::OPCACHE_ACTION,
            oldValue: null,
            newValue: implode(' ', $targets),
            reason: 'user_triggered',
            appliedBy: 'user',
            snapshotPath: null
        );

        $probe   = $this->probe();
        $dir     = $this->installDir . '/data';
        $results = [];
        $cached  = [];
        foreach ($targets as $ver) {
            $r = $probe->measure($diag, $ver);
            $cached[$ver] = OpcacheProbe::writeCache($dir, $ver, $r);
            $results[$ver] = $r;
        }
        // التشخيص التالي يجب أن يرى القياس الجديد
        $this->diag()->invalidateCache();

        $leaked = array_keys(array_filter($results, static fn (array $r): bool => $r['probe_file_removed'] !== true));
        return [
            'success'       => (bool) array_filter($results, static fn (array $r): bool => $r['ok'] === true),
            'change_log_id' => $changeLogId,
            'versions'      => $targets,
            'results'       => $results,
            'cached'        => $cached,
            'probe_files_left' => $leaked,
            'notes'         => $probe->notes(),
        ];
    }

    /**
     * GET /api/php/diagnostics
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function diagnostics(array $request): array
    {
        $refresh = in_array($request['refresh'] ?? null, ['1', 'true', 1, true], true);
        return $this->diag()->get($refresh);
    }

    /**
     * POST /api/php/slowlog   Body: {"domain": "example.com", "action": "on", "seconds": 5}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function slowlog(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        [$domain, $action, $seconds] = $this->validateSlowlog(
            $body['domain'] ?? null, $body['action'] ?? null, $body['seconds'] ?? null
        );

        $args   = $action === 'on' ? [$domain, 'on', $seconds] : [$domain, 'off'];
        $result = $this->runner()->run(
            self::SLOWLOG_SCRIPT,
            array_merge([$domain], self::SLOWLOG_ACTIONS, self::SLOWLOG_SECONDS),
            $args
        );
        // النتيجة التالية يجب أن تعكس الإعداد الجديد فوراً
        $this->diag()->invalidateCache();

        return $result + ['domain' => $domain, 'action' => $action, 'seconds' => $seconds !== null ? (int) $seconds : null];
    }

    /**
     * GET /api/php/pool/suggest?domain=example.com
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function poolSuggest(array $request): array
    {
        $domain = $this->validateDomain($request['domain'] ?? null);
        $diag   = $this->diag()->get(false);
        return PhpPoolTuning::suggest($diag, $this->rowOf($diag, $domain));
    }

    /**
     * POST /api/php/pool   Body: {"domain": "x.com", "settings": {"pm_max_children": 8}} | {"domain": "x.com", "reset": true}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function poolApply(array $request): array
    {
        $body   = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $domain = $this->validateDomain($body['domain'] ?? null);
        $reset  = $body['reset'] ?? false;
        if (!is_bool($reset)) {
            throw new InvalidArgumentException(Lang::t('reset يجب أن يكون true أو false'));
        }
        $confirm = $body['confirm_risk'] ?? false;
        if (!is_bool($confirm)) {
            throw new InvalidArgumentException(Lang::t('confirm_risk يجب أن يكون true أو false'));
        }
        if ($reset && array_key_exists('settings', $body)) {
            throw new InvalidArgumentException(Lang::t('reset لا يُرسل مع settings'));
        }

        // أرقام الخطر من تشخيص طازج (لا من الكاش)
        $diag = $this->diag()->get(true);
        $row  = $this->rowOf($diag, $domain);
        $pool = is_array($row['pool'] ?? null) ? $row['pool'] : [];
        if ($reset) {
            $settings = [];
            $newMc    = (int) PhpPoolTuning::CPANEL_DEFAULTS['pm_max_children'];
            $args     = [$domain, '--reset'];
        } else {
            $settings = PhpPoolTuning::validate($body['settings'] ?? null, $pool);
            $newMc    = (int) ($settings['pm_max_children'] ?? ($pool['max_children'] ?? PhpPoolTuning::CPANEL_DEFAULTS['pm_max_children']));
            $args     = array_merge([$domain], PhpPoolTuning::args($settings));
        }
        $risk = PhpPoolTuning::risk($diag, $row, $newMc);
        if ($risk['needs_confirm'] && $confirm !== true) {
            throw new ApiException(Lang::t('قيمة خطرة — تحتاج تأكيداً صريحاً: {0}', implode(' ', $risk['messages'])), 422,
                ['needs_confirm' => true, 'risk' => $risk, 'settings' => $settings, 'domain' => $domain]);
        }

        // الوسائط المسموحة = القيم نفسها بعد التحقق الصارم (لا نص من المستخدم كما هو)
        $result = $this->runner()->run(PhpPoolTuning::SCRIPT, $args, $args);
        $this->diag()->invalidateCache();
        return $result + ['domain' => $domain, 'reset' => $reset, 'settings' => $settings, 'risk' => $risk];
    }

    private function validateDomain(mixed $domain): string
    {
        if (!is_string($domain) || $domain === '' || strlen($domain) > 253) {
            throw new InvalidArgumentException(Lang::t('domain مطلوب كنص'));
        }
        foreach (array_keys($this->diag()->poolDomains()) as $d) {
            if ($d === $domain) {
                return $d;
            }
        }
        throw new InvalidArgumentException(Lang::t('دومين غير معروف أو بلا PHP-FPM: {0}', self::clip($domain)));
    }

    /**
     * @param array<string, mixed> $diag
     * @return array<string, mixed>
     */
    private function rowOf(array $diag, string $domain): array
    {
        foreach (is_array($diag['domains'] ?? null) ? $diag['domains'] : [] as $d) {
            if (is_array($d) && ($d['domain'] ?? null) === $domain && is_array($d['pool'] ?? null)) {
                return $d;
            }
        }
        throw new InvalidArgumentException(Lang::t('الدومين بلا pool في التشخيص الحالي: {0}', self::clip($domain)));
    }

    /**
     * يعيد القيم من القوائم الثابتة/قائمة الدومينات (وليس نص المستخدم نفسه).
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    public function validateSlowlog(mixed $domain, mixed $action, mixed $seconds): array
    {
        if (!is_string($action) || !in_array($action, self::SLOWLOG_ACTIONS, true)) {
            throw new InvalidArgumentException(Lang::t('action يجب أن يكون on أو off'));
        }
        $action = self::SLOWLOG_ACTIONS[array_search($action, self::SLOWLOG_ACTIONS, true)];

        $sec = null;
        if ($action === 'on') {
            $s = is_int($seconds) ? (string) $seconds : $seconds;
            if (!is_string($s) || !in_array($s, self::SLOWLOG_SECONDS, true)) {
                throw new InvalidArgumentException(Lang::t('seconds يجب أن يكون 3 أو 5 أو 10'));
            }
            $sec = self::SLOWLOG_SECONDS[array_search($s, self::SLOWLOG_SECONDS, true)];
        } elseif ($seconds !== null) {
            throw new InvalidArgumentException(Lang::t('seconds لا يُمرَّر مع off'));
        }

        if (!is_string($domain) || $domain === '' || strlen($domain) > 253) {
            throw new InvalidArgumentException(Lang::t('domain مطلوب كنص'));
        }
        $known = $this->diag()->poolDomains();
        foreach (array_keys($known) as $d) {
            if ($d === $domain) {
                return [$d, $action, $sec];
            }
        }
        throw new InvalidArgumentException(Lang::t('دومين غير معروف أو بلا PHP-FPM: {0}', self::clip($domain)));
    }

    private function diag(): PhpDiagnostics
    {
        return $this->diag ??= new PhpDiagnostics([
            'cache_file'  => $this->installDir . '/data/php_diag.json',
            'opcache_dir' => $this->installDir . '/data',
        ]);
    }

    private function db(): DB
    {
        return $this->db ??= DB::getInstance();
    }

    private function probe(): OpcacheProbe
    {
        return $this->probe ??= new OpcacheProbe();
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner();
    }

    private static function clip(string $s): string
    {
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
