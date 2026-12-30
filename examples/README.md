# Runnable examples

Run these commands from the repository root after installing the dependencies:

```bash
composer install
composer demo
```

The `demo` Composer script runs both examples in sequence:

- `appointment-lifecycle.php` creates a synthetic consultation booking and confirms it.
- `visit-lifecycle.php` walks a checked-in appointment through the visit lifecycle.

You can also run either example independently:

```bash
php examples/appointment-lifecycle.php
php examples/visit-lifecycle.php
```

All identifiers, dates, and amounts are synthetic. These are executable in-memory domain demonstrations, not a hosted application or a complete booking/POS workflow. They do not connect to a database, authenticate users, enforce tenant authorization, reserve availability atomically, or execute payments. For SQLite schema setup, see the [SQLite reference adapter guide](../adapters/sqlite/README.md).
