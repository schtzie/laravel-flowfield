← Back to [README](../README.md) · [Docs Index](README.md)

# Benchmarks

Measure query counts, wall-clock latency, CPU time, peak memory, and cache behavior across real datasets with the repeatable harness under `benchmarks/`.

## Running the Harness

The harness supports **SQLite**, **MariaDB**, and **PostgreSQL** databases alongside **array**, **file**, **Redis** (`phpredis`), and optional **DynamoDB** and **MongoDB** cache stores. Cache instrumentation tracks `get`, `hit`, `miss`, `put`, `forever`, `forget`, `flush`, `tag_flush`, `many_calls`, `many_keys`, `many_hits`, and `many_misses`. The canonical seed dataset is locked to the `20m` profile (`20,046,720` rows) and persisted in `benchmarks/datasets/` (SQLite snapshot plus JSON manifests for SQLite, MariaDB, and PostgreSQL; gitignored). MariaDB and PostgreSQL reuse persistent databases named `flowfield_bench_seed_20m` by default, while `--scale` selects the workload slice executed against that seed.

Host and container defaults switch automatically when running inside a container (`/.dockerenv`, `/run/.containerenv`, or Linux).

### Core and Seed Cache Flags

| Flag | Values | Default | Description |
|---|---|---|---|
| `--driver=` | `sqlite \| mariadb \| pgsql` | `sqlite` | Select the target database engine |
| `--scale=` | `small \| medium \| 20m` | `medium` | Select the workload profile run against the cached `20m` dataset |
| `--concurrency=` | integer `>= 1` | `1` (`BENCH_CONCURRENCY`) | Worker processes for `s14_concurrent_reads` via `pcntl_fork()` (`1` keeps runs sequential; throws `InvalidArgumentException` for non-integer or `< 1`) |
| `--seed-dir=` | path | `benchmarks/datasets` | Directory storing the persistent `20m` seed cache and manifests (gitignored) |
| `--seed-db=` | database name | `flowfield_bench_seed_20m` (`BENCH_SEED_DB_NAME` / `BENCH_DB_NAME`) | Persistent `20m` database name for MariaDB and PostgreSQL |
| `--fresh-seed` | boolean (no value) | `false` | Rebuild the cached `20m` dataset from scratch |
| `--keep-db` | boolean (no value) | always enabled | Kept for backwards compatibility; cached `20m` seed databases are never dropped |
| `--help` | boolean (no value) | none | Print CLI usage instructions and exit |

### Database Connection Flags (MariaDB and PostgreSQL)

| Flag | Default (host / container) | Env Fallback |
|---|---|---|
| `--host=` | `127.0.0.1` / `lerd-mariadb-12-3` or `lerd-postgres-18` | `BENCH_DB_HOST` |
| `--port=` | MariaDB `3307` / `3306`, PostgreSQL `5434` / `5432` | `BENCH_DB_PORT` |
| `--database=` | Alias for `--seed-db` (`--seed-db` takes precedence) | `BENCH_SEED_DB_NAME` / `BENCH_DB_NAME` |
| `--username=` | MariaDB `root`, PostgreSQL `postgres` | `BENCH_DB_USER` |
| `--password=` | `lerd` | `BENCH_DB_PASS` |

On a PostgreSQL seed cache `MISS` (or with `--fresh-seed`), `BenchDriver::prepareDatabase()` connects to `dbname=postgres` and runs `DROP DATABASE` and `CREATE DATABASE`. Pass a role that owns the target database and holds `CREATEDB` (or superuser `postgres`), especially on panel-managed hosts such as aaPanel where app users default to limited privileges.

### Redis Cache Flags

| Flag | Default (host / container) | Env Fallback | Description |
|---|---|---|---|
| `--redis-host=` | `127.0.0.1` / `lerd-redis` | `BENCH_REDIS_HOST` | Redis server hostname |
| `--redis-port=` | `6380` / `6379` | `BENCH_REDIS_PORT` | Redis server port |
| `--redis-db=` | `15` | `BENCH_REDIS_DB` | Logical Redis DB index (isolated from DB `0` by default) |
| `--redis-password=` | empty (`null`) | `BENCH_REDIS_PASS` | Optional Redis AUTH password |
| `--no-redis` | boolean (no value) | none | Explicitly skip Redis (Redis is required by default; otherwise exits `1`) |

### DynamoDB and MongoDB Cache Flags

