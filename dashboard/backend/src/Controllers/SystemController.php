<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\ApiException;
use Raad\Services\Compatibility;
use Raad\Services\DB;
use Raad\Services\JobRunner;
use Raad\Services\CommandRunner;
use Raad\Services\Lang;
use Raad\Services\UpdateCheck;

/**
 * SystemController — server profile, status, and webserver pattern management.
 */
class SystemController
{
    private DB $db;

    public function __construct()
    {
        $this->db = DB::getInstance();
    }

    /**
     * GET /api/system/profile
     * Returns hardware profile + current config snapshot.
     */
    public function profile(array $request): array
    {
        $profile = $this->db->getLatestProfile();
        $version = file_get_contents('/opt/raad/VERSION') ?: '1.0.0';

        $currentPattern = $this->db->getConfig('webserver_pattern') ?? 'unknown';
        $phpProfile     = $this->db->getConfig('php_profile')       ?? 'medium';
        $cacheLevel     = $this->db->getConfig('cache_level')       ?? 'medium';

        return [
            'version'          => trim($version),
            'hardware'         => $profile,
            'webserver_pattern'=> $currentPattern,
            'php_profile'      => $phpProfile,
            'cache_level'      => $cacheLevel,
            'os'               => $this->getOsInfo(),
        ];
    }

    /**
     * GET /api/system/status
     * Returns current status of all key services.
     */
    public function status(array $request): array
    {
        $services = [
            'nginx'    => $this->serviceActive('nginx'),
            'apache'   => $this->serviceActive('httpd'),
            'php83'    => $this->serviceActive('ea-php83-php-fpm'),
            'php84'    => $this->serviceActive('ea-php84-php-fpm'),
            'mysql'    => $this->serviceActive('mysqld') || $this->serviceActive('mariadb'),
            'redis'    => $this->serviceActive('redis') || $this->serviceActive('redis-server') || $this->serviceActive('valkey'),
            'fail2ban' => $this->serviceActive('fail2ban'),
            'modsec'   => $this->modSecActive(),
        ];

        return [
            'services'     => $services,
            // ملخّص للشارة العامة في الواجهة: ويب سيرفر واحد على الأقل + قاعدة البيانات
            'healthy'      => ($services['apache'] || $services['nginx']) && $services['mysql'],
            'uptime'       => $this->getUptime(),
            'load_average' => $this->getLoadAvg(),
        ];
    }

    /**
     * GET /api/webserver/pattern
     */
    public function currentPattern(array $request): array
    {
        $pattern = $this->db->getConfig('webserver_pattern') ?? 'unknown';
        $patternFile = '/opt/raad/data/current_pattern';
        if (is_file($patternFile)) {
            $pattern = trim(file_get_contents($patternFile));
        }
        return ['pattern' => $pattern];
    }

