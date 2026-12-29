<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/banner-readme-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="docs/images/banner-readme-light.png">
    <img src="docs/images/banner-readme-light.png" alt="Laravel FlowField" width="100%">
  </picture>
</p>

# Laravel FlowField

[![Latest Version on Packagist](https://img.shields.io/packagist/v/schtzie/laravel-flowfield.svg?style=flat-square)](https://packagist.org/packages/schtzie/laravel-flowfield)
[![Total Downloads](https://img.shields.io/packagist/dt/schtzie/laravel-flowfield.svg?style=flat-square)](https://packagist.org/packages/schtzie/laravel-flowfield)
[![PHP Version](https://img.shields.io/packagist/php-v/schtzie/laravel-flowfield.svg?style=flat-square)](https://packagist.org/packages/schtzie/laravel-flowfield)
[![License](https://img.shields.io/packagist/l/schtzie/laravel-flowfield.svg?style=flat-square)](LICENSE.md)
[![Tests](https://img.shields.io/github/actions/workflow/status/schtzie/laravel-flowfield/tests.yml?style=flat-square&label=tests)](https://github.com/schtzie/laravel-flowfield/actions/workflows/tests.yml)

Cache-backed aggregate and lookup fields for Laravel Eloquent, declared with PHP 8.1 attributes and invalidated on model events.

Laravel FlowField lets you define virtual `sum`, `count`, `avg`, `average` (alias for `avg`), `min`, `max`, `exists`, `doesnt_exist`, and `lookup` fields on Eloquent models without adding denormalized columns. Values are computed from Eloquent relationships, stored in your configured Laravel cache store, and invalidated after commit when related source models are created, updated, deleted, or restored.

[Docs Index](docs/README.md) · [Getting Started](docs/getting-started.md) · [Attributes & Filtering](docs/attributes-and-filtering.md) · [Queries & API Resources](docs/queries-and-api-resources.md) · [Relationships & Invalidation](docs/relationships-and-invalidation.md) · [Configuration & Octane](docs/configuration-and-octane.md) · [Benchmarks](docs/benchmarks.md)

## Why This Package?

When a `Customer` model needs a balance (the sum of ledger entries) or an `Item` needs `inventory_quantity` (the sum of stock movements), you usually choose between running the aggregate query on every read or maintaining a denormalized column that can drift out of sync.

In the late 1980s, PC&C (later Navision, now Microsoft Dynamics 365 Business Central) introduced **FlowFields**: virtual fields that compute aggregates on demand without storing the result in the main table. Navision defined seven FlowField types (Sum, Count, Average, Min, Max, Exist, and Lookup) and backed Sum fields with **SIFT** (Sum Index Field Technology).

This package adapts that model to Laravel using your configured cache store (Redis or Memcached recommended) as the read layer, PHP 8.1 attributes for declarations, and Eloquent model events for invalidation.

## Architecture

FlowField separates attribute declarations, cache management, SQL calculation, event-driven invalidation, and long-running worker cleanup. The three diagrams below trace the component boundaries, read path, and write invalidation path in `src/`.

### 1. Component Map

```mermaid
flowchart LR
    subgraph Model["Parent Model (HasFlowFields)"]
        Attr["#[FlowField] method"]
        Def["FlowFieldDefinition registry"]
        Read["$model->field / getFlowFieldValues()"]
        WithScope["scopeWithFlowFields() / scopeWithFlowFieldsIfMissing()"]
        OrderScope["scopeOrderByFlowField() (orderByStrategy)"]
    end

    subgraph Core["Core Support"]
        Cache["FlowFieldCache (L1 array, epoch keys, fail_open)"]
        Calc["FlowFieldCalculator (calculate, batch, ofMany, SQL helpers)"]
        Batch["FlowFieldBatch (defer, record, recordMany)"]
    end

    subgraph Source["Child Model (InvalidatesFlowFields)"]
        Events["created / updated / deleted / restored"]
    end

    subgraph Ops["Operations & Runtime"]
        Warm["flowfield:warm (--missing, --chunk)"]
        Flush["flowfield:flush"]
        List["flowfield:list (--json)"]
        Octane["ResetFlowFieldState (Octane listener)"]
    end

    Store[("L2 Cache Store")]
    DB[("Database")]

    Attr --> Def
    Def --> Read
    Def --> WithScope
    Def --> OrderScope
    Read -->|"remember()"| Cache
    WithScope -->|"warmBatch() / onlyMissing (L11+ & L10 retrieved)"| Cache
    OrderScope -->|"SQL fragments & validation"| Calc
    OrderScope -->|"subquery / join"| DB
    Cache -->|"miss, ttl: 0, or fail_open"| Calc
    Calc --> DB
    Cache <-->|"get / getMultiple / put / forever / forget"| Store
    Events -->|"column-diff & morphMap"| Batch
    Events -->|"DB::afterCommit()"| Cache
    Batch -->|"afterCommit() on defer exit"| Cache
    Warm -->|"warmBatch() / warm(--id)"| Cache
    Flush -->|"invalidateAll() per record"| Cache
    Octane -->|"flushL1() / clearPendingRetrievedFallbacks()"| Cache
    Octane -->|"reset()"| Batch
```

### 2. Read and Cache Flow

```mermaid
sequenceDiagram
    participant Caller as Caller / JsonResource
    participant Model as Parent Model (HasFlowFields)
    participant Cache as FlowFieldCache
    participant L1 as L1 Array ($l1Cache)
    participant L2 as L2 Cache Store
    participant Calc as FlowFieldCalculator
    participant DB as Database

    Caller->>Model: $model->field or getFlowFieldValues()
    Model->>Cache: remember(model, keyName, definition)

    alt resolved ttl == 0 (attribute or config)
        Cache->>Calc: calculate(model, definition)
        Calc->>DB: Execute aggregate / lookup SQL
        DB-->>Calc: Raw result
        Calc-->>Caller: Live value (no cache write)
    else resolved ttl != 0 (cached)
        Cache->>L1: Check in-request L1 (if l1_cache enabled)
        alt L1 hit
            L1-->>Caller: Cached value (0 SQL, 0 L2 calls)
        else L1 miss
            Cache->>L2: get(key, CACHE_MISS)
            alt L2 hit (0 / false, raw null misses in L2)
                L2-->>Cache: Cached value
                Cache->>L1: Populate L1 (FIFO, l1_max_entries)
                Cache-->>Caller: Cached value
            else L2 exception
                alt fail_open == true
                    Cache->>Cache: Log::warning()
                    Cache->>Calc: calculate(model, definition)
                    Calc->>DB: Fallback live SQL
                    DB-->>Caller: Live value
                else fail_open == false
                    Cache-->>Caller: Rethrow exception
                end
            else L2 miss
                Cache->>Calc: calculate(model, definition)
                Calc->>DB: Execute aggregate / lookup SQL
                DB-->>Calc: Raw result
                Calc-->>Cache: Computed value
                Cache->>L2: put(key, value, ttl) or forever()
                Cache->>L1: Populate L1
                Cache-->>Caller: Computed value
            end
        end
    end
```

For list queries, `scopeWithFlowFields()` routes through `FlowFieldCache::warmBatch()` via `Builder::afterQuery()` on Laravel 11+ (or a single guarded `retrieved` listener calling `calcFlowFields()` on Laravel 10). Both always recompute SQL and overwrite L2 and L1 rather than skipping warm keys; use `withFlowFieldsIfMissing()` (which runs `warmBatch(..., true)` via PSR-16 `getMultiple()`) when you want cache-aware warming, or omit `withFlowFields()` entirely on already-warm lists.

### 3. Write Invalidation and Multi-Hop Flow

```mermaid
flowchart TD
    Ev["Model event: created / updated / deleted / restored"]
    Resolve["Resolve $flowFieldTargets & $morphFlowFieldTargets (morphMap, MorphPivot fallback, usesFlowFields)"]
    Pointer{"Pointer changed or non-update event?"}
    Diff["Column-diff check: getAffectedFields()"]
    Skip["Skip invalidation (no relevant changes)"]
    BatchCheck{"FlowFieldBatch::isActive()?"}

    Record["FlowFieldBatch::record() (dedupe by class:conn:id)"]
    PropBatch["propagateToAncestors() up to max_invalidation_depth (pointer columns only)"]
    DeferExit["Outermost defer() exits -> grouped afterCommit() per (db, class, conn)"]
    FlushBatch["invalidateMany() (+ batched whereIn/warmBatch() if auto_warm)"]

    AfterCommit["DB::afterCommit() -> executeInvalidationChain(depth = 0)"]
    Visited{"claimVisit() cycle guard"}
    Stop["Stop (already visited)"]
    Inv{"affectedFields == null?"}
    InvAll["FlowFieldCache::invalidateAll()"]
    InvSel["FlowFieldCache::invalidate() per affected field"]
    NeedLoad{"auto_warm or (canPropagate and depth < maxDepth)?"}
    LoadFull["Model::find() + FlowFieldCache::warm(parent, affectedFields)"]
    LoadPtr["Select key & pointer columns only"]
    NextHop{"canPropagate and depth < maxDepth?"}
    Recurse["Recurse collectDirectParentTargets() with depth + 1, affectedFields = null"]

    Ev --> Resolve --> Pointer
    Pointer -->|"Yes"| BatchCheck
    Pointer -->|"No (updated non-pointer)"| Diff
    Diff -->|"Empty"| Skip
    Diff -->|"Affected fields"| BatchCheck

    BatchCheck -->|"Yes"| Record --> PropBatch --> DeferExit --> FlushBatch
    BatchCheck -->|"No"| AfterCommit --> Visited
    Visited -->|"Already seen"| Stop
    Visited -->|"First visit"| Inv
    Inv -->|"Yes"| InvAll --> NeedLoad
    Inv -->|"No"| InvSel --> NeedLoad
    NeedLoad -->|"No"| Stop
    NeedLoad -->|"Yes, auto_warm"| LoadFull{"Model::find() found?"}
    LoadFull -->|"Yes"| WarmParent["warm(parent, affectedFields)"] --> NextHop
    LoadFull -->|"No (soft-deleted)"| LoadPtr
    NeedLoad -->|"Yes, propagate only"| LoadPtr --> NextHop
    NextHop -->|"No"| Stop
    NextHop -->|"Yes"| Recurse --> Visited
```

`FlowFieldBatch::record()` and `DB::afterCommit()` ensure rolled-back transactions on the same database connection never flush or pollute cached values. On Laravel Octane, `ResetFlowFieldState` clears L1 values, pending Laravel 10 `retrieved` fallbacks, and buffered `FlowFieldBatch` state at operation boundaries while keeping immutable trait and metadata caches warm.

## Capabilities

| Capability | Summary |
|---|---|
| Field methods | `sum`, `count`, `avg`, `average` (alias), `min`, `max`, `exists`, `doesnt_exist`, `lookup` (plus `ofMany` on `HasOneOrMany` / `MorphOneOrMany`) |
| Filtering and distinct | AND-combined equality, `null`, `not_null`, `whereIn`, comparison operators, `between`, `not_between`, `not_in`, `date` (`ilike` intentionally omitted), and `distinct: true` on `count`/`sum`/`avg`/`average` |
| Relationship coverage | All 11 Eloquent relationship types on single reads and grouped `calculateBatch()` (`BelongsTo` by owner key, `MorphTo` per resolved morph type); `orderByFlowField()` on 9 types (`subquery` on all 9; opt-in `join` on all 9 aggregate types; `BelongsTo` and `MorphTo` throw) |
| Safe invalidation | `DB::afterCommit()` deferral, column-diff filtering, `Relation::morphMap()` resolution, multi-hop propagation (`max_invalidation_depth`, continuing through soft-deleted intermediates via pointer-only lookup without warming them), cycle guard, `FlowFieldBatch::defer()` / `recordMany()` with batched `auto_warm`, and pivot invalidation patterns |
| Runtime and operations | Bounded L1 cache, chunked PSR-16 `getMultiple()` batch reads ([`cache.batch_size`](docs/configuration-and-octane.md#cache-batch-size-guide), default `100` for DynamoDB `BatchGetItem`; `warmBatch(onlyMissing: true)` / `withFlowFieldsIfMissing()`), `ttl: 0` bypass, connection-scoped O(1) epoch-based keys (works on `array`, `file`, `database`, Redis, Memcached, DynamoDB, and MongoDB without `Cache::tags()`), `fail_open` fallback, native Laravel Octane `ResetFlowFieldState` listener, configurable `model_paths`, and `flowfield:warm` / `flowfield:flush` / `flowfield:list` commands |

## Requirements

- PHP 8.1 or higher
- Laravel 10, 11, 12, or 13

> **Deprecation notice (`v1.3.0`):** PHP 8.1, Laravel 10 (security EOL Feb 7, 2025), and Laravel 11 (security EOL Mar 12, 2026) are deprecated and planned for removal in `v2.0.0`. Target minimum will be Laravel `^12.0` / PHP `^8.2` (or Laravel `^13.0` / PHP `^8.3` if `v2.0.0` releases after Feb 24, 2027).

## Installation

```bash
composer require schtzie/laravel-flowfield
php artisan vendor:publish --tag=flowfield-config
```

Follow the full model setup, invalidation wiring, and Artisan guide in [Getting Started](docs/getting-started.md).

## Documentation

Full guides, API references, code examples, and caveats live in [docs/](docs/README.md):

| Guide | What It Covers |
|---|---|
| [Getting Started](docs/getting-started.md) | Installation, Quick Start, manual API (`calcFlowFields`, `flushFlowFields`, `FlowFieldCache`), and Artisan commands |
| [Attributes and Filtering](docs/attributes-and-filtering.md) | `#[FlowField]` reference, aggregates, `lookup` / `ofMany`, `where` operators (incl. `ilike` rationale), `distinct`, `ttl: 0`, and `getFlowFieldValues()` |
| [Queries and API Resources](docs/queries-and-api-resources.md) | `withFlowFields()`, `orderByFlowField()`, and `JsonResource` examples for single models, `withFlowFields()`, and collections |
| [Relationships and Invalidation](docs/relationships-and-invalidation.md) | Polymorphic relations, 11-relationship matrix, `chaperone()`, dot-notation rationale, `InvalidatesFlowFields`, `FlowFieldBatch`, and pivot invalidation |
| [Configuration and Octane](docs/configuration-and-octane.md) | `config/flowfield.php`, recommended performance settings, cache key format, and Laravel Octane (FrankenPHP, Swoole, RoadRunner) |
| [Use Cases and Limitations](docs/use-cases-and-limitations.md) | ERP, inventory, SaaS, and content examples, plus known package limitations |
| [Benchmarks](docs/benchmarks.md) | Benchmark CLI flags (`--concurrency`, `--no-redis`, opt-in DynamoDB/MongoDB), SQLite 20M-row report, `v1.2.0` (`concurrency = 1`) multi-DB metrics, and `v1.3.0` chunking and concurrency results |

## Benchmarks

On the historical `v1.2.0` `20,046,720`-row `medium` benchmark (`concurrency = 1`, sequential single-process CLI; `73 / 0` assertions and `4,992` logged SQL queries across SQLite, MariaDB, PostgreSQL, and Redis), warm L1 reads finished in `3.78 ms` to `5.25 ms` on the local `8`-core container (`2.58 ms` to `2.67 ms` on a `2` vCPU / `1.94 GB` Linux VPS), extended `calculateBatch()` ran in `3` queries with zero `pivot_*` columns, and PostgreSQL `'join'` ran `2.15x` faster on `sum` and `1.61x` faster on `doesnt_exist` on the `8`-core container (while `'subquery'` won on all three metrics on the `2` vCPU VPS). A subsequent `v1.3.0` SQLite `medium --concurrency=200` run (`80 / 0` assertions, epoch-based keys, live Redis `7.4.12`) verified `s02b` chunked batch reads (`8` `many()` calls / `616` keys, `0` SQL) and `s14_concurrent_reads` (`40,000` ops, `770.86 ops/s`, `0` SQL, `0` errors). See [docs/benchmarks.md](docs/benchmarks.md) for full tables, caveats, and CLI options.

## Testing and Code Style

```bash
composer test
composer analyse
composer lint:check
```

Verified locally on `5c70c67` with PHP `8.4.29` / PHPUnit `12.5.51`: `357 tests, 1,440 assertions` passing, `composer analyse` (PHPStan `level: max`, `14/14` files) returning `[OK] No errors`, `composer lint:check` (Laravel Pint) returning `PASS` (`54 files`), and live integration (`composer test:integration` on PHP `8.4.29`) passing on MariaDB `12.3` + Redis `7-alpine` (`4 tests, 68 assertions`), PostgreSQL `18` + Redis `7-alpine` (`4 tests, 68 assertions`), and MySQL `26.10.0` (`mysql:latest`) + Redis `7-alpine` (`4 tests, 68 assertions`). Cross-database benchmark verification (`concurrency = 1`) passed `73 / 0` assertions on SQLite `3.54.1`, MariaDB `12.3.4`, and PostgreSQL `18.6` (distinct from the earlier `66 / 66` standalone smoke run).

External-service integration tests live in `tests/Integration/ExternalServicesTest.php` and run via `composer test:integration` (excluded from `phpunit.xml` so `composer test` stays service-free; skips cleanly when `FLOWFIELD_IT_DB_DRIVER` is unset). See [CONTRIBUTING.md](CONTRIBUTING.md#integration-tests) for usage and safety notes.

## Based on

This project is a fork of [openplain/laravel-flowfield](https://github.com/openplain/laravel-flowfield), originally created by [Openplain](https://openplain.dev) under the MIT License, with modifications and enhancements maintained by [schtzie](https://github.com/schtzie).

## Inspiration

References for the Dynamics NAV / Business Central FlowField concept:

- [FlowFields overview](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-flowfields)
- [SIFT technology](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-sift-technology)
- [SIFT and SQL Server](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-sift-and-sql-server)
- [Migrating from SIFT to NCCI](https://learn.microsoft.com/en-us/dynamics365/business-central/dev-itpro/developer/devenv-migrating-from-sift-to-ncci)

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) for details.

## Security

Please report security vulnerabilities privately through GitHub Security Advisories for [schtzie/laravel-flowfield](https://github.com/schtzie/laravel-flowfield/security/advisories) rather than opening a public issue.

## Contributors

[![Contributors](https://contrib.rocks/image?repo=schtzie/laravel-flowfield)](https://github.com/schtzie/laravel-flowfield/graphs/contributors)

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md) for details.