Both drivers are opt-in and skipped automatically when the endpoint/DSN is omitted, `--no-dynamodb` / `--no-mongodb` is passed, or the optional SDK/extension is not installed. The runner never calls `DynamoDbStore::flush()`; DynamoDB resets rotate the FlowField root epoch only.

| Flag | Default | Env Fallback | Description |
|---|---|---|---|
| `--dynamodb-endpoint=` | empty (disabled) | `BENCH_DYNAMODB_ENDPOINT` | DynamoDB Local endpoint URL |
| `--dynamodb-table=` | `flowfield_bench_cache` | `BENCH_DYNAMODB_TABLE` | DynamoDB cache table name |
| `--dynamodb-region=` | `us-east-1` | `BENCH_DYNAMODB_REGION` | DynamoDB region |
| `--dynamodb-key=` | `FLOWFIELDLOCAL` | `BENCH_DYNAMODB_KEY` | Dummy alphanumeric access key for DynamoDB Local |
| `--dynamodb-secret=` | `FLOWFIELDSECRET` | `BENCH_DYNAMODB_SECRET` | Dummy secret key for DynamoDB Local |
| `--no-dynamodb` | boolean (no value) | none | Skip DynamoDB cache scenarios |
| `--mongodb-dsn=` | empty (disabled) | `BENCH_MONGODB_DSN` | MongoDB connection URI |
| `--mongodb-database=` | `flowfield_bench_cache` | `BENCH_MONGODB_DATABASE` | MongoDB database name |
| `--mongodb-collection=` | `cache` | `BENCH_MONGODB_COLLECTION` | MongoDB cache collection name |
| `--no-mongodb` | boolean (no value) | none | Skip MongoDB cache scenarios |

### Usage Examples

```bash
# Quick workload check against the cached 20m MariaDB database
php benchmarks/run.php --driver=mariadb --scale=small

# Run the medium workload on PostgreSQL without Redis scenarios
php benchmarks/run.php --driver=pgsql --scale=medium --no-redis

# Run the medium workload with 8 concurrent workers in Scenario 14
php benchmarks/run.php --driver=sqlite --scale=medium --concurrency=8

# Rebuild the cached 20m SQLite snapshot from scratch and run the 20m workload
php benchmarks/run.php --driver=sqlite --scale=20m --fresh-seed
```

When Redis is reachable (and `--no-redis` is omitted), the runner verifies epoch-based single-field invalidation (preserving sibling fields), root-epoch flush isolation (preserving unrelated app keys), batched writes (`FlowFieldBatch::defer()`), and Artisan `flowfield:warm` / `flowfield:flush` commands against the live Redis server, then clears the selected Redis DB (DB `15` by default) on exit. Relationship write helpers (`s08b`) and custom `MorphPivot` writes (`s08c`) run against `bench_array`.

### Concurrency (`--concurrency=N` and `s14_concurrent_reads`)

- **Flag and fallback:** `--concurrency=N` falls back to `BENCH_CONCURRENCY`, defaulting to `1` when unset or empty. `BenchDriver::resolveConfig()` trims the value and throws `InvalidArgumentException` unless it is an integer `>= 1`.
- **`ext-pcntl` requirement:** When `--concurrency > 1`, `benchmarks/run.php` checks `function_exists('pcntl_fork')` and exits with status `1` if `ext-pcntl` is unavailable.
- **Scope:** Scenarios `s01` through `s13` always remain sequential (`1` process). Only `s14_concurrent_reads` runs concurrently.
- **Mechanics:** `s14_concurrent_reads` warms `$readCustCount` customers (`25` on `small`, `100` on `medium`, `250` on `20m`) x `2` fields (`balance`, `entry_count`) into the shared L2 store (`bench_redis` when Redis is enabled, otherwise `bench_file`) with `l1_cache: false`, `tag_based: false`, and `fail_open: false`. Before calling `pcntl_fork()`, the parent calls `FlowFieldCache::resetMemoizedState()`, disconnects the DB connection (`$db->disconnect()`), and purges Redis / forgets the Redis cache drivers so children do not share open sockets. Each child resets memoized state, reconnects independently, hydrates the target customer models (flushing its query log afterwards), reads both fields while recording per-customer latency via `hrtime(true)`, checks for `null` values or thrown exceptions, writes per-worker JSON to `benchmarks/tmp/conc-worker-{w}.json`, and exits `1` on errors. The parent waits via `pcntl_waitpid()`, aggregates percentiles (`p50_ms`, `p95_ms`, `p99_ms`, `min_ms`, `max_ms`), and asserts `errors === 0` and `query_count === 0`.
- **Recommended values:** Keep `1` (default) for sequential baseline runs, use `4` for light local checks, and `8` to `16` for staging checks on `8` cores to avoid oversubscription tail latency.
- **Memory / swap caveat:** `s14_concurrent_reads` forks all worker processes simultaneously. Very high values (for example `c=1000` on a `4,787 MB` available / `0` swap Podman VM) were intentionally not executed to avoid OOM-killing container services.

