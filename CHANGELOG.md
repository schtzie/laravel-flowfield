# Changelog

All notable changes to `schtzie/laravel-flowfield` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Version dates match the published GitHub releases and tags.

## [Unreleased]

### Added

- `flowfield:list {model?} {--json}` Artisan command inspecting declared FlowFields, resolved TTLs, effective `orderByStrategy` (reporting `'subquery'` for `lookup` and `ofMany` even when global `order_by_strategy` is `'join'`), cache keys, `where` clauses, `[v2.0 deprecation]` warnings (`lookup` + `'*'`, `distinct: true` on non-distinct methods, `sum`/`avg`/`average` + `'*'`), and configuration diagnostics (`count` + `distinct: true` + `'*'`, duplicate `cacheKey`, missing relation method, invalid `ofMany` selector, and estimated encoded key length `> 220` bytes for Memcached's 250-byte limit).
- Optional `flowfield.cache.epoch_ttl` (`FLOWFIELD_CACHE_EPOCH_TTL`, default `null`, max `157_680_000` seconds / 5 years) with fail-loud `InvalidArgumentException` validation via `FlowFieldCache::resolveEpochTtl()` (never swallowed by `fail_open`).
- Per-entry finite-TTL expiration on the in-request L1 value and epoch caches (`$l1ExpiresAt`, `$l1RootEpochExpiresAt`, `$l1EntityEpochExpiresAt`, using `Carbon::now()` timestamps compatible with `Carbon::setTestNow()`).
- Automatic Laravel Queue and Horizon lifecycle reset: `FlowFieldServiceProvider::registerQueueListeners()` attaches `ResetFlowFieldState` to `Looping`, `JobProcessing`, `JobProcessed`, `JobFailed`, and `JobExceptionOccurred`, preserving outer `FlowFieldBatch` buffers on the `sync` queue driver and inside active `FlowFieldBatch::defer()` scopes.
- Batched single-model lookups via `FlowFieldCache::rememberMany()` backing `HasFlowFields::getFlowFieldValues()` (one epoch `getMultiple()`, one value `getMultiple()`, coalesced `calculateMany()` on misses, TTL-grouped chunked `putMany()` writes).
- Window-function batching for `HasOneOrMany` / `MorphOneOrMany` `ofMany` lookups (`ROW_NUMBER() OVER (...)` with portable `NULLS LAST` and `WHERE order_col IS NOT NULL` for non-`'latest'`/`'oldest'` selectors; proactive driver/version support check for PostgreSQL, MySQL `>= 8.0`, MariaDB `>= 10.2`, SQLite `>= 3.25`, SQL Server `>= 9.0` with automatic fallback on older versions, `column: '*'`, or complex base query shapes) and chunked `WHERE owner_key IN (...)` batching for `BelongsTo` (non-`MorphTo`) plain lookups.
- Automatic local `BelongsTo` and `MorphTo` self-invalidation on model `updated` events (`HasFlowFields::invalidateLocalRelationFlowFieldsOnUpdate()`) when a model's own foreign key or morph-type column changes (respecting `FlowFieldBatch::defer()` and `afterCommit()`).
- Read-only `FlowFieldCache::filterExistingEpochIds()` so whole-model `flowfield:flush` skips cold, uncached rows without minting new epoch keys and exits non-zero on cache store failure.
- Composer schema validation (`composer validate --strict`) and `--no-scripts` hardening in `.github/workflows/tests.yml`.
- Optional `flowfield.model_paths` config (`[]` by default, resolving at runtime to `['App\\Models\\' => app_path('Models')]` for `config:cache` portability) with `realpath()` canonicalization and FQCN deduplication in `BaseFlowFieldCommand::discoverModels()`.
- `flowfield:warm` flags `{--missing}` (skip already-cached entries via `warmBatch(..., true)`) and `{--chunk=200}` (validated positive integer batch size).
- Cache-aware batch reads and warming: `FlowFieldCache::readManyFromCache()` using PSR-16 `getMultiple()` (single batched read across keys and epochs), `FlowFieldCache::warmBatch(..., bool $onlyMissing = false)`, and `scopeWithFlowFieldsIfMissing()` (honored by Laravel 10 `retrieved` fallback `WeakMap`).
- `FlowFieldBatch::recordMany()` helper mirroring `FlowFieldCache::invalidateMany()` deduplication and null-skipping.
- `FlowFieldCache::usesInvalidatesFlowFields()` memoization cleared by `resetMemoizedState()` (preserved by `flushL1()`).
- Grouped `BelongsTo` and `MorphTo` batching inside `FlowFieldCalculator::calculateBatch()` (`O(1)` for `BelongsTo`; `O(distinct resolved morph types)` for `MorphTo`, skipping unresolved rows with 0 SQL).
- Opt-in `order_by_strategy: 'join'` support for `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` (reusing public `FlowFieldCalculator::resolveBatchRelationMeta()` with `->select([])` strict-mode safety), plus self-referencing `HasMany` `'join'` test coverage.
- Lean 2-leg CI integration matrix in `.github/workflows/tests.yml`: PHP `8.1` / Laravel `10.*` and PHP `8.4` / Laravel `13.*` against MySQL `8.4`, MariaDB `12.3`, PostgreSQL `18`, and Redis `7-alpine`.
- Driver-agnostic PSR-16 `getMultiple()` chunking via `FlowFieldCache::getMultipleChunked()` and `config('flowfield.cache.batch_size')` (`FLOWFIELD_CACHE_BATCH_SIZE`, default `100`, matching DynamoDB's 100-item `BatchGetItem` limit).
- Optional `composer.json` `suggest` entries for `aws/aws-sdk-php`, `ext-mongodb`, and `mongodb/laravel-mongodb` (no new hard dependencies).
- Standalone integration suites `tests/Integration/DynamoDbCacheTest.php` (`FLOWFIELD_IT_DYNAMODB=1`) and `tests/Integration/MongoDbCacheTest.php` (`FLOWFIELD_IT_MONGODB=1`), mocked chunking/driver tests in `tests/Unit/FlowFieldCacheChunkingTest.php`, and a lean `integration-cache` CI job (PHP `8.4` / Laravel `13.*`, DynamoDB Local `3.3.2`, MongoDB `8.0`, PostgreSQL `18`; with per-file `--fail-on-skipped`, job `timeout-minutes` limits, DynamoDB `listTables()` readiness check, and MongoDB `quit()` ping health check).
- Benchmark harness updates: `--concurrency=N` (`BENCH_CONCURRENCY`, default `1`, requires `ext-pcntl` when `> 1`) driving `pcntl_fork()` workers in `s14_concurrent_reads` (`s01` to `s13` remain sequential), Redis required by default (`--no-redis` escape hatch; exits `1` if missing/unreachable), `many_calls` / `many_keys` / `many_hits` / `many_misses` counters in `benchmarks/Support/InstrumentedCache.php`, opt-in DynamoDB/MongoDB flags in `benchmarks/run.php`, and the 205-model `warmBatch(onlyMissing: true)` chunking scenario (`s02b_warm_batch_205_*`).

### Changed

- `FlowFieldCache::warmBatch()`, `warm()`, `remember()`, and `rememberMany()` now snapshot or atomically initialize epochs via `store()->add()` (up to 3 attempts, 5-year cap when `epoch_ttl` is `null`, never falling back to unconditional rotation) before executing SQL, skipping stale post-SQL writes when another writer wins an absent entity epoch race. Bulk cache writes and `invalidateMany()` epoch rotations now use `putManyChunked()` (capped at `25` items on `DynamoDbStore` and `250` rows on `DatabaseStore`).
- `FlowFieldCache::invalidate()` (single-field) now bypasses L1 epoch caches (`bypassL1: true`) to read current epochs from L2 so stale in-process epochs never forget the wrong L2 key.
- `FlowFieldCache::handleCacheFailure()` and `FlowFieldBatch::defer()` now redact `QueryException` log messages to SQLSTATE only (never logging SQL or bound serialized values), cap non-`QueryException` log messages at `256` bytes with `exception_class`, re-throw `InvalidArgumentException` even under `fail_open: true`, and track `lastOperationFailed()` so `warmBatch(onlyMissing: true)` (0 SQL/0 writes on read failure), `flushFlowFields()`, `InvalidatesFlowFields`, `FlowFieldBatch` `auto_warm`, and `flowfield:flush` short-circuit on the first cache store failure. Non-`DatabaseStore` cache writes returning `false` now throw `RuntimeException`.
- `FlowFieldCache::encodeSegment()` now percent-encodes `%`, `:`, PSR-16 reserved characters (`{}()/\@`), and ASCII control/space bytes (`0x00`-`0x20`, `0x7F`); `normalizeEpochToken()` enforces `[A-Za-z0-9._-]+` and a 64-byte maximum.
- `FlowFieldCache::resolveTtl()` now parses digit-only strings safely while rejecting overflow, negative, and non-integer values.
- `HasFlowFields::flushFlowFields()` (no arguments) now delegates directly to O(1) `FlowFieldCache::invalidateAll()`, and both `calcFlowFields()` and `flushFlowFields()` require a persisted `int|string` primary key.
- `FlowFieldCalculator` now chunks `whereIn()` batches at `500` deduplicated keys (`dedupeScalarKeys()`), calls `->reorder()` before aggregates and `ofMany` ordering, qualifies aggregate columns against the related table with segment validation (`assertValidIdentifierSegments()`), ignores `distinct: true` on `count` with `column: '*'` instead of emitting invalid `COUNT(DISTINCT *)`, and validates `MorphTo` targets as concrete `Model` subclasses honoring `Relation::enforceMorphMap()` (caching only positive class checks).
- `HasFlowFields::scopeOrderByFlowField()` now assigns unique derived-table aliases (`__ff_agg`, `__ff_agg_2`, ...) for chained `'join'` sorts, qualifies `SELECT {parentTable}.*` when columns are `null` or `['*']`, and rewrites base relation `where` clauses, FlowField `where` keys (including JSON `col->path` selectors), and `SoftDeletingScope` against the `ff_{table}` alias in self-referencing `HasOneOrMany` subqueries.
- `InvalidatesFlowFields` and `FlowFieldBatch` now resolve each target model's own connection (`(new $targetClass)->getConnectionName()`) for cross-connection cache keys, ancestor loading, and `auto_warm` (`$modelClass::on($connection)`), normalize `BackedEnum` target IDs, continue multi-hop ancestor propagation even when an intermediate `HasFlowFields` parent has empty `$affectedFields`, accept pure-relay `InvalidatesFlowFields` models in `FlowFieldBatch::record()` / `recordMany()` and morph targets, deduplicate ancestor propagation by minimum depth across a `defer()` scope (`FlowFieldBatch::claimPropagation()`), normalize JSON-path (`col->path`) columns and detect base relation `where` clauses during selective invalidation, and preserve callback exceptions in `FlowFieldBatch::defer()` when flushing also throws.
- `flowfield:warm` now requires a `model` argument when `--field` is supplied and skips models with zero cacheable FlowFields (`ttl: 0`) without querying the table; `BaseFlowFieldCommand::discoverModels()` now skips non-`.php` files and normalizes relative path separators.
- Replaced `Cache::tags()` / `RedisTagSet` (`ZSCAN`) with epoch-based cache keys (`{prefix}:{rootEpoch}:{connection}:{table}:{id}:{entityEpoch}:{field}`) across all Laravel versions (10 to 13) and cache stores, fixing Laravel 10 + `phpredis >= 6.1.0` tag flush failures. Epoch tokens use `'e'.bin2hex(random_bytes(8))` stored at `{prefix}:__epoch__:root` and `{prefix}:__epoch__:{connection}:{table}:{id}` so eviction cannot reset tokens and resurrect stale values. `readManyFromCache()` / `warmBatch(..., onlyMissing: true)` batch epoch reads in a single `getMultiple()` call, and `l1_cache = false` reads current epochs directly from L2.
- `FlowFieldCache::flush()` and `invalidateAll()` now work in O(1) on every store (including `array`, `file`, and `database`) without throwing `LogicException` or touching unrelated keys. `config('flowfield.tag_based')` is kept as a deprecated no-op for config backwards compatibility, `FlowFieldCache::usesTags()` is deprecated and returns `false`, and the `Repository::tags()` ignore was removed from `phpstan.neon.dist`.
- `FlowFieldDefinition::__construct()` now validates `method` against `SUPPORTED_METHODS` and rejects `ofMany !== null && $method !== 'lookup'` eagerly on model boot (SemVer-safe subset).
- `FlowFieldDefinition::getRelevantColumns(?string $relatedKeyName = null)` tracks `$relatedKeyName ?? 'id'` instead of `'created_at'` for `ofMany: 'latest'|'oldest'`, matching `FlowFieldCalculator::resolveOfManyColumns()`.
- `FlowFieldBatch::flushPending()` groups default `afterCommit()` callbacks by `(db, class, connection)`, invalidates via `invalidateMany()`, and batches `auto_warm` loads via `whereIn()` (`array_chunk(..., 200)`) + `FlowFieldCache::warmBatch()` on the target connection.
- `InvalidatesFlowFields::loadParentForPropagation()` now removes `SoftDeletingScope` (pointer-only, never used for `auto_warm`) and honors `$connectionName`, so multi-hop propagation continues past soft-deleted intermediate parents without warming deleted models.
- `HasFlowFields::scopeOrderByFlowField()` and `applyJoinOrderBy()` now validate `$direction` strictly (`'asc'` or `'desc'`, case-insensitive) and guard table alias parsing.
- `FlowFieldCalculator::resolveBatchRelationMeta()` is now `public static`, and `calculateBatch()` fills normalized empty values for null/orphaned parent keys.

### Deprecated

- **PHP `8.1`, Laravel `10.*` (security EOL Feb 7, 2025), and Laravel `11.*` (security EOL Mar 12, 2026)**: support is deprecated in `v1.3.0` and planned for removal in `v2.0.0` (target minimum: Laravel `^12.0` / PHP `^8.2`, or Laravel `^13.0` / PHP `^8.3` if `v2.0.0` ships after Feb 24, 2027). Dropping both EOL majors together unlocks clean removal of the `afterQuery()` / `WeakMap` fallback because `Builder::afterQuery()` landed in Laravel `11.4.0`.
- **Laravel 10 retrieved-fallback helpers on `FlowFieldCache`** (`recordRetrievedFallback()`, `getPendingRetrievedFallback()`, and `clearPendingRetrievedFallbacks()`): scheduled for removal in `v2.0.0` alongside Laravel 10/11 support.
- **`config('flowfield.tag_based')` and `FlowFieldCache::usesTags()`**: already no-ops under epoch-based cache keys in `v1.3.0` and scheduled for removal in `v2.0.0`.

### Upgrade Notes

- Cache keys now include root and entity epoch segments (`{prefix}:{rootEpoch}:{connection}:{table}:{id}:{entityEpoch}:{field}`) and percent-encode `%`, `:`, PSR-16 reserved characters (`{}()/\@`), and ASCII control/space bytes. `FlowFieldCache::flush()` no longer throws `LogicException` on untagged stores (it rotates the root epoch and is governed by `fail_open` like other cache writes). Trade-off: old-epoch keys remain in the store until TTL expiration or eviction; set a finite `cache.ttl` (and optional `cache.epoch_ttl >= max(value ttl)`, clamped to 5 years) when memory growth under frequent invalidations matters, and keep prefixes/table/`cacheKey` names short on Memcached (`250`-byte key limit) and `DatabaseStore` (`255`-byte default `cache.key` column).
- Avoid warming shared FlowField caches from long-lived `REPEATABLE READ` transactions that started before a concurrent writer committed and invalidated, or flush affected models after commit.
- `flowfield:warm --field=...` now requires specifying a `model` argument and exits non-zero if omitted; `flowfield:flush` now exits non-zero on cache store failures even with `fail_open: true`.
- `HasFlowFields::calcFlowFields()` and `flushFlowFields()` now throw `InvalidArgumentException` on unpersisted models (`getKey() === null`), and `InvalidArgumentException` from invalid TTL or `epoch_ttl` configuration is never swallowed by `fail_open`.
- `applyJoinOrderBy()` now throws `InvalidArgumentException` for directions other than `'asc'` or `'desc'` (case-insensitive) instead of silently coercing invalid strings to `'asc'`.
- Multi-hop invalidation now continues through soft-deleted intermediate parents via pointer-only `SoftDeletingScope` removal without warming the soft-deleted parent record itself.
- Explicit `'join'` on `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` is now supported instead of throwing `InvalidArgumentException`.
- Subclasses overriding `FlowFieldDefinition::getRelevantColumns()` should accept the optional `?string $relatedKeyName = null` parameter.
- Deferred to `v2.0` (warnings only in `flowfield:list` during `v1.3.0`): rejecting `lookup` with `column: '*'`, rejecting `distinct: true` on non-distinct methods or `sum`/`avg`/`average` with `column: '*'`, and sentinel-wrapping cached `null` values.

## [1.2.1] - 2026-12-28

`v1.2.1: PHPStan level max, multi-DB/Redis integration CI, and README banners`

Changes merged on `main` since `v1.2.0` (`57e02dc...e44d7af`; `8` commits including PR #2 and PR #3).

### Added

- PHPStan `level: max` static analysis (`phpstan/phpstan: ^2.0`, `phpstan.neon.dist`, and `composer analyse`), chosen over Larastan so the Laravel 10 to 13 and `prefer-lowest` CI matrix stays compatible (PR #2, PR #3).
- External-service integration test suite (`tests/Integration/ExternalServicesTest.php`, `647` lines, `4 tests, 52 assertions` per engine), run via `composer test:integration` and excluded from `phpunit.xml` so `composer test` stays service-free; skips cleanly when `FLOWFIELD_IT_DB_DRIVER` is unset (PR #2, PR #3).
- Covers aggregates, filters, `distinct`, `ofMany`, strict-mode `GROUP BY` `calculateBatch()` without `pivot_*` leakage, `orderByFlowField()` `subquery` and `join` parity, `HasManyThrough` fallback, live Redis tagged invalidation (`l1_cache: false`, `cache.ttl => 0`), transaction rollback, multi-hop relay `auto_warm`, and custom `MorphPivot` attach/detach.
- GitHub Actions `integration` job (`Integration (MySQL, MariaDB, PostgreSQL, Redis)`) with health checks and existing SHA-pinned actions: MySQL `8.4` (`3308:3306`), MariaDB `12.3` (`3306:3306`), PostgreSQL `18` (`5432:5432`), and Redis `7` (`6379:6379`) (PR #2, PR #3).
- Light and dark README banners (`docs/images/banner-readme-light.{png,svg}` at `42,616 B` PNG / `3,695 B` SVG, `docs/images/banner-readme-dark.{png,svg}` at `41,963 B` PNG / `3,695 B` SVG, `1500x500`, wired via `<picture>` with `width="100%"` to preserve the `3:1` aspect ratio on GitHub) and a full-bleed `1280x640` GitHub social preview asset (`docs/images/banner-social-preview.{png,svg}` at `37,492 B` PNG / `3,612 B` SVG).

### Changed

- Hardened type narrowing and runtime guards across `src/` for PHPStan `level: max`:
  - `FlowFieldCalculator`: added `resolveRelation()` to validate Eloquent `Relation` returns (throws `InvalidArgumentException` otherwise), narrowed keys to `int|string`, and cast `count` values with `is_numeric()`.
  - `FlowFieldCache`: switched `static::CACHE_MISS` to `self::CACHE_MISS`, added `protected static` config helpers (`cachePrefix()`, `defaultConnectionName()`, `configuredStoreName()` supporting `string|UnitEnum|null`), required `int|string` model keys, typed `TaggedCache` for `flush()`, annotated definition arrays, and guarded `l1_max_entries` with `is_numeric()`.
  - `FlowFieldDefinition`: added `@phpstan-consistent-constructor` and validated `'date'` operator values to accept only `string|DateTimeInterface|null` (throws `InvalidArgumentException` on exact `'date'`, returns `false` otherwise).
  - `FlowFieldBatch`: guarded `$parent` with `instanceof Model`.
  - `BaseFlowFieldCommand`, `FlowFieldFlushCommand`, and `FlowFieldWarmCommand`: narrowed argument, option, model, key, and connection types while preserving `string|int` `--id` inputs, checked `is_subclass_of(Model::class)` during discovery, and used `Illuminate\Support\Collection` with `$instance->newQuery()`.
  - Kept `declare(strict_types=1)` disabled to preserve dynamic coercion from PDO, Artisan options, and environment values.
- Kept PHPStan ignores narrow: `trait.unused` on `src/Concerns/*`, four Illuminate interface/trait methods unavailable without Larastan (`Repository::tags()`, `Model::getFlowFieldDefinitions()` in `FlowFieldCache` and `FlowFieldWarmCommand`, `ConnectionInterface::afterCommit()`, `Model::find()`), and one `Query\Builder::selectRaw()` `literal-string` ignore in `FlowFieldCalculator` (validated via `COLUMN_IDENTIFIER_REGEX` and `grammar->wrap()`).
- Renamed the CI `lint` job to `Code style & static analysis` in `.github/workflows/tests.yml`.
- Updated `README.md` (`composer analyse`, PHPStan `level: max` result, link to `CONTRIBUTING.md#integration-tests`) and `CONTRIBUTING.md` (concise `Static Analysis` and `Integration Tests` sections with a runnable example, table-drop and Redis `flushdb()` warning for default DB `15`, and links to `ExternalServicesTest.php` and `.github/workflows/tests.yml`).

### Verification Notes

- `composer analyse` (PHPStan `level: max`, `13/13` files): `[OK] No errors`.
- `composer lint:check` (Laravel Pint): `passed`.
- `composer test` (PHP `8.4.28` / PHPUnit `12.5.51`): `338 tests, 1,306 assertions`.
- `composer test:integration`: MariaDB `12.3.4` + Redis `7.4.12` (`4 tests, 52 assertions`) and PostgreSQL `18.6` + Redis `7.4.12` (`4 tests, 52 assertions`).
- MySQL `8.4` is not installed locally and runs for the first time in GitHub Actions; upload `docs/images/banner-social-preview.png` manually in GitHub **Settings > General > Social preview**.

## [1.2.0] - 2026-12-27

`v1.2.0: orderByStrategy overrides, centralized TTL resolution, modular docs, and 20M benchmarks`

### Added

- Per-attribute `orderByStrategy` parameter on `#[FlowField]` and `FlowFieldDefinition` (`'subquery'`, `'join'`, or `null`) plus optional 3rd `$orderByStrategy` argument on `scopeOrderByFlowField()`. Precedence: scope argument > attribute > `config('flowfield.order_by_strategy')` > `'subquery'`.
- `FlowFieldCache::resolveTtl(?int $ttl = null): ?int` to centralize attribute-to-config TTL resolution and reject negative or non-integer values with `InvalidArgumentException`.
- Cached `20,046,720`-row benchmark harness in `BenchDriver` with manifest validation (`--seed-dir`, `--seed-db`, `--fresh-seed`), workload scaling (`--scale=small|medium|20m`), `s08b_relationship_writes`, `s08c_morph_pivot_writes`, SQL query hit counts, and deterministic `->orderBy('id')` parity tie-breakers.
- Modular documentation under `docs/` (`README.md`, `getting-started.md`, `attributes-and-filtering.md`, `queries-and-api-resources.md`, `relationships-and-invalidation.md`, `configuration-and-octane.md`, `use-cases-and-limitations.md`, and `benchmarks.md`) plus three Mermaid architecture diagrams in `README.md`.
- `tests/Feature/ConfigurationBehaviorTest.php` (`24 tests, 131 assertions` covering all 10 `config/flowfield.php` keys, multi-config combinations, and 2-hop / 3+ hop nested hierarchies), `OrderByStrategyOverrideTest.php`, `RelationshipWriteInvalidationTest.php`, and targeted TTL unit/feature tests.

### Changed

- Applied `resolveTtl()` across `FlowFieldCache::put()`, `remember()`, `filterCacheableDefinitions()`, `HasFlowFields::calcFlowFields()`, and `FlowFieldWarmCommand`, so global `config('flowfield.cache.ttl') = 0` fully bypasses L1 and L2 (positive field overrides still cache) and `calcFlowFields()` skips `ttl: 0` fields before running SQL.
- Updated `README.md`, `docs/queries-and-api-resources.md`, and `docs/relationships-and-invalidation.md` to clarify `warmBatch()` / `calcFlowFields()` always recompute SQL, document the recommended 3+ hop pattern with calling rules and `l1_max_entries` FIFO caveats, and publish `20,046,720`-row `medium` benchmark reports (`concurrency = 1`, sequential single-process CLI) for both local container (`8` cores, `5,908.02 MB` RAM, PHP `8.4.28`, Redis `7.4.12`) and Linux VPS (`2` vCPU, `1,935.65 MB` RAM, PHP `8.6.1`, Redis `8.12.2`). All six runs passed `73 / 0` assertions (`4,992` logged SQL queries).

### Fixed

- Added `InvalidatesFlowFields::resolveMorphTypeAttribute()` to fall back to `MorphPivot::$morphClass` via `ReflectionProperty` when Laravel `10.0.0` omits the morph type column from `detach()` attributes.
- Cleared pending Laravel 10 `retrieved` fallback state via `FlowFieldCache::clearPendingRetrievedFallbacks()` before plain warm-cache reads in `ConfigurationBehaviorTest`.
- Fixed a single-quote Pint style issue in `benchmarks/run.php`.

### Upgrade Notes

- Explicit `'join'` on `lookup`, `ofMany`, `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, or `HasOneThrough` now throws `InvalidArgumentException`. Global `config('flowfield.order_by_strategy') = 'join'` continues falling back to `'subquery'`.
- Negative or non-integer TTL values throw `InvalidArgumentException`. Global `cache.ttl => 0` disables caching for fields inheriting `null` while event-driven `invalidateAll()` still attempts L2 cleanup for stale keys or positive overrides.
- On Laravel 10, call `FlowFieldCache::clearPendingRetrievedFallbacks()` before later plain queries in the same request when a preceding `withFlowFields()` query should not re-trigger `calcFlowFields()`.
- Seed cache misses and `--fresh-seed` in PostgreSQL benchmarks run `DROP DATABASE` / `CREATE DATABASE` via `dbname=postgres`, so `--username` needs database ownership plus `CREATEDB` (or superuser `postgres`).

## [1.1.0] - 2026-12-26

`v1.1.0: Extended Aggregates, Grouped Batching, Octane Support, and Hardened Invalidation`

### Added

- `doesnt_exist` method, `average` alias for `avg`, and `distinct: true` on `sum`, `avg`, and `average` across `calculate()`, `calculateMany()`, `calculateBatch()`, and `orderByFlowField()` (`subquery` and `join`).
- `not_in`, `not_between`, and `date` (2-argument and 3-argument forms) `where` operators with strict arity validation and `whereIn` fallback preservation.
- Grouped `calculateBatch()` / `withFlowFields()` batching for `BelongsToMany`, `MorphToMany`, `MorphedByMany`, `HasManyThrough`, and `HasOneThrough` using strict-mode-safe `GROUP BY` queries with zero `pivot_*` column leakage and explicit morph-type isolation.
- `fail_open` cache fallback with `Log::warning()`, `FlowFieldBatch::defer()` / `record()` for bulk and mass-query writes, `FlowFieldCache::invalidateMany()`, multi-hop invalidation (`max_invalidation_depth`), and cycle protection (`A <-> B`).
- Bounded in-request L1 cache (`l1_cache`, `l1_max_entries`), `FlowFieldCache::flushL1()`, and opt-in derived-table `LEFT JOIN ... GROUP BY` sorting via `order_by_strategy: 'join'` for `HasOneOrMany` and `MorphOneOrMany` aggregates.
- Native Laravel Octane listener `Schtzie\FlowField\Listeners\ResetFlowFieldState` registered automatically on `RequestReceived`, `TaskReceived`, `TickReceived`, and `OperationTerminated` when `laravel/octane` is installed.
- Multi-database `2,268,820`-row `medium` benchmarks across SQLite `3.54.1`, MariaDB `12.3.4`, PostgreSQL `18.6`, and Redis `7.4.12`, plus API Resources (`JsonResource`), Octane, pivot invalidation, relationship matrix, and performance configuration docs.

### Changed

- Consolidated shared helpers across `FlowFieldCalculator`, `BaseFlowFieldCommand`, `InvalidatesFlowFields`, and `FlowFieldCache`, and restored `FlowFieldCache::warm()` validation (`InvalidArgumentException` on unpersisted models) and single-model non-`GROUP BY` behavior.
- Hardened `.github/workflows/tests.yml` (read-only permissions, concurrency, SHA-pinned actions, `prefer-lowest` matrix, lint/audit job), added PHP `8.6` matrix leg for Laravel `13`, and raised PHPUnit requirement to `^10.1`.

### Fixed

- Short-circuited unresolved `MorphTo` relations in `FlowFieldCalculator::isUnresolvedMorphTo()` to prevent Laravel 10 `SQLSTATE[HY000]: no such column` errors.
- Scoped Laravel 10 `withFlowFields()` `retrieved` fallback per event dispatcher using a `WeakMap` in `FlowFieldCache` to prevent listener stacking across requests.
- Preserved `removedScopes()` and base relation `wheres` / bindings in `calculateOfMany()` and `orderByFlowField()` for `BelongsToMany`, `HasManyThrough`, and `HasOneThrough` (fixing `SoftDeletes` consistency).
- Hardened cache safety: tagged single-field invalidation, root-tag `FlowFieldCache::flush()` (throwing `LogicException` on untagged stores even with `fail_open`), connection-scoped encoded keys (`%` and `:`), null primary key guards, `FlowFieldCache::resetMemoizedState()`, `DB::afterCommit()` deferral, and `doesnt_exist` handling in `InvalidatesFlowFields::getAffectedFields()`.
- Resolved `Relation::morphMap()` aliases via `Relation::getMorphedModel()`, validated column identifiers inside `buildAggregateFragment()`, wrapped columns via the query grammar, and aliased self-referencing subqueries in `orderByFlowField()`.
- Hardened `flowfield:warm` and `flowfield:flush` (`--id=0`, requiring a model with `--id`, validating `--field`, propagating exit codes, skipping `ttl: 0` on warm, and chunking via `chunkById(200)`).

### Upgrade Notes

- Republish or merge the new `config/flowfield.php` keys if you published the file earlier: `fail_open`, `max_invalidation_depth`, `l1_cache`, `l1_max_entries`, and `order_by_strategy`.
- `FlowFieldCache::flush()` throws `LogicException` on untagged stores to avoid wiping unrelated entries; use `php artisan flowfield:flush` instead.
- Set `FLOWFIELD_L1_CACHE=false` on Swoole coroutine mode and avoid `FlowFieldBatch::defer()` across coroutine yields.

## [1.0.1] - 2026-09-05

`v1.0.1: Fix Laravel 10 compatibility & Upgrade GitHub Actions to Node 24`

### Fixed

- Fixed `BadMethodCallException: Call to undefined method Builder::afterQuery()` on Laravel 10.x by falling back to the model's `retrieved` event in `scopeWithFlowFields()`.

### Changed

- Upgraded `actions/checkout` and `actions/cache` to `v5` for GitHub Actions Node 24 runners.
- Added `--dev` to `composer require` and set `COMPOSER_NO_AUDIT=1` and `COMPOSER_NO_BLOCKING=1` across CI matrix legs.

## [1.0.0] - 2026-09-04

First release of the `schtzie/laravel-flowfield` fork of [openplain/laravel-flowfield](https://github.com/openplain/laravel-flowfield).

### Added

- `lookup` FlowField (the 7th Navision type) fetching a single column via `->value($column)` and returning `null` when no related record exists.
- `ofMany` parameter on `#[FlowField]` for inline one-of-many lookups (`'latest'`, `'oldest'`, `'max'`, `'min'`, or `['col', 'agg']`).
- Polymorphic relation support (`morphMany` / `morphOne`) with `morphFlowFieldTargets` on `InvalidatesFlowFields` (including morph parent reassignment invalidation).
- Advanced `where` operators: `>`, `<`, `>=`, `<=`, `!=`, `<>`, `like`, `between`, `null` (`whereNull`), and `['not_null']` (`whereNotNull`).
- `distinct: true` on `#[FlowField]` for `COUNT(DISTINCT column)`.
- `ttl: 0` no-cache mode for individual FlowFields.
- `getFlowFieldValues(string ...$fields): array` bulk accessor on `HasFlowFields`.
- Laravel 13 support, `laravel/pint` (`pint.json`), and GitHub Actions CI matrix across PHP `8.1` to `8.5` and Laravel `10` to `13`.

### Changed

- Renamed package from `openplain/laravel-flowfield` to `schtzie/laravel-flowfield` and namespace from `Openplain\FlowField` to `Schtzie\FlowField`.
- Added `distinct` and `ofMany` parameters to `#[FlowField]` and `FlowFieldDefinition`.

### Fixed

- Added the morph-type constraint to correlated subqueries in `orderByFlowField()` for polymorphic relations.

## Upstream Initial Release (`openplain/laravel-flowfield`) - 2026-03-17

Original baseline commit (`2066577`) prior to the `schtzie/laravel-flowfield` fork:

- `#[FlowField]` attribute for declaring aggregate fields.
- `HasFlowFields` trait with cache-backed attribute resolution.
- `InvalidatesFlowFields` trait with automatic cache invalidation.
- `sum`, `count`, `avg`, `min`, `max`, and `exists` aggregations.
- `withFlowFields()` and `orderByFlowField()` query scopes.
- `flowfield:warm` and `flowfield:flush` Artisan commands.
- Support for any Laravel cache driver.

[Unreleased]: https://github.com/schtzie/laravel-flowfield/compare/v1.2.1...HEAD
[1.2.1]: https://github.com/schtzie/laravel-flowfield/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/schtzie/laravel-flowfield/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/schtzie/laravel-flowfield/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/schtzie/laravel-flowfield/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/schtzie/laravel-flowfield/releases/tag/v1.0.0
