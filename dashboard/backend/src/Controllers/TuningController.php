<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\CommandRunner;
use Raad\Services\SnapshotService;
use Raad\Services\DB;
use Raad\Services\Lang;

/**
 * TuningController — AI recommendations: list, apply, rollback.
 */
class TuningController
{
    /** توصية ضبط قاعدة البيانات بنسبة من الذاكرة لم تعد تُطبَّق (v2.5.0) */
    private const DB_PROFILE_MSG = 'ضبط قاعدة البيانات بنسبة من حجم الذاكرة لم يعد مدعوماً: '
        . 'على سيرفر قياسه الفعلي نسبة إصابة 99.99997% كان يرفع innodb_buffer_pool_size إلى 40% من الذاكرة '
        . 'فيسحبها من PHP-FPM مقابل صفر مكسب. افتح تبويب «قواعد البيانات» — كل إعداد هناك مبني على قياس، '
        . 'مع سببه ورقمه وإمكانية التطبيق بلا إعادة تشغيل حيثما أمكن.';

    private const PER_DOMAIN_MSG = 'على cPanel لكل موقع مجموعة PHP-FPM مستقلة — هذا الإجراء كان سيغيّر حد العمليات لكل المواقع دفعة واحدة. '
        . 'اضبط كل موقع من: PHP ← تشخيص PHP ← ⚙️ ضبط PHP-FPM لهذا الموقع.';

    /** قيم ثابتة مستقلة عن التوصية — لا تُبنى allowedArgs من القيم المُتحقَّق منها نفسها */
    private const PHP_PROFILES     = ['light', 'medium', 'high'];
    private const PHP_VERSIONS     = ['8.3', '8.4'];
    private const CACHE_LEVELS     = ['off', 'light', 'medium', 'high', 'maxturbo'];

    private CommandRunner $runner;
    private DB $db;
    private ?SnapshotService $snapshots;

    public function __construct(?DB $db = null, ?CommandRunner $runner = null, ?SnapshotService $snapshots = null)
    {
        $this->db        = $db ?? DB::getInstance();
        $this->runner    = $runner ?? new CommandRunner($this->db);
        // يُنشأ عند الحاجة فقط (المُنشئ ينشئ مجلد snapshots)
        $this->snapshots = $snapshots;
    }

    /**
     * GET /api/tuning/recommendations
     * Returns all pending auto-tuner recommendations.
     */
    public function list(array $request): array
    {
        $rows = $this->db->getPendingRecommendations();

        // Enrich with metadata — TICKET-018 FIX
        return array_map(function ($row) {
            $rec = [
                'id'                => $row['id'],
                'ts'                => $row['ts'],
                'module'            => $row['module'],
                'action'            => $row['action'],
                'current_value'     => $row['old_value'],
                'recommended_value' => $row['new_value'],
                'reason'            => $row['reason'],
                'applied_by'        => $row['applied_by'],
                'rolled_back'       => (bool) $row['rolled_back'],
                // TICKET-018 FIX: أعمدة DB مخصصة (أولوية) بدل null ثابت
                'confidence'        => $row['confidence'] ?? null,
                'impact'            => $row['impact'] ?? 'medium',
                'title'             => $this->getTitleForAction($row['action']),
            ];

            // Fallback: backward compat — سجلات قديمة قد تُخزّن metadata كـ JSON في reason
            // learning_loop.py يكتب reason كـ JSON حتى مع وجود عمود confidence — نفكّه دائماً
            if ($row['reason'] && str_starts_with($row['reason'], '{')) {
                try {
                    $meta = json_decode($row['reason'], true, 512, JSON_THROW_ON_ERROR);
                    $rec['confidence'] = $rec['confidence'] ?? ($meta['confidence'] ?? null);
                    $rec['impact']     = $row['impact'] ?? ($meta['impact'] ?? $rec['impact']);
                    $rec['title']      = $meta['title']      ?? $rec['title'];
                    $rec['reason']     = $meta['reason']     ?? $row['reason'];
                } catch (\JsonException) { /* keep as-is */ }
            }

            // توحيد الثقة كنسبة مئوية صحيحة (سجلات قديمة خزّنتها ككسر 0.80)
            if ($rec['confidence'] !== null && is_numeric($rec['confidence'])) {
                $c = (float) $rec['confidence'];
                $rec['confidence'] = (int) round($c <= 1 ? $c * 100 : $c);
            }

            return $rec;
        }, $rows);
    }