### Epoch-Based Key and Extended Strategy Assertions (`v1.3.0`)

- **7-segment epoch keys (`s03`):** The harness asserts delimiter-encoded keys match `{prefix}:{rootEpoch}:{connection}:{table}:{id}:{entityEpoch}:{field}` (regex `^ffbench:e[0-9a-f]{16}:conn%3Aa:bench_customers:tenant%3A42:e[0-9a-f]{16}:sum%251$`).
- **Zero tag flushes (`tag_flush=0`):** Scenarios `s08c`, `s10`, `s12`, and `s13` record `tag_flush=0` under epoch-based invalidation. `s12_artisan_flush_items` asserts O(1) rotation on `bench_file` (`forever=1,000`, `flush=0`, `4,001` files retained).
- **Extended `'join'` sorting (`s07`):** With global `order_by_strategy='join'`, the harness verifies `BelongsToMany` (`tag_weight`), `HasManyThrough` (`task_points`), and `HasOneThrough` (`primary_task_points`) execute with `LEFT JOIN`, while `lookup` (`latest_entry_type`) falls back to a correlated subquery.

## SQLite (20M Rows, `concurrency = 1`)

The primary scale run (`concurrency = 1`, sequential single-process CLI) exercises a 20,046,720-row SQLite file-backed dataset (`10M` ledger lines, `5M` stock movements, `3M` polymorphic comments, `1.8M` tasks; `2.16 GB` indexed) with PHP `8.4.28`, Laravel `13.49.0`, SQLite `3.54.1`, and OPcache CLI disabled. See [benchmarks/PERFORMANCE_REPORT.md](../benchmarks/PERFORMANCE_REPORT.md) for the full report and `EXPLAIN QUERY PLAN` output.

Key measured query reductions from batching, multi-aggregate coalescing, and selective warming:

| Scenario | Before Queries | After Queries | Change |
|---|---:|---:|---:|
| `flowfield:warm` (1,000 items, 3 fields, 5M movements) | 3,007 | 17 | -99.4% |
| `scopeWithFlowFields()` (100 customers, 5 fields incl. 1 `lookup`) | 501 | 102 | -79.6% |
| `auto_warm: true` (7 write operations) | 459 | 331 | -27.9% |

Additional measured takeaways on 20M rows:

- **L1 vs L2 `file` cache (100 customers x 2 fields)**: warm L1 took `6.75 ms` (`p95=0.11 ms`) vs `250.06 ms` (`p95=4.50 ms`) on warm L2 `file` and `1058.55 ms` on cold `file`.
- **Composite-indexed `orderByFlowField()` (`lookup` + `ofMany`)**: scanning 5,000 customers over 10M lines took `15.74 ms` (`13.89 ms` SQL) once indexed and warm.
- **Peak PHP memory**: `24 MB` during seeding and `40 MB` peak across the entire run (`128M` memory limit).

## Local Container Runs (20M Rows, `medium` Workload, `concurrency = 1`, 8 Cores / 5.9 GB RAM)

Cross-database verification (`v1.2.0`, `concurrency = 1`, sequential single-process CLI) on an `8`-core, `5,908.02 MB` RAM Linux container (Podman over macOS virtiofs, PHP `8.4.28`, Laravel `13.49.0`, OPcache CLI disabled, `128M` memory limit) exercised **SQLite `3.54.1`**, **MariaDB `12.3.4-MariaDB-ubu2404`**, **PostgreSQL `18.6`**, and **Redis `7.4.12`** (`phpredis`) on the cached `20m` seed dataset (`20,046,720` rows, `cache hit`, `medium` workload, `4,992` logged SQL queries, and `73 passed, 0 failed` checks on all three engines). See [benchmarks/PERFORMANCE_REPORT-sqlite.md](../benchmarks/PERFORMANCE_REPORT-sqlite.md), [benchmarks/PERFORMANCE_REPORT-mariadb.md](../benchmarks/PERFORMANCE_REPORT-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-pgsql.md](../benchmarks/PERFORMANCE_REPORT-pgsql.md) for full tables and `EXPLAIN` output.

