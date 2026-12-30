# Examples

Run these examples from the `packages/flow-core` directory after installing the development dependencies:

```bash
composer install
php examples/appointment-lifecycle.php
php examples/visit-lifecycle.php
```

All identifiers and values are synthetic. These examples demonstrate in-memory domain behavior only. They do not connect to a database, enforce authorization, reserve availability atomically, or execute payments.
