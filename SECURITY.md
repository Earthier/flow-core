# Security Policy

## Status

Flow Core is experimental and is not production-certified. It includes framework-independent credential authentication, tenant-membership checks, SQLite reference persistence, audit storage, and payment-recording orchestration. It does not provide a complete HTTP security boundary or production tenant-isolation certification.

## Reporting a vulnerability

Until a dedicated private security-reporting channel is configured, do not publish exploit details, credentials, customer data, or production identifiers in public issues. Contact the repository maintainer through a private GitHub security advisory if that feature is enabled for the repository.

If private reporting is unavailable, request a private contact route without including exploit details.

## Integrator responsibilities

A host application must implement and independently review:

- HTTP authentication integration and authorization at every sensitive operation.
- A shared/distributed LoginRateLimiter implementation for multi-instance deployments, generic authentication errors, secure cookie settings, CSRF protection, TLS, and token renewal.
- Account provisioning, password reset, MFA, and recovery procedures.
- Tenant scoping on every read and write.
- Atomic booking reservation and idempotency persistence.
- Immutable or tamper-evident financial audit records.
- Secret storage, rotation, and least-privilege access.
- Input validation, rate limiting, CSRF protection, and secure session handling.
- Backups, restoration tests, logging, and incident response.

Do not use this experimental package as the sole security boundary for a production system.
