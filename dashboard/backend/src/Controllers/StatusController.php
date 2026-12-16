<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\Services\CommandRunner;
use Raad\Services\Paths;
use Raad\Services\Lang;

/**
 * StatusController — صفحة «الحالة والعمليات» (مثل صفحة Engintron في WHM).
 *
 * GET  /api/status/overview  → {system, services, raad}  (تُستدعى كل 15 ثانية — يجب أن تبقى سريعة)
 * POST /api/status/service   → {service, action}  → modules/monitoring_agent/service_ctl.sh (يُسجَّل في change_log)
 * POST /api/status/tool      → {tool}             → modules/monitoring_agent/server_tools.sh (قراءة فقط، بلا change_log)
 *
 * الأمان: كل خدمة/عملية/أداة تُطابق قوائم ثابتة هنا، والقيم المُمرَّرة للسكربت تُؤخذ من
 * هذه القوائم (وليس من مدخلات المستخدم). أسماء وحدات systemd ثابتة أو مشتقة من أسماء
 * مجلدات /opt/cpanel/ea-phpNN بعد مطابقة صارمة، وتُمرَّر عبر escapeshellarg.
 */
class StatusController
{
    public const SERVICE_SCRIPT = 'service_ctl';
    public const TOOLS_SCRIPT   = 'server_tools';

    /** الخدمة → العمليات المسموحة (يطابق case في service_ctl.sh حرفياً) */
    public const SERVICE_ACTIONS = [
        'nginx'     => ['reload', 'restart', 'force-restart'],
        'httpd'     => ['restart'],
        'php-fpm'   => ['restart'],
        'mysql'     => ['restart'],
        'redis'     => ['restart'],
        'memcached' => ['restart'],
        'exim'      => ['restart'],
        'dovecot'   => ['restart'],
        'named'     => ['restart'],
        'cpanel'    => ['restart'],
        'lfd'       => ['restart'],
        'fail2ban'  => ['restart'],
        'crond'     => ['restart'],
        'web'       => ['restart'],
        'all'       => ['restart'],
    ];

    /** أدوات التشخيص (قراءة فقط) → العنوان المعروض */
    public const TOOLS = [
        'system_info'     => 'معلومات النظام',
        'nginx_test'      => 'فحص إعداد Nginx (nginx -t)',
        'apache_test'     => 'فحص إعداد Apache (httpd -t)',
        'nginx_errorlog'  => 'سجل أخطاء Nginx',
        'nginx_accesslog' => 'سجل وصول Nginx',
        'nginx_status'    => 'حالة Nginx (stub_status)',
        'connections'     => 'الاتصالات على 80/443 لكل IP',
        'top_processes'   => 'أعلى العمليات استهلاكاً',
        'top_php'         => 'عمليات PHP لكل مستخدم',
        'php_raw'         => 'عينات PHP الخام (للمعايرة)',
        'disk'            => 'المساحة والكاش',
    ];

