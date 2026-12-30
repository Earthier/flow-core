# Flow Core

Framework-independent domain primitives for appointment-based and service businesses.

> **Status: experimental foundation.** This package is newly authored as a clean-room extraction. It is not a complete booking, POS, or cashier application, is not connected to the Flow production application, and is not production-certified.

See [CHANGELOG.md](CHANGELOG.md) for the current development history. Community members can start with the [community preview testing guide](COMMUNITY_TESTING.md). Contribution and support guidance is in [CONTRIBUTING.md](CONTRIBUTING.md), [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md), [SUPPORT.md](SUPPORT.md), and [ROADMAP.md](ROADMAP.md).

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
composer demo
```

`composer demo` runs the included appointment and visit lifecycle examples. They demonstrate in-memory domain behavior and do not start a web server or create a complete application. See [Runnable examples](examples/README.md).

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
New-Item -ItemType Directory -Force .\var | Out-Null
$env:FLOW_CORE_DB = ".\var\flow-core.sqlite"
php .\bin\migrate.php
```

Linux/macOS:

```bash
mkdir -p ./var
export FLOW_CORE_DB="./var/flow-core.sqlite"
php bin/migrate.php
```

The migration runner is repeat-safe and records the applied migration. Create the database directory before running it. This initializes the persistence schema only; it does not create an administrator, seed business data, configure HTTP cookies or CSRF protection, or launch a web application. User and tenant provisioning must be performed through a trusted host-side administrative workflow.

## Included primitives

- Currency-labelled integer-minor-unit money value with overflow checks.
- Validated idempotency-key value object.
- Service definitions with duration, buffer, active state, and currency-safe base pricing.
- Tenant-scoped SQLite service catalog and staff directory repositories, with active-only listing.
- Persisted tenant business hours and staff weekly schedules with IANA timezone round-tripping.
- A SQLite booking schedule policy that enforces business hours, active staff working windows, tenant-wide closures, and staff-specific time-off blocks.
- A framework-neutral business configuration HTTP controller for service and staff catalogs, business hours, staff schedules, and one-off schedule blocks.
- A framework-neutral booking command HTTP controller for creation, status transitions, and rescheduling with required idempotency keys.
- A framework-neutral visit HTTP controller for opening visits from checked-in appointments and recording visit lifecycle transitions.
- A framework-neutral visit-invoice HTTP controller for finalizing a host-calculated invoice total after service completion.
- Tenant-scoped read-only booking and visit lookup endpoints with separate `booking.read` and `visit.read` capabilities.
- A framework-neutral register-session HTTP controller for opening tills, recording movements, and closing sessions with counted cash.
- A framework-neutral payment HTTP controller for recording externally confirmed captures and refunds against finalized visit invoices.
- Booking creation validates the current tenant service is active and that the request duration and quote currency still match its current definition.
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
- Credential authentication using PHP password verification, random opaque session tokens stored only as SHA-256 hashes, bounded session lifetime, revocation, and tenant-membership-backed context resolution.
- Framework-neutral authentication HTTP controller for login, tenant-context resolution, and logout, with a host-supplied login rate limiter; a SQLite reference limiter is included.
- Tenant-scoped repository, transaction, idempotency, and audit-writer interfaces.
- An authorized register-session application service for open, movement, and close commands with idempotency and audit events.
- An authorized booking application service for create, status transition, and reschedule commands with idempotency and audit events.
- An authorized visit application service for front-desk visit opening and lifecycle transitions.
- Immutable visit invoices and a payment/refund application service that records externally confirmed outcomes, matches the persisted invoice, enforces database-level payment/refund bounds, and records cash drawer effects.


## Register-session report API

The read-only `GET /api/v1/reports/register-sessions?from=...&to=...&limit=25&offset=0` endpoint returns tenant-scoped cashier session history, opening float, expected and counted balances, closeout variance, and movement totals by type. Timestamps must be RFC 3339 values with explicit timezones; the range is normalized to UTC and capped at 31 days. Results retain each session's currency and do not combine different currencies. The endpoint requires `report.read` and uses bounded pagination (maximum 100 sessions per page).

## Daily financial report API

