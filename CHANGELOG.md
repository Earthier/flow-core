# Changelog

All notable changes to Flow Core are documented here.

The project is currently experimental; versions and compatibility guarantees may change before a stable release.

## Unreleased
- Added tenant-scoped cashier register-session reporting with bounded pagination, opening/expected/counted balances, closeout variance, and cash movement breakdowns by type. Open sessions report a null counted balance and variance; currencies remain separate.
- Added a Composer `demo` script and extended CI to lint and execute both lifecycle examples on PHP 8.2, 8.3, and 8.4.

- Added tenant-scoped service catalog and staff directory repository ports with SQLite reference implementations.
- Added persisted tenant business hours and staff weekly schedules, including timezone and recurring-window round trips.
- Added a SQLite booking schedule policy that checks business hours, active staff membership, and staff working windows.
- Added business-configuration integration tests for tenant isolation, active filtering, schedule persistence, and policy enforcement.
- Connected booking creation to the current tenant service catalog; missing or inactive services, stale duration requests, and currency mismatches are rejected.
- Included the customer identifier in the booking idempotency fingerprint to prevent cross-customer key reuse.
- Added tenant-scoped one-off schedule blocks for business closures and staff time off, with SQLite persistence and booking-policy enforcement.
- Added schedule-block overlap, tenant-isolation, deletion, and policy integration tests.
- Added BusinessConfigurationService with role-capability checks, transaction-wrapped repository writes, and audit events.
- Added a framework-neutral business configuration HTTP controller for service/staff catalogs, business hours, staff schedules, and schedule-block management.
- Added HTTP integration tests for tenant isolation, authorization, malformed requests, validation errors, and configuration persistence.
- Added BookingController endpoints for booking creation, status transitions, and rescheduling, all requiring Idempotency-Key headers.
- Added HTTP booking tests for idempotent creation, lifecycle transitions, rescheduling, authorization, missing services, and staff conflicts.
- Added a dedicated AuthorizationException so HTTP controllers can distinguish denied capabilities from booking/configuration conflicts.
- Added VisitController endpoints for opening a visit from a checked-in appointment and recording visit lifecycle transitions.
- Added visit HTTP integration tests for idempotent opening, lifecycle progression, linked appointment synchronization, authorization, and validation.
- Added RegisterSessionController endpoints for opening registers, recording typed movements, and closing sessions with counted balances.
- Added register HTTP integration tests for idempotency, movement accounting, closeout variance, duplicate conflicts, and authorization.
- Added PaymentController endpoints for recording externally confirmed payment captures and refunds against finalized invoices.
- Added payment HTTP tests for idempotent cash capture, tender/change accounting, refund drawer outflow, authorization, missing invoices, and idempotency requirements.

- Added an atomic SQLite login rate limiter with configurable failure windows and lockout duration; it stores only a SHA-256 digest of the trusted client/email pair.
- Added rate-limit tests for lockout, retry delay, success reset, independent client/email keys, and storage privacy.

- Added framework-neutral authentication HTTP request/response values and login, tenant-context, and logout endpoints with bounded request bodies, no-store responses, and a required host-supplied login rate limiter.
- Added HTTP controller tests for login, tenant context, logout, rate limiting, malformed requests, and route/method handling.

- Added user accounts, tenant memberships, hashed opaque authentication sessions, session revocation, credential verification, and tenant-context resolution backed by active membership checks.
- Added SQLite identity and session repositories with append-only session records and database-enforced revocation-only updates.
- Added authentication integration tests for invalid credentials, disabled accounts, tenant isolation, expiry, revocation, and session immutability.

- Added deterministic, ordered SQLite migration discovery with one transaction per unapplied migration and repeat-safe version tracking.
- Added immutable, tenant-scoped visit invoices and database-level SQLite enforcement that cumulative captured payments cannot exceed the finalized invoice balance.
- Updated payment capture orchestration to require a persisted invoice and verify that the supplied amount due matches its finalized total.

- Added currency-safe integer-minor-unit money arithmetic and idempotency-key validation.
- Added service definitions, weekly working schedules, staff availability, booking requests, appointment lifecycle and rescheduling rules.
- Added visit milestone tracking with chronological event validation.
- Added cashier settlement, cash drawer, immutable register sessions, cash movement, closeout variance, and refund-bound validation.
- Added configurable capability policy, tenant-scoped persistence ports, transaction/idempotency interfaces, and audit metadata.
- Added PHPUnit tests, PHP 8.2–8.4 CI workflow, integration contracts, and runnable examples.
- Added an initial SQLite reference schema with tenant-scoped records, staff booking-overlap protection, one-open-register enforcement, unique movement references, open-session/currency validation for movements, immutable movement rows, and append-only audit triggers.
- Added a PDO transaction manager with nested savepoint support and tests for commit, rollback, and nested rollback.
- Added a tenant-scoped SQLite booking repository with microsecond-precision timestamp persistence, conflict queries, and integration tests.
- Added a SQLite audit writer with tenant-scoped append-only event storage.
- Added a SQLite register-session repository with tenant-scoped reads, immutable movement rows, signed adjustment persistence, and optimistic version checks.
- Added a persistence-port concurrency exception so application services do not depend on PDO adapter internals.
- Added register application commands with deny-by-default capability checks, idempotent retries, and append-only audit events.
- Added appointment optimistic version checks and booking application commands for creation, status transitions, and rescheduling.
- Added a required host schedule-policy port so booking commands validate working hours, staff schedules, holidays, breaks, and blocked periods before persistence.
- Added tenant-scoped SQLite visit persistence with chronological lifecycle milestones and optimistic version checks.
- Added visit application commands for front-desk opening, lifecycle transitions, idempotent retries, authorization, and audit events.
- Synchronized appointment status with visit service start and completion within the same transaction.
- Added append-only captured-payment and refund records, tenant-scoped SQLite repositories, cumulative refund constraints, and payment/refund command orchestration with cash register movements.
- Added a repeat-safe SQLite migration CLI that records applied schema versions and validates the required environment configuration.
- Added an atomic SQLite idempotency store that records JSON-compatible results in the same transaction as the operation and verifies that it shares the transaction manager's PDO connection.
- Added SQLite schema tests for tenant-scoped booking overlap, register-session uniqueness, movement references, and immutable audit events.
- Licensed the clean-room package under MIT; the license does not extend to the legacy deployment export.


- Added tenant-scoped booking and visit collection read endpoints with status filters and bounded offset pagination.
- Added a SQLite reference adapter for paginated resource lists and separate read-capability checks.
- Added tenant-scoped finalized invoice lookup and paginated captured-payment/refund history read endpoints.
- Added separate invoice/payment read capabilities and SQLite financial-history projections.
- Added tenant-scoped daily financial reporting with UTC date grouping, currency-separated captured/refund/net totals, payment-method breakdowns, a dedicated `report.read` capability, and a bounded 31-day query window.
- Latest confirmed test suite after register-session reporting: 183 tests and 493 assertions on PHP 8.2, 8.3, and 8.4.
