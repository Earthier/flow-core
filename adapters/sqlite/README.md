# SQLite reference adapter

This directory contains an initial SQLite schema for community adapters.

## Scope

- Tenant-scoped appointment, visit, immutable visit-invoice, captured-payment, refund, register-session, movement, idempotency, and audit tables.
- Tenant-scoped SQLite repositories for bookings, visits, invoices, register sessions, user accounts, tenant memberships, authentication sessions, service catalog, and staff directory.
- Persisted tenant business hours and staff weekly schedules with timezone metadata and ordered working windows.
- A reference booking schedule policy that checks business hours, active staff membership, staff working windows, tenant-wide closure blocks, and staff-specific time-off blocks.
- A framework-neutral business configuration HTTP controller; the host must resolve a trusted TenantContext before dispatch.
- Tenant-scoped SQLite schedule-block repository for one-off business closures and staff time off, stored as UTC microsecond intervals.
- Database-level prevention of overlapping active appointments for an assigned staff member.
- One open register session per tenant/register.
- Unique movement references per tenant/session.
- Movement inserts require an open register session and matching currency; movement rows are immutable.
- Append-only audit rows through SQLite triggers.
- SHA-256-only authentication token storage, unique session hashes, and database-enforced session immutability except one-way revocation.
- SQLite login rate-limit state keyed by a SHA-256 digest of the trusted client/email pair, with atomic failure-window updates and temporary lockout.
- Append-only visit invoices, captured payments, and refunds, with database triggers preventing cumulative payments above the finalized visit invoice and cumulative refunds above the captured payment amount.
- UTC Unix-microsecond timestamps and integer currency minor units.

The migrations are intentionally database-specific. The included CLI command discovers `*.sql` files in filename order, applies each unapplied migration in its own transaction, and records each version. Already-applied versions are skipped, so rerunning the command is safe. Add future migrations with the next zero-padded numeric prefix (for example, `002_...sql`); do not edit a migration that has already been applied to a shared database. This remains a reference adapter, not a complete production persistence layer.

## Apply

Requirements: PHP 8.2+, PDO, and the `pdo_sqlite` extension. The core domain library does not require SQLite; Composer lists this extension as an optional suggestion.

Use the included migration command after creating the target directory:

```powershell
$env:FLOW_CORE_DB = ".\\var\\flow-core.sqlite"
php .\\bin\\migrate.php
```

Or use your deployment's migration runner to apply every `*.sql` file in filename order, recording each migration version so applied files are not run again.

```sh
php bin/migrate.php
```

Ensure the connection enables foreign-key enforcement. The migration also enables it for the connection that executes the file; SQLite foreign-key enforcement is connection-scoped, so configure it on every application connection.

## Important limitations

- The SQLite booking, visit, idempotency, audit, and cash-register session repositories are implemented, alongside the PDO transaction manager. Booking, visit, and register-session saves return the new version; callers must retain it and reload on concurrency conflicts.
- The appointment triggers protect staff-assigned overlaps, but do not allocate unassigned bookings or other shared resources.
- The authentication service resolves active membership for a requested tenant, but the host must still enforce that context on every operation and derive tenant selection from trusted server-side routing or session state.
- Login rate limits, secure cookies, CSRF protection, password reset, MFA, and user/tenant provisioning remain host responsibilities.
- Recurring holiday calendars, breaks, and resource-level scheduling remain host responsibilities. One-off tenant closures and staff time-off intervals can be persisted as schedule blocks.
- Business configuration writes and audit events must use the same transaction-capable PDO connection. The controller is not a substitute for host authentication middleware or a complete business API.
- SQLite serializes writes; production throughput and lock behavior must be tested for the target workload.
- The idempotency adapter has no automatic expiry or stale-record cleanup policy. Hosts must define retention, cleanup, and operational recovery rules. Handle SQLite busy/locked errors with a bounded retry policy.
- The register repository maps each movement type to the domain's signed drawer effect. Movement actor IDs and occurrence timestamps are required for persistence; the adapter will reject movements missing either field.

Treat this schema as an integration starting point, not production certification.
