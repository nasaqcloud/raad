<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\EaEssentials;
use Raad\Services\JobRunner;
use Raad\Services\Lang;
use Raad\Services\StackStatus;

/**
 * StackController — installs software components via Bash modules.
 */
class StackController
{
    private CommandRunner $runner;
    private DB $db;

    private const COMPONENT_SCRIPTS = [
        'apache'    => 'install_apache',
        'nginx'     => 'install_nginx',
        'litespeed' => 'install_litespeed',
        'php83'     => 'install_php',
        'php84'     => 'install_php',
        'php85'     => 'install_php',
        'mysql'     => 'install_mysql',
        // مكوّنات لها سكربتات إعداد موجودة أصلاً (تثبيت + ضبط، idempotent)
        'redis'     => 'configure_redis',
        'modsec'    => 'configure_modsecurity',
        'fail2ban'  => 'configure_fail2ban',
    ];

    /** وسائط ثابتة لكل مكوّن — modsec يبدأ بوضع detection الآمن (يسجّل ولا يحجب) */
    private const COMPONENT_ARGS = [
        'php83'  => ['8.3'],
        'php84'  => ['8.4'],
        'php85'  => ['8.5'],
        'modsec' => ['detection'],
    ];

    public function __construct()
    {
        $this->db     = DB::getInstance();
        $this->runner = new CommandRunner($this->db);
    }

    /** GET /api/stack/status — المثبَّت وإصداره. @param array<string, mixed> $request @return array<string, mixed> */
    public function status(array $request): array
    {
        return (new StackStatus())->get();
    }

    /**
     * GET /api/stack/essentials?profile=wordpress|store|custom[&items=a,b] — قراءة فقط
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function essentials(array $request): array
    {
        [$profile, $items] = self::essentialsInput($request['profile'] ?? null, explode(',', (string) ($request['items'] ?? '')));
        $catalog = [];
        foreach (EaEssentials::phpCatalog() as $id => [$level, $why]) {
            $catalog[] = ['id' => $id, 'level' => $level, 'why' => $why];
        }
        return (new EaEssentials())->scan($profile, $items) + ['profiles' => EaEssentials::profiles(), 'catalog' => $catalog];
    }

    /**
     * POST /api/stack/essentials {action: apply|undo[, profile, items]}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function essentialsAction(array $request): array
    {
        $b      = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $action = $b['action'] ?? null;
        if ($action === 'undo') {
            $args  = ['undo'];
            $label = Lang::t('إزالة الإضافات التي ثبّتها رعد');
        } elseif ($action === 'apply') {
            [$profile, $items] = self::essentialsInput($b['profile'] ?? null, $b['items'] ?? []);
            if ($profile === 'custom' && $items === []) {
                throw new \InvalidArgumentException(Lang::t('اختر إضافة واحدة على الأقل'));
            }
            $args  = ['apply', $profile, ...$items];
            $label = Lang::t('تثبيت الإضافات الأساسية: {0}', EaEssentials::profiles()[$profile]['name']);
        } else {
            throw new \InvalidArgumentException('action must be apply or undo');
        }
        if (JobRunner::isAsyncRequest($request)) {
            $job = (new JobRunner($this->runner, $this->db))->startSequence($label, [[
                'script_key' => 'ea_essentials', 'allowed_args' => $args, 'args' => $args, 'label' => $label,
            ]]);
            return ['async' => true, 'success' => true, 'job' => $job];
        }
        return $this->runner->run('ea_essentials', $args, $args);
    }

    /**
     * البروفايل والإضافات من القوائم الثابتة فقط: ما يصل إلى السكربت مفتاح من phpCatalog().
     *
     * @return array{0: string, 1: string[]}
     */
    private static function essentialsInput(mixed $profile, mixed $items): array
    {
        $profile = is_string($profile) && $profile !== '' ? $profile : EaEssentials::DEFAULT_PROFILE;
        $items   = is_array($items) ? array_values(array_filter($items, static fn ($i): bool => $i !== '')) : [];
        $exts    = EaEssentials::extensions($profile, $items);
        return [$profile, $profile === 'custom' ? $exts : []];
    }

    /**
     * POST /api/stack/install
     * Body: {"components": ["apache", "php83", "mysql"]}
     */
    public function install(array $request): array
    {
        $body       = $request['_body'] ?? [];
        $components = $body['components'] ?? [];

        if (empty($components) || !is_array($components)) {
            throw new \InvalidArgumentException("components array is required and must not be empty.");
        }

        $allowed = array_keys(self::COMPONENT_SCRIPTS);
        foreach ($components as $comp) {
            if (!in_array($comp, $allowed, true)) {
                throw new \InvalidArgumentException("Unknown component: {$comp}. Allowed: " . implode(', ', $allowed));
            }
        }

        if (\Raad\Services\JobRunner::isAsyncRequest($request)) {
            $steps = [];
            foreach ($components as $comp) {
                $steps[] = [
                    'script_key'   => self::COMPONENT_SCRIPTS[$comp],
                    'allowed_args' => self::COMPONENT_ARGS[$comp] ?? [],
                    'args'         => self::COMPONENT_ARGS[$comp] ?? [],
                    'label'        => Lang::t('تثبيت / ترقية: {0}', $comp),
                ];
            }
            $jobRunner = new \Raad\Services\JobRunner($this->runner, $this->db);
            $job       = $jobRunner->startSequence(
                label: Lang::t('تثبيت حزمة البرامج ({0})', implode(', ', $components)),
                steps: $steps
            );
            return [
                'async'   => true,
                'success' => true,
                'job'     => $job,
            ];
        }

        $results = [];
        $allSuccess = true;

        foreach ($components as $comp) {
            $scriptKey = self::COMPONENT_SCRIPTS[$comp];
            $args      = self::COMPONENT_ARGS[$comp] ?? [];

            $result = $this->runner->run(
                scriptKey:   $scriptKey,
                allowedArgs: array_merge(...array_values(self::COMPONENT_ARGS)),
                userArgs:    $args
            );

            $results[$comp] = [
                'success'   => $result['success'],
                'exit_code' => $result['exit_code'],
                'output'    => substr($result['output'], 0, 2000), // truncate very long output
            ];

            if (!$result['success']) {
                $allSuccess = false;
            }
        }

        return [
            'success'  => $allSuccess,
            'results'  => $results,
            'output'   => implode("\n", array_column($results, 'output')),
        ];
    }
}
