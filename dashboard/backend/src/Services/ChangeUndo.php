<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * ChangeUndo — زر «تراجع» في سجل التغييرات.
 *
 * يعيد الملفات التي عدّلها السكربت ويحذف التي أنشأها، ثم يختبر إعداد الخدمات المعنية قبل
 * إعادة تحميلها. الكل أو لا شيء: أي فشل قبل إعادة التحميل يرجع كل ملف إلى ما كان قبل الضغط.
 * ما لا تكفي له استعادة ملفات (نمط الويب سيرفر، Redis، برق...) يُرفض مع الطريق الصحيح.
 */
class ChangeUndo
{
    /** بصمة «الملف غير موجود بعد التنفيذ» في سجل change_log */
    public const MISSING = 'missing';

    public function __construct(private readonly ?SnapshotService $snapshots = null)
    {
    }

    /**
     * لماذا لا يمكن التراجع من السجل؟ null = يمكن.
     *
     * @param array<string, mixed> $entry صف change_log
     */
    public function blockReason(array $entry): ?string
    {
        foreach (explode('+', (string) ($entry['module'] ?? '')) as $module) {
            $reason = match (true) {
                str_starts_with($module, 'apply_pattern_') =>
                    Lang::t('نمط الويب سيرفر يشمل المنافذ والخدمات لا الملفات وحدها — بدّل النمط من صفحة الويب سيرفر.'),
                $module === 'nginx_sync' =>
                    Lang::t('هذه الملفات تُولَّد من إعداداتك وستُكتب من جديد — أعد الإعداد نفسه إلى قيمته السابقة.'),
                $module === 'raad_migrate' =>
                    Lang::t('للعودة إلى ما قبل الانتقال استخدم: raad migrate --restore'),
                $module === 'set_cache_level', $module === 'configure_redis' =>
                    Lang::t('هذا التغيير يشمل خدمة Redis وكلمة مرورها — اختر المستوى السابق من صفحة الكاش.'),
                str_starts_with($module, 'barq_') =>
                    Lang::t('إعداد برق مرتبط بمحركه وبـ Apache — استخدم صفحة برق.'),
                $module === 'ea_essentials' =>
                    Lang::t('للتراجع استخدم زر «إزالة ما أضافه رعد» في صفحة البرامج.'),
                $module === 'raad_self_update' =>
                    Lang::t('للعودة استخدم زر «العودة للنسخة السابقة» في صفحة البرامج.'),
                str_starts_with($module, 'install_') =>
                    Lang::t('تثبيت البرامج لا يُلغى باستعادة ملف.'),
                default => null,
            };
            if ($reason !== null) {
                return $reason;
            }
        }

        $backups = CommandRunner::decodeSnapshots($entry['snapshot_path'] ?? null, $entry['original_path'] ?? null);
        if ($backups === []) {
            return Lang::t('لا توجد نسخة احتياطية لهذا التغيير');
        }
        foreach ($backups as $b) {
            if ($b['target'] === null || $b['target'] === '') {
                return Lang::t('لا يمكن تحديد المسار الأصلي للنسخة: {0}', basename($b['backup']));
            }
            if (!$this->service()->isRestorable($b['target'])) {
                return Lang::t('الملف {0} خارج المجلدات التي يعيدها رعد — استعده يدوياً من النسخة: {1}', $b['target'], $b['backup']);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $entry صف change_log اجتاز blockReason()
     * @return array{success: bool, error?: string, restored: string[], removed: string[], reloaded: array<string, bool>, notes: string[]}
     */
    public function undo(array $entry): array
    {
        $svc     = $this->service();
        $backups = CommandRunner::decodeSnapshots($entry['snapshot_path'] ?? null, $entry['original_path'] ?? null);
        $result  = ['success' => false, 'restored' => [], 'removed' => [], 'reloaded' => [], 'notes' => []];

        // ملف تغيّر بعد هذا التنفيذ: الاستعادة تمحو تعديلاً أحدث
        $changed = [];
        foreach ($backups as $b) {
            $now = is_file($b['target']) ? hash_file('sha256', $b['target']) : self::MISSING;
            // ملف اختفى بعدها: لا شيء يضيع
            if ($b['after'] !== null && $now !== $b['after'] && $now !== self::MISSING) {
                $changed[] = $b['target'];
            }
        }
        if ($changed !== []) {
            $result['error'] = Lang::t('تغيّرت هذه الملفات بعد هذا الإجراء، والتراجع سيمحو التعديل الأحدث: {0}. تراجع عن الأحدث أولاً أو عدّلها يدوياً.',
                implode(', ', array_unique($changed)));
            return $result;
        }

        $before = [];
        try {
            // بترتيب عكسي: سجلات قديمة قد تحمل نسختين للملف نفسه، والأقدم يُكتب أخيراً
            foreach (array_reverse($backups) as $b) {
                $before[$b['target']] ??= $svc->captureState($b['target']);
                if ($b['created']) {
                    $svc->removeFile($b['target']);
                    $result['removed'][] = $b['target'];
                } elseif ($svc->restoreSnapshot($b['backup'], $b['target'])) {
                    $result['restored'][] = $b['target'];
                } else {
                    throw new \RuntimeException(Lang::t('فشل نسخ الملف إلى: {0}', $b['target']));
                }
            }
            $result['restored'] = array_values(array_unique($result['restored']));
            $services = $this->servicesFor([...$result['restored'], ...$result['removed']]);
            foreach ($services as $service) {
                $this->testConfig($service);
            }
        } catch (\Throwable $e) {
            $left = [];
            foreach ($before as $target => $state) {
                if (!$svc->revertState($state)) {
                    $left[] = $target;
                }
            }
            $result['restored'] = $result['removed'] = [];
            $result['error'] = $left === []
                ? Lang::t('فشل التراجع ولم يتغيّر شيء: {0}', $e->getMessage())
                : Lang::t('فشل التراجع: {0} — وتعذّرت إعادة هذه الملفات، راجعها يدوياً: {1}', $e->getMessage(), implode(', ', $left));
            // httpd.conf أُعيد بناؤه بلا ملفاتنا: يُبنى من جديد بعد إعادتها
            if (in_array('@userdata', $services ?? [], true)) {
                $this->run('/usr/local/cpanel/scripts/rebuildhttpdconf');
            }
            return $result;
        }

        foreach ($services as $service) {
            if ($service !== '@userdata') {
                $result['reloaded'][ltrim($service, '@')] = $this->reload($service);
            }
        }
        $result['success'] = true;
        $result['notes']   = $this->notes($entry, $backups, $result);
        return $result;
    }

    /**
     * ما لا يعيده التراجع — يُعرض للمدير بدل نجاح مطلق.
     *
     * @param array<string, mixed> $entry
     * @param array<int, array{backup: string, target: string|null, created: bool, after: string|null}> $backups
     * @param array{restored: string[], removed: string[], reloaded: array<string, bool>} $result
     * @return string[]
     */
    private function notes(array $entry, array $backups, array $result): array
    {
        $notes = [];
        foreach ($result['reloaded'] as $service => $ok) {
            if (!$ok) {
                $notes[] = Lang::t('أُعيدت الملفات لكن فشلت إعادة تحميل {0} — القيم القديمة لم تسرِ بعد.', $service);
            }
        }
        $targets = [...$result['restored'], ...$result['removed']];
        if (preg_grep('#/etc/(my\.cnf|mysql/)#', $targets)) {
            $notes[] = Lang::t('قاعدة البيانات تعمل بالقيم الحالية حتى تعيد تشغيلها — رعد لا يعيد تشغيلها من تلقاء نفسه.');
        }
        if (in_array($entry['module'] ?? '', ['apply_php_profile', 'configure_brotli', 'configure_fastcgi_cache',
            'configure_apcu', 'apply_disable_functions', 'configure_modsecurity', 'apply_baseline'], true)) {
            $notes[] = Lang::t('القيمة المعروضة في صفحة الإعداد قد تبقى كما كانت قبل التراجع حتى تضبطها من جديد.');
        }
        if (array_filter($backups, static fn (array $b): bool => $b['after'] !== null) === []) {
            $notes[] = Lang::t('هذا التغيير من إصدار أقدم لا يسجّل الملفات الجديدة: إن أنشأ ملفات إعداد فهي باقية.');
        }
        return $notes;
    }

    /**
     * الخدمات المعنية من مسارات الملفات (يدعم أي إصدار ea-phpXX).
     *
     * @param string[] $targets
     * @return string[]
     */
    protected function servicesFor(array $targets): array
    {
        $services = [];
        foreach ($targets as $t) {
            if (preg_match('#^/opt/cpanel/(ea-php\d+)/#', $t, $m)) {
                $services[] = "{$m[1]}-php-fpm";
            } elseif (str_starts_with($t, '/etc/nginx/')) {
                $services[] = 'nginx';
            } elseif (str_starts_with($t, '/etc/apache2/conf.d/userdata/')) {
                // cPanel يضمّن هذه الملفات من httpd.conf: يُعاد بناؤه قبل الاختبار
                array_push($services, '@userdata', 'httpd');
            } elseif (str_starts_with($t, '/etc/apache2/') || str_starts_with($t, '/usr/local/apache/conf/')) {
                $services[] = 'httpd';
            } elseif (str_starts_with($t, '/etc/fail2ban/')) {
                $services[] = 'fail2ban';
            } elseif (preg_match('#/var/cpanel/(?:userdata/[^/]+/[^/]+\.php-fpm\.yaml|ApachePHPFPM/system_pool_defaults\.yaml)$#', $t)) {
                // (بلا ^: المسار نفسه مُتحقَّق منه في SnapshotService — يسمح باختبار بجذر وهمي)
                $services[] = '@php_fpm_rebuild';
            }
        }
        $services = array_values(array_unique($services));
        usort($services, static fn (string $a, string $b): int => ($b === '@userdata') <=> ($a === '@userdata'));
        return $services;
    }

    /** systemctl reload يعيد 0 حتى لو رفض Nginx الإعداد — الاختبار هنا يمنع إعداداً يُسقطه عند أول إعادة تشغيل. */
    private function testConfig(string $service): void
    {
        $cmd = match (true) {
            $service === 'nginx'     => ['/usr/sbin/nginx', '-t'],
            $service === '@userdata' => ['/usr/local/cpanel/scripts/rebuildhttpdconf'],
            $service === 'httpd'     => ['/usr/sbin/apachectl', 'configtest'],
            (bool) preg_match('/^(ea-php\d+)-php-fpm$/', $service, $m)
                                     => ["/opt/cpanel/{$m[1]}/root/usr/sbin/php-fpm", '-t'],
            default                  => null,
        };
        if ($cmd === null) {
            return;
        }
        [$code, $out] = $this->run(...$cmd);
        if ($code !== 0) {
            throw new \RuntimeException(Lang::t('الإعداد السابق لا يجتاز اختبار {0}: {1}', ltrim($service, '@'), mb_strimwidth($out, 0, 300, '…')));
        }
    }

    private function reload(string $service): bool
    {
        if ($service === '@php_fpm_rebuild') {
            return $this->run('/usr/local/cpanel/scripts/php_fpm_config', '--rebuild')[0] === 0
                && $this->run('/scripts/restartsrv_apache_php_fpm')[0] === 0;
        }
        // خدمة متوقفة تقرأ الملفات عند تشغيلها: ليست فشلاً
        return $this->run('systemctl', 'is-active', '--quiet', $service)[0] !== 0
            || $this->run('systemctl', 'reload', $service)[0] === 0;
    }

    /**
     * أداة غير موجودة (مسار مطلق) ⇒ تُتخطّى بنجاح. قابلة للتجاوز في الاختبارات.
     *
     * @return array{0: int, 1: string}
     */
    protected function run(string ...$cmd): array
    {
        if ($cmd[0][0] === '/' && !is_executable($cmd[0])) {
            return [0, ''];
        }
        $out  = [];
        $code = 1;
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
        return [$code, trim(implode(' ', array_slice($out, -4)))];
    }

    private function service(): SnapshotService
    {
        return $this->snapshots ?? new SnapshotService(Paths::installDir() . '/snapshots');
    }
}
