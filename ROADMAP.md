# Roadmap

Flow Core is an experimental domain library, not a complete business application. The roadmap is directional and does not promise release dates.

## Current foundation

- [x] Initial SQLite reference schema with tenant-scoped tables, staff-overlap trigger, one-open-register constraint, unique movement references, and append-only audit triggers.
- [x] PDO transaction manager with nested savepoint support and passing CI tests.
- [x] Tenant-scoped SQLite booking repository with microsecond-precision persistence and conflict queries.
- [x] SQLite audit writer and atomic idempotency store using the shared PDO transaction manager.
- [x] Tenant-scoped SQLite register-session repository with append-only movement persistence and optimistic locking.
- [x] Port-level concurrency exception contract, independent of PDO implementation.
- [x] Register application commands for open, movement, and close, with capability checks, idempotency, and audit writes.
- [x] Booking application commands for create, status transition, and reschedule, with capability checks, idempotency, audit writes, optimistic version checks, and a required host schedule-policy port.
- [x] Tenant-scoped SQLite visit repository with lifecycle timestamps and optimistic locking.
- [x] Append-only SQLite visit invoices, captured-payment and refund ledgers with database-level cumulative payment and refund protection.
- [x] Payment/refund application service with cash drawer integration and audit/idempotency.
- [x] Repeat-safe SQLite migration CLI with applied-version tracking.
- [x] Visit application commands for opening from checked-in appointments and transitioning visit states, with authorization, idempotency, and audit events.

- [x] Money and idempotency value objects.
- [x] Service definitions and recurring working schedules.
- [x] Staff slot generation, booking requests, appointment aggregate and lifecycle.
- [x] Visit lifecycle and chronological milestone tracking.
- [x] Cash settlement, cash drawer, register session and closeout domain logic.
- [x] Refund amount validation.
- [x] Capability policy, tenant-scoped repository ports, transaction and idempotency interfaces.
- [x] Audit event model and examples.

## Next engineering milestones

1. **Persistence integration hardening:** finish integration coverage for booking, audit, idempotency, and register-session adapters across supported PHP versions.
2. **Concurrency and idempotency:** verify double-booking prevention, one-open-register enforcement, duplicate movement prevention, stale register-session updates, and safe retry behavior.
3. **Application services:** payment-provider reconciliation and invoice adjustment/allocation workflows. Booking, visit, register, finalized visit invoice, payment capture, and refund command services are implemented as reference slices.
4. **HTTP/API boundary:** production framework adapters, request validation, distributed rate-limit deployment, CSRF protection, secure cookies, and authorization middleware. A SQLite reference rate limiter is available for single-database deployments. A framework-neutral authentication controller now provides login, tenant-context, and logout endpoints.
5. **Business configuration:** locale, timezone, currency exponent, service catalog, staff schedules, holidays, and payment methods.
6. **User interface:** public booking, reception, staff calendar, visit operations, cashier, and reporting.
7. **Release hardening:** supported deployment guide, backup/restore, upgrade process, dependency scanning, security review, and clean-install tests.

## Out of scope for the current package

Payment processing, CRM/messaging integrations, accounting exports, receipt rendering, account provisioning, password reset, MFA, HTTP session/cookie controls, complete tenant isolation enforcement, and a full UI are not implemented. They should be added as replaceable adapters or host-application features rather than hard-coded into the domain core.
