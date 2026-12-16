<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\JobRunner;
use Raad\Services\Lang;
use Raad\Services\OptimizePlan;
use Raad\Services\Paths;

/**
 * OptimizeController — معالج «حسّن كل شيء».
 *   GET  /api/optimize/plan[?refresh=1]  فحص (قراءة فقط) → خطة تُحفظ 15 دقيقة
 *   POST /api/optimize/step {id, async}  تنفيذ خطوة واحدة من الخطة المحفوظة كمهمة مستقلة
 * الواجهة تنفّذ الخطوات المختارة واحدة بعد أخرى: لكل خطوة سجلها الحي وصفّها في سجل
 * التغييرات، وفشل خطوة لا يُلغي ما نجح قبلها ولا يمنع ما بعدها.
 */
class OptimizeController
{
    private ?DB $db;
    private ?CommandRunner $runner;
    private OptimizePlan $plans;
    private string $installDir;

    public function __construct(?DB $db = null, ?CommandRunner $runner = null, ?OptimizePlan $plans = null, ?string $installDir = null)
    {
        $this->db         = $db;
        $this->runner     = $runner;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
        $this->plans      = $plans ?? new OptimizePlan($this->installDir . '/data/optimize_plan.json');
    }

    private function db(): DB
    {
        return $this->db ??= DB::getInstance();
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner($this->db());
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function plan(array $request): array
    {
        $refresh = in_array($request['refresh'] ?? null, ['1', 'true', 1, true], true);
        if (!$refresh && ($cached = $this->plans->load()) !== null) {
            return self::strip($cached) + ['cached' => true];
        }
        $plan = OptimizePlan::build(OptimizePlan::collect($this->db(), $this->installDir));
        $this->plans->save($plan);
        return self::strip($plan) + ['cached' => false];
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function step(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $step = $this->plans->claim($body['id'] ?? null);
        $jobSteps = OptimizePlan::jobSteps($step);
        $post     = is_array($step['post_config'] ?? null) ? $step['post_config'] : [];

        if (JobRunner::isAsyncRequest($request)) {
            $job = (new JobRunner($this->runner(), $this->db()))->startSequence((string) $step['title'], $jobSteps, $post);
            return ['async' => true, 'success' => true, 'job' => $job, 'step' => $step['id']];
        }
        $out = [];
        $ok  = true;
        foreach ($jobSteps as $s) {
            $r     = $this->runner()->run($s['script_key'], $s['allowed_args'], $s['args']);
            $out[] = $r['output'] ?? '';
            if (!($r['success'] ?? false)) {
                $ok = false;
                break;
            }
        }
        if ($ok) {
            foreach ($post as $k => $v) {
                $this->db()->setConfig((string) $k, (string) $v);
            }
        }
        return ['success' => $ok, 'output' => implode("\n", $out), 'step' => $step['id'],
                'message' => $ok ? Lang::t('اكتمل') : Lang::t('فشلت الخطوة')];
    }

    /**
     * ما يُرسل للمتصفح: بلا مصفوفة calls الداخلية (الأوامر تظهر نصاً في commands للشفافية).
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public static function strip(array $plan): array
    {
        $plan['steps'] = array_map(static function (array $s): array {
            unset($s['calls'], $s['post_config']);
            return $s;
        }, $plan['steps'] ?? []);
        return $plan;
    }
}