The read-only `GET /api/v1/reports/daily-financials?from=...&to=...` endpoint returns daily captured totals, refunds, net collected amounts, payment counts, refund counts, and payment-method totals. Both parameters must be RFC 3339 date-times with explicit timezones. Report days are grouped in UTC, amounts remain separated by currency, and the requested range cannot exceed 31 days. The authenticated tenant context supplies the tenant; callers need the `report.read` capability. The SQLite reference adapter includes supporting indexes.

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

The `Ports` namespace defines contracts for tenant-scoped booking and register repositories, transactions, idempotency, and audit writing. A PDO transaction manager with nested savepoint support is now included, along with ordered SQLite migrations for tenant-scoped appointments, visits, finalized invoices, payments/refunds, register sessions, movements, idempotency records, and append-only audit events. The SQLite schema includes database-level staff-overlap and one-open-register constraints, validates movement currency/session state, and makes movement and audit rows immutable. The SQLite booking repository now uses optimistic version checks; the idempotency store and audit writer provide tenant-scoped storage. Booking timestamps preserve microsecond precision, and the idempotency store commits its claim and JSON result in the same transaction. The idempotency adapter requires the same PDO connection as its transaction manager and returns JSON-native values consistently. The SQLite cash-register session repository is implemented with tenant-scoped reads, append-only movements, signed adjustment support, and optimistic version checks. `RegisterSessionService` coordinates authorized open, movement, and close commands with idempotency and audit writes. `BookingService` coordinates authorized booking creation, status changes, and rescheduling, using optimistic versions and the database overlap constraint. New booking creation resolves the service from the current tenant catalog and rejects missing or inactive services, stale durations, and quote-currency changes. `BusinessConfigurationService` coordinates capability-checked tenant configuration reads and transactional writes with audit events. `VisitService` coordinates visit opening from checked-in appointments and visit lifecycle transitions.

See [Integration Contracts](INTEGRATION_CONTRACTS.md) for required invariants.

## Business configuration HTTP API

`BusinessConfigurationController` exposes a small framework-neutral configuration API. The host must authenticate the request and pass a trusted `TenantContext`; the controller does not parse tenant or actor identity from request JSON.

| Method | Endpoint | Purpose |
|---|---|---|
| GET / PUT | `/api/v1/services` / `/api/v1/services/{serviceId}` | List, read, and save service definitions |
| GET / PUT | `/api/v1/staff` / `/api/v1/staff/{staffId}` | List, read, and save staff records |
| GET / PUT | `/api/v1/business-hours` | Read or save recurring business hours |
| GET / PUT | `/api/v1/staff/{staffId}/schedule` | Read or save a staff weekly schedule |
| PUT / DELETE | `/api/v1/schedule-blocks/{blockId}` | Save or remove a business closure or staff time-off block |

The configured `CapabilityPolicy` must grant `service.read`, `service.manage`, `staff.read`, `staff.manage`, `schedule.read`, and `schedule.manage` as appropriate. The configuration repositories, `TransactionManager`, and `AuditWriter` must share the same transaction-capable connection.

`BookingController` exposes booking commands:

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/v1/bookings` | Create a booking from the current tenant service definition |
| PATCH | `/api/v1/bookings/{appointmentId}/status` | Apply a booking lifecycle transition |
| PUT | `/api/v1/bookings/{appointmentId}/reschedule` | Reschedule while preserving appointment duration |

Every booking command requires a valid `Idempotency-Key` header. The controller requires a trusted `TenantContext`, and the host must configure the booking repository, service catalog, schedule policy, idempotency store, and audit writer with the transaction behavior required by `BookingService`.

`ResourceQueryController` exposes read-only lookup endpoints:

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/bookings/{appointmentId}` | Retrieve one booking in the active tenant |
| GET | `/api/v1/visits/{visitId}` | Retrieve one visit in the active tenant |

The host must grant `booking.read` and `visit.read` separately. Unknown or cross-tenant IDs return the same not-found response.

