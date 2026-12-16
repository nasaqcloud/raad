<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * Compatibility — فحص التوافق قبل أي تغيير على سيرفر لا نعرفه (قراءة فقط).
 *
 * رعد يُنشر مجانًا، فسيُثبَّت على سيرفرات فيها Engintron أو Nginx الرسمي من cPanel
 * (ea-nginx) أو LiteSpeed Enterprise. تفعيل نمط Nginx فوق أي منها يعني وكيلين
 * يتنازعان 80/443: أحدهما يفشل في الإقلاع، أو الأسوأ أن يُوجَّه Apache لمنفذ لا يسمعه أحد.
 * لذلك: هذا الفحص يحجب أنماط Nginx حين يجد مديرًا آخر للمنفذين، ويحذّر فقط عند الآثار.
 *
 * المؤشرات ملفات فقط (لا أوامر، لا شبكة) كي يُختبر على جذر وهمي ($root).
 * Nginx الذي ثبّته رعد نفسه لا يُعدّ تعارضًا: لا يحمل أيًّا من هذه المؤشرات.
 */
final class Compatibility
{
    /** الأنظمة المدعومة: ID في /etc/os-release → الإصدارات الرئيسية */
    public const SUPPORTED_OS = [
        'almalinux'  => [8, 9, 10],
        'rocky'      => [8, 9, 10],
        'cloudlinux' => [8, 9, 10],
        'rhel'       => [8, 9, 10],
    ];

    /** الأنماط التي تضع Nginx على 80/443 — كل ما عدا apache_only */
    public const NGINX_PATTERNS = ['nginx_apache', 'nginx_only', 'nginx_litespeed', 'full_hybrid', 'adaptive_mesh'];

    /** الأنماط التجريبية: مخفية ومرفوضة من الـ API حتى يفعّلها المدير صراحة */
    public const EXPERIMENTAL_PATTERNS = ['nginx_only', 'nginx_litespeed', 'full_hybrid', 'adaptive_mesh'];

    public function __construct(private readonly string $root = '')
    {
    }

    /**
     * @return array{os: array<string, mixed>, cpanel_version: ?string, conflicts: list<array<string, string>>, blocks_nginx: bool}
     */
    public function detect(): array
    {
        $conflicts = [];

        // Engintron مُفعَّل: الإضافة مسجّلة في WHM أو واجهتها موجودة
        if ($this->exists('/var/cpanel/apps/engintron.conf') || $this->exists('/usr/local/cpanel/whostmgr/docroot/cgi/engintron.php')) {
            $conflicts[] = $this->conflict('engintron', 'block', Lang::t('Engintron مثبّت'),
                Lang::t('Engintron يدير Nginx على المنفذين 80/443. انقل السيرفر إلى رعد بنقرة («الانتقال إلى رعد» أو raad migrate): نسخة احتياطية كاملة، وتراجع تلقائي عند أي فشل.'));
        } elseif ($this->exists('/usr/local/src/engintron') || $this->exists('/opt/engintron/engintron.sh')) {
            $conflicts[] = $this->conflict('engintron_leftover', 'warn', Lang::t('بقايا Engintron'),
                Lang::t('ملفات Engintron موجودة (/opt/engintron أو /usr/local/src/engintron) لكن الإضافة غير مسجّلة في WHM. غالبًا أُزيل Engintron وبقيت ملفاته.'));
        }

        // Nginx الرسمي من cPanel (ea-nginx)
        if ($this->exists('/etc/nginx/ea-nginx') || $this->exists('/etc/nginx/conf.d/ea-nginx.conf')) {
            $conflicts[] = $this->conflict('ea_nginx', 'block', Lang::t('Nginx من cPanel (ea-nginx) مثبّت'),
                Lang::t('cPanel يدير Nginx بنفسه على هذا السيرفر (ea-nginx). انقله إلى رعد بنقرة («الانتقال إلى رعد» أو raad migrate) مع نسخة احتياطية وتراجع تلقائي، أو استخدم رعد لبقية الأدوات دون تغيير الويب سيرفر.'));
        }

        // LiteSpeed Enterprise يحلّ محل Apache على 80/443. مؤشره إضافة WHM الخاصة به أو مفتاح الترخيص —
        // لا httpd_config.xml وحده: نمط nginx_litespeed التجريبي في رعد يكتبه أيضًا
        if ($this->exists('/usr/local/cpanel/whostmgr/docroot/cgi/lsws') || $this->exists('/usr/local/lsws/conf/license.key')) {
            $conflicts[] = $this->conflict('litespeed_enterprise', 'block', Lang::t('LiteSpeed Enterprise مثبّت'),
                Lang::t('LiteSpeed Enterprise يخدم المواقع مكان Apache. وضع Nginx أمامه غير مدعوم في رعد.'));
        }

        $os = $this->os();
        if (!$os['supported']) {
            $conflicts[] = $this->conflict('os_unsupported', 'warn', Lang::t('نظام تشغيل غير مختبَر'),
                Lang::t('رعد مختبَر على AlmaLinux وRocky وCloudLinux بالإصدارات 8 و9 و10. الأدوات تعمل، لكن غيّر الإعدادات بحذر.'));
        }

        $blocks = false;
        foreach ($conflicts as $c) {
            if ($c['severity'] === 'block') {
                $blocks = true;
            }
        }

        return [
            'os'             => $os,
            'cpanel_version' => $this->firstLine('/usr/local/cpanel/version'),
            'conflicts'      => $conflicts,
            'blocks_nginx'   => $blocks,
        ];
    }

    /**
     * يرفض تفعيل نمط Nginx حين يدير غيرنا المنفذين 80/443. apache_only مسموح دائمًا:
     * هو طريق العودة الآمن، ولا يضع شيئًا على المنفذين غير Apache نفسه.
     *
     * @return list<array<string, string>> التعارضات الحاجبة (فارغة = مسموح)
     */
    public function blockingFor(string $pattern): array
    {
        if (!in_array($pattern, self::NGINX_PATTERNS, true)) {
            return [];
        }
        return array_values(array_filter($this->detect()['conflicts'], static fn(array $c): bool => $c['severity'] === 'block'));
    }

    /** @return array{id: string, version: string, name: string, supported: bool} */
    public function os(): array
    {
        $raw = @file_get_contents($this->root . '/etc/os-release');
        $kv = [];
        if (is_string($raw)) {
            foreach (preg_split('/\R/', $raw) ?: [] as $line) {
                if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $m)) {
                    $kv[$m[1]] = trim($m[2], "\"'");
                }
            }
        }
        $id = strtolower($kv['ID'] ?? '');
        $ver = $kv['VERSION_ID'] ?? '';
        $major = (int) explode('.', $ver)[0];
        return [
            'id'        => $id,
            'version'   => $ver,
            'name'      => $kv['PRETTY_NAME'] ?? ($id !== '' ? "{$id} {$ver}" : 'unknown'),
            'supported' => isset(self::SUPPORTED_OS[$id]) && in_array($major, self::SUPPORTED_OS[$id], true),
        ];
    }

    /** @return array<string, string> */
    private function conflict(string $id, string $severity, string $title, string $detail): array
    {
        return ['id' => $id, 'severity' => $severity, 'title' => $title, 'detail' => $detail];
    }

    private function exists(string $abs): bool
    {
        return file_exists($this->root . $abs);
    }

    private function firstLine(string $abs): ?string
    {
        $raw = @file_get_contents($this->root . $abs);
        if (!is_string($raw)) {
            return null;
        }
        $line = trim(strtok($raw, "\n") ?: '');
        return $line === '' ? null : $line;
    }
}
