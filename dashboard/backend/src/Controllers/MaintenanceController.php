<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\ApiException;
use Raad\Services\AccessLogAnalyzer;
use Raad\Services\CommandRunner;
use Raad\Services\DiskReport;
use Raad\Services\JobRunner;
use Raad\Services\Lang;
use Raad\Services\MailQueue;
use Raad\Services\NginxCustom;
use Raad\Services\SslInventory;
use Raad\Services\SysctlProfile;

/**
 * MaintenanceController — تبويب «الصيانة»: ما كان صاحب السيرفر يحتاج أدوات أخرى من أجله.
 *
 * GET  /api/maint/logs/sources            مصادر سجلات الوصول
 * GET  /api/maint/logs?source=nginx|dom:…  تحليل سجل (قراءة فقط)
 * GET  /api/maint/ssl                     انتهاء الشهادات لكل دومين
 * POST /api/maint/ssl/autossl             تشغيل AutoSSL الآن (مهمة)
 * GET  /api/maint/mail                    طابور Exim
 * POST /api/maint/mail {action[, sender]} flush | rm_frozen | rm_bounces | rm_sender (مهمة)
 * GET  /api/maint/disk                    المساحة وما يمكن استرداده
 * POST /api/maint/disk {target}           تنظيف هدف واحد (مهمة)
 * GET  /api/maint/sysctl                  القيم الحالية مقابل المقترحة
 * POST /api/maint/sysctl {action}         apply | revert
 * GET  /api/maint/nginx-custom?file=…     قراءة ملف القواعد الخاصة
 * POST /api/maint/nginx-custom {file, content}  حفظ بعد nginx -t (422 برسالة nginx عند الرفض)
 *
 * لا قيمة من المستخدم تصل إلى سكربت إلا بعد مطابقتها لقائمة ثابتة أو لنتيجة فحص جديد.
 */
class MaintenanceController
{
    public const MAIL_ACTIONS  = ['flush', 'rm_frozen', 'rm_bounces', 'rm_sender'];
    public const SYSCTL_ACTIONS = ['apply', 'revert'];

    private ?CommandRunner $runner;
    /** @var callable|null fn(): MailQueue */
    private $mailFactory;

    public function __construct(?CommandRunner $runner = null, ?callable $mailFactory = null)
    {
        $this->runner      = $runner;
        $this->mailFactory = $mailFactory;
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner();
    }

    private function mail(): MailQueue
    {
        return $this->mailFactory !== null ? ($this->mailFactory)() : new MailQueue();
    }

