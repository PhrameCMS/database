# AGENTS.md — `phramecms/database`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/database` provides portable database abstraction for PhrameCMS:
- `ConnectionInterface` with transactions and parameterized execution
- Fluent, dialect-aware `QueryBuilder` (always bound parameters — never interpolated values)
- Portable `SchemaBuilder` (DDL tables, columns, keys, indexes, lightweight migration tracking)
- Drivers: internal `doctrine/dbal`-backed SQL driver (`PhrameCms\Database\Driver\Dbal*` for SQLite, PostgreSQL, MySQL/MariaDB) + pure-PHP in-memory driver for zero-extension unit tests

## Zero Vendor Leak Boundary (Hexagonal / Anti-Corruption Layer)
`phramecms/database` adopts the Hexagonal / Anti-Corruption Layer pattern using `doctrine/dbal` (`^4.2`) solely as an **internal SQL driver dependency** behind `PhrameCms\Database\Contract\*`:
- `Doctrine\DBAL\*` classes and exceptions are strictly internal to `PhrameCms\Database\Driver\Dbal*` (and internal builders).
- `Doctrine\DBAL\*` types MUST NEVER appear in `PhrameCms\Database\Contract\*`, public DTOs, or public exceptions (always translate DBAL exceptions into `PhrameCms\Database\Exception\*`).
- Downstream modules (`config`, `user`, `entity`) MUST depend only on `PhrameCms\Database\Contract\*`.

## Strict Boundaries (Non-Goals)
- No ORM, entity modeling, or field definitions (`phramecms/entity`); `doctrine/orm` is NEVER used in PhrameCMS
- No configuration sync/diffing (`phramecms/config`)
- Never expose raw SQL execution as an AI-callable Operation

## Dependencies (Early `0.x` Forgejo VCS)
- `doctrine/dbal` (`^4.2`) — internal SQL driver dependency only (never exposed outside `PhrameCms\Database\Driver\Dbal*` and internal builders)
- `phramecms/core` via `https://git.itsup.dk/PhrameCMS/core.git`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Database\` -> `src/`, tests: `PhrameCms\Database\Tests\` -> `tests/`.
- All unit tests MUST pass using the pure-PHP in-memory driver (zero external DB service required in CI); DBAL/PDO SQL driver tests may run conditionally when extensions are loaded.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` (lint + PHPStan + CS check + PHPUnit).
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
