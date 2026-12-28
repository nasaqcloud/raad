<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * StackStatus — هل كل برنامج في صفحة «البرامج» مثبّت، وبأي إصدار؟ (قراءة فقط من rpm)
 */
final class StackStatus
{
    /** أسماء الحزم لكل مكوّن: أول حزمة موجودة تكفي */
    public const PACKAGES = [
        'apache'   => ['ea-apache24', 'httpd'],
        'nginx'    => ['nginx', 'ea-nginx', 'nginx-core'],
        'php83'    => ['ea-php83-php-common'],
        'php84'    => ['ea-php84-php-common'],
        'php85'    => ['ea-php85-php-common'],
        'mysql'    => ['MariaDB-server', 'mariadb-server', 'mysql-community-server', 'mysql-server'],
        'redis'    => ['redis', 'valkey'],
        'modsec'   => ['ea-apache24-mod_security2', 'mod_security'],
        'fail2ban' => ['fail2ban-server', 'fail2ban'],
    ];

    /** @var callable(): ?string */
    private $query;

    /** @param ?callable(): ?string $query للاختبارات: أسطر «الاسم الإصدار» أو null عند الفشل */
    public function __construct(?callable $query = null)
    {
        $this->query = $query ?? static function (): ?string {
            $names = array_merge(...array_values(self::PACKAGES));
            $out = [];
            // rpm -q يعيد رمزًا غير صفري حين يغيب أي اسم؛ الحزم الموجودة تُطبع رغم ذلك
            @exec('LC_ALL=C timeout 20 rpm -q --qf ' . escapeshellarg('%{NAME} %{VERSION}\n') . ' '
                . implode(' ', array_map('escapeshellarg', $names)) . ' 2>/dev/null', $out);
            return $out === [] ? null : implode("\n", $out);
        };
    }

    /** @return array{available: bool, components: array<string, array{installed: bool, version: ?string}>} */
    public function get(): array
    {
        $raw  = ($this->query)();
        $have = [];
        foreach (explode("\n", (string) $raw) as $line) {
            if (preg_match('/^(\S+) ([0-9][A-Za-z0-9._~+-]*)$/', trim($line), $m)) {
                $have[$m[1]] = $m[2];
            }
        }
        $out = [];
        foreach (self::PACKAGES as $id => $names) {
            $found = null;
            foreach ($names as $n) {
                if (isset($have[$n])) {
                    $found = $have[$n];
                    break;
                }
            }
            $out[$id] = ['installed' => $found !== null, 'version' => $found];
        }
        return ['available' => $raw !== null, 'components' => $out];
    }
}
