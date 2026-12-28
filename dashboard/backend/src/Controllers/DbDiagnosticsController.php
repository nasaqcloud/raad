<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\ApiException;
use Raad\Services\CommandRunner;
use Raad\Services\DbAudit;
use Raad\Services\DbDiagnostics;
use Raad\Services\DbFirstSetup;
use Raad\Services\DbQuerySample;
use Raad\Services\DbTuning;
use Raad\Services\DbWatch;
use Raad\Services\DbWpRules;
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
 *      | {action: drop_index|clean_transients|clean_oembed|autoload_off|autoload_on, database, table[, index|option]}
 *      | {action: cron_real|cron_undo, domain} | {action: sample, seconds: 10|20|60}
 *      → modules/db_tuner/db_maintain.sh أو db_sample.sh أو wp_cron.sh (مهمة خلفية مع ?async=1) — فقط على ما ظهر في الفحص الحالي
 * GET  /api/db/watch                   → المتابعة التلقائية: الوضع والتنبيهات وآخر تغيير
 * POST /api/db/watch {mode: off|alert|safe} | {undo: true} → modules/db_tuner/db_watch.sh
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
    /** إجراءات بسكربت آخر: [مفتاح السكربت، أول وسيط أو null] */
    private const OTHER_SCRIPTS = ['cron_real' => ['wp_cron', 'real'], 'cron_undo' => ['wp_cron', 'undo'], 'sample' => ['db_sample', null]];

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
        return DbTuning::suggest($diag) + ['first_setup' => DbFirstSetup::plan($diag, $this->diag()->canRotateLogs())];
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
                          'split' => DbTuning::split($settings, is_array($diag['server'] ?? null) ? $diag['server'] : []), 'risk' => $risk];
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
        $extra  = is_string($action) && isset(DbWpRules::ACTION_FIELDS[$action]);
        if (!is_string($action) || (!$extra && $action !== 'sample' && !in_array($action, self::MAINTAIN_ACTIONS, true))) {
            throw new InvalidArgumentException(Lang::t('إجراء غير معروف'));
        }
        if ($action === 'sample') {
            $sec = is_int($body['seconds'] ?? null) ? (string) $body['seconds'] : ($body['seconds'] ?? null);
            if (!in_array($sec, DbQuerySample::SECONDS, true)) {
                throw new InvalidArgumentException(Lang::t('seconds يجب أن يكون 10 أو 20 أو 60'));
            }
            $args = [$sec];
        } else {
            $diag = $this->diag()->get(true);
            $this->requireRunning($diag);
            $args = $extra ? self::itemArgs($action, $body, is_array($diag['recommendations'] ?? null) ? $diag['recommendations'] : [])
                : self::maintainArgs($action, $body, is_array($diag['audit'] ?? null) ? $diag['audit'] : []);
        }
        $script = self::OTHER_SCRIPTS[$action][0] ?? self::MAINTAIN_SCRIPT;
        $label = match ($action) {
            'optimize'         => Lang::t('OPTIMIZE للجدول {0}', $args[1] . '.' . $args[2]),
            'convert'          => Lang::t('تحويل {0} إلى InnoDB', $args[1] . '.' . $args[2]),
            'remove_anonymous' => Lang::t('حذف مستخدمي MySQL المجهولين'),
            'drop_index'       => Lang::t('حذف الفهرس {0}', implode('.', array_slice($args, 1))),
            'clean_transients' => Lang::t('حذف القيم المؤقتة المنتهية من {0}', $args[1]),
            'clean_oembed'     => Lang::t('حذف صفوف oembed_cache من {0}', $args[1]),
            'autoload_off'     => Lang::t('إيقاف التحميل التلقائي للخيار {0}', $args[3]),
            'autoload_on'      => Lang::t('إعادة التحميل التلقائي للخيار {0}', $args[3]),
            'cron_real'        => Lang::t('تشغيل cron حقيقي لموقع {0}', $args[1]),
            'cron_undo'        => Lang::t('إعادة wp-cron المعتاد لموقع {0}', $args[1]),
            'sample'           => Lang::t('عيّنة استعلامات ({0} ث)', $args[0]),
            default            => Lang::t('حذف قاعدة test الفارغة'),
        };

        if (JobRunner::isAsyncRequest($request)) {
            $job = (new JobRunner($this->runner()))->startSequence($label, [[
                'script_key' => $script, 'allowed_args' => $args, 'args' => $args, 'label' => $label,
            ]]);
            $this->diag()->invalidateCache();
            return ['async' => true, 'success' => true, 'job' => $job, 'action' => $action];
        }
        $result = $this->runner()->run($script, $args, $args);
        $this->diag()->invalidateCache();
        return $result + ['action' => $action];
    }

    /**
     * GET /api/db/watch — يقرأ ملف الحالة وحده، فيعمل ولو كانت قاعدة البيانات متوقفة.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function watch(array $request): array
    {
        return DbWatch::present(DbWatch::load($this->installDir . '/data'), time());
    }

    /**
     * POST /api/db/watch   Body: {"mode": "off|alert|safe"} | {"undo": true}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function setWatch(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $undo = $this->boolArg($body, 'undo');
        if ($undo === array_key_exists('mode', $body)) {
            throw new InvalidArgumentException(Lang::t('mode أو undo مطلوب'));
        }
        $i = $undo ? false : array_search($body['mode'], DbWatch::MODES, true);
        if (!$undo && $i === false) {
            throw new InvalidArgumentException(Lang::t('mode يجب أن يكون off أو alert أو safe'));
        }
        $arg    = $undo ? 'undo' : DbWatch::MODES[$i];
        $result = $this->runner()->run('db_watch', [...DbWatch::MODES, 'undo'], [$arg]);
        if ($undo) {
            $this->diag()->invalidateCache();
        }
        return $result + ['watch' => $this->watch([])];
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
     * وسائط إجراء اختياري من سطر توصية: لا يُقبل إلا ما يطابق عنصراً ظهر في الفحص الجديد حرفياً،
     * والوسائط المُرجَعة هي نسخة الفحص لا نص المستخدم.
     *
     * @param array<string, mixed> $body
     * @param array<int, array<string, mixed>> $recs
     * @return string[]
     */
    public static function itemArgs(string $action, array $body, array $recs): array
    {
        $fields = DbWpRules::ACTION_FIELDS[$action];
        foreach ($fields as $f) {
            if (!is_string($body[$f] ?? null) || $body[$f] === '') {
                throw new InvalidArgumentException(Lang::t('{0} مطلوب', $f));
            }
        }
        foreach ($recs as $r) {
            foreach (is_array($r['items'] ?? null) ? $r['items'] : [] as $i) {
                $a = is_array($i['action'] ?? null) ? $i['action'] : [];
                if (($a['action'] ?? null) !== $action) {
                    continue;
                }
                $vals = array_map(static fn (string $f): string => (string) ($a[$f] ?? ''), $fields);
                if ($vals === array_map(static fn (string $f): string => $body[$f], $fields)) {
                    return array_merge([self::OTHER_SCRIPTS[$action][1] ?? $action], $vals);
                }
            }
        }
        throw new ApiException(Lang::t('هذا العنصر لم يعد في الفحص الحالي — حدّث الصفحة'), 409);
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
