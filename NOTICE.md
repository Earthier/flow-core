# Third-Party Notices

## Flow Core source

The PHP source under `src/` is a newly authored, framework-independent domain package. It does not copy source files, assets, or integrations from the Easy!Appointments or client deployment trees in the parent repository.

The package uses PHP standard-library classes. It does not bundle third-party runtime code.

## Development dependency

The test suite declares PHPUnit as a development dependency in `composer.json`. Composer resolves and installs PHPUnit and its transitive dependencies for development/testing; those packages retain their own licenses and notices.

## Separation from the legacy deployment export

The parent repository contains a separate Easy!Appointments-based deployment export with upstream licensing and attribution requirements. That legacy source tree is not part of this package directory and must not be copied into a public distribution without a separate source and license review.
