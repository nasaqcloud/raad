<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * SysctlProfile — ضبط نواة لينكس لسيرفر ويب (شبكة + ذاكرة + ملفات).
 *
 * كل مفتاح له قاعدة لا قيمة مفروضة: min (ارفع إن كان أقل فقط)، max (اخفض إن كان أعلى فقط)،
 * exact، أو range. سيرفر ضبطه صاحبه أعلى من اقتراحنا لا نلمسه. BBR يُقترح فقط إن كانت
 * النواة تعرضه في tcp_available_congestion_control (وإلا أي كتابة تفشل).
 *
 * التطبيق عبر modules/maintenance/sysctl_tune.sh: يحفظ القيم الحالية أولاً ثم يكتب
 * /etc/sysctl.d/90-raad.conf ويطبّقه؛ revert يعيد القيم المحفوظة ويحذف الملف.
 */
final class SysctlProfile
{
    public const CONF = '/etc/sysctl.d/90-raad.conf';

    /** [rule, value, why] — يجب أن تطابق قائمة sysctl_tune.sh البيضاء */
    public const KEYS = [
        'net.core.somaxconn'               => ['min', '4096', 'طابور الاتصالات المنتظرة لكل منفذ. القيمة القديمة 128 تُسقط اتصالات تحت ذروة زيارات أو هجوم.'],
        'net.ipv4.tcp_max_syn_backlog'     => ['min', '8192', 'اتصالات نصف مفتوحة (SYN) قبل الإسقاط — يحمي من موجات SYN.'],
        'net.core.netdev_max_backlog'      => ['min', '16384', 'حزم تنتظر المعالجة عند بطاقة الشبكة قبل الإسقاط.'],
        'net.ipv4.tcp_fin_timeout'         => ['max', '15', 'مدة بقاء الاتصال المغلق في FIN_WAIT_2 (الافتراضي 60 ث) — تقليلها يحرّر المنافذ والذاكرة أسرع.'],
        'net.ipv4.tcp_tw_reuse'            => ['exact', '1', 'إعادة استعمال منافذ TIME_WAIT للاتصالات الصادرة (Nginx → Apache، PHP → MySQL/Redis).'],
        'net.ipv4.ip_local_port_range'     => ['range', '10240 65535', 'نطاق المنافذ المحلية للاتصالات الصادرة — أوسع = لا نفاد منافذ بين Nginx وApache.'],
        'net.ipv4.tcp_slow_start_after_idle' => ['exact', '0', 'لا يعيد بدء TCP من الصفر بعد ثانية خمول في اتصالات keep-alive وHTTP/2.'],
        'net.ipv4.tcp_syncookies'          => ['exact', '1', 'حماية من إغراق SYN.'],
        'net.ipv4.tcp_mtu_probing'         => ['exact', '1', 'يتجنب انقطاع الاتصالات خلف شبكات MTU صغيرة (VPN، بعض مزوّدي الجوال).'],
        'net.core.default_qdisc'           => ['exact', 'fq', 'مجدول الحزم المطلوب لعمل BBR بشكل صحيح.'],
        'net.ipv4.tcp_congestion_control'  => ['exact', 'bbr', 'BBR من Google: سرعة أعلى وزمن أقل للزوار البعيدين وعلى الشبكات المزدحمة.'],
        'vm.swappiness'                    => ['max', '10', 'لا ينقل ذاكرة MySQL وPHP إلى swap إلا عند الضرورة (الافتراضي 30–60).'],
        'fs.file-max'                      => ['min', '2097152', 'الحد الأقصى للملفات المفتوحة على مستوى النظام.'],
        'fs.inotify.max_user_watches'      => ['min', '524288', 'مراقبة الملفات لأدوات النسخ الاحتياطي ومزامنة cPanel ومراقبة الأمان.'],
    ];
    /** المفاتيح التي تتطلب BBR متاحاً */
    public const BBR_KEYS = ['net.core.default_qdisc', 'net.ipv4.tcp_congestion_control'];

    private string $root;

    public function __construct(string $root = '')
    {
        $this->root = rtrim($root, '/');
    }

    private function read(string $key): ?string
    {
        $f = $this->root . '/proc/sys/' . str_replace('.', '/', $key);
        $v = @file_get_contents($f);
        return is_string($v) ? trim(preg_replace('/\s+/', ' ', $v) ?? $v) : null;
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $bbr  = str_contains(' ' . ($this->read('net.ipv4.tcp_available_congestion_control') ?? '') . ' ', ' bbr ')
            || $this->read('net.ipv4.tcp_congestion_control') === 'bbr';
        $rows = [];
        $changes = [];
        foreach (self::KEYS as $k => [$rule, $want, $why]) {
            $cur = $this->read($k);
            $avail = $cur !== null && (!in_array($k, self::BBR_KEYS, true) || $bbr);
            $target = $avail ? self::target($rule, $want, $cur) : null;
            $rows[] = ['key' => $k, 'current' => $cur, 'recommended' => $target ?? $want, 'rule' => $rule,
                       'why' => Lang::t($why), 'available' => $avail, 'change' => $target !== null && $target !== $cur];
            if ($target !== null && $target !== $cur) {
                $changes[$k] = $target;
            }
        }
        return [
            'keys'      => $rows,
            'changes'   => $changes,
            'bbr'       => $bbr,
            'applied'   => @is_file($this->root . self::CONF),
            'writable'  => @is_writable($this->root . '/proc/sys/net/core/somaxconn'),
        ];
    }

    /** القيمة المطلوبة بحسب القاعدة — أو القيمة الحالية إن كانت تحقق القاعدة أصلاً */
    public static function target(string $rule, string $want, string $cur): string
    {
        return match ($rule) {
            'min'   => (is_numeric($cur) && (int) $cur >= (int) $want) ? $cur : $want,
            'max'   => (is_numeric($cur) && (int) $cur <= (int) $want) ? $cur : $want,
            'range' => self::rangeOk($cur, $want) ? $cur : $want,
            default => $want,
        };
    }

    /** نطاق الحالي يشمل المطلوب (أدنى أقل أو مساوٍ، أعلى أكبر أو مساوٍ) */
    private static function rangeOk(string $cur, string $want): bool
    {
        $c = array_map('intval', preg_split('/\s+/', trim($cur)) ?: []);
        $w = array_map('intval', preg_split('/\s+/', trim($want)) ?: []);
        return count($c) === 2 && $c[0] <= $w[0] && $c[1] >= $w[1];
    }

    /**
     * وسائط sysctl_tune.sh apply: key=value من التغييرات المحسوبة هنا فقط.
     *
     * @param array<string, string> $changes
     * @return string[]
     */
    public static function args(array $changes): array
    {
        $a = ['apply'];
        foreach ($changes as $k => $v) {
            if (!isset(self::KEYS[$k]) || !preg_match('/^[a-z0-9]+( [0-9]+)?$/', $v)) {
                throw new \InvalidArgumentException(Lang::t('قيمة sysctl غير مقبولة: {0}', $k));
            }
            $a[] = "{$k}={$v}";
        }
        return $a;
    }
}
