# Changelog

All notable changes to `dreamfactory/df-schema-contracts` are documented here.

## Unreleased

### Added

- The enriched data model (`GET {service}/_spec?model=true&enrich=true`) lists
  only the columns, samples and relationships the active contract covers when a
  service shapes its responses.

### Changed

- Responses keep the aggregates a request asks for (`fields=SUM(amount)`,
  `COUNT(*)`, ...) when the column is in the contract, on every database. Other
  keys are shaped as plain columns.
- Contracts support table aliases and table names in any letter case. They stay
  stored under the database name.
- A column alias set after a contract was locked is left out of the enriched
  model, as it is from API responses, until the table is re-locked.

### Fixed

- `phpunit.xml` loads, so the documented test command runs.

## 0.1.0 (unreleased)

Initial package. SQL schema contracts for DreamFactory.

### Added

- Canonical connector-neutral schema model (`ServiceSchema`, `TableSchema`,
  `FieldSchema`, `RelationshipSchema`, `IndexSchema`).
- `CanonicalSchemaAdapter` interface + priority-based `AdapterRegistry`.
- `DefaultSqlAdapter` — consume-only adapter over `BaseDbService`.
- `Normalizer` — maps DreamFactory connector schema to canonical JSON, with
  best-effort MySQL/MariaDB `enum(...)`/`set(...)` and JSON/JSONB/geometry
  detection from `db_type`.
- Snapshot storage: `schema_contract_service` and `schema_contract_snapshot`
  tables + Eloquent models. Immutable, versioned, hashed contracts.
- `DriftEngine` with stable `Kind` identifiers and four-level `Severity`
  (breaking / potentially_breaking / additive / cosmetic).
- `OpenApiSchemaGenerator` — canonical JSON to OpenAPI 3.0 Schema Objects,
  with mode-aware source selection (locked snapshot vs live).
- System resource at `/api/v2/system/schema_contract` covering service and
  table level: list, summary, mode config, lock/unlock, test preview, diff,
  snapshot history, promote, and OpenAPI generation.
- Runtime contract enforcement, per service via `runtime_enforcement`
  (`off` / `shape_response` / `strict`), independent of `mode`:
  - `shape_response` — strips response fields absent from the table's active
    locked contract, on every verb that returns rows.
  - `strict` — additionally rejects writes referencing non-contract or
    read-only fields with a 400.
  - Alias-aware in both directions; embedded related records (`?related=`)
    are shaped one level deep within a service, including across schemas.
- `schema-contracts:describe` and `schema-contracts:prune` artisan commands.
- Audit columns (`created_by_id` / `last_modified_by_id`) on contract writes.
- Polyfill for PHP 8.4 `request_parse_body()` so DELETE/PATCH/PUT work on
  PHP 8.3 hosts.

### Validated against

- SQLite, MySQL, Oracle (incl. non-default schema), PostgreSQL (incl.
  multi-schema, cross-schema foreign keys, JSON/JSONB, NUMERIC decimals).

### Known gaps (future work)

- Per-connector enrichment (Postgres arrays/native enums, Snowflake VARIANT,
  SQL Server computed columns, etc.) — vendor metadata not yet pushed into
  `native`.
- `indexes` not yet populated by the normalizer.
- Runtime enforcement does not shape cross-service relationships or nesting
  deeper than one level; those pass through unshaped. Contracts locked before
  the canonical model captured `alias` must be re-locked to gain alias-aware
  enforcement.
