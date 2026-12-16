<?php

declare(strict_types=1);

namespace Raad\Services;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * DiskReport — أين ذهبت مساحة القرص، وكم يمكن استرداده بأمان (قراءة فقط).
 *
 * الأهداف القابلة للتنظيف هنا هي نفسها في modules/maintenance/disk_cleanup.sh وبنفس المعايير
 * بالضبط (tests/test_modules.sh يتحقق من التطابق على شجرة وهمية): ما يقدّره هذا الملف هو ما
 * سيحذفه السكربت، لا أكثر.
 *
 *   journal         سجلات systemd فوق 200 MB (journalctl --vacuum-size)
 *   pkg_cache       كاش dnf/yum (dnf clean all)
 *   rotated_logs    سجلات مدوّرة/مضغوطة أقدم من 7 أيام في /var/log وأرشيف cPanel
 *   tmp             ملفات /tmp و/var/tmp لم تُقرأ ولم تُعدَّل منذ 10 أيام
 *   core_dumps      تفريغات الانهيار في /var/lib/systemd/coredump
 *   raad_snapshots  نسخ رعد الاحتياطية الأقدم من 30 يوماً (التراجع عن تغييرات أقدم يصبح غير ممكن)
 */
final class DiskReport
{
    public const TARGETS = ['journal', 'pkg_cache', 'rotated_logs', 'tmp', 'core_dumps', 'raad_snapshots'];
    public const JOURNAL_KEEP     = 209715200;   // 200 MB
    public const LOG_DAYS         = 7;
    public const TMP_DAYS         = 10;
    public const SNAPSHOT_DAYS    = 30;
    public const MAX_FILES        = 200000;
    public const BIG_LOGS         = 10;

    public const LOG_DIRS      = ['/var/log', '/usr/local/cpanel/logs/archive'];
    public const TMP_DIRS      = ['/tmp', '/var/tmp'];
    public const CACHE_DIRS    = ['/var/cache/dnf', '/var/cache/yum'];
    public const COREDUMP_DIR  = '/var/lib/systemd/coredump';
    public const BIG_LOG_DIRS  = ['/var/log', '/etc/apache2/logs', '/usr/local/cpanel/logs'];
    /** اسم ملف سجل مدوَّر: مضغوط، أو لاحقة تاريخ، أو رقم تدوير */
    public const ROTATED_RE    = '/(\.(gz|xz|bz2|zst)|[-.]\d{8}|\.\d+)$/';

    private string $root;
    private int $now;
    private string $snapshots;
    /** @var callable fn(string[] $argv): ?string */
    private $exec;

    public function __construct(string $root = '', ?int $now = null, ?string $snapshotsDir = null, ?callable $exec = null)
    {
        $this->root      = rtrim($root, '/');
        $this->now       = $now ?? time();
        $this->snapshots = $snapshotsDir ?? (Paths::installDir() . '/snapshots');
        $this->exec      = $exec ?? static function (array $argv): ?string {
            if (!is_executable($argv[0])) {
                return null;
            }
            $out = @shell_exec((is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 15 ' : '')
                . implode(' ', array_map('escapeshellarg', $argv)) . ' 2>/dev/null');
            return is_string($out) ? $out : null;
        };
    }

    private function p(string $abs): string
    {
        return $this->root . $abs;
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        $targets = [];
        foreach (self::TARGETS as $t) {
            $targets[$t] = $this->estimate($t);
        }
        return [
            'mounts'      => $this->mounts(),
            'targets'     => $targets,
            'reclaimable' => array_sum(array_column($targets, 'bytes')),
            'big_logs'    => $this->bigLogs(),
        ];
    }

    /** @return array{bytes: int, files: int, available: bool} */
    public function estimate(string $target): array
    {
        $r = ['bytes' => 0, 'files' => 0, 'available' => true];
        switch ($target) {
            case 'journal':
                $out = ($this->exec)(['/usr/bin/journalctl', '--disk-usage']);
                if ($out === null || !preg_match('/take up ([\d.]+)([KMGT]?)/i', $out, $m)) {
                    return ['bytes' => 0, 'files' => 0, 'available' => false];
                }
                $mul = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, 'T' => 1099511627776][strtoupper($m[2])];
                $r['bytes'] = max(0, (int) ((float) $m[1] * $mul) - self::JOURNAL_KEEP);
                return $r;
            case 'pkg_cache':
                foreach (self::CACHE_DIRS as $d) {
                    $this->walk($this->p($d), static fn () => true, $r);
                }
                return $r;
            case 'rotated_logs':
                foreach (self::LOG_DIRS as $d) {
                    $this->walk($this->p($d), fn (\SplFileInfo $f) => preg_match(self::ROTATED_RE, $f->getFilename()) === 1
                        && $this->ageDays($f->getMTime()) > self::LOG_DAYS, $r);
                }
                return $r;
            case 'tmp':
                foreach (self::TMP_DIRS as $d) {
                    $this->walk($this->p($d), fn (\SplFileInfo $f) => $this->ageDays($f->getATime()) > self::TMP_DAYS
                        && $this->ageDays($f->getMTime()) > self::TMP_DAYS, $r, 'systemd-private-');
                }
                return $r;
            case 'core_dumps':
                $this->walk($this->p(self::COREDUMP_DIR), static fn () => true, $r);
                return $r;
            case 'raad_snapshots':
                $this->walk($this->snapshots, fn (\SplFileInfo $f) => $this->ageDays($f->getMTime()) > self::SNAPSHOT_DAYS, $r);
                return $r;
        }
        throw new \InvalidArgumentException(Lang::t('هدف تنظيف غير معروف'));
    }

