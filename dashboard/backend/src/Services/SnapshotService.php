<?php

declare(strict_types=1);

namespace Raad\Services;

use RuntimeException;

/**
 * SnapshotService — creates/restores file backups before any modification.
 *
 * Every Bash module calls backup_file() from common.sh.
 * This PHP service provides the same functionality for PHP-level operations
 * and also exposes snapshot management to the REST API (list, restore, cleanup).
 */
class SnapshotService
{
    /**
     * البادئات المسموح بالاستعادة إليها فقط — يمنع استخدام rollback لكتابة
     * ملفات عشوائية (مثل /root/.ssh/authorized_keys) حتى لو عُبث بسجل change_log.
     */
    public const ALLOWED_TARGET_PREFIXES = [
        '/etc/',
        '/opt/cpanel/',
        '/usr/local/apache/conf/',
        '/var/cpanel/',
    ];

    private string $snapshotsDir;

    /** @var string[] */
    private array $allowedTargetPrefixes;

    /**
     * @param string[]|null $allowedTargetPrefixes للاختبارات فقط — الافتراضي ALLOWED_TARGET_PREFIXES
     */
    public function __construct(
        string $snapshotsDir = '/opt/raad/snapshots',
        ?array $allowedTargetPrefixes = null
    ) {
        $this->snapshotsDir          = rtrim($snapshotsDir, '/');
        // إعدادات الويب سيرفر (ملف واحد من رعد نفسه): المزامنة تلتقط تغيّرها خلال ثوانٍ
        $this->allowedTargetPrefixes = $allowedTargetPrefixes
            ?? [...self::ALLOWED_TARGET_PREFIXES, Paths::installDir() . '/config/webserver.json'];

        if (!is_dir($this->snapshotsDir)) {
            mkdir($this->snapshotsDir, 0700, true);
        }
    }

