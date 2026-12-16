<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\ApiException;
use Raad\Services\CloakingScan;
use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\Paths;
use Raad\Services\SecurityBaseline;
use Raad\Services\SecurityScan;
use Raad\Services\Lang;

/**
 * SecurityController — تبويب «الحماية»:
 *
 *   GET  /api/security/disable-functions   المستوى الحالي + ModSecurity + Fail2ban (كما كان)
 *   POST /api/security/disable-functions   تطبيق مستوى واحد (كما كان)
 *   GET  /api/security/modsecurity         حالة الـ WAF
 *   POST /api/security/modsecurity         on|learning|off
 *   GET  /api/security/scan[?refresh=1]    فحص الأمان (قراءة فقط، كاش 15 دقيقة)
 *   POST /api/security/cloaking            فحص التمويه الحيّ (إجراء صريح — يُسجَّل في change_log)
 *   GET  /api/security/baseline            تقرير «الحماية الأساسية» — لا يكتب شيئاً
 *   POST /api/security/baseline            تطبيقها (بوابة خطر: 422 بالأسباب قبل أي كتابة)
 *
 * **الفحص لا يُجري فحص التمويه أبداً**: GET /scan قراءة ملفات فقط. فحص التمويه يحتاج
 * طلبات HTTP حيّة بأربع هويات لكل عنوان، فلا يُشغَّل إلا على POST صريح أو من cron.
 */
class SecurityController
{
    private CommandRunner $runner;
    private DB $db;
    private string $installDir;
    private ?SecurityScan $scan = null;
    private ?CloakingScan $cloak = null;

    public function __construct(?CommandRunner $runner = null, ?DB $db = null, ?string $installDir = null,
        ?SecurityScan $scan = null, ?CloakingScan $cloak = null)
    {
        $this->db         = $db ?? DB::getInstance();
        $this->runner     = $runner ?? new CommandRunner($this->db);
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
        $this->scan       = $scan;
        $this->cloak      = $cloak;
    }

    // ── فحص الأمان ───────────────────────────────────────────────────────────

    private function scanner(): SecurityScan
    {
        return $this->scan ??= new SecurityScan([
            'cache_file'   => $this->installDir . '/data/security_scan.json',
            'checksum_dir' => $this->installDir . '/data',
            'install_dir'  => $this->installDir,
        ]);
    }

    private function cloakScanner(): CloakingScan
    {
        return $this->cloak ??= new CloakingScan([
            'cache_file' => $this->installDir . '/data/cloaking_scan.json',
            'state_file' => $this->installDir . '/data/sitemap_state.json',
            'block'      => $this->db->getConfig('cloaking_block') === '1',
        ]);
    }

