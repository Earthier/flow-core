# SQLite reference adapter

This directory contains an initial SQLite schema for community adapters.

## Scope

- Tenant-scoped appointment, register-session, movement, idempotency, and audit tables.
- A tenant-scoped PDO booking repository with microsecond-precision time round-tripping and conflict queries.
- Database-level prevention of overlapping active appointments for an assigned staff member.
- One open register session per tenant/register.
- Unique movement references per tenant/session.
- Movement inserts require an open register session and matching currency; movement rows are immutable.
- Append-only audit rows through SQLite triggers.
- UTC Unix-microsecond timestamps and integer currency minor units.

The migration is intentionally database-specific. It is not automatically applied by Flow Core and is not yet a complete repository implementation.

## Apply

Use a fresh SQLite database and apply the migration using your deployment's migration runner:

```sh
sqlite3 flow-core.sqlite < adapters/sqlite/migrations/001_initial_schema.sql
```

Ensure the connection enables foreign-key enforcement. The migration also enables it for the connection that executes the file; SQLite foreign-key enforcement is connection-scoped, so configure it on every application connection.

## Important limitations

- The SQLite `BookingRepository` and PDO transaction manager are implemented. `CashRegisterSessionRepository`, `IdempotencyStore`, and `AuditWriter` adapters are still outstanding.
- The appointment triggers protect staff-assigned overlaps, but do not allocate unassigned bookings or other shared resources.
- A host must still authorize every operation and derive tenant IDs from trusted server-side identity.
- SQLite serializes writes; production throughput and lock behavior must be tested for the target workload.
- Idempotency claim/result handling still needs an atomic adapter implementation. Do not use the table as a drop-in implementation without that logic.
- Financial movement types and signed effects must be mapped explicitly by a repository; this schema does not infer accounting semantics.

Treat this schema as an integration starting point, not production certification.