    /**
     * Create a snapshot of a file before modifying it.
     * Returns the absolute path to the snapshot file.
     *
     * @throws RuntimeException if the file cannot be read or the snapshot cannot be written
     */
    public function createSnapshot(string $filePath): string
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("Cannot snapshot — file not found: {$filePath}");
        }

        $basename     = basename($filePath);
        $timestamp    = time();
        $snapshotName = "{$basename}.{$timestamp}.bak";
        $snapshotPath = "{$this->snapshotsDir}/{$snapshotName}";

        if (!copy($filePath, $snapshotPath)) {
            throw new RuntimeException(
                "Failed to create snapshot of '{$filePath}' at '{$snapshotPath}'"
            );
        }

        chmod($snapshotPath, 0600);
        return $snapshotPath;
    }

    /**
     * Restore a snapshot to its target path.
     *
     * @throws RuntimeException if snapshot or target path is invalid
     */
    public function restoreSnapshot(string $snapshotPath, string $targetPath): bool
    {
        // Security: ensure snapshot is inside the snapshots directory
        $realSnapshot = realpath($snapshotPath);
        $realDir      = realpath($this->snapshotsDir);

        if ($realSnapshot === false || $realDir === false) {
            throw new RuntimeException("Invalid snapshot or snapshots directory path.");
        }

        if (!str_starts_with($realSnapshot, $realDir . '/')) {
            throw new RuntimeException(
                "Security violation: snapshot path is outside snapshots directory."
            );
        }

        if (!is_file($realSnapshot)) {
            throw new RuntimeException("Snapshot file not found: {$snapshotPath}");
        }

        $writePath = $this->validateTargetPath($targetPath);

        // copy() يُعيد false عند الفشل — نُعيده للمستدعي ليتحقق منه (لا نجاح وهمي)
        return @copy($realSnapshot, $writePath);
    }

    /**
     * التحقق من مسار الهدف: مطلق، بدون "..", وضمن ALLOWED_TARGET_PREFIXES
     * (نصياً وبعد حلّ الروابط الرمزية للمجلد/الملف). يُعيد المسار الفعلي للكتابة.
     *
     * @throws RuntimeException
     */
    public function validateTargetPath(string $targetPath): string
    {
        if ($targetPath === '' || $targetPath[0] !== '/' || str_contains($targetPath, "\0")) {
            throw new RuntimeException("Invalid restore target (must be an absolute path): {$targetPath}");
        }

        if (in_array('..', explode('/', $targetPath), true)) {
            throw new RuntimeException("Invalid restore target (contains '..'): {$targetPath}");
        }

        if (!$this->isAllowedTarget($targetPath)) {
            throw new RuntimeException("Restore target is outside the allowed directories: {$targetPath}");
        }

        $targetDir = dirname($targetPath);
        $realDir   = realpath($targetDir);
        if ($realDir === false || !is_dir($realDir)) {
            throw new RuntimeException("Target directory does not exist: {$targetDir}");
        }

        // حلّ الروابط الرمزية: الوجهة الفعلية يجب أن تبقى ضمن القائمة المسموحة
        $resolved = $realDir . '/' . basename($targetPath);
        if (is_link($resolved)) {
            $linkTarget = realpath($resolved);
            if ($linkTarget === false) {
                throw new RuntimeException("Restore target is a dangling symlink: {$targetPath}");
            }
            $resolved = $linkTarget;
        }

        if (!$this->isAllowedTarget($resolved)) {
            throw new RuntimeException("Restore target resolves outside the allowed directories: {$resolved}");
        }

        if (is_dir($resolved)) {
            throw new RuntimeException("Restore target is a directory: {$resolved}");
        }

        return $resolved;
    }

    /** هل يقبل رعد الكتابة إلى هذا المسار؟ (بلا استثناء — لإظهار زر التراجع أو إخفائه) */
    public function isRestorable(string $targetPath): bool
    {
        return $targetPath !== '' && !in_array('..', explode('/', $targetPath), true) && $this->isAllowedTarget($targetPath);
    }

    /** يحذف ملفاً أنشأه رعد. غائب أصلاً = نجاح. */
    public function removeFile(string $targetPath): void
    {
        if (!is_dir(dirname($targetPath)) || (!file_exists($targetPath) && !is_link($targetPath))) {
            return;
        }
        // المسار الفعلي بعد حلّ الروابط يجب أن يبقى ضمن القائمة، والرابط نفسه لا يُتبع
        $this->validateTargetPath($targetPath);
        if (is_link($targetPath) || !@unlink($targetPath)) {
            throw new RuntimeException("Cannot remove file: {$targetPath}");
        }
    }

    /**
     * حالة ملف قبل لمسه (محتوى وصلاحيات) ليُعاد إن فشل التراجع في منتصفه.
     *
     * @return array{path: string, content: string|null, mode: int, uid: int, gid: int}
     */
    public function captureState(string $targetPath): array
    {
        $state = ['path' => $targetPath, 'content' => null, 'mode' => 0, 'uid' => 0, 'gid' => 0];
        if (!is_file($targetPath)) {
            return $state;
        }
        $path    = $this->validateTargetPath($targetPath);
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Cannot read file: {$targetPath}");
        }
        return ['path' => $path, 'content' => $content, 'mode' => fileperms($path) & 07777,
            'uid' => (int) fileowner($path), 'gid' => (int) filegroup($path)];
    }

    /** @param array{path: string, content: string|null, mode: int, uid: int, gid: int} $state */
    public function revertState(array $state): bool
    {
        if ($state['content'] === null) {
            return !is_file($state['path']) || @unlink($state['path']);
        }
        $existed = is_file($state['path']);
        if (@file_put_contents($state['path'], $state['content']) !== strlen($state['content'])) {
            return false;
        }
        if (!$existed) {
            @chown($state['path'], $state['uid']);
            @chgrp($state['path'], $state['gid']);
            @chmod($state['path'], $state['mode']);
        }
        return true;
    }

    private function isAllowedTarget(string $path): bool
    {
        foreach ($this->allowedTargetPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * List all available snapshots, optionally filtered by filename fragment.
     *
     * @return array<int, array{name: string, path: string, size: int, created_at: int}>
     */
    public function listSnapshots(?string $filter = null): array
    {
        $snapshots = [];

        foreach (glob("{$this->snapshotsDir}/*.bak") ?: [] as $path) {
            $name = basename($path);

            if ($filter !== null && !str_contains($name, $filter)) {
                continue;
            }

            $snapshots[] = [
                'name'       => $name,
                'path'       => $path,
                'size'       => (int) filesize($path),
                'created_at' => (int) filemtime($path),
            ];
        }

        // Sort newest first
        usort($snapshots, static fn ($a, $b) => $b['created_at'] <=> $a['created_at']);

        return $snapshots;
    }

    /**
     * Delete snapshots older than $keepDays days.
     * Returns the number of deleted files.
     */
    public function cleanOldSnapshots(int $keepDays = 30): int
    {
        $cutoff  = time() - ($keepDays * 86400);
        $deleted = 0;

        foreach (glob("{$this->snapshotsDir}/*.bak") ?: [] as $path) {
            if (filemtime($path) < $cutoff) {
                unlink($path);
                $deleted++;
            }
        }

        return $deleted;
    }
}