    /**
     * GET /api/security/scan[?refresh=1]
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function scan(array $request): array
    {
        $refresh = in_array($request['refresh'] ?? null, ['1', 'true', 1, true], true);
        $data    = $this->scanner()->get($refresh);
        // آخر نتيجة تمويه تُعرض من الكاش فقط: لا طلب HTTP واحد في تحميل الصفحة
        $data['cloaking_last'] = $this->cloakScanner()->cached();
        $data['cloaking_mode'] = $this->db->getConfig('cloaking_block') === '1' ? 'block' : 'alert_only';
        $data['last_cron_at']  = $this->db->getConfig('security_scan_cron_at');
        return $data;
    }

    /**
     * POST /api/security/cloaking   Body: {"domain": "example.com"} أو {} لكل المواقع
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function cloaking(array $request): array
    {
        $body   = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $domain = $body['domain'] ?? null;
        if ($domain !== null) {
            if (!is_string($domain) || $domain === '' || strlen($domain) > 253
                || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,62})(?:\.[a-z0-9-]{1,63})+$/i', $domain)) {
                throw new InvalidArgumentException(Lang::t('domain غير صالح'));
            }
        }
        // فحص ينفّذ طلبات خارجية بإرادة المستخدم — يترك أثراً في سجل التدقيق مثل أي إجراء
        $changeLogId = $this->db->insertChangeLog(
            module: 'security_hardener',
            action: 'cloaking_scan',
            oldValue: null,
            newValue: $domain ?? 'all',
            reason: 'user_triggered',
            appliedBy: 'user',
            snapshotPath: null
        );
        $data = $this->cloakScanner()->run($domain);
        return $data + ['change_log_id' => $changeLogId];
    }

    // ── الحماية الأساسية ────────────────────────────────────────────────────

    /**
     * GET /api/security/baseline[?level=…][&items=a,b]
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function baselineReport(array $request): array
    {
        $body = [];
        if (isset($request['level'])) {
            $body['level'] = $request['level'];
        }
        if (isset($request['items']) && is_string($request['items']) && $request['items'] !== '') {
            $body['items'] = explode(',', $request['items']);
        }
        [$level, $items] = SecurityBaseline::validate($body);

        $scanner = $this->scanner();
        $posture = $scanner->serverPosture();
        // المواقع من آخر فحص مخزَّن — التقرير لا يشغّل فحصاً كاملاً (ولا طلب HTTP) أبداً
        $cached = $scanner->cached();
        $sites  = is_array($cached['sites'] ?? null) ? $cached['sites'] : [];
        $report = SecurityBaseline::report($posture, $sites, $level, $items);
        return $report + [
            'posture'        => $posture,
            'sites_source'   => $cached === null ? Lang::t('لا فحص مخزَّن بعد — شغّل فحص الأمان لرؤية حالة كل موقع') : Lang::t('آخر فحص مخزَّن'),
            'sites_at'       => $cached['generated_at'] ?? null,
        ];
    }

    /**
     * POST /api/security/baseline   Body: {"level": "wp-safe", "items": [...], "confirm_risk": true}
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function baselineApply(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        [$level, $items] = SecurityBaseline::validate($body);
        $confirm = $body['confirm_risk'] ?? false;
        if (!is_bool($confirm)) {
            throw new InvalidArgumentException(Lang::t('confirm_risk يجب أن يكون true أو false'));
        }
        $risk = SecurityBaseline::risk($level, $items);
        if ($risk['needs_confirm'] && $confirm !== true) {
            throw new ApiException(Lang::t('بنود قد تغيّر سلوك مواقع عاملة — تحتاج تأكيداً صريحاً: {0}', implode(' | ', $risk['messages'])), 422,
                ['needs_confirm' => true, 'risk' => $risk, 'level' => $level, 'items' => $items]);
        }

        $args   = SecurityBaseline::args('apply', $level, $items);
        $result = $this->runner->run(SecurityBaseline::SCRIPT, $args, $args);
        if ($result['success']) {
            $this->db->setConfig('security_baseline_level', $level);
            $this->db->setConfig('security_baseline_items', implode(',', $items));
            // تحصين جديد = وضع التحصين تغيّر: النتيجة المخزَّنة لم تعد تعبّر عن الواقع
            $this->scanner()->invalidateCache();
        }
        return $result + [
            'level'   => $level,
            'items'   => $items,
            'risk'    => $risk,
            'parsed'  => self::parseItems((string) ($result['output'] ?? '')),
            'cache_warning' => Lang::t('فرّغ كاش Nginx ثم تحقق بطلب جديد — المحجوب قد يظل يُخدَم من الكاش.'),
        ];
    }

    /**
     * أسطر ITEM|<key>|<state>|<changes>|<detail> التي يطبعها apply_baseline.sh.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function parseItems(string $output): array
    {
        $out = [];
        foreach (explode("\n", $output) as $line) {
            $f = explode('|', trim($line));
            if (count($f) >= 5 && $f[0] === 'ITEM') {
                $out[] = ['key' => $f[1], 'state' => $f[2], 'changes' => (int) $f[3],
                    'detail' => implode('|', array_slice($f, 4))];
            }
        }
        return $out;
    }

    /**
     * GET /api/security/disable-functions
     */
    public function getLevel(array $request): array
    {
        return [
            'level'      => $this->db->getConfig('disable_functions_level') ?? null,
            'modsecurity'=> $this->getModSecMode(),
            'fail2ban'   => $this->getFail2banStatus(),
        ];
    }