    /**
     * تعريف الخدمات المعروضة: المرشّحات بالترتيب (أول وحدة loaded تُعتمد) والملفات التنفيذية لقراءة الإصدار.
     * php-fpm يُكتشف ديناميكياً من /opt/cpanel/ea-php*.
     */
    private const SERVICES = [
        'nginx'     => ['label' => 'Nginx — الواجهة الأمامية والكاش', 'units' => ['nginx'],
                        'bin' => ['/usr/sbin/nginx'], 'ver' => ['-v'], 're' => '~nginx/([\d.]+)~'],
        'httpd'     => ['label' => 'Apache — خادم الويب', 'units' => ['httpd'],
                        'bin' => ['/usr/sbin/httpd'], 'ver' => ['-v'], 're' => '~Apache/([\d.]+)~'],
        'php-fpm'   => ['label' => 'PHP-FPM — معالجات PHP', 'units' => []],
        'mysql'     => ['label' => 'قاعدة البيانات MySQL / MariaDB', 'units' => ['mysqld', 'mariadb', 'mysql'],
                        'bin' => ['/usr/sbin/mysqld', '/usr/sbin/mariadbd'], 'ver' => ['--version'],
                        're' => '~Ver\s+([\d.]+(?:-MariaDB)?)~'],
        'redis'     => ['label' => 'Redis / Valkey — كاش الكائنات', 'units' => ['redis', 'redis-server', 'valkey'],
                        'bin' => ['/usr/bin/redis-server', '/usr/bin/valkey-server'], 'ver' => ['--version'], 're' => '~v=([\d.]+)~'],
        'memcached' => ['label' => 'Memcached', 'units' => ['memcached'],
                        'bin' => ['/usr/bin/memcached'], 'ver' => ['-V'], 're' => '~memcached\s+([\d.]+)~'],
        'exim'      => ['label' => 'Exim — البريد الصادر', 'units' => ['exim'],
                        'bin' => ['/usr/sbin/exim'], 'ver' => ['-bV'], 're' => '~Exim version\s+([\d.]+)~'],
        'dovecot'   => ['label' => 'Dovecot — IMAP/POP3', 'units' => ['dovecot'],
                        'bin' => ['/usr/sbin/dovecot'], 'ver' => ['--version'], 're' => '~^([\d.]+)~'],
        'named'     => ['label' => 'DNS (BIND / PowerDNS)', 'units' => ['named', 'pdns'],
                        'bin' => ['/usr/sbin/named'], 'ver' => ['-v'], 're' => '~BIND\s+([\d.]+)~'],
        'cpanel'    => ['label' => 'cPanel (cpsrvd)', 'units' => ['cpanel']],
        'lfd'       => ['label' => 'LFD — جدار CSF', 'units' => ['lfd']],
        'fail2ban'  => ['label' => 'Fail2ban', 'units' => ['fail2ban'],
                        'bin' => ['/usr/bin/fail2ban-client'], 'ver' => ['--version'], 're' => '~v?([\d.]+)~'],
        'crond'     => ['label' => 'Cron — المهام المجدولة', 'units' => ['crond']],
    ];

    /** مدة صلاحية كاش الإصدارات (ثوانٍ) */
    private const VERSIONS_TTL = 60;

    private ?CommandRunner $runner;
    private string $installDir;

    /**
     * @param CommandRunner|null $runner     للاختبارات: runner وهمي. الافتراضي يُنشأ عند أول حاجة
     * @param string|null        $installDir للاختبارات: الافتراضي Paths::installDir()
     */
    public function __construct(?CommandRunner $runner = null, ?string $installDir = null)
    {
        $this->runner     = $runner;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
    }

    // ── Endpoints ───────────────────────────────────────────────────────────

    /**
     * GET /api/status/overview
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function overview(array $request): array
    {
        return [
            'system'       => $this->systemInfo(),
            'services'     => $this->services(),
            'raad'         => [
                'version' => $this->raadVersion(),
                'pattern' => $this->currentPattern(),
            ],
            'generated_at' => date('c'),
        ];
    }

    /**
     * POST /api/status/service   Body: {"service": "nginx", "action": "reload"}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function service(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        [$service, $action] = self::validateServiceAction($body['service'] ?? null, $body['action'] ?? null);

        $result = $this->runner()->run(self::SERVICE_SCRIPT, self::serviceAllowedArgs(), [$service, $action]);
        return $result + ['service' => $service, 'action' => $action];
    }

    /**
     * POST /api/status/tool   Body: {"tool": "nginx_test"}
     *
     * لا نعيد مفتاح success: فشل الأداة (مثل nginx -t) نتيجة تشخيص مشروعة تُعرض كاملة
     * وليست خطأ API — الحقل ok يحمل النتيجة.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function tool(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $tool = self::validateTool($body['tool'] ?? null);

        $result = $this->runner()->runReadOnly(self::TOOLS_SCRIPT, array_keys(self::TOOLS), [$tool]);

        return [
            'tool'        => $tool,
            'title'       => Lang::t(self::TOOLS[$tool]),
            'ok'          => $result['ok'],
            'exit_code'   => $result['exit_code'],
            'output'      => $result['output'],
            'duration_ms' => $result['duration_ms'],
            'truncated'   => $result['truncated'],
            'ran_at'      => date('c'),
        ];
    }

    // ── Validation ──────────────────────────────────────────────────────────

    /**
     * يعيد القيم من القوائم الثابتة (وليس نص المستخدم نفسه).
     *
     * @return array{0: string, 1: string}
     */
    public static function validateServiceAction(mixed $service, mixed $action): array
    {
        if (!is_string($service) || !is_string($action)) {
            throw new InvalidArgumentException(Lang::t('service و action مطلوبان كنصوص'));
        }
        foreach (self::SERVICE_ACTIONS as $svc => $actions) {
            if ($svc !== $service) {
                continue;
            }
            foreach ($actions as $act) {
                if ($act === $action) {
                    return [$svc, $act];
                }
            }
            throw new InvalidArgumentException(Lang::t('عملية غير مسموحة لهذه الخدمة: {0}', self::clip($action)));
        }
        throw new InvalidArgumentException(Lang::t('خدمة غير معروفة: {0}', self::clip($service)));
    }

