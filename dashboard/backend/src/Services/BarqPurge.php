<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * BarqPurge — يوصل مسح الكاش من رعد إلى محرك برق عبر واجهة إدارته المحلية (docs/api.md في برق).
 *
 * صفحات الدومينات المفعَّلة لبرق في كاش المحرك لا في كاش Nginx: بدون هذا يقول رعد «مُسح»
 * والزائر يرى الصفحة القديمة حتى تنتهي مدتها (6 ساعات).
 *
 * الإبطال lazy: أول زائر بعد المسح قد يأخذ النسخة القديمة مرة واحدة بينما تُجدَّد في الخلفية،
 * فلا تنهال الزيارات على PHP دفعة واحدة. يُستدعى بصلاحية root فقط (التوكن في barq.yaml).
 */
class BarqPurge
{
    public const OK = 'ok';
    public const FAILED = 'failed';
    public const NOT_CONFIGURED = 'not_configured';

    private const URLS_PER_CALL = 100;

    public function __construct(
        private readonly string $yamlFile = '/etc/barq/barq.yaml',
        private readonly string $stateFile = '/opt/raad/data/webserver_state.json',
        private readonly float $timeout = 5.0,
    ) {
    }

    /** كل المواقع */
    public function all(): string
    {
        return $this->post('/purge/all', new \stdClass());
    }

    /**
     * كل صفحات هذه الأسماء (المحرك لا يمسح ببادئة مسار: مسح /blog/* يشمل الموقع كله، وlazy يجعله رخيصًا)
     *
     * @param list<string> $hosts
     */
    public function hosts(array $hosts): string
    {
        $res = self::NOT_CONFIGURED;
        foreach ($hosts as $h) {
            $res = $this->post('/purge/all', ['host' => $h]);
            if ($res !== self::OK) {
                return $res;
            }
        }
        return $res;
    }

    /** @param list<string> $urls */
    public function urls(array $urls): string
    {
        $list = [];
        foreach ($urls as $u) {
            $p = CachePurge::parseUrl($u);
            // %d8 و%D8 مفتاحان مختلفان في المحرك كما في Nginx
            foreach (CachePurge::uriVariants($p['uri']) as $uri) {
                $list['https://' . $p['host'] . $uri] = true;
            }
        }
        $res = self::NOT_CONFIGURED;
        foreach (array_chunk(array_keys($list), self::URLS_PER_CALL) as $chunk) {
            $res = $this->post('/purge/url', ['urls' => $chunk]);
            if ($res !== self::OK) {
                return $res;
            }
        }
        return $res;
    }

    /** @param array<string, mixed>|\stdClass $body */
    private function post(string $path, array|\stdClass $body): string
    {
        $yaml = is_file($this->yamlFile) ? (string) @file_get_contents($this->yamlFile) : '';
        if (!preg_match('/^\s*admin_token:\s*"?([^"#\s]{32,})"?/m', $yaml, $t)) {
            return self::NOT_CONFIGURED;
        }
        $addr = preg_match('/^\s*admin_listen:\s*"?([0-9a-zA-Z.\[\]:-]+:\d+)"?/m', $yaml, $a) ? $a[1] : '127.0.0.1:7070';
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES);

        $fp = @stream_socket_client('tcp://' . $addr, $errno, $err, $this->timeout);
        if ($fp === false) {
            // محرك متوقف ولا دومين يمر عليه: لا كاش يُمسح. وإلا فالمسح فشل فعلًا
            return $this->hasActiveHosts() ? self::FAILED : self::NOT_CONFIGURED;
        }
        stream_set_timeout($fp, (int) ceil($this->timeout));
        fwrite($fp, "POST {$path} HTTP/1.0\r\nHost: {$addr}\r\nAuthorization: Bearer {$t[1]}\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\nConnection: close\r\n\r\n" . $json);
        $status = (string) fgets($fp, 256);
        fclose($fp);
        return preg_match('#^HTTP/1\.[01] 2\d\d#', $status) ? self::OK : self::FAILED;
    }

    private function hasActiveHosts(): bool
    {
        $s = json_decode((string) @file_get_contents($this->stateFile), true);
        return is_array($s) && !empty($s['barq']['active']);
    }
}
