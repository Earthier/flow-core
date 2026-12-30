# Flow Core

Framework-independent domain primitives for appointment-based and service businesses.

> **Status: experimental foundation.** This package is newly authored as a clean-room extraction. It is not a complete booking, POS, or cashier application, is not connected to the Flow production application, and is not production-certified.

See [CHANGELOG.md](CHANGELOG.md) for the current development history. Community guidance is in [CONTRIBUTING.md](CONTRIBUTING.md), [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md), [SUPPORT.md](SUPPORT.md), and [ROADMAP.md](ROADMAP.md).

## Requirements

- PHP 8.2+
- Composer 2
- PDO SQLite for the SQLite reference adapter and migration command

## Download and install for development

Clone the public repository:

```bash
git clone https://github.com/Earthier/flow-core.git
cd flow-core
composer install
composer test
```

The package has not yet been published to Packagist or tagged as a stable release. Until then, applications can consume it through a Composer VCS repository:

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "https://github.com/Earthier/flow-core"
    }
  ],
  "require": {
    "bridgework/flow-core": "dev-main"
  }
}
```

Use a pinned commit or release tag for deployed applications rather than tracking `dev-main`.

## Initialize the SQLite reference database

The reference migration can be applied with the included CLI command. Set `FLOW_CORE_DB` to a persistent database file.

PowerShell:

```powershell
$env:FLOW_CORE_DB = ".\\var\\flow-core.sqlite"
php .\\bin\\migrate.php
```

Linux/macOS:

```bash
export FLOW_CORE_DB="./var/flow-core.sqlite"
php bin/migrate.php
```

The migration runner is repeat-safe and records the applied migration. Create the database directory before running it. This initializes the persistence schema only; it does not create an administrator, configure authentication, seed business data, or launch a web application.

## Included primitives

- Currency-labelled integer-minor-unit money value with overflow checks.
- Validated idempotency-key value object.
- Service definitions with duration, buffer, active state, and currency-safe base pricing.
- Booking lifecycle and explicit allowed status transitions.
- Weekly working schedules using ISO weekdays and explicit IANA timezones.
- Time-range overlap and booking-slot generation with blocked periods and service buffers.
- Validated booking intent derived from a service definition.
- Immutable appointment aggregate with validated lifecycle transitions and controlled rescheduling.
- Staff schedule wrapper that generates availability across recurring working windows.
- Visit aggregate with chronological check-in, service, payment, completion, and void milestones.
- Cash and non-cash settlement calculations.
- Cash drawer expected-balance and variance calculations.
- Immutable cash register sessions with typed movements, duplicate-reference rejection, closeout variance, and signed adjustments.
- Refund value object with remaining-captured-balance validation.
- Configurable role/capability policy with deny-by-default behavior.
- Tenant-scoped repository, transaction, idempotency, and audit-writer interfaces.
- An authorized register-session application service for open, movement, and close commands with idempotency and audit events.
- An authorized booking application service for create, status transition, and reschedule commands with idempotency and audit events.
- An authorized visit application service for front-desk visit opening and lifecycle transitions.


## Quick example

```php
use BridgeWork\FlowCore\Booking\Appointment;
use BridgeWork\FlowCore\Booking\BookingRequest;
use BridgeWork\FlowCore\Booking\BookingStatus;
use BridgeWork\FlowCore\Catalog\ServiceDefinition;
use BridgeWork\FlowCore\Shared\Money;
use DateTimeImmutable;

$service = new ServiceDefinition(
    id: 'consultation',
    name: 'Consultation',
    durationSeconds: 1800,
    basePrice: new Money(2500, 'EGP'), // 25.00 only if the host uses 2 minor digits
    bufferSeconds: 300,
);

$request = BookingRequest::forService(
    customerId: 'customer-reference',
    service: $service,
    staffId: 'staff-reference',
    startsAt: new DateTimeImmutable('2026-12-30T09:00:00+02:00'),
);

