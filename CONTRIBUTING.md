# Contributing to Flow Core

Flow Core is an experimental, framework-independent library for service-business domain logic. Contributions are welcome under the package's MIT license.

## Before opening a change

1. Keep domain code independent of frameworks, databases, vendors, and client-specific deployments.
2. Do not include real customer, staff, business, or operational data in fixtures or examples.
3. Add or update PHPUnit tests for behavior changes, boundary conditions, and invalid inputs.
4. Preserve integer-minor-unit money arithmetic; do not use floating-point values for financial calculations.
5. Document timezone, currency, concurrency, and persistence assumptions explicitly.
6. Run `composer test`, PHP syntax checks, and the examples locally when the development environment supports them.
7. Keep public APIs small and explain breaking changes.

## Pull requests

Describe the behavior, compatibility impact, tests run, and any migration or security implications. Keep changes focused and avoid mixing refactors with behavior changes. Do not claim tests passed unless they were actually executed.

## Scope

The MIT license applies only to the clean-room Flow Core package. Do not copy source, assets, branding, configuration, or operational data from the parent repository's legacy deployment export into contributions.