    /**
     * POST /api/webserver/pattern
     * Body: {"pattern": "nginx_apache"}
     */
    public function applyPattern(array $request): array
    {
        $body = $request['_body'] ?? [];
        $pattern = $body['pattern'] ?? '';

        $allowed = ['apache_only', 'nginx_only', 'nginx_apache', 'nginx_litespeed', 'full_hybrid', 'adaptive_mesh'];
        if (!in_array($pattern, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid pattern: {$pattern}");
        }

        // الأنماط التجريبية مرفوضة ما لم يفعّلها المدير صراحة (الواجهة تخفيها أيضًا — هذا الحارس الحقيقي)
        if (in_array($pattern, Compatibility::EXPERIMENTAL_PATTERNS, true) && !$this->experimentalEnabled()) {
            throw new ApiException(Lang::t('النمط {0} تجريبي ومعطّل. فعّل «إظهار الأنماط التجريبية» في صفحة الويب سيرفر أولًا.', $pattern), 403);
        }
        // وكيل آخر يدير 80/443 (Engintron، ea-nginx، LiteSpeed Enterprise) → لا نمط Nginx فوقه
        $blocking = (new Compatibility())->blockingFor($pattern);
        if ($blocking !== []) {
            throw new ApiException(
                Lang::t('لا يمكن تفعيل نمط Nginx: {0}', implode(' · ', array_column($blocking, 'title'))),
                409,
                ['conflicts' => $blocking]
            );
        }

        $scriptMap = [
            'apache_only'     => 'apply_pattern_apache_only',
            'nginx_only'      => 'apply_pattern_nginx_only',
            'nginx_apache'    => 'apply_pattern_nginx_apache',
            'nginx_litespeed' => 'apply_pattern_nginx_litespeed',
            'full_hybrid'     => 'apply_pattern_full_hybrid',
            'adaptive_mesh'   => 'apply_pattern_adaptive_mesh',
        ];

        $runner = new \Raad\Services\CommandRunner($this->db);

        if (\Raad\Services\JobRunner::isAsyncRequest($request)) {
            $jobRunner = new \Raad\Services\JobRunner($runner, $this->db);
            $job = $jobRunner->startSequence(
                label:      Lang::t('تطبيق نمط الويب سيرفر ({0})', $pattern),
                steps:      [[
                    'script_key'   => $scriptMap[$pattern],
                    'allowed_args' => [],
                    'args'         => [],
                    'label'        => Lang::t('تطبيق النمط: {0}', $pattern),
                ]],
                postConfig: ['webserver_pattern' => $pattern]
            );
            return [
                'async'   => true,
                'success' => true,
                'job'     => $job,
            ];
        }

        $result = $runner->run($scriptMap[$pattern], [], []);

        if ($result['success']) {
            $this->db->setConfig('webserver_pattern', $pattern);
        }

        return $result;
    }

    /**
     * GET /api/system/compat — فحص التوافق (قراءة فقط) + حالة مفتاح الأنماط التجريبية.
     */
    public function compat(array $request): array
    {
        return (new Compatibility())->detect() + [
            'experimental_enabled' => $this->experimentalEnabled(),
            'experimental_patterns' => Compatibility::EXPERIMENTAL_PATTERNS,
        ];
    }

    /**
     * POST /api/system/experimental — Body: {"enabled": true}
     */
    public function setExperimental(array $request): array
    {
        $enabled = ($request['_body']['enabled'] ?? null) === true;
        $this->db->setConfig('experimental_patterns', $enabled ? '1' : '0');
        return ['experimental_enabled' => $enabled];
    }

    /**
     * GET /api/system/update[?refresh=1] — هل يوجد إصدار أحدث؟ (لا يثبّت شيئًا)
     */
    public function updateCheck(array $request): array
    {
        $refresh = (string) ($request['refresh'] ?? '') === '1';
        return (new UpdateCheck())->get($refresh);
    }

    /** وسائط self_update.sh لكل إجراء. بلا --force أبدًا: تجاوز الرفض من الطرفية فقط */
    public const UPDATE_ARGS = [
        'update'    => ['update', '--no-db-setup', '--no-ea-setup'],
        'reinstall' => ['reinstall', '--no-db-setup', '--no-ea-setup'],
        'rollback'  => ['rollback'],
    ];

    /**
     * POST /api/system/update {action: update|reinstall|rollback} — مهمة خلفية
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function updateAction(array $request): array
    {
        $action = $request['_body']['action'] ?? null;
        if (!is_string($action) || !isset(self::UPDATE_ARGS[$action])) {
            throw new \InvalidArgumentException('action must be update, reinstall or rollback');
        }
        $info = (new UpdateCheck())->get();
        if ($action === 'rollback' ? !$info['can_rollback'] : $info['dev_build']) {
            throw new \InvalidArgumentException($action === 'rollback'
                ? Lang::t('لا توجد نسخة سابقة محفوظة')
                : Lang::t('هذه نسخة تطوير فيها ما لم يُنشر بعد، وتحديثها من الموقع يمحوه.'));
        }
        $label = match ($action) {
            'update'    => Lang::t('تحديث رعد'),
            'reinstall' => Lang::t('إعادة تثبيت رعد'),
            default     => Lang::t('العودة إلى النسخة السابقة من رعد'),
        };
        $args = self::UPDATE_ARGS[$action];
        $job  = (new JobRunner(new CommandRunner($this->db), $this->db))->startSequence($label, [[
            'script_key' => 'raad_self_update', 'allowed_args' => $args, 'args' => $args, 'label' => $label,
        ]]);
        return ['async' => true, 'success' => true, 'job' => $job];
    }

    private function experimentalEnabled(): bool
    {
        return $this->db->getConfig('experimental_patterns') === '1';
    }

    /**
     * GET /api/webserver/http3
     * AUDIT §5.2: HTTP/3 (QUIC) كخيار متقدم فوق أي نمط Nginx حالي.
     */
    public function getHttp3(array $request): array
    {
        return ['enabled' => $this->db->getConfig('http3_enabled') === '1'];
    }

    /**
     * POST /api/webserver/http3
     * Body: {"enabled": true}
     */
    public function setHttp3(array $request): array
    {
        $body    = $request['_body'] ?? [];
        $enabled = !empty($body['enabled']);
        $mode    = $enabled ? 'on' : 'off';

        $runner = new \Raad\Services\CommandRunner($this->db);
        $result = $runner->run(
            scriptKey:   'enable_http3',
            allowedArgs: ['on', 'off'],
            userArgs:    [$mode]
        );

        if ($result['success']) {
            $this->db->setConfig('http3_enabled', $enabled ? '1' : '0');
        }

        return $result;
    }

    // ── Private Helpers ─────────────────────────────────────────────────────

    private function serviceActive(string $name): bool
    {
        $output   = [];
        $exitCode = 0;
        exec("systemctl is-active " . escapeshellarg($name) . " 2>/dev/null", $output, $exitCode);
        return $exitCode === 0;
    }

    private function modSecActive(): bool
    {
        $output   = [];
        exec("grep -rl 'SecRuleEngine On' /etc/apache2/ /etc/nginx/ 2>/dev/null | head -1", $output);
        return !empty($output);
    }

    private function getUptime(): string
    {
        if (!is_file('/proc/uptime')) {
            return 'unknown';
        }
        $seconds = (int) explode(' ', file_get_contents('/proc/uptime'))[0];
        $days    = intdiv($seconds, 86400);
        $hours   = intdiv($seconds % 86400, 3600);
        $mins    = intdiv($seconds % 3600, 60);
        return "{$days}d {$hours}h {$mins}m";
    }

    private function getLoadAvg(): array
    {
        if (function_exists('sys_getloadavg')) {
            $load = sys_getloadavg();
            return ['1m' => round($load[0], 2), '5m' => round($load[1], 2), '15m' => round($load[2], 2)];
        }
        return ['1m' => 0, '5m' => 0, '15m' => 0];
    }

    private function getOsInfo(): array
    {
        $info = ['name' => 'unknown', 'version' => ''];
        if (is_file('/etc/os-release')) {
            foreach (file('/etc/os-release') as $line) {
                $line = trim($line);
                if (str_starts_with($line, 'PRETTY_NAME=')) {
                    $info['name'] = trim(substr($line, 12), '"');
                }
                if (str_starts_with($line, 'VERSION_ID=')) {
                    $info['version'] = trim(substr($line, 11), '"');
                }
            }
        }
        return $info;
    }
}
