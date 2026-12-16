<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\Services\CacheHosts;
use Raad\Services\CachePurge;
use Raad\Services\CommandRunner;
use Raad\Services\Lang;
use Raad\Services\Paths;

/**
 * DomainCacheController — الكاش لكل دومين: الإعداد، والمسح لدومين أو لرابط، وإضافة ووردبريس.
 *
 * GET  /api/cache/domains         → {domains:[…], presets, pattern, spool}
 * POST /api/cache/domains         → {domain, mode: default|off|ttl, ttl?} ← حفظ ثم nginx_sync apply
 * POST /api/cache/purge           → {domain} | {url} | {urls:[…]}
 * POST /api/cache/wp-helper       → {domain, action: install|remove}
 *
 * كل دومين يُقبل فقط إن كان في /etc/userdatadomains (القائمة الفعلية من cPanel)، وكل
 * رابط يُقبل فقط إن كان دومينه منها. الوسائط تمر على CommandRunner بقائمة مسموحة
 * مبنية من القيمة المتحقَّق منها نفسها.
 */
class DomainCacheController
{
    public const PURGE_SCRIPT = 'cache_purge';
    public const WP_SCRIPT = 'wp_helper';
    public const MAX_URLS = 20;

    private ?CommandRunner $runner;
    private string $installDir;
    private string $userdata;