$appointment = Appointment::fromRequest('appointment-reference', $request);
$confirmed = $appointment->transitionTo(BookingStatus::Confirmed);
```

This creates an in-memory domain object only. The host must check availability, authorize the action, persist the change inside a transaction, and append an audit event. Identifiers above are synthetic examples.

Runnable examples are available in [`examples/`](examples/README.md) for appointment and visit lifecycles.

## Application integration ports

The `Ports` namespace defines contracts for tenant-scoped booking and register repositories, transactions, idempotency, and audit writing. A PDO transaction manager with nested savepoint support is now included, along with an initial SQLite schema for tenant-scoped appointments, register sessions, movements, idempotency records, and append-only audit events. The SQLite schema includes database-level staff-overlap and one-open-register constraints, validates movement currency/session state, and makes movement and audit rows immutable. The SQLite booking repository now uses optimistic version checks; the idempotency store and audit writer provide tenant-scoped storage. Booking timestamps preserve microsecond precision, and the idempotency store commits its claim and JSON result in the same transaction. The idempotency adapter requires the same PDO connection as its transaction manager and returns JSON-native values consistently. The SQLite cash-register session repository is implemented with tenant-scoped reads, append-only movements, signed adjustment support, and optimistic version checks. `RegisterSessionService` coordinates authorized open, movement, and close commands with idempotency and audit writes. `BookingService` coordinates authorized booking creation, status changes, and rescheduling, using optimistic versions and the database overlap constraint. `VisitService` coordinates visit opening from checked-in appointments and visit lifecycle transitions.

See [Integration Contracts](INTEGRATION_CONTRACTS.md) for required invariants.

## Design boundaries

This package intentionally has no database, framework, HTTP, payment-provider, messaging, or CRM dependencies. A host application must supply authentication, tenant scoping, authorization actor resolution, payment/CRM integrations, and the remaining persistence adapters. SQLite booking, register, visit, audit, and idempotency adapters are included as a reference; tenant-specific schedules and holiday rules remain host responsibilities.

The booking request and appointment objects validate domain state; they do not reserve a slot. A production application must perform availability checks and reservation writes atomically in its persistence layer to prevent double booking. Appointment and register-session aggregates carry optimistic versions; the host must use the version returned by each successful save and reload before retrying stale writes.

Weekly schedule windows are local wall-clock times in the configured IANA timezone. Nonexistent local times during daylight-saving transitions are rejected; the host should define and test its policy for repeated local times. Overnight shifts must be split across weekdays. The host application remains responsible for holiday exceptions, staff-specific overrides, daylight-saving policy, and persisted schedule changes.

Availability treats `bufferSeconds` as additional occupied time after the service duration. Businesses that require a pre-service buffer should include that rule in their host-side scheduling policy.

Amounts are integer minor units. Currency exponent rules must be applied by the host application; the package does not assume every currency has two decimal places.

## Persistence starter

A first persistence slice is available under [`adapters/sqlite/`](adapters/sqlite/README.md). It is an explicit SQLite reference schema, not a complete database adapter. `PdoTransactionManager` implements the transaction port and uses savepoints for nested calls. Focused PHPUnit tests cover transaction behavior, booking persistence, tenant scoping, database constraints, audit writing, and idempotency retries; GitHub Actions has executed the suite and exposed issues that are being corrected; check the latest workflow before treating the branch as passing.

## Verification status

- PHP 8.4 syntax checks passed for the 29 domain source files in the package, using a local verification mirror of the committed source.
- 42 focused manual runtime assertions have passed across the earlier and current verification runs, covering money arithmetic, idempotency, booking lifecycle and availability, timezone handling, staff schedules, appointment transitions, cashier settlement, register movements and closeout, refund bounds, permissions, and audit metadata.
- The PHPUnit suite, including new PDO transaction and SQLite schema constraint tests, is committed but has not been executed. Composer/PHPUnit was unavailable in the preparation environment. GitHub Actions has run the suite on PHP 8.2, 8.3, and 8.4. A passing run has been observed for the persistence foundation; later changes are being rechecked before a stable status is claimed.
- Composer metadata parsed as valid JSON and the GitHub Actions workflow YAML parsed successfully.
- Both included CLI examples executed successfully against the local verification mirror.
- A package-only scan of all 67 tracked files found no client brand references, private keys, credential assignments, private-network endpoints, or deployment-specific domains. A test uses a synthetic `.test` email placeholder.
- These manual checks do not replace PHPUnit, integration tests, database concurrency tests, or independent security review.

## Important limitations

- No HTTP API, user interface, installer, or complete application. An initial SQLite schema and PDO transaction manager are included, and the cash-register session repository now has optimistic-locking tests.
- No customer PII model, staff directory, or persisted staff scheduling repository.
- The SQLite booking repository uses the overlap constraints, but a complete application command must still combine authorization, idempotency, availability checks, persistence, and audit writes in one transaction.
- No payment gateway or card processing.
- No payment ledger, payment-provider integration, refund execution workflow, or receipt renderer.
- No multi-tenant data isolation implementation; host integration must enforce it.
- No production security certification.

## Third-party notices

See [NOTICE.md](NOTICE.md) for the package's third-party dependency and source-separation statement.

## License

Flow Core is licensed under the [MIT License](LICENSE). This license applies only to the clean-room files inside `packages/flow-core`; it does not license the parent repository, the Easy!Appointments-based deployment export, client-specific implementation, or any other third-party material. See [NOTICE.md](NOTICE.md) before reusing this package alongside other components.