    /**
     * @param array<string, mixed> $request
     * @param string[] $args
     * @return array<string, mixed>
     */
    private function exec(array $request, string $script, array $args, string $label): array
    {
        if (JobRunner::isAsyncRequest($request)) {
            $job = (new JobRunner($this->runner()))->startSequence($label, [[
                'script_key' => $script, 'allowed_args' => $args, 'args' => $args, 'label' => $label,
            ]]);
            return ['async' => true, 'success' => true, 'job' => $job];
        }
        return $this->runner()->run($script, $args, $args);
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    private static function body(array $request): array
    {
        return is_array($request['_body'] ?? null) ? $request['_body'] : [];
    }

    // ── سجلات الوصول ────────────────────────────────────────────────────────

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function logSources(array $request): array
    {
        return ['sources' => (new AccessLogAnalyzer())->sources()];
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function logs(array $request): array
    {
        $src = $request['source'] ?? 'nginx';
        if (!is_string($src)) {
            throw new InvalidArgumentException(Lang::t('مصدر سجل غير معروف'));
        }
        return (new AccessLogAnalyzer())->analyze($src);
    }

    // ── SSL ─────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function ssl(array $request): array
    {
        return (new SslInventory())->inventory();
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function autossl(array $request): array
    {
        return $this->exec($request, 'autossl_run', [], Lang::t('تشغيل AutoSSL لكل المستخدمين'));
    }

    // ── البريد ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function mailQueue(array $request): array
    {
        return $this->mail()->summary();
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function mailAction(array $request): array
    {
        $b = self::body($request);
        $action = $b['action'] ?? null;
        if (!is_string($action) || !in_array($action, self::MAIL_ACTIONS, true)) {
            throw new InvalidArgumentException(Lang::t('action يجب أن يكون flush أو rm_frozen أو rm_bounces أو rm_sender'));
        }
        $args  = [$action];
        $label = match ($action) {
            'flush'      => Lang::t('تسليم طابور البريد الآن'),
            'rm_frozen'  => Lang::t('حذف الرسائل المجمّدة'),
            'rm_bounces' => Lang::t('حذف الارتدادات العالقة'),
            default      => '',
        };
        if ($action === 'rm_sender') {
            $sender = self::mailSender($b['sender'] ?? null, $this->mail()->summary());
            $args[] = $sender;
            $label  = Lang::t('حذف رسائل {0} من الطابور', $sender);
        }
        return $this->exec($request, 'mail_queue', $args, $label);
    }

    /**
     * المرسل المطلوب حذف رسائله يجب أن يكون في قائمة أكثر المرسلين في الطابور الحالي.
     *
     * @param array<string, mixed> $summary
     */
    public static function mailSender(mixed $sender, array $summary): string
    {
        if (!is_string($sender) || preg_match(MailQueue::SENDER_RE, $sender) !== 1) {
            throw new InvalidArgumentException(Lang::t('عنوان المرسل غير صالح'));
        }
        foreach ($summary['top_senders'] ?? [] as $s) {
            if (($s['name'] ?? null) === strtolower($sender) && ($s['removable'] ?? false) === true) {
                return (string) $s['name'];
            }
        }
        throw new ApiException(Lang::t('{0} ليس بين أكثر المرسلين في الطابور الحالي', $sender), 409);
    }

    // ── القرص ───────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function disk(array $request): array
    {
        return (new DiskReport())->report();
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function diskClean(array $request): array
    {
        $t = self::body($request)['target'] ?? null;
        if (!is_string($t) || !in_array($t, DiskReport::TARGETS, true)) {
            throw new InvalidArgumentException(Lang::t('هدف تنظيف غير معروف'));
        }
        $t = DiskReport::TARGETS[array_search($t, DiskReport::TARGETS, true)];
        return $this->exec($request, 'disk_cleanup', [$t], Lang::t('تنظيف القرص: {0}', $t));
    }

    // ── sysctl ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function sysctl(array $request): array
    {
        return (new SysctlProfile())->status();
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function sysctlAction(array $request): array
    {
        $a = self::body($request)['action'] ?? null;
        if (!is_string($a) || !in_array($a, self::SYSCTL_ACTIONS, true)) {
            throw new InvalidArgumentException(Lang::t('action يجب أن يكون apply أو revert'));
        }
        $changes = [];
        if ($a === 'revert') {
            $args = ['revert'];
        } else {
            $changes = (new SysctlProfile())->status()['changes'];
            if ($changes === []) {
                throw new ApiException(Lang::t('كل القيم مضبوطة أصلاً — لا شيء لتطبيقه'), 409);
            }
            $args = SysctlProfile::args($changes);
        }
        $r = $this->runner()->run('sysctl_tune', $args, $args);
        if (!$r['success']) {
            throw new ApiException(Lang::t('فشل ضبط النواة — راجع المخرجات'), 500,
                ['output' => $r['output'], 'exit_code' => $r['exit_code']]);
        }
        return $r + ['action' => $a, 'changes' => $changes];
    }

    // ── قواعد Nginx الخاصة ─────────────────────────────────────────────────

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function nginxCustom(array $request): array
    {
        return (new NginxCustom())->get(NginxCustom::validKey($request['file'] ?? 'custom_rules'));
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    public function nginxCustomSave(array $request): array
    {
        $b   = self::body($request);
        $key = NginxCustom::validKey($b['file'] ?? null);
        (new NginxCustom())->stage($key, $b['content'] ?? null);
        $r = $this->runner()->run(NginxCustom::SCRIPT, [$key], [$key]);
        if (!$r['success']) {
            throw new ApiException(Lang::t('رفض nginx -t القواعد — لم يُحفظ شيء والإعداد السابق يعمل'), 422,
                ['output' => $r['output'], 'exit_code' => $r['exit_code']]);
        }
        return $r + ['file' => $key];
    }
}