    public function __construct(?CommandRunner $runner = null, ?string $installDir = null, ?string $userdata = null)
    {
        $this->runner     = $runner;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
        $this->userdata   = $userdata ?? (getenv('RAAD_USERDATADOMAINS') ?: '/etc/userdatadomains');
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function list(array $request): array
    {
        $hosts = CacheHosts::forInstall($this->installDir)->all();
        $state = json_decode((string) @file_get_contents($this->installDir . '/data/webserver_state.json'), true);
        $applied = is_array($state['host_cache']['domains'] ?? null) ? $state['host_cache']['domains'] : [];
        $barq = is_array($state['barq']['active'] ?? null) ? $state['barq']['active'] : [];
        $out = [];
        foreach ($this->domains() as $d => $info) {
            if ($info['type'] === 'parked') {
                continue; // الدومين المتوقف يتبع موقع أصله
            }
            $cfg = $hosts[$d] ?? null;
            $wpRoot = $info['docroot'];
            $out[] = [
                'domain'  => $d,
                'user'    => $info['user'],
                'type'    => $info['type'],
                'cache'   => $cfg['cache'] ?? 'default',
                'ttl'     => $cfg['ttl'] ?? null,
                'applied' => $applied[$d] ?? null,
                'barq'    => in_array($d, $barq, true),
                'wp'      => $wpRoot !== '' && (is_file("$wpRoot/wp-config.php") || is_file(dirname($wpRoot) . '/wp-config.php')),
                'helper'  => $wpRoot !== '' && is_file("$wpRoot/wp-content/mu-plugins/raad-cache-helper.php"),
            ];
        }
        return [
            'domains' => $out,
            'presets' => CacheHosts::TTL_PRESETS,
            'pattern' => trim((string) @file_get_contents($this->installDir . '/data/current_pattern')) ?: 'unknown',
            'spool'   => is_dir(getenv('RAAD_PURGE_SPOOL') ?: '/var/spool/raad-purge'),
        ];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function set(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $domain = $this->knownDomain($body['domain'] ?? null);
        $mode = is_string($body['mode'] ?? null) ? $body['mode'] : '';
        $ttl = $body['ttl'] ?? null;
        if (!in_array($mode, CacheHosts::MODES, true)) {
            throw new InvalidArgumentException(Lang::t('الوضع يجب أن يكون default أو off أو ttl'));
        }
        if ($mode === 'ttl' && (!is_int($ttl) || !in_array($ttl, CacheHosts::TTL_PRESETS, true))) {
            throw new InvalidArgumentException(Lang::t('مدة الكاش يجب أن تكون إحدى: {0}', implode(', ', CacheHosts::TTL_PRESETS)));
        }
        $hosts = CacheHosts::forInstall($this->installDir);
        $previous = null;
        $ws = new WebServerController($this->runner, $this->installDir);
        $result = $ws->reapplyWith(
            function () use ($hosts, $domain, $mode, $ttl, &$previous): void {
                $previous = $hosts->set($domain, $mode, $mode === 'ttl' ? $ttl : null);
            },
            function () use ($hosts, &$previous): void {
                $hosts->restore($previous);
            }
        );
        return $result + ['domain' => $domain, 'mode' => $mode, 'ttl' => $mode === 'ttl' ? $ttl : null];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function purge(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        if (isset($body['domain'])) {
            $domain = $this->knownDomain($body['domain']);
            $args = ['domain', $domain];
        } else {
            $urls = isset($body['url']) ? [$body['url']] : (is_array($body['urls'] ?? null) ? $body['urls'] : []);
            $urls = array_values(array_filter(array_map(
                static fn(mixed $u): string => is_string($u) ? trim($u) : '',
                $urls
            ), static fn(string $u): bool => $u !== ''));
            if ($urls === [] || count($urls) > self::MAX_URLS) {
                throw new InvalidArgumentException(Lang::t('أدخل رابطًا واحدًا على الأقل (حتى {0})', self::MAX_URLS));
            }
            $known = $this->domains();
            foreach ($urls as $u) {
                try {
                    $p = CachePurge::parseUrl(str_ends_with($u, '*') ? substr($u, 0, -1) : $u);
                } catch (InvalidArgumentException) {
                    throw new InvalidArgumentException(Lang::t('رابط غير صالح: {0}', mb_substr($u, 0, 120)));
                }
                $bare = str_starts_with($p['host'], 'www.') ? substr($p['host'], 4) : $p['host'];
                if (!isset($known[$p['host']]) && !isset($known[$bare])) {
                    throw new InvalidArgumentException(Lang::t('الدومين {0} ليس من دومينات هذا السيرفر', $p['host']));
                }
            }
            $args = array_merge(['url'], $urls);
        }
        $result = $this->runner()->run(self::PURGE_SCRIPT, $args, $args);
        $summary = null;
        foreach (explode("\n", (string) ($result['output'] ?? '')) as $line) {
            if (str_starts_with($line, 'result: ')) {
                $summary = json_decode(substr($line, 8), true);
            }
        }
        return $result + ['purge' => $summary];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function wpHelper(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $domain = $this->knownDomain($body['domain'] ?? null);
        $action = ($body['action'] ?? '') === 'remove' ? 'remove' : 'install';
        return $this->runner()->run(self::WP_SCRIPT, [$action, $domain], [$action, $domain]);
    }

    /**
     * دومينات cPanel: الاسم ← {user, type, docroot}. الأسماء بحرف بدل مستبعدة.
     *
     * @return array<string, array{user: string, type: string, docroot: string}>
     */
    public function domains(): array
    {
        $out = [];
        $fh = @fopen($this->userdata, 'r');
        if ($fh === false) {
            return $out;
        }
        while (($line = fgets($fh)) !== false) {
            $p = strpos($line, ': ');
            if ($p === false) {
                continue;
            }
            $d = strtolower(substr($line, 0, $p));
            $f = explode('==', trim(substr($line, $p + 2)));
            if (!CachePurge::validHost($d) || count($f) < 5 || isset($out[$d])) {
                continue;
            }
            $out[$d] = ['user' => $f[0], 'type' => $f[2], 'docroot' => $f[4]];
        }
        fclose($fh);
        ksort($out);
        return $out;
    }

    private function knownDomain(mixed $d): string
    {
        $d = is_string($d) ? strtolower(trim($d)) : '';
        if ($d === '' || !isset($this->domains()[$d])) {
            throw new InvalidArgumentException(Lang::t('الدومين غير موجود في cPanel: {0}', mb_substr($d, 0, 120)));
        }
        return $d;
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner();
    }
}
