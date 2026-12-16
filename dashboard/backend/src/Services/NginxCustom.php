<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * NginxCustom — محرر قواعد Nginx الخاصة مع اختبار قبل الحفظ.
 *
 * رعد يولّد كل إعداد Nginx ويعيد توليده كل دقيقة، فتعديل nginx.conf يدوياً يضيع. الملفان
 * المسموح تحريرهما هما نقطتا التوسعة اللتان لا يكتبهما المولّد أبداً:
 *   custom_rules  /etc/nginx/raad/custom_rules.conf        داخل كل server (كل الدومينات)
 *   custom_http   /etc/nginx/conf.d/raad-custom-http.conf  على مستوى http (map، limit_req_zone، upstream)
 *
 * الحفظ: النص يُكتب إلى ملف مرحلي (0600) → nginx_custom.sh ينسخ الأصل احتياطياً، يضع الجديد،
 * يشغّل nginx -t، وعند أي خطأ يعيد الأصل ويُرجع رسالة nginx كما هي. لا حفظ بلا اختبار ناجح.
 */
final class NginxCustom
{
    public const FILES = [
        'custom_rules' => '/etc/nginx/raad/custom_rules.conf',
        'custom_http'  => '/etc/nginx/conf.d/raad-custom-http.conf',
    ];
    public const MAX_BYTES = 262144;
    public const SCRIPT    = 'nginx_custom';

    private string $root;
    private string $stagingDir;

    public function __construct(string $root = '', ?string $stagingDir = null)
    {
        $this->root       = rtrim($root, '/');
        $this->stagingDir = $stagingDir ?? (Paths::installDir() . '/data/staging');
    }

    public static function validKey(mixed $key): string
    {
        if (!is_string($key) || !isset(self::FILES[$key])) {
            throw new \InvalidArgumentException(Lang::t('ملف غير مسموح: custom_rules أو custom_http فقط'));
        }
        return $key;
    }

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        $path = self::FILES[self::validKey($key)];
        $abs  = $this->root . $path;
        $raw  = @is_file($abs) ? @file_get_contents($abs, false, null, 0, self::MAX_BYTES + 1) : '';
        return [
            'file'      => $key,
            'path'      => $path,
            'exists'    => @is_file($abs),
            'content'   => is_string($raw) ? $raw : '',
            'too_large' => is_string($raw) && strlen($raw) > self::MAX_BYTES,
            'nginx'     => @is_executable($this->root . '/usr/sbin/nginx'),
        ];
    }

    /** يتحقق من النص ويكتبه في الملف المرحلي، ويعيد مساره */
    public function stage(string $key, mixed $content): string
    {
        self::validKey($key);
        if (!is_string($content)) {
            throw new \InvalidArgumentException(Lang::t('content مطلوب نصاً'));
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(Lang::t('الملف أكبر من {0} KB', (string) (self::MAX_BYTES / 1024)));
        }
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            throw new \InvalidArgumentException(Lang::t('النص يحتوي بايتات غير صالحة'));
        }
        $content = str_replace("\r\n", "\n", $content);
        if ($content !== '' && !str_ends_with($content, "\n")) {
            $content .= "\n";
        }
        if (!@is_dir($this->stagingDir) && !@mkdir($this->stagingDir, 0700, true)) {
            throw new \RuntimeException(Lang::t('تعذّر إنشاء مجلد staging'));
        }
        @chmod($this->stagingDir, 0700);
        $f   = $this->stagingDir . "/nginx-{$key}.conf";
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        $old = umask(0077);
        $ok  = @file_put_contents($tmp, $content) !== false && @rename($tmp, $f);
        umask($old);
        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException(Lang::t('تعذّرت كتابة الملف المرحلي'));
        }
        return $f;
    }
}
