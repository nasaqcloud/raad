<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * UpdateCheck — هل يوجد إصدار أحدث من رعد؟ (قراءة فقط — التثبيت في modules/maintenance/self_update.sh)
 *
 * يقرأ ملف VERSION المنشور بجانب الحزمة (package.sh يرفعه مع raad-latest.tar.gz)،
 * ويحفظ النتيجة 12 ساعة في data/update_check.json كي لا تتصل كل زيارة للوحة بالشبكة.
 * فشل الشبكة ليس خطأً في اللوحة: يُعاد error نصًّا وتبقى بقية الصفحة سليمة.
 *
 * المصدر: [update] url في config/plugin.conf، وإلا DEFAULT_URL.
 */
final class UpdateCheck
{
    public const DEFAULT_URL = 'https://nasaqcloud.com/downloads/raad';
    public const TTL_SECONDS = 43200;

    /** @var callable(string): ?string */
    private $fetch;

    /**
     * @param ?callable(string): ?string $fetch للاختبارات: يعيد نص الرابط أو null عند الفشل
     */
    public function __construct(private readonly ?string $installDir = null, ?callable $fetch = null)
    {
        $this->fetch = $fetch ?? static function (string $url): ?string {
            $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => false,
                'header' => "User-Agent: raad-update-check\r\n"]]);
            $body = @file_get_contents($url, false, $ctx);
            return is_string($body) ? $body : null;
        };
    }

    /** @return array<string, mixed> */
    public function get(bool $refresh = false): array
    {
        $dir = $this->installDir ?? Paths::installDir();
        $current = self::firstVersion((string) @file_get_contents($dir . '/VERSION'));
        $url = $this->baseUrl($dir);
        $cacheFile = $dir . '/data/update_check.json';

        $cached = null;
        if (!$refresh && is_file($cacheFile)) {
            $c = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($c) && isset($c['checked_at']) && time() - (int) $c['checked_at'] < self::TTL_SECONDS && ($c['url'] ?? '') === $url) {
                $cached = $c;
            }
        }

        if ($cached === null) {
            $body = ($this->fetch)($url . '/VERSION');
            $latest = $body !== null ? self::firstVersion($body) : null;
            $cached = [
                'checked_at' => time(),
                'url'        => $url,
                'latest'     => $latest,
                'error'      => $latest === null ? Lang::t('تعذّر الوصول إلى {0}', $url . '/VERSION') : null,
            ];
            if (is_dir($dir . '/data')) {
                @file_put_contents($cacheFile, json_encode($cached), LOCK_EX);
                @chmod($cacheFile, 0600);
            }
        }

        $latest = $cached['latest'] ?? null;
        $last   = json_decode((string) @file_get_contents($dir . '/data/self_update.json'), true);
        return [
            'dev_build'        => is_file($dir . '/data/dev_build'),
            'can_rollback'     => (glob($dir . '/backups/self/raad-*.tar.gz') ?: []) !== [],
            'last'             => is_array($last) ? $last : null,
            'current'          => $current,
            'latest'           => $latest,
            'update_available' => $current !== null && $latest !== null && version_compare($latest, $current, '>'),
            'checked_at'       => date('c', (int) $cached['checked_at']),
            'error'            => $cached['error'] ?? null,
            // يعمل من أي إصدار مثبّت، حتى ما قبل «raad update»
            'command'          => 'curl -sSL ' . $url . '/raad.sh | bash',
        ];
    }

    private function baseUrl(string $dir): string
    {
        $ini = @parse_ini_file($dir . '/config/plugin.conf', true, INI_SCANNER_RAW);
        $url = is_array($ini) ? (string) ($ini['update']['url'] ?? '') : '';
        // https فقط، بلا مسافات أو اقتباسات — قيمة الإعداد تُعرض في أمر يُنسخ إلى الطرفية
        if (!preg_match('#^https://[A-Za-z0-9.-]+(/[A-Za-z0-9._~/-]*)?$#', $url)) {
            $url = self::DEFAULT_URL;
        }
        return rtrim($url, '/');
    }

    private static function firstVersion(string $raw): ?string
    {
        $line = trim(strtok($raw, "\n") ?: '');
        return preg_match('/^\d+\.\d+\.\d+$/', $line) ? $line : null;
    }
}
