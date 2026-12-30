# Roadmap

Flow Core is an experimental domain library, not a complete business application. The roadmap is directional and does not promise release dates.

## Current foundation

- [x] Money and idempotency value objects.
- [x] Service definitions and recurring working schedules.
- [x] Staff slot generation, booking requests, appointment aggregate and lifecycle.
- [x] Visit lifecycle and chronological milestone tracking.
- [x] Cash settlement, cash drawer, register session and closeout domain logic.
- [x] Refund amount validation.
- [x] Capability policy, tenant-scoped repository ports, transaction and idempotency interfaces.
- [x] Audit event model and examples.

## Next engineering milestones

1. **Reference persistence adapter:** choose a supported database, add schema/migrations, transaction handling, optimistic locking, and tenant-scoped repositories.
2. **Concurrency and idempotency:** prove double-booking prevention, one-open-register enforcement, duplicate movement prevention, and safe retry behavior with integration tests.
3. **Application services:** booking commands, cancellation/rescheduling, visit operations, register open/close, payment allocation, and refund orchestration.
4. **HTTP/API boundary:** authentication integration, tenant resolution, request validation, rate limits, and authorization middleware.
5. **Business configuration:** locale, timezone, currency exponent, service catalog, staff schedules, holidays, and payment methods.
6. **User interface:** public booking, reception, staff calendar, visit operations, cashier, and reporting.
7. **Release hardening:** supported deployment guide, backup/restore, upgrade process, dependency scanning, security review, and clean-install tests.

## Out of scope for the current package

Payment processing, CRM/messaging integrations, accounting exports, receipt rendering, production authentication, tenant isolation enforcement, and a full UI are not implemented. They should be added as replaceable adapters or host-application features rather than hard-coded into the domain core.
