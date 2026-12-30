# Community preview testing

Flow Core is open for experimental community evaluation. This guide helps contributors report useful findings without treating the project as a complete application.

## Start here

1. Clone the repository and follow the [README installation steps](README.md#download-and-install-for-development).
2. Run `composer test`.
3. Run `composer demo`.
4. Review the [SQLite adapter guide](adapters/sqlite/README.md) if you are evaluating persistence.
5. Read [Integration Contracts](INTEGRATION_CONTRACTS.md) and [SECURITY.md](SECURITY.md) before integrating the package into another application.

## Useful areas to evaluate

- Booking lifecycle and invalid state transitions.
- Schedule windows, timezones, closures, and staff time off.
- Tenant-scoped reads and authorization behavior.
- Idempotency and optimistic concurrency expectations.
- Register-session movements and closeout variance.
- Invoice finalization, externally confirmed payment records, and refund limits.
- Daily financial and register-session reports.
- SQLite migrations, repeat-safe migration behavior, and tenant isolation.

The included examples are in-memory demonstrations. They do not start a web server or provide a complete booking, POS, or cashier application.

## Report a finding

Open a [GitHub Issue](https://github.com/Earthier/flow-core/issues/new/choose) and include:

- The exact commit SHA or release tag tested.
- PHP version, operating system, and relevant extension versions.
- The command or API operation used.
- Minimal synthetic input and steps to reproduce.
- Expected behavior and actual behavior.
- Whether the issue is a defect, unclear documentation, integration question, or proposed improvement.

Do not include real customer, staff, appointment, payment, credential, or business data. Do not publish security vulnerabilities or exploit details in a public issue; follow [SECURITY.md](SECURITY.md).

## Scope and expectations

This is an experimental library foundation, not a production-certified application. Hosts remain responsible for HTTP middleware, secure cookies and CSRF controls, tenant isolation, provisioning, provider integrations, backups, and deployment-specific security and concurrency validation.

Community feedback is welcome. Maintainer response times and compatibility guarantees are not established.