    public static function validateTool(mixed $tool): string
    {
        if (!is_string($tool)) {
            throw new InvalidArgumentException(Lang::t('tool مطلوب كنص'));
        }
        foreach (array_keys(self::TOOLS) as $known) {
            if ($known === $tool) {
                return $known;
            }
        }
        throw new InvalidArgumentException(Lang::t('أداة غير معروفة: {0}', self::clip($tool)));
    }

    /**
     * كل القيم المسموح تمريرها لـ service_ctl.sh (خدمات + عمليات).
     *
     * @return string[]
     */
    public static function serviceAllowedArgs(): array
    {
        $args = array_keys(self::SERVICE_ACTIONS);
        foreach (self::SERVICE_ACTIONS as $actions) {
            $args = array_merge($args, $actions);
        }
        return array_values(array_unique($args));
    }

    // ── System (من /proc مباشرة — بلا shell) ─────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function systemInfo(): array
    {
        $mem  = self::readMeminfo();
        $load = self::readLoad();

        $totalMb = intdiv($mem['MemTotal'] ?? 0, 1024);
        $availMb = intdiv($mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0), 1024);
        $swapTot = intdiv($mem['SwapTotal'] ?? 0, 1024);
        $swapUse = $swapTot - intdiv($mem['SwapFree'] ?? 0, 1024);

        // disk_free_space = المتاح لغير root (f_bavail)، فالمستخدَم هنا يشمل الكتل المحجوزة لـ root —
        // أي النسبة التي تهمّ المواقع فعلاً (قد تزيد قليلاً عن Use% في df)
        $diskTotal = @disk_total_space('/');
        $diskFree  = @disk_free_space('/');
        $gb        = 1024 ** 3;
        $disk      = null;
        if (is_float($diskTotal) && is_float($diskFree) && $diskTotal > 0) {
            $used = $diskTotal - $diskFree;
            $disk = [
                'mount'    => '/',
                'total_gb' => round($diskTotal / $gb, 1),
                'used_gb'  => round($used / $gb, 1),
                'pct'      => round($used / $diskTotal * 100, 1),
            ];
        }

