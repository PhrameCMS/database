# AGENTS.md — `phramecms/database`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/database` provides portable database abstraction for PhrameCMS:
- `ConnectionInterface` with transactions and parameterized execution
- Fluent, dialect-aware `QueryBuilder` (always bound parameters — never interpolated values)
- Portable `SchemaBuilder` (DDL tables, columns, keys, indexes, lightweight migration tracking)
- Drivers: `PdoDriver` (SQLite, PostgreSQL, MySQL/MariaDB dialects) + pure-PHP `InMemoryDriver`

## Strict Boundaries (Non-Goals)
- No ORM, entity modeling, or field definitions (`phramecms/entity`)
- No configuration sync/diffing (`phramecms/config`)
- Never expose raw SQL execution as an AI-callable Operation

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core` via `https://git.itsup.dk/PhrameCMS/core.git`

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `Phrame\Database\` -> `src/`, tests: `Phrame\Database\Tests\` -> `tests/`.
- All unit tests MUST pass using `InMemoryDriver` (zero external DB service required in CI); PDO driver tests may run conditionally when extensions are loaded.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` (lint + PHPStan + CS check + PHPUnit).
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
