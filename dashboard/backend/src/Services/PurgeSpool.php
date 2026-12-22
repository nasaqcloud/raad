<?php

declare(strict_types=1);

namespace Raad\Services;

use InvalidArgumentException;

/**
 * PurgeSpool — طلبات المسح من مواقع العملاء (إضافة «Raad Cache Helper» لووردبريس).
 *
 * ملفات الكاش ملك root، وموقع العميل يعمل بصلاحية مستخدم cPanel. القناة الوحيدة بينهما
 * مجلد محلي: /var/spool/raad-purge (root:root 1733 — كـ /tmp: يكتب فيه الجميع، ولا يحذف
 * أو يعيد تسمية ملف إلا صاحبه). الإضافة تكتب فيه طلبًا JSON، ووحدة systemd من نوع path
 * تشغّل هذا المعالج فور ظهوره (والـ cron كل دقيقة شبكة أمان).
 *
 * المصادقة من النواة لا من توكن: مالك الملف (uid) هو هوية الطالب، ولا يُمسح إلا دومين
 * يملكه هذا المستخدم في /etc/userdatadomains (أو www. منه). الطلب محلي بالضرورة: لا شبكة.
 *
 * root يقرأ ملفًا كتبه مستخدم: lstat أولًا (ملف عادي، لا رابط رمزي)، ثم فتح ومطابقة
 * inode بـ fstat، وحد للحجم. الحذف بعدها داخل مجلد لا يملكه إلا root، فلا سباق.
 *
 * صيغة الطلب:  {"v":1, "urls":["https://a.com/post/"], "hosts":["a.com"]}
 *   urls  ← مسح الروابط بعينها (كل نسخها)
 *   hosts ← مسح كل كاش الدومين (محدود بمرة كل HOST_INTERVAL ثانية لكل دومين)
 */
final class PurgeSpool
{
    public const MAX_BYTES = 65536;
    public const MAX_FILES = 200;
    public const MAX_SCAN = 5000;
    public const STRAY_AGE = 60;
    public const MAX_URLS = 200;
    public const MAX_HOSTS = 20;
    public const HOST_INTERVAL = 30;

    public function __construct(
        private readonly CachePurge $purge,
        private readonly string $spoolDir = '/var/spool/raad-purge',
        private readonly string $userdataDomains = '/etc/userdatadomains',
        private readonly string $stateDir = '/run/raad-purge',
        private readonly string $passwdFile = '/etc/passwd',
        private readonly int $strayAge = self::STRAY_AGE,
        private readonly ?BarqPurge $barq = null,
    ) {
    }

