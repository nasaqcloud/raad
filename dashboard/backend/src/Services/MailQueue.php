<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * MailQueue — طابور Exim (قراءة فقط): الحجم، المجمّد، المرتدّ، وأكثر المرسلين.
 *
 * طابور يكبر فجأة هو أوضح علامة على حساب مخترق يرسل سبام — والمرسل الأعلى هو الخيط الأول.
 * القراءة بـ exim -bpc ثم exim -bp (بحد أقصى للأسطر)، والإجراءات عبر mail_queue.sh.
 */
final class MailQueue
{
    public const MAX_LINES = 200000;
    public const TOP       = 15;
    public const OLDEST    = 30;
    public const SENDER_RE = '/^[A-Za-z0-9._%+=-]{1,64}@[A-Za-z0-9.-]{1,253}$/';

    /** @var callable fn(string[] $argv, int $maxLines): ?array{0: int, 1: string[]} */
    private $exec;
    private string $exim;

    public function __construct(?callable $exec = null, string $exim = '/usr/sbin/exim')
    {
        $this->exec = $exec ?? [self::class, 'run'];
        $this->exim = $exim;
    }

    /**
     * @param string[] $argv
     * @return array{0: int, 1: string[]}|null
     */
    public static function run(array $argv, int $maxLines): ?array
    {
        if (!is_executable($argv[0])) {
            return null;
        }
        $cmd = (is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 30 ' : '')
            . implode(' ', array_map('escapeshellarg', $argv)) . ' 2>/dev/null | head -n ' . $maxLines;
        $out = [];
        $rc  = -1;
        @exec($cmd, $out, $rc);
        return [$rc, $out];
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $cnt = ($this->exec)([$this->exim, '-bpc'], 2);
        if ($cnt === null) {
            return ['available' => false, 'reason' => Lang::t('Exim غير مثبّت على هذا السيرفر')];
        }
        $total = (int) trim($cnt[1][0] ?? '0');
        $list  = $total > 0 ? (($this->exec)([$this->exim, '-bp'], self::MAX_LINES) ?? [0, []]) : [0, []];
        return ['available' => true, 'total' => $total] + self::parse($list[1], $total);
    }

    /**
     * تحليل مخرجات exim -bp.
     *
     * @param string[] $lines
     * @return array<string, mixed>
     */
    public static function parse(array $lines, int $total): array
    {
        $msgs = [];
        $cur  = null;
        foreach ($lines as $l) {
            if (preg_match('/^\s*(\d+)([smhdw])\s+([\d.]+[KMG]?)\s+(\S+)\s+<([^>]*)>(\s+\*\*\* frozen \*\*\*)?/', $l, $m)) {
                if ($cur !== null) {
                    $msgs[] = $cur;
                }
                $mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800][$m[2]];
                $cur = ['age_s' => (int) $m[1] * $mult, 'age' => $m[1] . $m[2], 'size' => $m[3], 'id' => $m[4],
                        'sender' => strtolower($m[5]), 'frozen' => !empty($m[6]), 'rcpt' => []];
            } elseif ($cur !== null && preg_match('/^\s+(?:D\s+)?(\S+@\S+)\s*$/', $l, $m)) {
                $cur['rcpt'][] = strtolower($m[1]);
            }
        }
        if ($cur !== null) {
            $msgs[] = $cur;
        }
        $senders = []; $sDomains = []; $rDomains = [];
        $frozen = 0; $bounces = 0; $oldest = 0;
        foreach ($msgs as $msg) {
            $frozen  += $msg['frozen'] ? 1 : 0;
            $bounces += $msg['sender'] === '' ? 1 : 0;
            $oldest   = max($oldest, $msg['age_s']);
            if ($msg['sender'] !== '') {
                $senders[$msg['sender']] = ($senders[$msg['sender']] ?? 0) + 1;
                $dom = substr($msg['sender'], strrpos($msg['sender'], '@') + 1);
                $sDomains[$dom] = ($sDomains[$dom] ?? 0) + 1;
            }
            foreach (array_unique(array_map(static fn ($r) => substr($r, strrpos($r, '@') + 1), $msg['rcpt'])) as $rd) {
                $rDomains[$rd] = ($rDomains[$rd] ?? 0) + 1;
            }
        }
        $top = static function (array $a): array {
            arsort($a);
            $o = [];
            foreach (array_slice($a, 0, self::TOP, true) as $k => $v) {
                $o[] = ['name' => (string) $k, 'count' => $v];
            }
            return $o;
        };
        usort($msgs, static fn (array $a, array $b): int => $b['age_s'] <=> $a['age_s']);
        $topSenders = $top($senders);
        foreach ($topSenders as &$s) {
            $s['removable'] = preg_match(self::SENDER_RE, $s['name']) === 1;
        }
        unset($s);
        return [
            'parsed'         => count($msgs),
            'truncated'      => count($msgs) < $total,
            'frozen'         => $frozen,
            'bounces'        => $bounces,
            'oldest_s'       => $oldest,
            'top_senders'    => $topSenders,
            'sender_domains' => $top($sDomains),
            'rcpt_domains'   => $top($rDomains),
            'oldest'         => array_map(static fn ($x) => ['id' => $x['id'], 'age' => $x['age'], 'size' => $x['size'],
                'sender' => $x['sender'] === '' ? '<>' : $x['sender'], 'frozen' => $x['frozen'],
                'rcpt' => implode(', ', array_slice($x['rcpt'], 0, 3)) . (count($x['rcpt']) > 3 ? ' …' : '')],
                array_slice($msgs, 0, self::OLDEST)),
        ];
    }
}
