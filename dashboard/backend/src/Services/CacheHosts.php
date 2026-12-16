<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;
use RuntimeException;

/**
 * CacheHosts — إعداد الكاش لكل دومين (config/cache_hosts.json).
 *
 *   {"version":1,"hosts":{"a.com":{"cache":"off"},"b.com":{"cache":"ttl","ttl":3600}}}
 *
 * القراءة والتحقق والكتابة الذرّية هنا، والتطبيق في مولّد Nginx (nginx_sync.php:
 * host_cache_decision) الذي يقرأ الملف نفسه. دومين بلا سطر = يتبع إعداد السيرفر العام.
 *
 * المدد قائمة ثابتة لا رقم حر: كل مدة مستعملة موضع مسمّى في locations.conf، فالقائمة
 * تحدّ عددها. TTL_PRESETS يجب أن تطابق HOST_CACHE_TTLS في المولّد (اختبار يقارنهما).
 */
final class CacheHosts
{
    public const TTL_PRESETS = [5, 30, 60, 300, 600, 1800, 3600, 21600, 86400];
    public const MODES = ['default', 'off', 'ttl'];

    public function __construct(private readonly string $file)
    {
    }

    public static function forInstall(?string $installDir = null): self
    {
        return new self(rtrim($installDir ?? Paths::installDir(), '/') . '/config/cache_hosts.json');
    }

    public function file(): string
    {
        return $this->file;
    }

    /**
     * @return array<string, array{cache: string, ttl?: int}>
     */
    public function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $j = json_decode((string) @file_get_contents($this->file), true);
        $hosts = is_array($j) && is_array($j['hosts'] ?? null) ? $j['hosts'] : [];
        $out = [];
        foreach ($hosts as $d => $cfg) {
            try {
                $out[(string) $d] = self::normalize((string) $d, is_array($cfg) ? $cfg : []);
            } catch (InvalidArgumentException) {
                continue; // المولّد يتجاهله بتحذير أيضًا
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * يتحقق ويعيد السطر بصيغته المخزنة.
     *
     * @param array<string, mixed> $cfg
     * @return array{cache: string, ttl?: int}
     */
    public static function normalize(string $domain, array $cfg): array
    {
        if (!CachePurge::validHost(strtolower($domain))) {
            throw new InvalidArgumentException('invalid domain');
        }
        $mode = $cfg['cache'] ?? null;
        if ($mode === 'off') {
            return ['cache' => 'off'];
        }
        if ($mode === 'ttl') {
            $ttl = $cfg['ttl'] ?? null;
            if (!is_int($ttl) || !in_array($ttl, self::TTL_PRESETS, true)) {
                throw new InvalidArgumentException('ttl must be one of: ' . implode(', ', self::TTL_PRESETS));
            }
            return ['cache' => 'ttl', 'ttl' => $ttl];
        }
        throw new InvalidArgumentException('cache must be off or ttl');
    }

    /**
     * يضبط دومينًا: mode = default (يحذف السطر) | off | ttl (مع $ttl من القائمة).
     * يعيد المحتوى السابق (null = لم يكن الملف موجودًا) ليُستعاد عند فشل التطبيق.
     */
    public function set(string $domain, string $mode, ?int $ttl = null): ?string
    {
        $domain = strtolower(trim($domain));
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('mode must be default, off or ttl');
        }
        $all = $this->all();
        if ($mode === 'default') {
            unset($all[$domain]);
            if (!CachePurge::validHost($domain)) {
                throw new InvalidArgumentException('invalid domain');
            }
        } else {
            $all[$domain] = self::normalize($domain, ['cache' => $mode, 'ttl' => $ttl]);
        }
        ksort($all);
        $previous = is_file($this->file) ? (string) file_get_contents($this->file) : null;
        $this->write(json_encode(['version' => 1, 'hosts' => (object) $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return $previous;
    }

    /** إعادة الملف كما كان (null = لم يكن موجودًا) */
    public function restore(?string $previous): void
    {
        if ($previous === null) {
            @unlink($this->file);
            return;
        }
        $this->write($previous);
    }

    private function write(string $content): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("cannot create {$dir}");
        }
        $tmp = $dir . '/.' . basename($this->file) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content) !== strlen($content)) {
            @unlink($tmp);
            throw new RuntimeException('cannot write cache_hosts.json');
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new RuntimeException('cannot replace cache_hosts.json');
        }
    }
}
