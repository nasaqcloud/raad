<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * SslInventory — انتهاء شهادات SSL لكل دومين (قراءة فقط).
 *
 * المصدر: /var/cpanel/ssl/apache_tls/<vhost>/combined (الشهادة + السلسلة + المفتاح). تُقرأ كتل
 * CERTIFICATE فقط؛ المفتاح الخاص لا يُحلَّل ولا يغادر هذا الملف أبداً.
 * الدومينات الرئيسية والفرعية والإضافية بلا مجلد apache_tls تُذكر كـ «بلا SSL».
 *
 * الحالات: expired (انتهت) · critical (≤ 7 أيام) · warning (≤ 20 يوماً) · ok · self_signed · mismatch.
 * AutoSSL يجدّد Let's Encrypt/Sectigo قبل الانتهاء بنحو 30 يوماً، فشهادة تحت 20 يوماً تعني أن
 * التجديد التلقائي يفشل — وهذا ما يستحق التنبيه.
 */
final class SslInventory
{
    public const TLS_DIR       = '/var/cpanel/ssl/apache_tls';
    public const USERDOMAINS   = '/etc/userdatadomains';
    public const CRITICAL_DAYS = 7;
    public const WARNING_DAYS  = 20;
    public const MAX_DOMAINS   = 2000;

    private string $root;
    private int $now;

    public function __construct(string $root = '', ?int $now = null)
    {
        $this->root = rtrim($root, '/');
        $this->now  = $now ?? time();
    }

    private function p(string $abs): string
    {
        return $this->root . $abs;
    }

    /** @return array<string, mixed> */
    public function inventory(): array
    {
        $certs = [];
        $dir   = $this->p(self::TLS_DIR);
        $seen  = [];
        foreach ((@is_dir($dir) ? (@scandir($dir) ?: []) : []) as $vh) {
            if ($vh === '.' || $vh === '..' || !preg_match('/^[A-Za-z0-9*._-]{1,255}$/', $vh)) {
                continue;
            }
            $f = "{$dir}/{$vh}/combined";
            if (!@is_file($f)) {
                $f = "{$dir}/{$vh}/certificates";
            }
            if (!@is_file($f)) {
                continue;
            }
            $raw = @file_get_contents($f, false, null, 0, 262144);
            if (!is_string($raw)) {
                continue;
            }
            $c = $this->describe(strtolower($vh), $raw);
            if ($c !== null) {
                $certs[] = $c;
                $seen[strtolower($vh)] = true;
            }
            if (count($certs) >= self::MAX_DOMAINS) {
                break;
            }
        }
        $missing = [];
        foreach ($this->userDomains() as $d => $info) {
            if (!isset($seen[$d]) && !$this->coveredBy($d, $certs)) {
                $missing[] = ['domain' => $d, 'user' => $info['user'], 'type' => $info['type']];
            }
        }
        $order = ['expired' => 0, 'critical' => 1, 'mismatch' => 2, 'self_signed' => 3, 'warning' => 4, 'ok' => 5];
        usort($certs, static fn (array $a, array $b): int =>
            [$order[$a['status']] ?? 9, $a['days_left'] ?? 0] <=> [$order[$b['status']] ?? 9, $b['days_left'] ?? 0]);
        $counts = array_fill_keys(array_keys($order), 0);
        foreach ($certs as $c) {
            $counts[$c['status']]++;
        }
        return [
            'certificates' => $certs,
            'unsecured'    => array_slice($missing, 0, self::MAX_DOMAINS),
            'counts'       => $counts + ['unsecured' => count($missing), 'total' => count($certs)],
            'autossl'      => @is_executable($this->p('/usr/local/cpanel/bin/autossl_check')),
            'checked_at'   => date('c', $this->now),
        ];
    }

    /**
     * أول كتلة شهادة في الملف (الطرفية) → وصف. المفتاح الخاص يُتجاهل كلياً.
     *
     * @return array<string, mixed>|null
     */
    public function describe(string $vhost, string $pem): ?array
    {
        if (!preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $x = @openssl_x509_parse($m[0]);
        if (!is_array($x) || !isset($x['validTo_time_t'])) {
            return null;
        }
        $to   = (int) $x['validTo_time_t'];
        $days = (int) floor(($to - $this->now) / 86400);
        $sans = [];
        foreach (explode(',', (string) ($x['extensions']['subjectAltName'] ?? '')) as $s) {
            $s = trim($s);
            if (str_starts_with($s, 'DNS:')) {
                $sans[] = strtolower(substr($s, 4));
            }
        }
        $cn      = strtolower((string) ($x['subject']['CN'] ?? ''));
        $issuer  = (string) ($x['issuer']['O'] ?? $x['issuer']['CN'] ?? '');
        $selfSig = ($x['issuer'] ?? null) == ($x['subject'] ?? null);
        $names   = $sans !== [] ? $sans : [$cn];
        $covers  = self::matches($vhost, $names);
        $status  = match (true) {
            $days < 0                    => 'expired',
            $days <= self::CRITICAL_DAYS => 'critical',
            !$covers                     => 'mismatch',
            $selfSig                     => 'self_signed',
            $days <= self::WARNING_DAYS  => 'warning',
            default                      => 'ok',
        };
        return [
            'domain'      => $vhost,
            'cn'          => $cn,
            'names'       => array_slice($names, 0, 50),
            'names_count' => count($names),
            'issuer'      => $issuer,
            'not_after'   => gmdate('Y-m-d', $to),
            'days_left'   => $days,
            'self_signed' => $selfSig,
            'covers'      => $covers,
            'status'      => $status,
        ];
    }

    /** @param string[] $names */
    public static function matches(string $domain, array $names): bool
    {
        foreach ($names as $n) {
            if ($n === $domain) {
                return true;
            }
            if (str_starts_with($n, '*.') && substr_count($domain, '.') >= 2
                && substr($domain, strpos($domain, '.') + 1) === substr($n, 2)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, array<string, mixed>> $certs */
    private function coveredBy(string $d, array $certs): bool
    {
        foreach ($certs as $c) {
            if ($c['status'] !== 'expired' && self::matches($d, $c['names'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * /etc/userdatadomains: «domain: user==owner==type==main==docroot==ip:port==…» — main/sub/addon فقط
     * (parked تشترك في شهادة الدومين الأصلي).
     *
     * @return array<string, array{user: string, type: string}>
     */
    public function userDomains(): array
    {
        $raw = @file_get_contents($this->p(self::USERDOMAINS), false, null, 0, 8388608);
        $out = [];
        foreach (is_string($raw) ? explode("\n", $raw) : [] as $line) {
            if (!preg_match('/^([a-z0-9.*-]+):\s*(.+)$/i', trim($line), $m)) {
                continue;
            }
            $f = explode('==', $m[2]);
            $type = $f[2] ?? '';
            if (!in_array($type, ['main', 'sub', 'addon'], true) || str_starts_with($m[1], '*')) {
                continue;
            }
            $out[strtolower($m[1])] = ['user' => $f[0], 'type' => $type];
        }
        return $out;
    }
}
