# Integration Contracts

Flow Core is a domain library. It does not own an HTTP request, cookie jar, login throttling, tenant-selection UI, or transaction manager. Framework-independent credential authentication, session persistence, and tenant-membership resolution are included; the host must supply the HTTP boundary and trusted request lifecycle.

## Authentication and tenant context

- Store passwords only as PHP password_hash output using PASSWORD_DEFAULT; never accept or persist plaintext passwords outside the authentication call.
- AuthenticationService verifies credentials, issues 256-bit random bearer tokens, and persists only SHA-256 token hashes. The raw token is returned once and must be delivered only over TLS.
- Session lifetimes are bounded to five minutes through thirty days. Hosts should choose shorter access lifetimes where appropriate and implement secure renewal/rotation policies.
- Resolve a tenant context from the presented token and an active tenant membership. Never trust a tenant ID supplied by a browser without checking membership.
- Disable or revoke access promptly when a user or membership is deactivated. Session revocation is persisted and session rows cannot be deleted or altered except for their first revocation.
- AuthenticationController requires a LoginRateLimiter; the SQLite reference adapter is available. The clientKey must be derived by trusted server middleware and must not come from request JSON. Multi-instance deployments must use a shared atomic rate-limit store.
- The HTTP host remains responsible for a distributed rate-limit implementation, secure HttpOnly/Secure/SameSite cookies if cookies are used, CSRF protection for cookie-authenticated requests, TLS, origin checks, password reset, MFA, and account provisioning.
- The reference controller returns bearer tokens in a no-store JSON response. The host must enforce TLS and must never log response bodies or authorization headers.
- Do not place raw bearer tokens in URLs, logs, analytics, or exception messages. Treat them as secrets.

## Tenant isolation

Every repository method receives a `tenantId`. Implementations must:

- Resolve tenant identity from the authenticated server-side context, never trust a client-supplied tenant ID.
- Include tenant scope in every read, update, delete, conflict lookup, and uniqueness constraint.
- Reject writes when an aggregate does not belong to the requested tenant.
- Never use an unscoped fallback query.
- Add database constraints that include tenant identifiers where appropriate.

The interfaces make tenant scope visible but cannot enforce correct SQL or storage behavior by themselves. Review every adapter.

## Booking concurrency

A safe booking command should execute the following inside one database transaction:

1. Resolve the tenant and authenticated actor.
2. Authorize the requested action.
3. Claim the idempotency key for the tenant and request hash.
4. Lock or otherwise serialize the relevant staff/resource calendar.
5. Query conflicting non-terminal appointments.
6. Re-check the requested interval against current working hours and blocked periods.
7. Persist the appointment and audit event.
8. Persist the idempotent response before committing.

A check-then-insert sequence without a transaction, lock, or exclusion constraint can double-book under concurrent requests. The `BookingRepository` interface is deliberately not a concurrency guarantee. The SQLite reference schema has a staff-overlap trigger; `BookingService` checks conflicts before saving, while the database trigger remains the final race-condition guard. `BookingService` also requires a host-provided `BookingSchedulePolicy` to validate current business hours, staff schedules, holidays, breaks, and blocked periods. Appointments use optimistic versions, and callers must use the aggregate returned by `saveForTenant`.

## Register sessions and financial records

- Enforce at most one open session per tenant/register using a database constraint or equivalent atomic claim.
- Persist immutable session versions or use optimistic locking to prevent lost updates.
- Enforce uniqueness for movement references at the database level; the in-memory duplicate check is not enough across workers.
- Store monetary values as integer minor units with an explicit currency code and configured currency exponent.
- Record refunds as separate, auditable records linked to the original captured payment.
- Never store card security codes, full card numbers, or payment-provider secrets in Flow Core records.
- Require a reason and actor for manual adjustments and corrections.
- Keep an immutable audit trail for open, movement, refund, adjustment, and closeout actions.

Flow Core does not execute provider payments or refunds. `PaymentService` records only externally confirmed outcomes; the host must complete provider capture/refund operations and reconcile asynchronous webhooks before calling it. A finalized, tenant-scoped `VisitInvoice` must be persisted before capture; the amount supplied to `PaymentService` must exactly match that invoice. The SQLite reference schema enforces invoice currency and cumulative captured-payment limits in a database trigger, including direct writes and concurrent SQLite writers. Other database adapters must implement an equivalent atomic balance guard. Invoice records are immutable in this reference slice; corrections require a future adjustment workflow. Cash payments/refunds require an open register session, and invoice, payment, refund, register, idempotency, and audit writes must share one transaction-capable connection.

`BookingService`, `VisitService`, and `RegisterSessionService` require trusted tenant, actor, and role values from the host. Visit opening requires an appointment already transitioned to `checked_in`; the visit repository enforces one visit per appointment within a tenant. The SQLite register repository, idempotency store, and audit writer must use the same PDO connection and shared `PdoTransactionManager` so command writes, idempotency results, and audit events commit or roll back together. The service returns the currently persisted aggregate after an idempotent retry; clients should treat the returned version as authoritative.

## Idempotency

An `IdempotencyStore` implementation must be tenant-scoped and atomic. The same tenant/key/request hash should return the previously committed result. Reusing a key with a different request hash should return a conflict. Define expiration and retention rules, and do not silently discard an in-progress operation.

## Audit events

Audit metadata accepts scalar values only and should not contain customer PII, credentials, payment credentials, or message bodies. Store actor and tenant identifiers from trusted server-side context. Audit storage should be append-only for application roles.

## Transactions and error handling

The `TransactionManager` callback must either commit all related writes or roll them all back. Do not swallow exceptions that should abort the operation. If the host uses an external provider, use an outbox/reconciliation design rather than pretending the provider call and database write share one transaction.

## Minimum adapter tests

Before production use, test:

- Cross-tenant reads and writes are denied.
- Concurrent booking requests cannot reserve the same staff/resource interval.
- Concurrent requests with the same idempotency key execute once.
- Reuse of an idempotency key with a different payload is rejected.
- Concurrent register opens cannot create two active sessions.
- Duplicate cash movement references are rejected at persistence level.
- Refund totals cannot exceed captured payment totals under concurrent requests.
- Audit entries are appended for all financial state changes.
- Transaction failures leave no partial booking, register, refund, or audit writes.