    /**
     * يعالج كل الطلبات الحالية ويحذفها (الصالح وغير الصالح).
     *
     * @return list<array<string, mixed>> سطر لكل طلب
     */
    public function process(): array
    {
        $out = [];
        if (!is_dir($this->spoolDir) || is_link($this->spoolDir)) {
            return $out;
        }
        $dh = @opendir($this->spoolDir);
        if ($dh === false) {
            return $out;
        }
        $n = 0;
        $seen = 0;
        while (($name = readdir($dh)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (++$seen > self::MAX_SCAN) {
                break; // البقية في الدورة التالية
            }
            $path = $this->spoolDir . '/' . $name;
            if ($name[0] === '.' || !str_ends_with($name, '.json')) {
                $this->sweepStray($path, $this->strayAge);
                continue;
            }
            if (++$n > self::MAX_FILES) {
                break;
            }
            $res = ['file' => $name];
            try {
                [$uid, $raw] = $this->readSafely($path);
                $res['uid'] = $uid;
                $res += $this->handle($uid, $raw);
            } catch (InvalidArgumentException $e) {
                $res['error'] = $e->getMessage();
            }
            if (!@unlink($path)) {
                $this->sweepStray($path, 0); // مجلد باسم x.json مثلًا
            }
            $out[] = $res;
        }
        closedir($dh);
        return $out;
    }

    /** هل بقي في الطابور شيء (طلب أو ملف مؤقت في طريقه)؟ */
    public function pending(): bool
    {
        $dh = @opendir($this->spoolDir);
        if ($dh === false) {
            return false;
        }
        $found = false;
        while (($name = readdir($dh)) !== false) {
            if ($name !== '.' && $name !== '..') {
                $found = true;
                break;
            }
        }
        closedir($dh);
        return $found;
    }

    /**
     * ما ليس طلبًا (ملف مؤقت لم يكتمل، مجلد، FIFO…) يُحذف بعد STRAY_AGE ثانية: وحدة systemd
     * تراقب «المجلد غير فارغ»، فملف منسي واحد يبقيها تدور. العمر من ctime (لا يضبطه المستخدم).
     * unlink/rmdir داخل مجلد يملكه root لا يتبعان رابطًا؛ والمجلد غير الفارغ يُترك لـ rm
     * (يعمل بـ openat/unlinkat فلا سباق روابط رمزية فيه).
     */
    private function sweepStray(string $path, int $minAge): void
    {
        $st = @lstat($path);
        if ($st === false || time() - (int) $st['ctime'] < $minAge) {
            return;
        }
        if (($st['mode'] & 0170000) !== 0040000) {
            @unlink($path);
            return;
        }
        if (!@rmdir($path) && is_executable('/bin/rm')) {
            exec('/bin/rm -rf --one-file-system -- ' . escapeshellarg($path) . ' 2>/dev/null');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(int $uid, string $raw): array
    {
        $req = json_decode($raw, true);
        if (!is_array($req)) {
            throw new InvalidArgumentException('request is not JSON');
        }
        $user = $this->userFor($uid);
        $owned = $uid === 0 ? null : $this->ownedHosts($user);
        if ($owned === []) {
            throw new InvalidArgumentException("user {$user} owns no domains");
        }

        $urls = is_array($req['urls'] ?? null) ? array_slice(array_values($req['urls']), 0, self::MAX_URLS) : [];
        $hosts = is_array($req['hosts'] ?? null) ? array_slice(array_values($req['hosts']), 0, self::MAX_HOSTS) : [];
        $res = ['user' => $user, 'urls' => 0, 'deleted' => 0, 'denied' => [], 'throttled' => []];

        $purged = [];
        foreach ($urls as $u) {
            if (!is_string($u)) {
                continue;
            }
            try {
                $p = CachePurge::parseUrl($u);
            } catch (InvalidArgumentException) {
                $res['denied'][] = substr($u, 0, 200);
                continue;
            }
            if ($owned !== null && !isset($owned[$p['host']])) {
                $res['denied'][] = $p['host'];
                continue;
            }
            $r = $this->purge->purgeUrl($u);
            $purged[] = $u;
            $res['urls']++;
            $res['deleted'] += $r['deleted'];
        }

        $allowed = [];
        foreach ($hosts as $h) {
            $h = is_string($h) ? strtolower(trim($h)) : '';
            if (!CachePurge::validHost($h) || ($owned !== null && !isset($owned[$h]))) {
                $res['denied'][] = substr($h, 0, 200);
                continue;
            }
            if (!$this->hostSlotFree($h)) {
                $res['throttled'][] = $h;
                continue;
            }
            $allowed[] = $h;
            // الدومين وwww منه: الموقع نفسه، والزائر قد يأتي بأيهما
            if (!str_starts_with($h, 'www.') && ($owned === null || isset($owned['www.' . $h]))) {
                $allowed[] = 'www.' . $h;
            }
        }
        if ($allowed !== []) {
            $r = $this->purge->purgeHosts(array_values(array_unique($allowed)));
            $res['hosts'] = array_values(array_unique($allowed));
            $res['deleted'] += $r['deleted'];
        }
        // بعد فحص الملكية أعلاه فقط: لا يصل المحرك إلا رابط أو دومين يملكه صاحب الطلب
        if ($this->barq !== null) {
            $b = array_filter([
                $purged !== [] ? $this->barq->urls($purged) : null,
                $allowed !== [] ? $this->barq->hosts($res['hosts']) : null,
            ]);
            if ($b !== []) {
                $res['barq'] = in_array(BarqPurge::FAILED, $b, true) ? BarqPurge::FAILED : reset($b);
            }
        }
        $res['denied'] = array_values(array_unique($res['denied']));
        return $res;
    }

    /**
     * الدومينات التي يملكها مستخدم cPanel (كل الأنواع: main/addon/sub/parked) + www. منها.
     *
     * @return array<string, true>
     */
    public function ownedHosts(string $user): array
    {
        $out = [];
        $fh = @fopen($this->userdataDomains, 'r');
        if ($fh === false) {
            return $out;
        }
        while (($line = fgets($fh)) !== false) {
            $p = strpos($line, ': ');
            if ($p === false) {
                continue;
            }
            $domain = strtolower(substr($line, 0, $p));
            $fields = explode('==', trim(substr($line, $p + 2)));
            if (($fields[0] ?? '') !== $user || !CachePurge::validHost($domain)) {
                continue;
            }
            $out[$domain] = true;
            if (!str_starts_with($domain, 'www.')) {
                $out['www.' . $domain] = true;
            }
        }
        fclose($fh);
        return $out;
    }

    /** اسم المستخدم لـ uid من /etc/passwd (لا امتداد posix مطلوب) */
    public function userFor(int $uid): string
    {
        $fh = @fopen($this->passwdFile, 'r');
        if ($fh !== false) {
            while (($line = fgets($fh)) !== false) {
                $f = explode(':', $line);
                if (isset($f[2]) && (string) $uid === $f[2]) {
                    fclose($fh);
                    return $f[0];
                }
            }
            fclose($fh);
        }
        throw new InvalidArgumentException("unknown uid {$uid}");
    }

    /**
     * يقرأ ملف الطلب دون اتباع رابط رمزي، ويعيد [مالكه، محتواه].
     *
     * @return array{0: int, 1: string}
     */
    private function readSafely(string $path): array
    {
        $st = @lstat($path);
        if ($st === false || ($st['mode'] & 0170000) !== 0100000) {
            throw new InvalidArgumentException('not a regular file');
        }
        if ($st['size'] > self::MAX_BYTES) {
            throw new InvalidArgumentException('request too large');
        }
        // n = O_NONBLOCK: لو استُبدل الملف بـ FIFO بعد lstat لا يعلّق الفتح (ثم يرفضه فحص inode)
        $fh = @fopen($path, 'rbn');
        if ($fh === false) {
            throw new InvalidArgumentException('cannot open request');
        }
        $fst = fstat($fh);
        // استُبدل الملف بين lstat و fopen (رابط إلى ملف آخر)؟ ⇒ نرفض
        if ($fst === false || $fst['ino'] !== $st['ino'] || $fst['dev'] !== $st['dev']) {
            fclose($fh);
            throw new InvalidArgumentException('request changed while reading');
        }
        $raw = (string) fread($fh, self::MAX_BYTES + 1);
        fclose($fh);
        if (strlen($raw) > self::MAX_BYTES) {
            throw new InvalidArgumentException('request too large');
        }
        return [(int) $st['uid'], $raw];
    }

    /** مسح دومين كامل يمر على كل ملفات الكاش — مرة كل HOST_INTERVAL ثانية لكل دومين */
    private function hostSlotFree(string $host): bool
    {
        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0700, true) && !is_dir($this->stateDir)) {
            return true;
        }
        $f = $this->stateDir . '/host-' . md5($host);
        clearstatcache(true, $f);
        $last = @filemtime($f);
        if ($last !== false && time() - $last < self::HOST_INTERVAL) {
            return false;
        }
        @touch($f);
        return true;
    }
}