    /**
     * POST /api/security/disable-functions
     * Body: {"level": "wp-safe"}
     */
    public function applyLevel(array $request): array
    {
        $body    = $request['_body'] ?? [];
        $level   = $body['level'] ?? '';
        $allowed = ['strict', 'balanced', 'wp-safe'];

        if (!in_array($level, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid level: {$level}. Allowed: " . implode(', ', $allowed));
        }

        $result = $this->runner->run(
            scriptKey:   'apply_disable_functions',
            allowedArgs: $allowed,
            userArgs:    [$level]
        );

        if ($result['success']) {
            $this->db->setConfig('disable_functions_level', $level);
        }

        return $result;
    }

    /**
     * GET /api/security/modsecurity
     */
    public function modsecStatus(array $request): array
    {
        return [
            'status' => $this->getModSecMode(),
            'rules'  => $this->getModSecRuleCount(),
        ];
    }

    /** قيم الواجهة → وسيط configure_modsecurity.sh (off|detection|prevention) */
    private const MODSEC_UI_TO_SCRIPT = [
        'on'       => 'prevention',
        'learning' => 'detection',
        'off'      => 'off',
    ];

    /**
     * POST /api/security/modsecurity
     * Body: {"mode": "on|off|learning"}
     */
    public function applyModsec(array $request): array
    {
        $body = $request['_body'] ?? [];
        $mode = $body['mode'] ?? '';

        if (!is_string($mode) || !isset(self::MODSEC_UI_TO_SCRIPT[$mode])) {
            throw new \InvalidArgumentException(
                "Invalid ModSecurity mode: {$mode}. Allowed: " . implode(', ', array_keys(self::MODSEC_UI_TO_SCRIPT))
            );
        }

        $scriptMode = self::MODSEC_UI_TO_SCRIPT[$mode];

        $result = $this->runner->run(
            scriptKey:   'configure_modsecurity',
            allowedArgs: array_values(self::MODSEC_UI_TO_SCRIPT),
            userArgs:    [$scriptMode]
        );

        if ($result['success']) {
            // نفس القيمة التي يكتبها السكربت نفسه (prevention|detection|off)
            $this->db->setConfig('modsecurity_mode', $scriptMode);
        }

        return $result;
    }

    // ── Private Helpers ─────────────────────────────────────────────────────

    /**
     * يُعيد وضع ModSecurity بقيم الواجهة الموحّدة: 'on' | 'learning' | 'off'
     * (القيمة المخزّنة قد تكون من السكربت prevention|detection|off أو قيم قديمة).
     */
    private function getModSecMode(): string
    {
        $map = [
            'prevention' => 'on',       'on'       => 'on',       'active'   => 'on',
            'detection'  => 'learning', 'learning' => 'learning',
            'off'        => 'off',      'inactive' => 'off',
        ];

        $stored = $this->db->getConfig('modsecurity_mode');
        if ($stored !== null && isset($map[$stored])) {
            return $map[$stored];
        }

        $output = [];
        exec("grep -rh 'SecRuleEngine' /etc/apache2/conf.d/ /etc/nginx/ 2>/dev/null | grep -v '^\\s*#' | head -1", $output);
        if (!empty($output[0])) {
            // DetectionOnly أولاً — لأن str_contains('DetectionOnly', 'On') صحيحة أيضاً
            if (str_contains($output[0], 'DetectionOnly')) return 'learning';
            if (preg_match('/SecRuleEngine\s+On\b/i', $output[0])) return 'on';
        }
        return 'off';
    }

    private function getFail2banStatus(): string
    {
        $output = [];
        exec("systemctl is-active fail2ban 2>/dev/null", $output, $code);
        return ($code === 0) ? 'active' : 'inactive';
    }

    private function getModSecRuleCount(): int
    {
        $output = [];
        exec("find /etc/apache2/conf.d/modsec_vendor_configs/ /usr/share/modsecurity-crs/ -name '*.conf' 2>/dev/null | wc -l", $output);
        return (int) ($output[0] ?? 0);
    }
}