`ResourceListController` exposes bounded tenant-scoped collection reads:

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/bookings?status=confirmed&limit=25&offset=0` | List bookings, optionally filtered by a valid booking status |
| GET | `/api/v1/visits?status=checked_in&limit=25&offset=0` | List visits, optionally filtered by a valid visit status |

Both list endpoints default to 25 records, accept a maximum page size of 100, and return `total`, `limit`, `offset`, and `has_more` pagination metadata. The `booking.read` and `visit.read` capabilities are checked independently. Tenant identity is taken only from the trusted `TenantContext`; it is never accepted from query parameters. The SQLite adapter uses deterministic newest-first ordering with an ID tie-breaker.

`VisitInvoiceController` exposes invoice finalization:

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/v1/visits/{visitId}/invoice` | Finalize the trusted host-calculated total for a visit awaiting payment |

Invoice finalization requires the `invoice.finalize` capability and an `Idempotency-Key`. The host must calculate the authoritative total from trusted catalog, tax, discount, and adjustment data; the request amount must never be accepted directly from an untrusted customer-facing client. Finalized invoices are immutable and unique per tenant/visit.

`VisitController` exposes visit commands:

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/v1/visits` | Open a visit from a checked-in appointment |
| PATCH | `/api/v1/visits/{visitId}/status` | Record a chronological visit lifecycle transition |

Visit commands also require a valid `Idempotency-Key` header and trusted `TenantContext`. `VisitService` synchronizes the linked appointment status when service starts and when service is completed.

`RegisterSessionController` exposes cashier drawer commands:

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/v1/register-sessions` | Open a register session with an opening float |
| POST | `/api/v1/register-sessions/{sessionId}/movements` | Record a cash sale, refund, expense, paid-in/out, or adjustment |
| POST | `/api/v1/register-sessions/{sessionId}/close` | Close a session using the counted cash balance |

Register commands require a valid `Idempotency-Key` header and trusted `TenantContext`. The controller returns the expected balance and closeout variance; it does not process customer payments or provider transactions.

`PaymentController` exposes payment settlement records:

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/v1/payments/capture` | Record an externally confirmed payment against the finalized visit invoice |
| POST | `/api/v1/payments/{paymentId}/refunds` | Record an externally confirmed refund against a captured payment |

Payment commands require a valid `Idempotency-Key` header and trusted `TenantContext`. The controller obtains the amount due from the tenant's finalized invoice repository rather than trusting a client-supplied balance. The host must complete and confirm any external provider operation before invoking these endpoints. Flow Core does not accept card numbers, CVVs, provider secrets, or raw payment credentials.

`FinancialQueryController` exposes read-only invoice and settlement history:

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/v1/visits/{visitId}/invoice` | Retrieve the finalized invoice for a visit |
| GET | `/api/v1/visits/{visitId}/payments?limit=25&offset=0` | Retrieve captured payment history for a visit |
| GET | `/api/v1/payments/{paymentId}/refunds?limit=25&offset=0` | Retrieve refund history for a captured payment |

Invoice reads require `invoice.read`; payment and refund history require `payment.read`. Payment and refund collections use newest-first ordering, default to 25 records, cap page size at 100, and return total/has-more pagination metadata. The SQLite adapter scopes every lookup to the trusted tenant context and returns a constrained projection of financial fields.

Register session reporting is available through `RegisterSessionReportController` at `GET /api/v1/reports/register-sessions?from=...&to=...&limit=25&offset=0`. It uses the trusted tenant context and the `report.read` capability, requires RFC 3339 timestamps with explicit timezones, normalizes the range to UTC, and limits each report to 31 days and 100 sessions per page. Results include opening float, expected and counted balances, variance (counted minus expected; null while open), and movement totals by type. Currency is kept per session; the report never combines different currencies. Sessions are selected by opening time using an inclusive start and exclusive end.

## Design boundaries

This package intentionally has no database, framework, HTTP, payment-provider, messaging, or CRM dependencies. A host application must supply authentication, tenant scoping, authorization actor resolution, payment/CRM integrations, and the remaining persistence adapters. SQLite booking, register, visit, invoice, payment, refund, audit, idempotency, service-catalog, staff-directory, business-hours, staff-schedule, and one-off schedule-block adapters are included as a reference. Recurring holiday rules, breaks, and resource allocation remain host responsibilities.