    /** نفس تقريب find -mtime +N: الأيام الكاملة منذ آخر تعديل */
    private function ageDays(int $t): int
    {
        return intdiv(max(0, $this->now - $t), 86400);
    }

    /**
     * يمشي الملفات العادية (لا يتبع الروابط الرمزية ولا يعبر إلى نظام ملفات آخر)، ويجمع ما يطابق.
     *
     * @param array{bytes: int, files: int, available: bool} $r
     */
    private function walk(string $dir, callable $match, array &$r, ?string $prunePrefix = null): void
    {
        if (!@is_dir($dir) || is_link($dir)) {
            return;
        }
        $dev = @stat($dir)['dev'] ?? null;
        try {
            $it = new RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $f) use ($prunePrefix, $dev): bool {
                        if ($f->isLink()) {
                            return false;
                        }
                        if ($f->isDir()) {
                            if ($prunePrefix !== null && str_starts_with($f->getFilename(), $prunePrefix)) {
                                return false;
                            }
                            return $dev === null || (@stat($f->getPathname())['dev'] ?? $dev) === $dev;
                        }
                        return true;
                    }
                ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            $seen = 0;
            foreach ($it as $f) {
                if (++$seen > self::MAX_FILES) {
                    break;
                }
                if ($f->isFile() && $match($f)) {
                    $r['files']++;
                    $r['bytes'] += (int) $f->getSize();
                }
            }
        } catch (Throwable) {
            // مجلد غير مقروء — التقدير جزئي
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function mounts(): array
    {
        $out = ($this->exec)(['/usr/bin/df', '-PB1', '-x', 'tmpfs', '-x', 'devtmpfs', '-x', 'overlay', '-x', 'squashfs']);
        $rows = [];
        foreach (explode("\n", (string) $out) as $i => $l) {
            $c = preg_split('/\s+/', trim($l));
            if ($i === 0 || !is_array($c) || count($c) < 6 || !ctype_digit($c[1])) {
                continue;
            }
            $size = (int) $c[1];
            $used = (int) $c[2];
            $rows[] = ['mount' => $c[5], 'device' => $c[0], 'size' => $size, 'used' => $used, 'avail' => (int) $c[3],
                       'used_pct' => $size > 0 ? round($used / $size * 100, 1) : null];
        }
        return $rows;
    }

    /** أكبر ملفات السجل الحالية (معلومة فقط — لا تُحذف تلقائياً) @return array<int, array<string, mixed>> */
    public function bigLogs(): array
    {
        $all = [];
        foreach (self::BIG_LOG_DIRS as $d) {
            $r = ['bytes' => 0, 'files' => 0, 'available' => true];
            $dir = $this->p($d);
            if (!@is_dir($dir)) {
                continue;
            }
            try {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
                $n = 0;
                foreach ($it as $f) {
                    if (++$n > self::MAX_FILES) {
                        break;
                    }
                    if ($f->isFile() && !$f->isLink() && $f->getSize() >= 52428800) {
                        $all[substr($f->getPathname(), strlen($this->root))] = (int) $f->getSize();
                    }
                }
            } catch (Throwable) {
            }
            unset($r);
        }
        arsort($all);
        $o = [];
        foreach (array_slice($all, 0, self::BIG_LOGS, true) as $path => $size) {
            $o[] = ['path' => (string) $path, 'bytes' => $size];
        }
        return $o;
    }
}