| Scenario | SQLite `3.54.1` | MariaDB `12.3.4` | PostgreSQL `18.6` |
|---|---:|---:|---:|
| Total benchmark run (`73 / 0` assertions, `4,992` queries, peak RAM) | `142.02 s` (`42.5 MB`) | `1,244.86 s` (`42.5 MB`) | `218.11 s` (`42.5 MB`) |
| Warm L1 over Redis (`100 x 2` reads, `0` SQL) | `3.78 ms` (`p50=0.035 ms`) | `4.22 ms` (`p50=0.036 ms`) | `5.25 ms` (`p50=0.048 ms`) |
| Warm L2 Redis tagged (`100 x 2` reads, `0` SQL) | `45.80 ms` (`p50=0.440 ms`) | `48.25 ms` (`p50=0.468 ms`) | `70.06 ms` (`p50=0.674 ms`) |
| Warm L2 `file` untagged (`100 x 2` reads, `0` SQL) | `230.54 ms` (`p50=2.094 ms`) | `223.36 ms` (`p50=1.975 ms`) | `236.81 ms` (`p50=2.146 ms`) |
| Cold all methods (`29` queries) | `762.15 ms` (`742.50 ms` SQL) | `342.35 ms` (`318.88 ms` SQL) | `123.27 ms` (`99.11 ms` SQL) |
| `withFlowFields()` N=100 (`102` queries) | `194.49 ms` (`64.12 ms` SQL) | `278.67 ms` (`152.91 ms` SQL) | `502.13 ms` (`342.63 ms` SQL) |
| Extended `calculateBatch()` (100 customers, `400` ops, `3` queries) | `141.49 ms` (`0` `pivot_`) | `185.68 ms` (`0` `pivot_`) | `508.70 ms` (`0` `pivot_`) |
| `orderByFlowField()` `sum` (`subquery` vs `join`, `1` query) | `637.95 ms` vs `737.85 ms` | `5,750.52 ms` vs `6,800.22 ms` | `3,348.19 ms` vs `1,555.08 ms` |
| `orderByFlowField()` `doesnt_exist` (`subquery` vs `join`, `1` query) | `409.39 ms` vs `637.98 ms` | `5,495.75 ms` vs `4,415.92 ms` | `1,588.02 ms` vs `987.94 ms` |
| `orderByFlowField()` `distinct_sum` (`subquery` vs `join`, `1` query) | `535.33 ms` vs `954.32 ms` | `6,643.03 ms` vs `7,650.96 ms` | `4,914.82 ms` vs `5,745.30 ms` |
| `orderByFlowField()` `lookup` + `ofMany` (`latest`, `1` query) | `555.08 ms` | `7,531.49 ms` | `1,747.65 ms` |
| Relationship write helpers `s08b` (`10` ops, `48` queries) | `81.55 ms` | `99.53 ms` | `102.36 ms` |
| Custom `MorphPivot` writes `s08c` (`3` ops, `19` queries) | `36.34 ms` | `51.70 ms` | `56.30 ms` |
| Redis mass writes, unbatched (`100` rows, `401` queries) | `1,983.88 ms` (`500` tag flushes) | `846.03 ms` (`500` tag flushes) | `1,124.50 ms` (`500` tag flushes) |
| Redis mass writes, `FlowFieldBatch::defer()` (`400` queries) | `1,612.33 ms` (`3` tag flushes) | `657.10 ms` (`3` tag flushes) | `874.86 ms` (`3` tag flushes) |
| `flowfield:warm` (`1,000` items, `17` queries, Redis vs `file`) | `28,150.89 ms` vs `45,091.64 ms` | `459,982.10 ms` vs `645,959.14 ms` | `25,813.19 ms` vs `38,341.64 ms` |
| `flowfield:flush` (`1,000` items, `6` queries, Redis vs `file`) | `718.95 ms` vs `14,790.67 ms` | `510.55 ms` vs `7,187.32 ms` | `711.64 ms` vs `8,555.10 ms` |

Running strict-mode MariaDB and PostgreSQL checks also verified and guarded `FlowFieldCalculator::calculateMany()` against `BelongsToMany` pivot-column leakage in multi-aggregate `SELECT` queries, and confirmed on live Redis that single-field `flushFlowFields()` leaves sibling fields intact while `FlowFieldCache::flush()` preserves unrelated application keys. Most of MariaDB's total runtime came from SQL execution during the 1,000-item `flowfield:warm` runs (`457,631.94 ms` SQL on Redis and `632,003.77 ms` SQL on `file`). Single-run numbers reflect local container I/O variance at capture time.

