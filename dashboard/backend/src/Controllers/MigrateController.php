<?php

declare(strict_types=1);

namespace Raad\Controllers;

use InvalidArgumentException;
use Raad\Services\CommandRunner;
use Raad\Services\DB;
use Raad\Services\JobRunner;
use Raad\Services\Lang;
use Raad\Services\Paths;

/**
 * MigrateController — الانتقال من Engintron أو ea-nginx إلى رعد (modules/migrate/migrate.sh).
 *
 * GET  /api/migrate/plan  → كشف وخطة (السكربت بوضعَي detect/plan وحدهما — لا يغيّران شيئًا)
 * POST /api/migrate/run   → {source: engintron|ea-nginx, confirm: true, async} ← مهمة حية واحدة
 *
 * السكربت نفسه يأخذ النسخة الاحتياطية ويتراجع تلقائيًا عند أي فشل؛ هنا التحقق والتشغيل فقط.
 * المصدر يجب أن يطابق ما يكشفه السكربت (يرفض السكربت أيضًا لو اختلف).
 */
class MigrateController
{
    public const SCRIPT = 'raad_migrate';
    public const SOURCES = ['engintron', 'ea-nginx'];

    private ?CommandRunner $runner;
    private ?DB $db;
    private string $installDir;

    public function __construct(?CommandRunner $runner = null, ?DB $db = null, ?string $installDir = null)
    {
        $this->runner     = $runner;
        $this->db         = $db;
        $this->installDir = rtrim($installDir ?? Paths::installDir(), '/');
    }

    private function db(): DB
    {
        return $this->db ??= DB::getInstance();
    }

    private function runner(): CommandRunner
    {
        return $this->runner ??= new CommandRunner($this->db());
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function plan(array $request): array
    {
        $allowed = ['detect', 'plan', 'auto'];
        // run() لا runReadOnly: قائمة السكربتات «قراءة فقط» لا تتسع لسكربت يستطيع الكتابة.
        // الوسائط المسموحة هنا detect/plan وحدها، وكلاهما لا يغيّر شيئًا على السيرفر.
        $det = $this->runner()->run(self::SCRIPT, $allowed, ['detect']);
        $kv = self::parseDetect((string) ($det['output'] ?? ''));
        $source = $kv['source'] ?? 'none';
        $blockers = array_values(array_filter(explode(';', $kv['blockers'] ?? ''), static fn ($b) => trim($b) !== ''));

        $planText = '';
        if (in_array($source, self::SOURCES, true) && $blockers === []) {
            $p = $this->runner()->run(self::SCRIPT, $allowed, ['plan', 'auto']);
            $planText = self::stripLog((string) ($p['output'] ?? ''));
        }
        $last = json_decode((string) @file_get_contents($this->installDir . '/data/migration.json'), true);

        return [
            'ok'                => (bool) ($det['success'] ?? false),
            'source'            => $source,
            'engintron_version' => $kv['engintron_version'] ?? '',
            'ea_nginx_version'  => $kv['ea_nginx_version'] ?? '',
            'apache_ports'      => $kv['apache_ports'] ?? '',
            'nginx_active'      => ($kv['nginx_active'] ?? '0') === '1',
            'pattern'           => $kv['pattern'] ?? 'unknown',
            'handover'          => ($kv['handover'] ?? '0') === '1',
            'blockers'          => $blockers,
            'can_migrate'       => in_array($source, self::SOURCES, true) && $blockers === [],
            'plan'              => $planText,
            'last'              => is_array($last) ? $last : null,
        ];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function run(array $request): array
    {
        $body = is_array($request['_body'] ?? null) ? $request['_body'] : [];
        $source = $body['source'] ?? null;
        if (!is_string($source) || !in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException(Lang::t('المصدر يجب أن يكون engintron أو ea-nginx'));
        }
        if (($body['confirm'] ?? null) !== true) {
            throw new InvalidArgumentException(Lang::t('أكّد الانتقال أولًا (confirm: true)'));
        }
        $allowed = ['run', '--yes', ...self::SOURCES];
        $args = ['run', $source, '--yes'];
        $label = Lang::t('الانتقال من {0} إلى رعد', $source === 'engintron' ? 'Engintron' : 'ea-nginx');

        if (JobRunner::isAsyncRequest($request)) {
            $job = (new JobRunner($this->runner(), $this->db()))->startSequence($label, [[
                'script_key'   => self::SCRIPT,
                'allowed_args' => $allowed,
                'args'         => $args,
                'label'        => $label,
            ]], ['webserver_pattern' => 'nginx_apache']);
            return ['async' => true, 'success' => true, 'job' => $job];
        }
        $r = $this->runner()->run(self::SCRIPT, $allowed, $args);
        if ($r['success'] ?? false) {
            $this->db()->setConfig('webserver_pattern', 'nginx_apache');
        }
        return $r;
    }

    /** @return array<string, string> سطور key=value من «migrate.sh detect» */
    public static function parseDetect(string $out): array
    {
        $kv = [];
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            if (preg_match('/^([a-z_]+)=(.*)$/', $line, $m)) {
                $kv[$m[1]] = trim($m[2]);
            }
        }
        return $kv;
    }

    /** الخطة بلا سطور السجل ([INFO] …) */
    private static function stripLog(string $out): string
    {
        $lines = array_filter(preg_split('/\r?\n/', $out) ?: [], static fn ($l) => !preg_match('/^\[(INFO|WARN|ERROR)\]/', $l));
        return trim(implode("\n", $lines));
    }
}
