<?php

declare(strict_types=1);

namespace Raad\Services;

/**
 * FastCgiClient — عميل FastCGI أدنى (بلا اعتماديات) لسؤال صفحة حالة PHP-FPM عبر unix socket.
 *
 * البروتوكول (FastCGI 1.0): كل سجل = ترويسة 8 بايت
 *   version(1)=1 · type(1) · requestId(2) · contentLength(2) · paddingLength(1) · reserved(1)
 * ثم المحتوى ثم الحشو. نرسل: BEGIN_REQUEST (responder، keep_conn=0) → PARAMS … → PARAMS فارغ
 * → STDIN فارغ، ونقرأ STDOUT/STDERR حتى END_REQUEST.
 *
 * الحمايات: مهلة اتصال/قراءة كلية (افتراضي 1 ث)، سقف للاستجابة (256 KB)، رفض أي سجل بإصدار
 * أو نوع غير متوقع، وفصل صارم بين الترويسات والجسم ("\r\n\r\n"). لا استثناءات — النتيجة دائماً مصفوفة.
 */
final class FastCgiClient
{
    public const MAX_RESPONSE = 262144;

    private const VERSION        = 1;
    private const BEGIN_REQUEST  = 1;
    private const END_REQUEST    = 3;
    private const PARAMS         = 4;
    private const STDIN          = 5;
    private const STDOUT         = 6;
    private const STDERR         = 7;
    private const RESPONDER      = 1;
    private const REQUEST_ID     = 1;

    /**
     * @param array<string, string> $params
     * @return array{ok: bool, error: ?string, status: ?int, headers: array<string, string>, body: string, stderr: string, app_status: ?int}
     */
    public static function request(string $socket, array $params, float $timeout = 1.0, int $maxBytes = self::MAX_RESPONSE): array
    {
        $out = ['ok' => false, 'error' => null, 'status' => null, 'headers' => [], 'body' => '', 'stderr' => '', 'app_status' => null];
        $deadline = microtime(true) + $timeout;

        $errno  = 0;
        $errstr = '';
        $fh = @stream_socket_client('unix://' . $socket, $errno, $errstr, $timeout);
        if ($fh === false) {
            $out['error'] = 'connect: ' . ($errstr !== '' ? $errstr : "errno {$errno}");
            return $out;
        }
        stream_set_blocking($fh, true);

        $req = self::record(self::BEGIN_REQUEST, pack('nCx5', self::RESPONDER, 0));
        $kv  = '';
        foreach ($params as $k => $v) {
            $kv .= self::nvLen(strlen((string) $k)) . self::nvLen(strlen((string) $v)) . $k . $v;
        }
        foreach (str_split($kv, 65535) as $chunk) {
            if ($chunk !== '') {
                $req .= self::record(self::PARAMS, $chunk);
            }
        }
        $req .= self::record(self::PARAMS, '') . self::record(self::STDIN, '');

        if (!self::writeAll($fh, $req, $deadline)) {
            fclose($fh);
            $out['error'] = 'write failed or timed out';
            return $out;
        }

        $stdout = '';
        $total  = 0;
        while (true) {
            $hdr = self::readExact($fh, 8, $deadline);
            if ($hdr === null) {
                fclose($fh);
                $out['error'] = microtime(true) >= $deadline ? 'timeout' : 'connection closed before END_REQUEST';
                return $out;
            }
            $h = unpack('Cversion/Ctype/nid/nlen/Cpad/Crsv', $hdr);
            if ($h === false || $h['version'] !== self::VERSION || !in_array($h['type'], [self::STDOUT, self::STDERR, self::END_REQUEST], true)) {
                fclose($fh);
                $out['error'] = 'invalid FastCGI record';
                return $out;
            }
            $total += $h['len'] + $h['pad'];
            if ($total > $maxBytes) {
                fclose($fh);
                $out['error'] = "response larger than {$maxBytes} bytes";
                return $out;
            }
            $content = $h['len'] > 0 ? self::readExact($fh, $h['len'], $deadline) : '';
            $pad     = $h['pad'] > 0 ? self::readExact($fh, $h['pad'], $deadline) : '';
            if ($content === null || $pad === null) {
                fclose($fh);
                $out['error'] = microtime(true) >= $deadline ? 'timeout' : 'truncated record';
                return $out;
            }
            if ($h['type'] === self::STDOUT) {
                $stdout .= $content;
            } elseif ($h['type'] === self::STDERR) {
                $out['stderr'] .= $content;
            } else {   // END_REQUEST: appStatus(4) protocolStatus(1) reserved(3)
                if (strlen($content) >= 5) {
                    $e = unpack('NappStatus/CprotocolStatus', $content);
                    $out['app_status'] = $e === false ? null : $e['appStatus'];
                    if ($e !== false && $e['protocolStatus'] !== 0) {
                        fclose($fh);
                        $out['error'] = 'protocol status ' . $e['protocolStatus'];
                        return $out;
                    }
                }
                break;
            }
        }
        fclose($fh);

        if ($stdout === '') {
            $out['error'] = 'empty response (END_REQUEST without STDOUT)';
            return $out;
        }
        $sep = strpos($stdout, "\r\n\r\n");
        if ($sep === false) {
            $out['error'] = 'malformed response (no header/body separator)';
            return $out;
        }
        foreach (explode("\r\n", substr($stdout, 0, $sep)) as $line) {
            $c = strpos($line, ':');
            if ($c === false || $c === 0) {
                $out['error'] = 'malformed response header';
                return $out;
            }
            $out['headers'][strtolower(trim(substr($line, 0, $c)))] = trim(substr($line, $c + 1));
        }
        $out['status'] = isset($out['headers']['status']) && preg_match('/^(\d{3})/', $out['headers']['status'], $m) ? (int) $m[1] : 200;
        $out['body']   = substr($stdout, $sep + 4);
        $out['ok']     = $out['status'] === 200;
        if (!$out['ok']) {
            $out['error'] = 'HTTP status ' . $out['status'];
        }
        return $out;
    }

    /** سجل FastCGI مع حشو حتى مضاعف 8 */
    public static function record(int $type, string $content, int $id = self::REQUEST_ID): string
    {
        $len = strlen($content);
        $pad = (8 - $len % 8) % 8;
        return pack('CCnnCx', self::VERSION, $type, $id, $len, $pad) . $content . str_repeat("\0", $pad);
    }

    private static function nvLen(int $n): string
    {
        return $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
    }

    /** @param resource $fh */
    private static function writeAll($fh, string $data, float $deadline): bool
    {
        while ($data !== '') {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return false;
            }
            stream_set_timeout($fh, (int) $left, (int) (($left - (int) $left) * 1e6));
            $n = @fwrite($fh, $data);
            if ($n === false || $n === 0) {
                return false;
            }
            $data = (string) substr($data, $n);
        }
        return true;
    }

    /** @param resource $fh */
    private static function readExact($fh, int $n, float $deadline): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            stream_set_timeout($fh, (int) $left, max(1000, (int) (($left - (int) $left) * 1e6)));
            $chunk = @fread($fh, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($fh);
                if (!empty($meta['timed_out']) || feof($fh)) {
                    return null;
                }
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
