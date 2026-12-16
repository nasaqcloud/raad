<?php

declare(strict_types=1);

namespace Raad\Models;

/**
 * Data Transfer Object for a server_profile row.
 */
final class ServerProfile
{
    public function __construct(
        public readonly ?int $id = null,
        public readonly int $cpuCores = 0,
        public readonly int $ramMb = 0,
        public readonly string $diskType = 'ssd',
        public readonly string $osName = '',
        public readonly ?string $detectedAt = null,
    ) {}

    /**
     * Create from database row array.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            cpuCores: (int) ($row['cpu_cores'] ?? 0),
            ramMb: (int) ($row['ram_mb'] ?? 0),
            diskType: $row['disk_type'] ?? 'ssd',
            osName: $row['os_name'] ?? '',
            detectedAt: $row['detected_at'] ?? null,
        );
    }

    /**
     * Suggest a base PHP profile based on hardware specs.
     */
    public function suggestPhpProfile(): string
    {
        if ($this->ramMb < 4096) {
            return 'light';
        }
        if ($this->ramMb < 16384) {
            return 'medium';
        }
        return 'high';
    }

    /**
     * Suggest max PHP-FPM children based on available RAM and avg process size.
     *
     * @param int $avgProcessMb Average PHP-FPM process size in MB (measured)
     * @param int $reservedMb   RAM reserved for other services (MySQL, Nginx, OS)
     */
    public function suggestMaxChildren(int $avgProcessMb = 40, int $reservedMb = 0): int
    {
        $reserved = $reservedMb > 0 ? $reservedMb : (int) ($this->ramMb * 0.35);
        $available = $this->ramMb - $reserved;
        $maxChildren = (int) ($available / max($avgProcessMb, 1));
        return max($maxChildren, 5); // Minimum 5 workers
    }

    /**
     * Convert to associative array for API responses.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'cpu_cores'   => $this->cpuCores,
            'ram_mb'      => $this->ramMb,
            'disk_type'   => $this->diskType,
            'os_name'     => $this->osName,
            'detected_at' => $this->detectedAt,
        ];
    }
}
