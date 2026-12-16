<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\ApiException;
use Raad\Services\CommandRunner;
use Raad\Services\DbAudit;
use Raad\Services\DbDiagnostics;
use Raad\Services\DbTuning;
use Raad\Services\JobRunner;
use Raad\Services\Paths;
use Raad\Services\Lang;

/**
 * DbDiagnosticsController — «تشخيص قواعد البيانات» (تبويب قواعد البيانات).
 *
 * GET  /api/db/diagnostics[?refresh=1] → نتيجة DbDiagnostics (قراءة فقط، كاش 30 ثانية)
 * GET  /api/db/suggest                 → القيم الحالية ومصادرها + المقترحة مع السبب + أرقام الخطر
 * POST /api/db/tune {settings:{…}} | {reset:true} [, confirm_risk:true] [, restart:true]
 *      → modules/db_tuner/db_tune.sh عبر run() — بوابة خطر ذاكرة (422 بالأرقام)
 * POST /api/db/slowlog {action: on|off, seconds: 1|2|5|10}
 *      → نفس السكربت بمفاتيح slow_query_log/long_query_time فقط
 * POST /api/db/maintain {action: optimize|convert, database, table} | {action: remove_anonymous|drop_test_db}
 *      → modules/db_tuner/db_maintain.sh (مهمة خلفية مع ?async=1) — فقط على ما ظهر في الفحص الحالي
 *
 * الأمان: كل قيمة تمر عبر DbTuning::validate (قائمة بيضاء + مدى + تطبيع)، والوسائط المُمرَّرة
 * للـ runner هي القيم المطبَّعة نفسها لا نص المستخدم. أي مدخل آخر → 422 قبل الوصول للـ runner.
 */
class DbDiagnosticsController
{
    public const SLOWLOG_ACTIONS = ['on', 'off'];
    public const SLOWLOG_SECONDS = ['1', '2', '5', '10'];
    public const MAINTAIN_ACTIONS = ['optimize', 'convert', 'remove_anonymous', 'drop_test_db'];
    public const MAINTAIN_SCRIPT  = 'db_maintain';

    private ?CommandRunner $runner;
    private ?DbDiagnostics $diag;
    private string $installDir;

    public function __construct(?CommandRunner $runner = null, ?DbDiagnostics $diag = null, ?string $installDir = null)
    {
        $this->runner     = $runner;
        $this->diag       = $diag;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
    }