## Remote VPS Runs (20M Rows, `medium` Workload, `concurrency = 1`, 2 vCPU / 1.94 GB RAM)

Separate runs (`v1.2.0`, `concurrency = 1`, sequential single-process CLI) on a Linux VPS (`Linux 6.8.0-138-generic`, `x86_64`, `2` CPU cores, `1,935.65 MB` RAM, PHP `8.6.1`, Laravel `13.49.0`, OPcache CLI disabled, `500M` memory limit) exercised **SQLite `3.45.1`**, **MariaDB `13.0.2-MariaDB-log`**, **PostgreSQL `18.7`**, and **Redis `8.12.2`** (`phpredis`) on the same `20,046,720`-row `20m` dataset and `medium` workload (`4,992` logged SQL queries and `73 passed, 0 failed` checks on all three engines). See [benchmarks/PERFORMANCE_REPORT-vps-sqlite.md](../benchmarks/PERFORMANCE_REPORT-vps-sqlite.md), [benchmarks/PERFORMANCE_REPORT-vps-mariadb.md](../benchmarks/PERFORMANCE_REPORT-vps-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-vps-pgsql.md](../benchmarks/PERFORMANCE_REPORT-vps-pgsql.md) for full tables and `EXPLAIN` output.

| Scenario | SQLite `3.45.1` (cache `hit`) | MariaDB `13.0.2` (`built & saved`) | PostgreSQL `18.7` (`built & saved`) |
|---|---:|---:|---:|
| Seed / snapshot copy (`s01_seed`) | `16.02 s` (copy) | `433.72 s` (full build) | `156.36 s` (full build) |
| Total benchmark run (`73 / 0` assertions, `4,992` queries, peak RAM) | `48.36 s` (`38.0 MB`) | `705.06 s` (`38.0 MB`) | `372.62 s` (`38.0 MB`) |
| Non-seed runtime (`total - s01_seed`) | `32.34 s` | `271.35 s` | `216.26 s` |
| Warm L1 over Redis (`100 x 2` reads, `0` SQL) | `2.58 ms` (`p50=0.025 ms`) | `2.61 ms` (`p50=0.025 ms`) | `2.67 ms` (`p50=0.025 ms`) |
| Warm L2 Redis tagged (`100 x 2` reads, `0` SQL) | `20.47 ms` (`p50=0.194 ms`) | `20.20 ms` (`p50=0.197 ms`) | `25.64 ms` (`p50=0.213 ms`) |
| Warm L2 `file` untagged (`100 x 2` reads, `0` SQL) | `10.62 ms` (`p50=0.102 ms`) | `11.03 ms` (`p50=0.101 ms`) | `11.48 ms` (`p50=0.103 ms`) |
| Cold all methods (`29` queries) | `778.64 ms` (`770.39 ms` SQL) | `692.16 ms` (`683.20 ms` SQL) | `55.24 ms` (`45.13 ms` SQL) |
| `withFlowFields()` N=100 (`102` queries) | `133.82 ms` (`61.18 ms` SQL) | `161.17 ms` (`85.35 ms` SQL) | `172.92 ms` (`94.17 ms` SQL) |
| Extended `calculateBatch()` (100 customers, `400` ops, `3` queries) | `274.13 ms` (`0` `pivot_`) | `191.74 ms` (`0` `pivot_`) | `432.27 ms` (`0` `pivot_`) |
| `orderByFlowField()` `sum` (`subquery` vs `join`, `1` query) | `727.65 ms` vs `846.02 ms` | `3,801.92 ms` vs `4,615.49 ms` | `2,471.54 ms` vs `3,235.62 ms` |
| `orderByFlowField()` `doesnt_exist` (`subquery` vs `join`, `1` query) | `419.31 ms` vs `737.35 ms` | `4,043.08 ms` vs `2,163.81 ms` | `1,692.02 ms` vs `3,801.84 ms` |
| `orderByFlowField()` `distinct_sum` (`subquery` vs `join`, `1` query) | `660.73 ms` vs `993.60 ms` | `4,597.16 ms` vs `3,976.62 ms` | `3,431.20 ms` vs `3,874.44 ms` |
| `orderByFlowField()` `lookup` + `ofMany` (`latest`, `1` query) | `1,284.95 ms` | `4,281.28 ms` | `1,384.53 ms` |
| Relationship write helpers `s08b` (`10` ops, `48` queries) | `44.84 ms` | `53.20 ms` | `51.26 ms` |
| Custom `MorphPivot` writes `s08c` (`3` ops, `19` queries) | `18.20 ms` | `20.17 ms` | `31.02 ms` |
| Redis mass writes, unbatched (`100` rows, `401` queries) | `210.25 ms` (`500` tag flushes) | `362.66 ms` (`500` tag flushes) | `342.69 ms` (`500` tag flushes) |
| Redis mass writes, `FlowFieldBatch::defer()` (`400` queries) | `149.02 ms` (`3` tag flushes, `-29.1%`) | `251.65 ms` (`3` tag flushes, `-30.6%`) | `254.42 ms` (`3` tag flushes, `-25.8%`) |
| `flowfield:warm` (`1,000` items, `17` queries, Redis vs `file`) | `10,806.71 ms` vs `15,282.80 ms` | `40,992.47 ms` vs `51,571.43 ms` | `4,257.02 ms` vs `5,560.58 ms` |
| `flowfield:flush` (`1,000` items, `6` queries, Redis vs `file`) | `229.90 ms` vs `193.42 ms` | `238.97 ms` vs `203.52 ms` | `237.04 ms` vs `217.10 ms` |

