# PhrameCMS Database (`phramecms/database`)

Database abstraction module for **PhrameCMS**, providing portable query building, schema DDL management, and pluggable storage drivers.

## Responsibilities

- **`ConnectionInterface`**: Unified abstraction for parameterized queries, transactions (`beginTransaction`, `commit`, `rollback`, `transactional()`), and driver metadata.
- **Fluent `QueryBuilder`**: Safe, dialect-aware `SELECT`, `INSERT`, `UPDATE`, and `DELETE` builders using bound parameters exclusively (never string-interpolated user/agent values).
- **Portable `SchemaBuilder`**: Declarative DDL for creating, altering, and dropping tables, columns, primary/unique keys, foreign keys, and indexes across database engines — enabling modules like `config`, `user`, and `entity` to manage tables portably.
- **Pluggable Drivers**:
  - `PdoDriver` with dialect adapters for **SQLite**, **PostgreSQL**, and **MySQL/MariaDB**.
  - Pure-PHP `InMemoryDriver` for ultra-fast, zero-extension unit and integration testing.
- **Migration Tracking**: Lightweight module-scoped schema version tracking.

## Explicitly Out of Scope

- ORM / ActiveRecord / CMS entity modeling (see [`phramecms/entity`](https://git.itsup.dk/PhrameCMS/entity))
- Configuration sync or diffing (see [`phramecms/config`](https://git.itsup.dk/PhrameCMS/config))
- Exposing raw SQL execution to AI agents (agents interact only through typed Operations in higher-level modules)

## Dependencies

- PHP `^8.5`
- `phramecms/core`

## Ecosystem

Part of the [PhrameCMS](https://git.itsup.dk/org/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://git.itsup.dk/PhrameCMS/cms) for the starter distribution and architecture docs.