    /**
     * GET /api/db/diagnostics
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
     * GET /api/db/suggest
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function suggest(array $request): array
    {
        $refresh = in_array($request['refresh'] ?? null, ['1', 'true', 1, true], true);
        $diag    = $this->diag()->get($refresh);
        $this->requireRunning($diag);
        return DbTuning::suggest($diag);
    }

    /**
     * POST /api/db/tune   Body: {"settings": {"key_buffer_size": "16M"}} | {"reset": true}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function tune(array $request): array
    {
        $body    = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $reset   = $this->boolArg($body, 'reset');
        $confirm = $this->boolArg($body, 'confirm_risk');
        $restart = $this->boolArg($body, 'restart');
        if ($reset && array_key_exists('settings', $body)) {
            throw new InvalidArgumentException(Lang::t('reset لا يُرسل مع settings'));
        }
        if (!$reset && !array_key_exists('settings', $body)) {
            throw new InvalidArgumentException(Lang::t('settings أو reset مطلوب'));
        }

        // أرقام الخطر من تشخيص طازج (لا من الكاش)
        $diag = $this->diag()->get(true);
        $this->requireRunning($diag);

        $settings = $reset ? [] : DbTuning::validate($body['settings'] ?? null);
        $risk     = DbTuning::risk($diag, $settings);
        if ($risk['needs_confirm'] && $confirm !== true) {
            throw new ApiException(Lang::t('قيمة خطرة — تحتاج تأكيداً صريحاً: {0}', implode(' ', $risk['messages'])), 422,
                ['needs_confirm' => true, 'risk' => $risk, 'settings' => $settings]);
        }

        $args = $reset ? ['--reset'] : DbTuning::args($settings);
        if ($restart) {
            $args[] = '--restart';
        }
        // القائمة المسموحة = الوسائط نفسها بعد التحقق الصارم (لا نص من المستخدم كما هو)
        $result = $this->runner()->run(DbTuning::SCRIPT, $args, $args);
        $this->diag()->invalidateCache();
        return $result + ['reset' => $reset, 'settings' => $settings, 'restart' => $restart,
                          'split' => DbTuning::split($settings), 'risk' => $risk];
    }

    /**
     * POST /api/db/slowlog   Body: {"action": "on", "seconds": 2}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function slowlog(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        [$action, $seconds] = $this->validateSlowlog($body['action'] ?? null, $body['seconds'] ?? null);

        $settings = $action === 'on'
            ? ['slow_query_log' => 'ON', 'long_query_time' => $seconds]
            : ['slow_query_log' => 'OFF'];
        $settings = DbTuning::validate($settings);
        $args     = DbTuning::args($settings);
        $result   = $this->runner()->run(DbTuning::SCRIPT, $args, $args);
        $this->diag()->invalidateCache();
        return $result + ['action' => $action, 'seconds' => $seconds !== null ? (float) $seconds : null, 'settings' => $settings];
    }

    /**
     * POST /api/db/maintain — إصلاح بضغطة من الفحص الشامل.
     * القاعدة الأمنية: لا يُقبل جدول لم يظهر في الفحص الحالي (تحديث جديد بلا كاش) — فلا يمكن
     * توجيه OPTIMIZE أو ALTER إلى أي جدول آخر حتى لو كان الاسم صالحاً.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function maintain(array $request): array
    {
        $body   = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $action = $body['action'] ?? null;
        if (!is_string($action) || !in_array($action, self::MAINTAIN_ACTIONS, true)) {
            throw new InvalidArgumentException(Lang::t('action يجب أن يكون optimize أو convert أو remove_anonymous أو drop_test_db'));
        }
        $diag = $this->diag()->get(true);
        $this->requireRunning($diag);
        $args = self::maintainArgs($action, $body, is_array($diag['audit'] ?? null) ? $diag['audit'] : []);
        $label = match ($action) {
            'optimize'         => Lang::t('OPTIMIZE للجدول {0}', $args[1] . '.' . $args[2]),
            'convert'          => Lang::t('تحويل {0} إلى InnoDB', $args[1] . '.' . $args[2]),
            'remove_anonymous' => Lang::t('حذف مستخدمي MySQL المجهولين'),
            default            => Lang::t('حذف قاعدة test الفارغة'),
        };

        if (JobRunner::isAsyncRequest($request)) {
            $job = (new JobRunner($this->runner()))->startSequence($label, [[
                'script_key' => self::MAINTAIN_SCRIPT, 'allowed_args' => $args, 'args' => $args, 'label' => $label,
            ]]);
            $this->diag()->invalidateCache();
            return ['async' => true, 'success' => true, 'job' => $job, 'action' => $action];
        }
        $result = $this->runner()->run(self::MAINTAIN_SCRIPT, $args, $args);
        $this->diag()->invalidateCache();
        return $result + ['action' => $action];
    }

    /**
     * يبني وسائط db_maintain.sh من قوائم الفحص (لا من نص المستخدم): الاسم المُرجَع هو نسخة القائمة.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $audit
     * @return string[]
     */
    public static function maintainArgs(string $action, array $body, array $audit): array
    {
        if ($action === 'remove_anonymous') {
            if (($audit['users']['anonymous'] ?? []) === []) {
                throw new ApiException(Lang::t('لا مستخدمين مجهولين في الفحص الحالي'), 409);
            }
            return ['remove_anonymous'];
        }
        if ($action === 'drop_test_db') {
            $t = $audit['test_db'] ?? null;
            if (!is_array($t) || ($t['exists'] ?? false) !== true || (int) ($t['tables'] ?? -1) !== 0) {
                throw new ApiException(Lang::t('قاعدة test غير موجودة أو ليست فارغة'), 409);
            }
            return ['drop_test_db'];
        }
        $db  = $body['database'] ?? null;
        $tbl = $body['table'] ?? null;
        if (!is_string($db) || !is_string($tbl) || preg_match(DbAudit::IDENT_RE, $db) !== 1 || preg_match(DbAudit::IDENT_RE, $tbl) !== 1) {
            throw new InvalidArgumentException(Lang::t('database وtable مطلوبان بأسماء ASCII صالحة'));
        }
        $list = $action === 'optimize' ? ($audit['fragmented'] ?? []) : ($audit['myisam']['tables'] ?? []);
        foreach (is_array($list) ? $list : [] as $t) {
            if (($t['database'] ?? null) === $db && ($t['table'] ?? null) === $tbl) {
                return [$action, (string) $t['database'], (string) $t['table']];
            }
        }
        throw new ApiException($action === 'optimize'
            ? Lang::t('الجدول {0} ليس ضمن الجداول المجزّأة في الفحص الحالي', "{$db}.{$tbl}")
            : Lang::t('الجدول {0} ليس ضمن جداول MyISAM في الفحص الحالي', "{$db}.{$tbl}"), 409);
    }

    /**
     * يعيد القيم من القوائم الثابتة (وليس نص المستخدم نفسه).
     *
     * @return array{0: string, 1: ?string}
     */
    public function validateSlowlog(mixed $action, mixed $seconds): array
    {
        if (!is_string($action) || !in_array($action, self::SLOWLOG_ACTIONS, true)) {
            throw new InvalidArgumentException(Lang::t('action يجب أن يكون on أو off'));
        }
        $action = self::SLOWLOG_ACTIONS[array_search($action, self::SLOWLOG_ACTIONS, true)];
        $sec = null;
        if ($action === 'on') {
            $s = (is_int($seconds) || is_float($seconds)) ? (string) (int) $seconds : $seconds;
            if (!is_string($s) || !in_array($s, self::SLOWLOG_SECONDS, true)) {
                throw new InvalidArgumentException(Lang::t('seconds يجب أن يكون 1 أو 2 أو 5 أو 10'));
            }
            $sec = self::SLOWLOG_SECONDS[array_search($s, self::SLOWLOG_SECONDS, true)];
        } elseif ($seconds !== null) {
            throw new InvalidArgumentException(Lang::t('seconds لا يُمرَّر مع off'));
        }
        return [$action, $sec];
    }

    /** @param array<string, mixed> $body */
    private function boolArg(array $body, string $key): bool
    {
        $v = $body[$key] ?? false;
        if (!is_bool($v)) {
            throw new InvalidArgumentException(Lang::t('{0} يجب أن يكون true أو false', $key));
        }
        return $v;
    }

    /** @param array<string, mixed> $diag */
    private function requireRunning(array $diag): void
    {
        if (($diag['server']['running'] ?? false) !== true) {
            throw new ApiException(Lang::t('MariaDB/MySQL غير متاح — لا يمكن الاقتراح أو الضبط بلا أرقام حيّة'), 503,
                ['connection' => $diag['server']['connection'] ?? null, 'notes' => $diag['notes'] ?? []]);
        }
    }

    private function diag(): DbDiagnostics
    {
        return $this->diag ??= new DbDiagnostics([
            'cache_file'     => $this->installDir . '/data/db_diag.json',
            'php_cache_file' => $this->installDir . '/data/php_diag.json',
        ]);
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner();
    }
}
