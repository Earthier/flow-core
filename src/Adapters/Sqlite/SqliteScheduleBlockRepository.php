<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Booking\ScheduleBlock;
use BridgeWork\FlowCore\Booking\TimeRange;
use BridgeWork\FlowCore\Ports\ScheduleBlockRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteScheduleBlockRepository implements ScheduleBlockRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function saveForTenant(string $tenantId, ScheduleBlock $block): void
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('A tenant ID is required to save a schedule block.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO schedule_blocks
                (tenant_id, id, staff_id, starts_at, ends_at, reason, created_at)
             VALUES
                (:tenant_id, :id, :staff_id, :starts_at, :ends_at, :reason, :created_at)
             ON CONFLICT(tenant_id, id) DO UPDATE SET
                staff_id = excluded.staff_id,
                starts_at = excluded.starts_at,
                ends_at = excluded.ends_at,
                reason = excluded.reason'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'id' => $block->id,
            'staff_id' => $block->staffId,
            'starts_at' => self::toMicroseconds($block->timeRange->start),
            'ends_at' => self::toMicroseconds($block->timeRange->end),
            'reason' => $block->reason,
            'created_at' => self::toMicroseconds(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
        ]);
    }

    public function findOverlappingForTenant(string $tenantId, ?string $staffId, TimeRange $requestedTime): array
    {
        $statement = $this->connection->prepare(
            'SELECT id, staff_id, starts_at, ends_at, reason
             FROM schedule_blocks
             WHERE tenant_id = :tenant_id
               AND (staff_id IS NULL OR staff_id = :staff_id)
               AND starts_at < :requested_end
               AND ends_at > :requested_start
             ORDER BY starts_at, id'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'requested_start' => self::toMicroseconds($requestedTime->start),
            'requested_end' => self::toMicroseconds($requestedTime->end),
        ]);

        $blocks = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $blocks[] = new ScheduleBlock(
                (string) $row['id'],
                $row['staff_id'] === null ? null : (string) $row['staff_id'],
                new TimeRange(
                    self::fromMicroseconds((int) $row['starts_at']),
                    self::fromMicroseconds((int) $row['ends_at']),
                ),
                (string) $row['reason'],
            );
        }

        return $blocks;
    }

    public function deleteForTenant(string $tenantId, string $blockId): bool
    {
        $statement = $this->connection->prepare(
            'DELETE FROM schedule_blocks WHERE tenant_id = :tenant_id AND id = :id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'id' => $blockId]);

        return $statement->rowCount() === 1;
    }

    private static function toMicroseconds(DateTimeImmutable $dateTime): int
    {
        return ($dateTime->getTimestamp() * 1_000_000) + (int) $dateTime->format('u');
    }

    private static function fromMicroseconds(int $value): DateTimeImmutable
    {
        $seconds = intdiv($value, 1_000_000);
        $microseconds = $value % 1_000_000;
        if ($microseconds < 0) {
            --$seconds;
            $microseconds += 1_000_000;
        }

        $dateTime = DateTimeImmutable::createFromFormat(
            'U.u',
            sprintf('%d.%06d', $seconds, $microseconds),
            new DateTimeZone('UTC')
        );
        if ($dateTime === false) {
            throw new RuntimeException('Stored schedule block timestamp is invalid.');
        }

        return $dateTime;
    }
}
