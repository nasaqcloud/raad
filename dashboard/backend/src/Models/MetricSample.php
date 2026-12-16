<?php

declare(strict_types=1);

namespace Raad\Models;

/**
 * Data Transfer Object for a metric sample row.
 */
final class MetricSample
{
    public function __construct(
        public readonly ?int $id = null,
        public readonly ?string $ts = null,
        public readonly ?float $cpuLoad1m = null,
        public readonly ?int $ramUsedMb = null,
        public readonly ?int $diskIoReadKb = null,
        public readonly ?int $diskIoWriteKb = null,
        public readonly ?int $mysqlConnections = null,
        public readonly ?int $phpFpmActiveWorkers = null,
        public readonly ?int $phpFpmQueueLen = null,
        public readonly ?float $cacheHitRatio = null,
    ) {}

    /**
     * Create from database row array.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            ts: $row['ts'] ?? null,
            cpuLoad1m: isset($row['cpu_load_1m']) ? (float) $row['cpu_load_1m'] : null,
            ramUsedMb: isset($row['ram_used_mb']) ? (int) $row['ram_used_mb'] : null,
            diskIoReadKb: isset($row['disk_io_read_kb']) ? (int) $row['disk_io_read_kb'] : null,
            diskIoWriteKb: isset($row['disk_io_write_kb']) ? (int) $row['disk_io_write_kb'] : null,
            mysqlConnections: isset($row['mysql_connections']) ? (int) $row['mysql_connections'] : null,
            phpFpmActiveWorkers: isset($row['php_fpm_active_workers']) ? (int) $row['php_fpm_active_workers'] : null,
            phpFpmQueueLen: isset($row['php_fpm_queue_len']) ? (int) $row['php_fpm_queue_len'] : null,
            cacheHitRatio: isset($row['cache_hit_ratio']) ? (float) $row['cache_hit_ratio'] : null,
        );
    }

    /**
     * Convert to associative array for API responses.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                     => $this->id,
            'ts'                     => $this->ts,
            'cpu_load_1m'            => $this->cpuLoad1m,
            'ram_used_mb'            => $this->ramUsedMb,
            'disk_io_read_kb'        => $this->diskIoReadKb,
            'disk_io_write_kb'       => $this->diskIoWriteKb,
            'mysql_connections'      => $this->mysqlConnections,
            'php_fpm_active_workers' => $this->phpFpmActiveWorkers,
            'php_fpm_queue_len'      => $this->phpFpmQueueLen,
            'cache_hit_ratio'        => $this->cacheHitRatio,
        ];
    }
}