    /**
     * POST /api/tuning/apply/{id}
     * Applies a pending recommendation by executing the corresponding script.
     */
    public function apply(array $request): array
    {
        $id = (int) ($request['id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException("Invalid recommendation ID: {$id}");
        }

        $rec = $this->findPendingRecommendation($id);

        // ضبط قاعدة البيانات من نسبة من الذاكرة (tune_mysql.sh) أُزيل في v2.5.0: كان يرفع
        // innodb_buffer_pool_size إلى 40% من RAM دون النظر إلى نسبة الإصابة (99.99997% على
        // سيرفر حقيقي) فيسحب الذاكرة من PHP-FPM مقابل صفر مكسب. البديل: «تشخيص قواعد البيانات».
        if ($rec['action'] === 'mysql_buffer_pool') {
            $this->db->setRecommendationStatus($id, 'dismissed');
            return [
                'success'       => false,
                'output'        => '',
                'error'         => Lang::t(self::DB_PROFILE_MSG),
                'exit_code'     => -1,
                'change_log_id' => $id,
            ];
        }

        // cPanel EA4: حد العمليات يُضبط لكل موقع (تشخيص PHP) — لا كتابة لـ system_pool_defaults.yaml للسيرفر كله
        if (in_array($rec['action'], ['enable_elastic_fpm', 'fpm_max_children'], true) && $this->cpanelPerDomainPools()) {
            $this->db->setRecommendationStatus($id, 'dismissed');
            return [
                'success'       => false,
                'output'        => '',
                'error'         => Lang::t(self::PER_DOMAIN_MSG),
                'exit_code'     => -1,
                'change_log_id' => $id,
            ];
        }

        // H6: تفعيل Elastic FPM عبر systemd (خارج نطاق CommandRunner — لا ينفذ أوامر غير موجودة)
        if ($rec['action'] === 'enable_elastic_fpm') {
            $out  = [];
            $code = 0;
            exec('systemctl enable --now raad-elastic-fpm.service 2>&1', $out, $code);
            $result = [
                'success'       => ($code === 0),
                'output'        => implode("\n", $out),
                'exit_code'     => $code,
                'change_log_id' => $id,
            ];
            if ($result['success']) {
                $this->db->setConfig('elastic_fpm_enabled', '1');
                $this->db->setRecommendationStatus($id, 'applied');
            }
            return $result;
        }

        [$scriptKey, $allowedArgs, $args, $configUpdates] = $this->resolveRecommendationScript($rec);

        if ($scriptKey === null) {
            return [
                'success'       => false,
                'output'        => '',
                'error'         => Lang::t('لا يوجد إجراء تلقائي للتوصية \'{0}\' — يلزم ضبط يدوي.', $rec['action']),
                'exit_code'     => -1,
                'change_log_id' => $id,
            ];
        }

        $result = $this->runner->run(
            scriptKey:   $scriptKey,
            allowedArgs: $allowedArgs,
            userArgs:    $args
        );

        if ($result['success']) {
            foreach ($configUpdates as $key => $value) {
                $this->db->setConfig($key, $value);
            }
            // حالة صريحة 'applied' بدل rolled_back=1 (الذي يعني تراجعاً فعلياً)
            $this->db->setRecommendationStatus($id, 'applied');
        }

        return $result;
    }

    /**
     * POST /api/tuning/dismiss/{id}
     * تجاهل توصية معلّقة — لا علاقة له بالتراجع عن تغيير (rollback).
     */
    public function dismiss(array $request): array
    {
        $id = (int) ($request['id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException("Invalid recommendation ID: {$id}");
        }

        $this->findPendingRecommendation($id);
        $this->db->setRecommendationStatus($id, 'dismissed');

        return ['success' => true, 'id' => $id, 'status' => 'dismissed'];
    }

    /**
     * POST /api/rollback/{change_log_id}
     * Rolls back a specific change using its stored snapshot.
     */
    public function rollback(array $request): array
    {
        $id = (int) ($request['change_log_id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException("Invalid change log ID: {$id}");
        }

        $stmt = $this->db->getPdo()->prepare(
            "SELECT * FROM change_log WHERE id = ?"
        );
        $stmt->execute([$id]);
        $entry = $stmt->fetch();

        if (!$entry) {
            throw new \RuntimeException("Change log entry #{$id} not found.");
        }

        if ($entry['rolled_back']) {
            return ['message' => "Change #{$id} was already rolled back.", 'already_done' => true];
        }

        if ($entry['applied_by'] === 'auto_tuner') {
            throw new \InvalidArgumentException(Lang::t('هذا السجل توصية وليس تغييراً مُطبَّقاً — استخدم "تجاهل" بدل التراجع.'));
        }

        $backups = CommandRunner::decodeSnapshots($entry['snapshot_path'] ?? null, $entry['original_path'] ?? null);
        if ($backups === []) {
            return [
                'success' => false,
                'error'   => Lang::t('لا توجد نسخة احتياطية لهذا التغيير'),
                'module'  => $entry['module'],
                'action'  => $entry['action'],
            ];
        }

        $snapService = $this->snapshots ?? new SnapshotService();
        $restored    = [];
        $errors      = [];

        // بترتيب عكسي: إن نُسخ نفس الملف مرتين في التنفيذ نفسه تُكتب أقدم نسخة أخيراً
        foreach (array_reverse($backups) as $b) {
            $target = $b['target'];
            if ($target === null || $target === '') {
                $errors[] = Lang::t('لا يمكن تحديد المسار الأصلي للنسخة: {0}', basename($b['backup']));
                continue;
            }
            try {
                if ($snapService->restoreSnapshot($b['backup'], $target)) {
                    $restored[] = $target;
                } else {
                    $errors[] = Lang::t('فشل نسخ الملف إلى: {0}', $target);
                }
            } catch (\RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }

        $restored = array_values(array_unique($restored));

        if ($errors !== []) {
            // فشل (كلي أو جزئي) — لا نُعلِّم rolled_back=1 ولا نعيد نجاحاً وهمياً
            return [
                'success'  => false,
                'error'    => Lang::t('فشل التراجع: {0}', implode(' | ', $errors)),
                'restored' => $restored,
                'module'   => $entry['module'],
                'action'   => $entry['action'],
            ];
        }

        // إعادة تحميل الخدمات حسب مسارات الملفات المُستعادة (يدعم أي إصدار ea-phpXX)
        $reloadOutput = $this->reloadServicesForTargets($restored);

        $this->db->rollbackChange($id, 'user_request');

        return [
            'success'  => true,
            'message'  => "Change #{$id} rolled back successfully.",
            'restored' => $restored,
            'reloaded' => $reloadOutput,
            'module'   => $entry['module'],
            'action'   => $entry['action'],
        ];
    }

    /**
     * GET /api/tuning/elastic-fpm
     * AUDIT §5.2: Elastic FPM كانت تحتاج تفعيلاً يدوياً عبر endpoint منفصل
     * دون واجهة toggle واضحة — هذا الـ endpoint يكشف الحالة الفعلية للخدمة.
     */
    public function getElasticFpmStatus(array $request): array
    {
        $out  = [];
        $code = 0;
        exec('systemctl is-active raad-elastic-fpm.service 2>/dev/null', $out, $code);
        $active = ($code === 0) && !empty($out) && trim($out[0]) === 'active';

        $out2 = [];
        exec('systemctl is-enabled raad-elastic-fpm.service 2>/dev/null', $out2);
        $enabled = !empty($out2) && trim($out2[0]) === 'enabled';

        return ['active' => $active, 'enabled_on_boot' => $enabled];
    }

    /**
     * POST /api/tuning/elastic-fpm
     * Body: {"enabled": true}
     * تفعيل/تعطيل مباشر عبر toggle واضح بدل الاعتماد فقط على تطبيق توصية AI.
     */
    public function toggleElasticFpm(array $request): array
    {
        $body    = $request['_body'] ?? [];
        $enabled = !empty($body['enabled']);
        if ($enabled && $this->cpanelPerDomainPools()) {
            return ['success' => false, 'output' => '', 'error' => Lang::t(self::PER_DOMAIN_MSG)];
        }

        $cmd = $enabled
            ? 'systemctl enable --now raad-elastic-fpm.service 2>&1'
            : 'systemctl disable --now raad-elastic-fpm.service 2>&1';

        $out  = [];
        $code = 0;
        exec($cmd, $out, $code);
        $success = ($code === 0);

        if ($success) {
            $this->db->setConfig('elastic_fpm_enabled', $enabled ? '1' : '0');
            $this->db->insertChangeLog(
                module: 'monitoring_agent',
                action: $enabled ? 'enable_elastic_fpm' : 'disable_elastic_fpm',
                oldValue: null,
                newValue: $enabled ? 'enabled' : 'disabled',
                reason: 'user_toggle',
                appliedBy: 'user',
                snapshotPath: null
            );
        }

        return [
            'success' => $success,
            'output'  => implode("\n", $out),
            'enabled' => $enabled,
        ];
    }

    // ── Private Helpers ─────────────────────────────────────────────────────

    private function getTitleForAction(string $action): string
    {
        return match ($action) {
            'fpm_max_children'    => Lang::t('رفع الحد الأقصى لـ PHP-FPM Workers'),
            'cache_level_upgrade' => Lang::t('ترقية مستوى الكاش'),
            'mysql_buffer_pool'   => Lang::t('زيادة innodb_buffer_pool_size (لم تعد تُطبَّق — استخدم تبويب قواعد البيانات)'),
            'enable_elastic_fpm'  => Lang::t('تفعيل Elastic FPM'),
            default               => $action,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function findPendingRecommendation(int $id): array
    {
        $stmt = $this->db->getPdo()->prepare(
            "SELECT * FROM change_log
             WHERE id = ? AND applied_by = 'auto_tuner' AND rolled_back = 0
               AND (status IS NULL OR status = 'pending')"
        );
        $stmt->execute([$id]);
        $rec = $stmt->fetch();

        if (!$rec) {
            throw new \RuntimeException("Recommendation #{$id} not found or already applied/dismissed.");
        }
        return $rec;
    }

    /**
     * يحوّل توصية إلى [scriptKey, allowedArgs, args, configUpdates].
     * allowedArgs تُبنى من ثوابت الصنف فقط (لا من القيم المُمرَّرة) لتبقى القائمة البيضاء فعّالة.
     *
     * @param array<string, mixed> $rec
     * @return array{0: string|null, 1: string[], 2: string[], 3: array<string, string>}
     */
    private function resolveRecommendationScript(array $rec): array
    {
        $newValue = trim((string) ($rec['new_value'] ?? ''));

        switch ($rec['action']) {
            case 'fpm_max_children':
                // H5 FIX: إصدار PHP من الإعداد الحالي (يكتبه PhpController) وليس من قيمة التوصية
                $phpVersion = (string) ($this->db->getConfig('php_version') ?? '8.3');
                if (!in_array($phpVersion, self::PHP_VERSIONS, true)) {
                    $phpVersion = '8.3';
                }

                // التوصية إما اسم بروفايل (fallback في learning_loop) أو عدد workers
                // (tuning_recommender) — apply_php_profile.sh يحسب max_children من
                // البروفايل، لذا نرفع البروفايل الحالي درجة واحدة بدل تثبيت 'medium'.
                if (in_array($newValue, self::PHP_PROFILES, true)) {
                    $profile = $newValue;
                } else {
                    $current = (string) ($this->db->getConfig('php_profile') ?? 'medium');
                    $idx     = array_search($current, self::PHP_PROFILES, true);
                    $idx     = ($idx === false) ? 1 : $idx;
                    if ($idx >= count(self::PHP_PROFILES) - 1) {
                        throw new \RuntimeException(
                            Lang::t('البروفايل الحالي \'{0}\' هو الأعلى — رفع pm.max_children إلى {1} يتطلب ضبطاً يدوياً.', $current, $newValue)
                        );
                    }
                    $profile = self::PHP_PROFILES[$idx + 1];
                }

                return [
                    'apply_php_profile',
                    array_merge(self::PHP_PROFILES, self::PHP_VERSIONS),
                    [$profile, $phpVersion],
                    ['php_profile' => $profile, 'php_version' => $phpVersion],
                ];

            case 'cache_level_upgrade':
                $level = in_array($newValue, self::CACHE_LEVELS, true) ? $newValue : 'high';
                return ['set_cache_level', self::CACHE_LEVELS, [$level], ['cache_level' => $level]];

            case 'mysql_buffer_pool':
                // tune_mysql.sh أُزيل (v2.5.0) — لا مسار تطبيق لهذه التوصية إطلاقاً.
                // الحارس في apply() يلتقطها قبل الوصول إلى هنا؛ هذا سياج ثانٍ.
                throw new \RuntimeException(Lang::t(self::DB_PROFILE_MSG));
        }

        return [null, [], [], []];
    }

    /**
     * إعادة تحميل الخدمات المرتبطة بالملفات المُستعادة — مشتقة من المسار (version-aware).
     *
     * @param string[] $targets
     * @return array<string, bool> service → reload succeeded
     */
    /**
     * أداتا cPanel لإعادة توليد pools PHP-FPM ثم إعادة تشغيلها (قابلة للتجاوز في الاختبارات).
     *
     * @return array{0: string, 1: string}
     */
    /** سيرفر cPanel EA4 بـ pool لكل دومين (قابلة للتجاوز في الاختبارات). */
    protected function cpanelPerDomainPools(): bool
    {
        return is_dir('/var/cpanel/userdata') && is_file('/usr/local/cpanel/scripts/php_fpm_config');
    }

    protected function fpmRebuildBinaries(): array
    {
        return ['/usr/local/cpanel/scripts/php_fpm_config', '/scripts/restartsrv_apache_php_fpm'];
    }

    private function reloadServicesForTargets(array $targets): array
    {
        $services = [];
        foreach ($targets as $t) {
            if (preg_match('#^/opt/cpanel/(ea-php\d+)/#', $t, $m)) {
                $services[] = "{$m[1]}-php-fpm";
            } elseif (str_starts_with($t, '/etc/nginx/')) {
                $services[] = 'nginx';
            } elseif (str_starts_with($t, '/etc/apache2/') || str_starts_with($t, '/usr/local/apache/conf/')) {
                $services[] = 'httpd';
            } elseif (str_starts_with($t, '/etc/fail2ban/')) {
                $services[] = 'fail2ban';
            } elseif (preg_match('#/var/cpanel/(?:userdata/[^/]+/[^/]+\.php-fpm\.yaml|ApachePHPFPM/system_pool_defaults\.yaml)$#', $t)) {
                // (بلا ^: المسار نفسه مُتحقَّق منه في SnapshotService — يسمح باختبار بجذر وهمي)
                // إعداد pools في cPanel (مثل سجل البطء من «تشخيص PHP»): يلزم توليد ملفات الـ pools من YAML
                $services[] = '@php_fpm_rebuild';
            }
        }

        $result = [];
        foreach (array_unique($services) as $svc) {
            if ($svc === '@php_fpm_rebuild') {
                $ok = false;
                [$cfgBin, $restartBin] = $this->fpmRebuildBinaries();
                if (is_executable($cfgBin)) {
                    $code = 1;
                    exec(escapeshellarg($cfgBin) . ' --rebuild >/dev/null 2>&1', $out, $code);
                    $ok = $code === 0;
                    if ($ok && is_executable($restartBin)) {
                        exec(escapeshellarg($restartBin) . ' >/dev/null 2>&1', $out, $code);
                        $ok = $code === 0;
                    }
                }
                $result['php-fpm (rebuild)'] = $ok;
                continue;
            }
            $out  = [];
            $code = 0;
            exec('systemctl reload ' . escapeshellarg($svc) . ' 2>/dev/null', $out, $code);
            $result[$svc] = ($code === 0);
        }
        return $result;
    }
}