Key differences compared to the local container runs above:

- On native Linux disk, warm L2 `file` reads (`10.62 ms` to `11.48 ms`) beat loopback Redis (`20.20 ms` to `25.64 ms`), while L1 stayed fastest (`2.58 ms` to `2.67 ms`, `7.7x` to `9.6x` faster than Redis L2). Redis remains necessary for shared multi-worker/Octane state (these `v1.2.0` `concurrency = 1` runs predated `v1.3.0`'s epoch-based cache keys, which removed the `Cache::tags()` requirement).
- On this `2` vCPU / `1.94 GB` RAM VPS, PostgreSQL `18.7` ran `'subquery'` faster than `'join'` across all three `orderByFlowField()` metrics (`sum`, `doesnt_exist`, and `distinct_sum`), reversing the `8`-core / `5.9 GB` container result. MariaDB `13.0.2` ran `'join'` faster on `doesnt_exist` (`1.87x`) and `distinct_sum` (`1.16x`), while `'subquery'` won on `sum`. Benchmark your own target host before switching global `order_by_strategy` to `'join'`.
- `flowfield:warm` (`1,000` items, `17` queries) completed far faster than under local macOS virtiofs: `4,257.02 ms` / `5,560.58 ms` on PostgreSQL `18.7`, `10,806.71 ms` / `15,282.80 ms` on SQLite `3.45.1`, and `40,992.47 ms` / `51,571.43 ms` on MariaDB `13.0.2` (with `38.0 MB` peak PHP memory on all three).
- Both the local container and VPS runs are `concurrency = 1` (sequential, single-process CLI) benchmarks with `opcache.enable_cli=0` and loopback Redis (`127.0.0.1`). Production multi-server deployments with separate Redis networks, active OPcache, and concurrent HTTP requests should validate latency and `order_by_strategy` under realistic load in staging.

## Chunked Batch Reads Simulation (`v1.3.0`, SQLite `small` + Redis `7.4.12`)

Redis is required by default when running `benchmarks/run.php`; if Redis is unreachable or `ext-redis` is missing (and `--no-redis` is omitted), the harness exits with status `1` and reports the missing connection or extension. To verify the `cache.batch_size` (`100`) chunking path added for DynamoDB's 100-item `BatchGetItem` cap and epoch-based invalidation without overwriting the historical `medium` `20m` reports above, `benchmarks/run.php --driver=sqlite --scale=small --redis-host=lerd-redis --redis-port=6379 --redis-db=14 --no-dynamodb --no-mongodb` was executed earlier in the same session on the cached `20m` SQLite snapshot (`20,046,720` rows, PHP `8.4.29`, Laravel `13.49.0`, SQLite `3.54.1`, Redis `7.4.12`, `8` CPU cores, `5,908 MB` RAM, OPcache CLI disabled, `128M` memory limit). Its JSON output was later overwritten on disk when the `medium` `c=200` run wrote `benchmarks/results-sqlite.json`, so only `c=200` is persisted in the git working tree.

- Result: `79 passed / 0 failed` assertions, `total_wall_ms=90,182.98 ms` (seed cache hit copied in `4,619.88 ms`).
- **Active services:** Redis `7.4.12` (`phpredis` on `lerd-redis:6379/db14`; DB `15` untouched).
- **Skipped locally:** DynamoDB Local and MongoDB (`aws/aws-sdk-php`, `ext-mongodb`, and `mongodb/laravel-mongodb` are not installed in the base container image, and no local DynamoDB/MongoDB service images were present).

| Scenario (`batch_size=100`, epoch-based keys) | Store | Wall Time | Throughput | SQL Queries | `many_calls` | `many_keys` (`hits` / `misses`) | Extra Notes |
|---|---|---:|---:|---:|---:|---:|---|
| `s02b_warm_batch_205_bench_array` (`205` models x `2` fields, `410` ops) | `array` | `29.93 ms` | `13,700.20 ops/s` | `0` | `8` | `616` (`616` / `0`) | `1` root + `205` entity epochs (`3` chunks) + `410` value keys (`5` chunks) |
| `s02b_warm_batch_205_bench_redis` (`205` models x `2` fields, `410` ops) | `redis` | `34.30 ms` | `11,952.83 ops/s` | `0` | `8` | `616` (`616` / `0`) | Live Redis `7.4.12` (`15.3x` faster than `file`) |
| `s02b_warm_batch_205_bench_file` (`205` models x `2` fields, `410` ops) | `file` | `525.03 ms` | `780.91 ops/s` | `0` | `8` | `616` (`616` / `0`) | `0` SQL on warm L2 with chunked `getMultiple()` |
| `s12_artisan_warm_items` (`1,000` items) | `file` | `35,852.86 ms` | `27.89 ops/s` | `17` (`21,494.66 ms` SQL) | `0` | `0` | `forever=4,001`, `4,001` files written |
| `s12_artisan_flush_items` (`1,000` items) | `file` | `5,018.28 ms` | `199.27 ops/s` | `6` (`1.49 ms` SQL) | `0` | `0` | `forever=1,000`, `flush=0`, `4,001` files retained (O(1) epoch rotation) |
| `s13_redis_mass_unbatched_20` (`20` rows) | `redis` | `152.90 ms` | `130.81 ops/s` | `81` (`59.38 ms` SQL) | `0` | `0` | `forever=100`, `tag_flush=0` |
| `s13_redis_mass_batch_defer_20` (`20` rows) | `redis` | `129.83 ms` | `154.05 ops/s` | `80` (`72.35 ms` SQL) | `0` | `0` | `forever=3` (`-97%` epoch writes), `tag_flush=0` |
| `s13_redis_artisan_warm_items` (`1,000` items) | `redis` | `13,435.85 ms` | `74.43 ops/s` | `17` (`11,974.62 ms` SQL) | `0` | `0` | `forever=4,001` |
| `s13_redis_artisan_flush_items` (`1,000` items) | `redis` | `343.90 ms` | `2,907.82 ops/s` | `6` (`0.97 ms` SQL) | `0` | `0` | `forever=1,000`, `flush=0`, `tag_flush=0` |

These local measurements validate driver chunking behavior (`8` `getMultiple()` calls for `616` keys at `batch_size=100`, `0` SQL on warm batches) and epoch-based invalidation on live Redis `7.4.12`. They do not simulate real AWS DynamoDB network RTT, IAM signing latency, eventual consistency, or `UnprocessedKeys` throttling.

## Concurrency Scaling (`v1.3.0`, SQLite `medium` + Redis `7.4.12`)

The `medium` workload (`4,992` logged SQL queries, cached `20m` SQLite snapshot, `20,046,720` rows, `lerd-php84-fpm:local`, PHP `8.4.29`, Laravel `13.49.0`, SQLite `3.54.1`, Redis `7.4.12` on `lerd-redis:6379/db14`, `8` CPU cores, `5,908.01 MB` RAM, `0` swap, OPcache CLI disabled, `128M` memory limit, DynamoDB and MongoDB skipped) was run at `concurrency=1`, `100`, and `200`. Only the `c=200` run is persisted in the git working tree in [benchmarks/results-sqlite.json](../benchmarks/results-sqlite.json) and [benchmarks/PERFORMANCE_REPORT-sqlite.md](../benchmarks/PERFORMANCE_REPORT-sqlite.md); `sqlite/small` `c=1`, `sqlite/medium` `c=1`, and `sqlite/medium` `c=100` were executed earlier in the same session and later overwritten on disk by `c=200`.

| Run | Assertions | Total Wall | Peak RAM (overall / `s14`) | Same-run `c=1` `s02_warm_l2_redis_untagged` | `s14_concurrent_reads` (`bench_redis`) |
|---|---|---:|---:|---|---|
| `c=1` (earlier session run) | `79 / 0` | `328,365.74 ms` | `42.0 MB` / n/a | `185.69 ops/s` (`wall=1,077.04 ms`, `p50` not in stdout extract) | skipped (sequential) |
| `c=100` (earlier session run) | `80 / 0` | `390,600.21 ms` | `42.0 MB` / n/a | `157.49 ops/s`, `p50=12.49 ms` | `20,000` ops, `29,915.27 ms` (`668.55 ops/s`, `p50=256.14 ms`, `p95=394.93 ms`, `p99=540.97 ms`, `min=18.29 ms`, `max=1,430.32 ms`, `0` SQL, `0` errors) |
| `c=200` (on disk) | `80 / 0` | `343,417.248 ms` | `44.0 MB` / `42.0 MB` | `169.60 ops/s`, `p50=11.6897 ms` | `40,000` ops, `51,890.028 ms` (`770.86 ops/s`, `p50=397.9096 ms`, `p95=725.193 ms`, `p99=847.2603 ms`, `min=16.0922 ms`, `max=3,009.8943 ms`, `0` SQL, `0` errors) |

The `c=1` `s02_warm_l2_redis_untagged` value (`185.69 ops/s`, `wall=1,077.04 ms`) comes from that earlier session's stdout extract rather than the persisted JSON file on disk.

Additional verified `c=200` results on disk (`benchmarks/results-sqlite.json`):

- **`s02b_warm_batch_205_*` (`205` customers x `2` fields = `410` ops, `batch_size=100`, `0` SQL, `many_calls=8`, `many_keys=616`, `many_hits=616`, `many_misses=0`):** `bench_array` `499.881 ms` (`820.20 ops/s`), `bench_redis` `507.449 ms` (`807.96 ops/s`), `bench_file` `2,048.88 ms` (`200.11 ops/s`).
- **`s02_warm_l2_*` single-field reads (`100` customers x `2` fields = `200` ops, `0` SQL):** each read calls `getMultiple()` for root and entity epochs (`many_calls=200`, `many_keys=400`, `many_hits=400`, `many_misses=0`).
- **Epoch flush retention (`s12_artisan_flush_items`):** `13,537.561 ms`, `6` queries, `forever=1,000`, `flush=0`, `4,001` files retained (`83.21 KB`).
- **Redis Artisan flush (`s13_redis_artisan_flush_items`):** `3,201.328 ms`, `6` queries, `forever=1,000`, `tag_flush=0`.
- **Higher concurrency omitted:** `c=1000` was not run on the `4,787 MB` available / `0` swap Podman VM to avoid OOM-killing container services when `s14_concurrent_reads` forks all workers simultaneously.

### `Sys CPU` / Podman virtiofs Caveat (`PHP 8.4.29` vs `v1.2.0` `PHP 8.4.28`, `concurrency = 1`)

The `PHP 8.4.29` local container runs showed substantially elevated kernel (`Sys CPU`) overhead compared to the historical `PHP 8.4.28` `v1.2.0` (`concurrency = 1`) baseline:

| Scenario (`100 x 2` reads, `0` SQL) | `v1.2.0` `concurrency = 1` (`PHP 8.4.28`, `HEAD`) | `v1.3.0` `c=200` (`PHP 8.4.29`, on disk) |
|---|---|---|
| `s02_warm_l1_array_tagged` | `4.002 ms` (`2.988 ms` User, `0.981 ms` Sys) | `322.958 ms` (`68.698 ms` User, `254.278 ms` Sys) |
| `s02_warm_l1_redis_tagged` | `3.78 ms` (`3.701 ms` User, `0 ms` Sys) | `315.94 ms` (`60.549 ms` User, `255.381 ms` Sys) |
| `s02_warm_l1_file_untagged` | `4.264 ms` (`4.212 ms` User, `0.044 ms` Sys) | `472.88 ms` (`68.979 ms` User, `403.873 ms` Sys) |
| `total_run` | `142,022.129 ms` (`38,216.438 ms` Sys) | `343,417.248 ms` (`157,615.246 ms` Sys) |

Because pure in-memory L1 reads are dominated by `Sys CPU` in the `PHP 8.4.29` Podman/virtiofs environment, absolute wall-clock latency from these `v1.3.0` container runs is **not** directly comparable apples-to-apples to the historical `v1.2.0` `PHP 8.4.28` (`concurrency = 1`) baseline. Compare `s14_concurrent_reads` against the same-run `c=1` `s02_warm_l2_redis_untagged` baseline instead.

---

Previous: [Use Cases and Limitations](use-cases-and-limitations.md) · Back to [Docs Index](README.md)