        return [
            'hostname'       => (string) (gethostname() ?: php_uname('n')),
            'os'             => self::osName(),
            'kernel'         => php_uname('r'),
            'cpanel_version' => self::firstLine('/usr/local/cpanel/version'),
            'uptime_seconds' => self::uptimeSeconds(),
            'load'           => $load,
            'cpus'           => self::cpuCount(),
            'mem'            => [
                'total_mb'     => $totalMb,
                'used_mb'      => max(0, $totalMb - $availMb),
                'available_mb' => $availMb,
            ],
            'swap'           => [
                'total_mb' => $swapTot,
                'used_mb'  => max(0, $swapUse),
            ],
            'disk'           => $disk,
        ];
    }

    /** @return array<string, int> kB */
    private static function readMeminfo(): array
    {
        $out = [];
        $raw = @file_get_contents('/proc/meminfo');
        if (!is_string($raw)) {
            return $out;
        }
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $out[$m[1]] = (int) $m[2];
            }
        }
        return $out;
    }

    /** @return float[] [1, 5, 15] */
    private static function readLoad(): array
    {
        $raw = @file_get_contents('/proc/loadavg');
        if (is_string($raw)) {
            $p = preg_split('/\s+/', trim($raw));
            if (is_array($p) && count($p) >= 3) {
                return [(float) $p[0], (float) $p[1], (float) $p[2]];
            }
        }
        $l = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        return is_array($l) ? [round($l[0], 2), round($l[1], 2), round($l[2], 2)] : [0.0, 0.0, 0.0];
    }

    private static function uptimeSeconds(): int
    {
        $raw = @file_get_contents('/proc/uptime');
        return is_string($raw) ? (int) (float) explode(' ', trim($raw))[0] : 0;
    }

    private static function cpuCount(): int
    {
        $raw = @file_get_contents('/proc/cpuinfo');
        $n   = is_string($raw) ? preg_match_all('/^processor\s*:/m', $raw) : 0;
        return max(1, (int) $n);
    }

    private static function osName(): string
    {
        foreach (['/etc/cloudlinux-release', '/etc/almalinux-release', '/etc/redhat-release'] as $f) {
            $line = self::firstLine($f);
            if ($line !== null) {
                return $line;
            }
        }
        $raw = @file_get_contents('/etc/os-release');
        if (is_string($raw) && preg_match('/^PRETTY_NAME=(.*)$/m', $raw, $m)) {
            return trim($m[1], "\"' ");
        }
        return 'unknown';
    }

    private static function firstLine(string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $raw  = (string) @file_get_contents($file, false, null, 0, 4096);
        $line = trim(strtok($raw, "\n") ?: '');
        return $line !== '' ? $line : null;
    }

    // ── Services ────────────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    public function services(): array
    {
        $phpUnits = $this->phpFpmUnits();

        // استدعاء systemctl show واحد لكل الوحدات المرشّحة (محدود بمهلة)
        $candidates = [];
        foreach (self::SERVICES as $def) {
            foreach ($def['units'] as $u) {
                $candidates[] = $u;
            }
        }
        $candidates = array_merge($candidates, array_keys($phpUnits));
        $states     = $this->unitStates(array_values(array_unique($candidates)));
        $versions   = $this->versions($states, $phpUnits);

        $out = [];
        foreach (self::SERVICES as $id => $def) {
            if ($id === 'php-fpm') {
                $out[] = $this->phpFpmService(Lang::t($def['label']), $phpUnits, $states);
                continue;
            }

            $unit = null;
            foreach ($def['units'] as $u) {
                if (($states[$u]['LoadState'] ?? '') === 'loaded') {
                    $unit = $u;
                    break;
                }
            }
            $st        = $unit !== null ? $states[$unit] : [];
            $installed = $unit !== null;
            $active    = ($st['ActiveState'] ?? '') === 'active';
            $label     = Lang::t($def['label']);
            if ($id === 'named' && $unit === 'pdns') {
                $label = 'DNS (PowerDNS)';
            }

            $out[] = [
                'id'        => $id,
                'label'     => $label,
                'unit'      => $unit ?? $def['units'][0],
                'installed' => $installed,
                'active'    => $installed && $active,
                'state'     => $installed ? self::stateText($st) : 'not-installed',
                'since'     => $installed && $active ? $this->sinceIso($st) : null,
                'version'   => $installed ? ($versions[$id] ?? null) : null,
                'actions'   => $installed ? self::SERVICE_ACTIONS[$id] : [],
            ];
        }
        return $out;
    }

    /**
     * صف واحد لكل إصدارات PHP-FPM (إعادة التشغيل عبر restartsrv_apache_php_fpm تشملها كلها)،
     * مع تفصيل كل وحدة في units.
     *
     * @param array<string, string> $phpUnits unit → version
     * @param array<string, array<string, string>> $states
     * @return array<string, mixed>
     */
    private function phpFpmService(string $label, array $phpUnits, array $states): array
    {
        $units = [];
        foreach ($phpUnits as $unit => $ver) {
            $st = $states[$unit] ?? [];
            if (($st['LoadState'] ?? '') !== 'loaded') {
                continue;
            }
            $active  = ($st['ActiveState'] ?? '') === 'active';
            $units[] = [
                'unit'    => $unit,
                'version' => $ver,
                'active'  => $active,
                'state'   => self::stateText($st),
                'since'   => $active ? $this->sinceIso($st) : null,
            ];
        }

        $installed = $units !== [];
        $activeN   = count(array_filter($units, static fn (array $u): bool => $u['active']));
        $since     = null;
        foreach ($units as $u) {
            if ($u['since'] !== null && ($since === null || $u['since'] < $since)) {
                $since = $u['since'];
            }
        }

        return [
            'id'        => 'php-fpm',
            'label'     => $label,
            'unit'      => $installed ? implode(', ', array_column($units, 'unit')) : 'ea-php*-php-fpm',
            'installed' => $installed,
            'active'    => $installed && $activeN > 0,
            'state'     => !$installed ? 'not-installed'
                : ($activeN === count($units) ? 'active' : ($activeN === 0 ? 'inactive' : 'partial')),
            'since'     => $since,
            'version'   => $installed ? implode(', ', array_column($units, 'version')) : null,
            'actions'   => $installed ? self::SERVICE_ACTIONS['php-fpm'] : [],
            'units'     => $units,
        ];
    }

    /**
     * ea-php83 → ['ea-php83-php-fpm' => '8.3'] — من أسماء المجلدات بعد مطابقة صارمة فقط.
     * قابل للتجاوز في الاختبارات (عبر dirs).
     *
     * @return array<string, string>
     */
    protected function phpFpmUnits(): array
    {
        return self::phpUnitsFromDirs(glob('/opt/cpanel/ea-php*', GLOB_ONLYDIR) ?: []);
    }

    /**
     * @param string[] $dirs
     * @return array<string, string>
     */
    public static function phpUnitsFromDirs(array $dirs): array
    {
        $out = [];
        foreach ($dirs as $dir) {
            if (preg_match('/^ea-php(\d)(\d{1,2})$/', basename($dir), $m)) {
                $out["ea-php{$m[1]}{$m[2]}-php-fpm"] = "{$m[1]}.{$m[2]}";
            }
        }
        ksort($out, SORT_NATURAL);
        return $out;
    }

    /**
     * systemctl show لكل الوحدات في استدعاء واحد (الكتل بنفس ترتيب الوحدات، يفصلها سطر فارغ).
     * قابل للتجاوز في الاختبارات.
     *
     * @param string[] $units أسماء ثابتة/مُتحقَّق منها فقط
     * @return array<string, array<string, string>>
     */
    protected function unitStates(array $units): array
    {
        $units = array_values(array_filter($units, static fn (string $u): bool => (bool) preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $u)));
        if ($units === [] || !function_exists('exec')) {
            return [];
        }

        $cmd = 'timeout 3 systemctl show --no-pager'
            . ' -p Id,LoadState,ActiveState,SubState,ActiveEnterTimestamp,ActiveEnterTimestampMonotonic';
        foreach ($units as $u) {
            $cmd .= ' ' . escapeshellarg($u . '.service');
        }
        $lines = [];
        $code  = 1;
        exec($cmd . ' 2>/dev/null', $lines, $code);

        return self::parseShow($units, $lines);
    }

    /**
     * @param string[] $units
     * @param string[] $lines
     * @return array<string, array<string, string>>
     */
    public static function parseShow(array $units, array $lines): array
    {
        $blocks = [[]];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                if ($blocks[count($blocks) - 1] !== []) {
                    $blocks[] = [];
                }
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq !== false) {
                $blocks[count($blocks) - 1][substr($line, 0, $eq)] = substr($line, $eq + 1);
            }
        }
        if ($blocks[count($blocks) - 1] === []) {
            array_pop($blocks);
        }

        // ترتيب الكتل = ترتيب الوحدات؛ إن اختلف العدد (خرج غير متوقع) لا نخمّن
        if (count($blocks) !== count($units)) {
            return [];
        }
        $out = [];
        foreach ($units as $i => $u) {
            $out[$u] = $blocks[$i];
        }
        return $out;
    }

    /** @param array<string, string> $st */
    private static function stateText(array $st): string
    {
        $a = $st['ActiveState'] ?? 'unknown';
        $s = $st['SubState'] ?? '';
        return ($s !== '' && $s !== $a) ? "{$a} ({$s})" : $a;
    }

    /**
     * وقت دخول الحالة active بصيغة ISO. نفضّل الطابع الزمني النصي، ثم monotonic + وقت الإقلاع.
     *
     * @param array<string, string> $st
     */
    private function sinceIso(array $st): ?string
    {
        $txt = trim($st['ActiveEnterTimestamp'] ?? '');
        if ($txt !== '' && $txt !== 'n/a') {
            $ts = strtotime($txt);
            if ($ts !== false && $ts > 0) {
                return date('c', $ts);
            }
        }
        $mono = (int) ($st['ActiveEnterTimestampMonotonic'] ?? 0);
        $boot = self::bootTime();
        if ($mono > 0 && $boot > 0) {
            return date('c', $boot + intdiv($mono, 1000000));
        }
        return null;
    }

    private static function bootTime(): int
    {
        $raw = @file_get_contents('/proc/stat');
        return (is_string($raw) && preg_match('/^btime\s+(\d+)/m', $raw, $m)) ? (int) $m[1] : 0;
    }

    // ── الإصدارات (مخزّنة مؤقتاً 60 ثانية في data/status_versions.json) ─────────

    /**
     * @param array<string, array<string, string>> $states
     * @param array<string, string> $phpUnits
     * @return array<string, string>
     */
    private function versions(array $states, array $phpUnits): array
    {
        $installed = [];
        foreach (self::SERVICES as $id => $def) {
            foreach ($def['units'] as $u) {
                if (($states[$u]['LoadState'] ?? '') === 'loaded') {
                    $installed[] = $id;
                    break;
                }
            }
        }
        sort($installed);
        $key = implode(',', $installed);

        $file   = $this->installDir . '/data/status_versions.json';
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['key'] ?? null) === $key
            && is_int($cached['at'] ?? null) && time() - $cached['at'] < self::VERSIONS_TTL
            && is_array($cached['versions'] ?? null)) {
            return array_filter($cached['versions'], 'is_string');
        }

        $versions = [];
        foreach ($installed as $id) {
            $v = $this->probeVersion($id);
            if ($v !== null) {
                $versions[$id] = $v;
            }
        }
        if (in_array('cpanel', $installed, true)) {
            $cp = self::firstLine('/usr/local/cpanel/version');
            if ($cp !== null) {
                $versions['cpanel'] = $cp;
            }
        }

        $this->writeCache($file, ['key' => $key, 'at' => time(), 'versions' => $versions]);
        return $versions;
    }

    /**
     * تشغيل "<bin> <flag>" بمسارات ثابتة من SERVICES فقط — قابل للتجاوز في الاختبارات.
     */
    protected function probeVersion(string $id): ?string
    {
        $def = self::SERVICES[$id] ?? null;
        if ($def === null || !isset($def['bin'], $def['ver'], $def['re']) || !function_exists('exec')) {
            return null;
        }
        foreach ($def['bin'] as $bin) {
            if (!is_executable($bin)) {
                continue;
            }
            $cmd = 'timeout 2 ' . escapeshellarg($bin);
            foreach ($def['ver'] as $flag) {
                $cmd .= ' ' . escapeshellarg($flag);
            }
            $lines = [];
            $code  = 1;
            exec($cmd . ' 2>&1', $lines, $code);
            $text = implode("\n", array_slice($lines, 0, 5));
            if (preg_match($def['re'], $text, $m)) {
                return substr($m[1], 0, 40);
            }
        }
        return null;
    }

    /** @param array<string, mixed> $data */
    private function writeCache(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $tmp = $dir . '/.status_versions.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
            @chmod($tmp, 0640);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
            }
        }
    }

    // ── Raad ────────────────────────────────────────────────────────────────

    private function raadVersion(): string
    {
        foreach ([$this->installDir . '/VERSION', dirname(__DIR__, 4) . '/VERSION'] as $f) {
            $v = self::firstLine($f);
            if ($v !== null) {
                return $v;
            }
        }
        return 'unknown';
    }

    private function currentPattern(): string
    {
        return self::firstLine($this->installDir . '/data/current_pattern') ?? 'unknown';
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner();
    }

    private static function clip(string $s): string
    {
        // قصّ بالبايت آمن: sendResponse يستبدل أي UTF-8 مكسور (JSON_INVALID_UTF8_SUBSTITUTE)
        return strlen($s) > 64 ? substr($s, 0, 64) . '…' : $s;
    }
}
