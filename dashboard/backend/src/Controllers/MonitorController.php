<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\ChangeUndo;
use Raad\Services\DbWatch;
use Raad\Services\Paths;
use Raad\Services\DB;
use Raad\Models\MetricSample;

/**
 * MonitorController — live metrics, historical data, and change log.
 */
class MonitorController
{
    private DB $db;

    public function __construct()
    {
        $this->db = DB::getInstance();
    }

    /**
     * GET /api/monitor/live
     * Returns the most recent metric sample.
     */
    public function live(array $request): array
    {
        // Get latest row from DB
        $stmt = $this->db->getPdo()->query(
            "SELECT * FROM metric_sample ORDER BY ts DESC LIMIT 1"
        );
        $row = $stmt->fetch();

        if (!$row) {
            // Collect live metrics on-the-fly if no stored data yet
            return $this->collectLiveMetrics();
        }

        return MetricSample::fromRow($row)->toArray();
    }

    /**
     * GET /api/monitor/history?range=24h
     * Returns metric samples for chart rendering.
     */
    public function history(array $request): array
    {
        $range = $request['range'] ?? '24h';
        $allowed = ['1h', '6h', '24h', '7d', '30d'];

        if (!in_array($range, $allowed, true)) {
            $range = '24h';
        }

        $offsetMap = [
            '1h'  => '-1 hours',
            '6h'  => '-6 hours',
            '24h' => '-24 hours',
            '7d'  => '-7 days',
            '30d' => '-30 days',
        ];

        // تقليل العينات للمدى الكبير: النافذة كلها تُقسَّم إلى limit سلة زمنية متساوية
        // وتُؤخذ آخر عينة في كل سلة. (سابقًا ORDER BY ts ASC LIMIT كان يعيد أقدم N عينة
        // فقط: مخطط «24 ساعة» يعرض أول ساعتين ونصف منها ويقف.)
        $limitMap  = ['1h' => 60, '6h' => 72, '24h' => 144, '7d' => 168, '30d' => 180];
        $secondMap = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];
        $limit     = $limitMap[$range] ?? 144;
        $bucket    = max(1, intdiv($secondMap[$range] ?? 86400, $limit));

        $stmt = $this->db->getPdo()->prepare(
            "SELECT * FROM metric_sample
             WHERE id IN (
                 SELECT MAX(id) FROM metric_sample
                 WHERE ts >= datetime('now', :offset)
                 GROUP BY CAST(strftime('%s', ts) AS INTEGER) / :bucket
             )
             ORDER BY ts ASC
             LIMIT :lim"
        );
        $stmt->bindValue(':offset', $offsetMap[$range]);
        $stmt->bindValue(':bucket', $bucket, \PDO::PARAM_INT);
        // +1: النافذة المتحركة قد تلمس سلة جزئية في كل طرف
        $stmt->bindValue(':lim', $limit + 1, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        return [
            'range'   => $range,
            'samples' => array_map(fn($r) => MetricSample::fromRow($r)->toArray(), $rows),
        ];
    }

    /**
     * GET /api/monitor/changelog
     * Returns recent change log entries for the audit table.
     */
    public function changelog(array $request): array
    {
        // clamp إلى [1, 200] — limit=-1 في SQLite يعني "بلا حد"
        $limit = max(1, min((int) ($request['limit'] ?? 50), 200));

        $undo  = new ChangeUndo();
        $watch = DbWatch::load(Paths::installDir() . '/data');
        return array_map(static function (array $row) use ($undo, $watch): array {
            $row['rolled_back'] = (bool) $row['rolled_back'];
            // الواجهة تُظهر زر التراجع فقط إن كان التراجع ممكناً فعلاً، وإلا فالسبب عند المرور على «—»
            $row['can_rollback'] = !$row['rolled_back']
                && ($row['applied_by'] ?? '') !== 'auto_tuner'
                && trim((string) ($row['snapshot_path'] ?? '')) !== '';
            if ($row['can_rollback'] && ($why = $undo->blockReason($row)) !== null) {
                $row['can_rollback']  = false;
                $row['rollback_note'] = $why;
            }
            if (!$row['rolled_back'] && ($row['applied_by'] ?? '') === 'auto_tuner' && DbWatch::ownsChange($watch, (int) $row['id'])) {
                $row['can_rollback'] = true;
            }
            return $row;
        }, $this->db->getChangeLog($limit));
    }

    // ── Live Collection Fallback ─────────────────────────────────────────────

    private function collectLiveMetrics(): array
    {
        $load = sys_getloadavg();

        // RAM
        $ramUsed = 0;
        if (is_file('/proc/meminfo')) {
            $meminfo = [];
            foreach (file('/proc/meminfo') as $line) {
                [$key, $val] = array_pad(explode(':', $line, 2), 2, '');
                $meminfo[trim($key)] = (int) trim($val);
            }
            $ramUsed = (int) (($meminfo['MemTotal'] - $meminfo['MemAvailable']) / 1024);
        }

        // MySQL connections
        $mysqlConn = 0;
        $output    = [];
        exec("mysql -e \"SHOW STATUS LIKE 'Threads_connected'\" 2>/dev/null | awk '/Threads_connected/{print \$2}'", $output);
        if (!empty($output[0])) {
            $mysqlConn = (int) $output[0];
        }

        return [
            'id'                     => null,
            'ts'                     => date('c'),
            'cpu_load_1m'            => round($load[0], 2),
            'ram_used_mb'            => $ramUsed,
            'disk_io_read_kb'        => null,
            'disk_io_write_kb'       => null,
            'mysql_connections'      => $mysqlConn,
            'php_fpm_active_workers' => null,
            'php_fpm_queue_len'      => null,
            'cache_hit_ratio'        => null,
        ];
    }
}
