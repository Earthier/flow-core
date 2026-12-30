<?php

declare(strict_types=1);

namespace BridgeWork\FlowCore\Adapters\Sqlite;

use BridgeWork\FlowCore\Cashier\VisitInvoice;
use BridgeWork\FlowCore\Ports\VisitInvoiceRepository;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SqliteVisitInvoiceRepository implements VisitInvoiceRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function findForVisit(string $tenantId, string $visitId): ?VisitInvoice
    {
        $statement = $this->connection->prepare(
            'SELECT visit_id, amount_due_minor, currency, issued_at
             FROM visit_invoices
             WHERE tenant_id = :tenant_id AND visit_id = :visit_id'
        );
        $statement->execute(['tenant_id' => $tenantId, 'visit_id' => $visitId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return new VisitInvoice(
            (string) $row['visit_id'],
            new Money((int) $row['amount_due_minor'], (string) $row['currency']),
            self::fromMicroseconds((int) $row['issued_at'])
        );
    }

    public function saveForTenant(string $tenantId, VisitInvoice $invoice): VisitInvoice
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('A tenant ID is required to persist an invoice.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO visit_invoices
             (tenant_id, visit_id, amount_due_minor, currency, issued_at)
             VALUES (:tenant_id, :visit_id, :amount_due_minor, :currency, :issued_at)'
        );
        $statement->execute([
            'tenant_id' => $tenantId,
            'visit_id' => $invoice->visitId,
            'amount_due_minor' => $invoice->amountDue->minor,
            'currency' => $invoice->amountDue->currency,
            'issued_at' => self::toMicroseconds($invoice->issuedAt),
        ]);

        return $invoice;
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
            throw new RuntimeException('Stored invoice timestamp is invalid.');
        }

        return $dateTime;
    }
}
