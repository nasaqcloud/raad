<?php

declare(strict_types=1);

namespace Raad\Models;

/**
 * Data Transfer Object for a change_log row.
 */
final class ChangeLogEntry
{
    public function __construct(
        public readonly ?int $id = null,
        public readonly ?string $ts = null,
        public readonly string $module = '',
        public readonly string $action = '',
        public readonly ?string $oldValue = null,
        public readonly ?string $newValue = null,
        public readonly ?string $reason = null,
        public readonly string $appliedBy = 'user',
        public readonly ?string $snapshotPath = null,
        public readonly bool $rolledBack = false,
    ) {}

    /**
     * Create from database row array.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            ts: $row['ts'] ?? null,
            module: $row['module'] ?? '',
            action: $row['action'] ?? '',
            oldValue: $row['old_value'] ?? null,
            newValue: $row['new_value'] ?? null,
            reason: $row['reason'] ?? null,
            appliedBy: $row['applied_by'] ?? 'user',
            snapshotPath: $row['snapshot_path'] ?? null,
            rolledBack: (bool) ($row['rolled_back'] ?? false),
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
            'id'            => $this->id,
            'ts'            => $this->ts,
            'module'        => $this->module,
            'action'        => $this->action,
            'old_value'     => $this->oldValue,
            'new_value'     => $this->newValue,
            'reason'        => $this->reason,
            'applied_by'    => $this->appliedBy,
            'snapshot_path' => $this->snapshotPath,
            'rolled_back'   => $this->rolledBack,
        ];
    }
}
