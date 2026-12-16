<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\Lang;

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
        'modsec' => ['detection'],
    ];

    public function __construct()
    {
        $this->db     = DB::getInstance();
        $this->runner = new CommandRunner($this->db);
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