The booking request and appointment objects validate domain state; they do not reserve a slot. A production application must perform availability checks and reservation writes atomically in its persistence layer to prevent double booking. Appointment and register-session aggregates carry optimistic versions; the host must use the version returned by each successful save and reload before retrying stale writes.

Weekly schedule windows are local wall-clock times in the configured IANA timezone. Nonexistent local times during daylight-saving transitions are rejected; the host should define and test its policy for repeated local times. Overnight shifts must be split across weekdays. The SQLite reference repositories persist tenant business hours, staff weekly schedules, tenant-wide closure blocks, and staff-specific time-off blocks. Recurring holiday rules, breaks, and policy for repeated local times during daylight-saving transitions remain host responsibilities.

Availability treats `bufferSeconds` as additional occupied time after the service duration. Businesses that require a pre-service buffer should include that rule in their host-side scheduling policy.

Amounts are integer minor units. Currency exponent rules must be applied by the host application; the package does not assume every currency has two decimal places.

## Persistence starter

A first persistence slice is available under [`adapters/sqlite/`](adapters/sqlite/README.md). It is an explicit SQLite reference schema, not a complete database adapter. `PdoTransactionManager` implements the transaction port and uses savepoints for nested calls. Focused PHPUnit tests cover transaction behavior, booking and visit persistence, tenant scoping, invoice/payment balance constraints, audit writing, idempotency retries, and repeat-safe migrations. Check the latest GitHub Actions run before integrating changes.

## Verification status

- GitHub Actions passed on PHP 8.2, 8.3, and 8.4.
- Authentication integration coverage includes credential verification, disabled users, tenant membership checks, token expiry/revocation, and password-hash rotation.
- PHPUnit: **183 tests, 493 assertions passed** in the latest confirmed run.
- CI syntax checks passed for PHP files under `src/`, `tests/`, `bin/`, and `examples/`.
- The initial clean-room package export was scanned for client brand references, private keys, credential assignments, private-network endpoints, and deployment-specific domains. Later additions are community-authored and must remain subject to review.
- Composer metadata and the GitHub Actions workflow were validated.
- The earlier CLI examples passed local verification. The migration command is exercised against a temporary SQLite database in PHPUnit and verified to be repeat-safe.
- Passing tests do not replace production concurrency testing, an independent security review, or deployment-specific validation.

## Important limitations

- No advanced booking/visit search (date, customer, or staff filters), payment reconciliation, user interface, installer, or complete application. Daily financial and register-session reporting HTTP endpoints are included. Read-only invoice, payment, and refund history endpoints are included. Framework-neutral authentication, business-configuration, booking, visit, visit-invoice, register-session, and payment command controllers are included. Ordered SQLite migrations and a PDO transaction manager are included.
- No customer PII model, recurring holiday calendar, break manager, or general business HTTP API. Tenant-scoped staff records, recurring schedules, one-off business closures, and staff time-off blocks are included.
- `BookingService` coordinates authorization, idempotency, staff-conflict checks, persistence, and audit writes. The host must provide the required schedule policy and configure the booking, idempotency, and audit adapters on one transaction-capable connection.
- No payment gateway or card processing. `PaymentService` records confirmed payment/refund outcomes only; the host must integrate the provider and persist a finalized visit invoice before capture. The SQLite reference schema guards cumulative captures against that invoice.
- Tenant membership records and tenant-context resolution are included, but they are not a complete multi-tenant security boundary. Hosts must derive the requested tenant from trusted routing or server-side selection and enforce the returned context on every operation.
- No production security certification. The authentication service does not provide HTTP middleware, login throttling, password reset, MFA, secure cookie configuration, CSRF protection, or account provisioning.

## Third-party notices

See [NOTICE.md](NOTICE.md) for the package's third-party dependency and source-separation statement.

## License

Flow Core is licensed under the [MIT License](LICENSE). This license applies only to the clean-room files in this public repository; it does not license the original private repository, the Easy!Appointments-based deployment export, client-specific implementation, or any other third-party material. See [NOTICE.md](NOTICE.md) before reusing this package alongside other components.
