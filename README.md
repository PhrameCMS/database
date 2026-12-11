<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Database (`phramecms/database`)

Database abstraction module for **PhrameCMS**, providing portable query building, schema DDL management, and pluggable storage drivers.

## Installation

```bash
composer require phramecms/database
```

## Responsibilities

- **`ConnectionInterface`**: Unified abstraction for parameterized queries, transactions (`beginTransaction`, `commit`, `rollback`, `transactional()`, `afterCommit()`), and driver metadata.
- **Fluent `QueryBuilder`**: Safe, dialect-aware `SELECT`, `INSERT`, `UPDATE`, and `DELETE` builders using bound parameters exclusively (never string-interpolated user/agent values).
- **Portable `SchemaBuilder`**: Declarative DDL for creating, altering, and dropping tables, columns, primary/unique keys, foreign keys, and indexes across database engines — enabling modules like `config`, `user`, and `entity` to manage tables portably.
- **Pluggable Drivers**:
  - Internal `doctrine/dbal`-backed SQL driver (`PhrameCms\Database\Driver\Dbal*`) supporting **SQLite**, **PostgreSQL**, and **MySQL/MariaDB**.
  - Pure-PHP in-memory driver for ultra-fast, zero-extension unit and integration testing.
- **Migration Tracking**: Lightweight module-scoped schema version tracking.

## Zero Vendor Leak Boundary

`phramecms/database` follows the **Hexagonal / Anti-Corruption Layer** pattern: `doctrine/dbal` (`^4.2`) is encapsulated strictly as an **internal SQL driver dependency** behind `PhrameCms\Database\Contract\*`, avoiding SQL dialect/DDL reinvention with **zero vendor lock-in** across PhrameCMS:

- `Doctrine\DBAL\*` classes and exceptions are strictly internal to `PhrameCms\Database\Driver\Dbal*` (and internal builders).
- `Doctrine\DBAL\*` types **MUST NEVER** appear in `PhrameCms\Database\Contract\*`, public DTOs, or public exceptions — always translate DBAL exceptions into `PhrameCms\Database\Exception\*`.
- Downstream modules (`config`, `user`, `entity`) **MUST** depend only on `PhrameCms\Database\Contract\*`.

## Explicitly Out of Scope

- ORM / ActiveRecord / CMS entity modeling (see [`phramecms/entity`](https://github.com/PhrameCMS/entity)); `doctrine/orm` is **never** used in PhrameCMS
- Configuration sync or diffing (see [`phramecms/config`](https://github.com/PhrameCMS/config))
- Exposing raw SQL execution to AI agents (agents interact only through typed Operations in higher-level modules)

## Dependencies

- PHP `^8.5`
- `doctrine/dbal` (`^4.2`, internal SQL driver dependency — strictly encapsulated behind `PhrameCms\Database\Contract\*`)
- `phramecms/core` (`^0.2`)
- `psr/clock` (`^1.0`)

## Local Verification

```bash
composer check
```

Runs PHP syntax linting, PHPStan (`max`), PHP-CS-Fixer (`--dry-run`), and the PHPUnit test suite.

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.
