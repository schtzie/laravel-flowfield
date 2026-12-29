← Back to [README](../README.md) · [Docs Index](README.md)

# Benchmarks

Measure query counts, wall-clock latency, CPU time, peak memory, and cache behavior across real datasets with the repeatable harness under `benchmarks/`.

## Running the Harness

The harness supports **SQLite**, **MariaDB**, and **PostgreSQL** databases alongside **array**, **file**, and **Redis** (`phpredis`) cache stores. The canonical seed dataset is locked to the `20m` profile (`20,046,720` rows) and persisted in `benchmarks/datasets/` (SQLite snapshot plus JSON manifests for SQLite, MariaDB, and PostgreSQL; gitignored). MariaDB and PostgreSQL reuse persistent databases named `flowfield_bench_seed_20m` by default, while `--scale` selects the workload slice executed against that seed.

Host and container defaults switch automatically when running inside a container (`/.dockerenv`, `/run/.containerenv`, or Linux).

### Core and Seed Cache Flags

| Flag | Values | Default | Description |
|---|---|---|---|
| `--driver=` | `sqlite \| mariadb \| pgsql` | `sqlite` | Select the target database engine |
| `--scale=` | `small \| medium \| 20m` | `medium` | Select the workload profile run against the cached `20m` dataset |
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
| `--no-redis` | boolean (no value) | none | Skip all Redis cache scenarios |

### Usage Examples

```bash
# Quick workload check against the cached 20m MariaDB database
php benchmarks/run.php --driver=mariadb --scale=small

# Run the medium workload on PostgreSQL without Redis scenarios
php benchmarks/run.php --driver=pgsql --scale=medium --no-redis

# Rebuild the cached 20m SQLite snapshot from scratch and run the 20m workload
php benchmarks/run.php --driver=sqlite --scale=20m --fresh-seed
```

When Redis is reachable (and `--no-redis` is omitted), the runner verifies tagged single-field invalidation, root-tag flush isolation, batched writes, relationship writes, custom `MorphPivot` writes, and Artisan commands against the live Redis server, then clears the selected Redis DB (DB `15` by default) on exit.

## SQLite (20M Rows)

The primary scale run exercises a 20,046,720-row SQLite file-backed dataset (`10M` ledger lines, `5M` stock movements, `3M` polymorphic comments, `1.8M` tasks; `2.16 GB` indexed) with PHP `8.4.28`, Laravel `13.49.0`, SQLite `3.54.1`, and OPcache CLI disabled. See [benchmarks/PERFORMANCE_REPORT.md](../benchmarks/PERFORMANCE_REPORT.md) for the full report and `EXPLAIN QUERY PLAN` output.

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

## Local Container Runs (20M Rows, `medium` Workload, 8 Cores / 5.9 GB RAM)

Cross-database verification on an `8`-core, `5,908.02 MB` RAM Linux container (Podman over macOS virtiofs, PHP `8.4.28`, Laravel `13.49.0`, OPcache CLI disabled, `128M` memory limit) exercised **SQLite `3.54.1`**, **MariaDB `12.3.4-MariaDB-ubu2404`**, **PostgreSQL `18.6`**, and **Redis `7.4.12`** (`phpredis`) on the cached `20m` seed dataset (`20,046,720` rows, `cache hit`, `medium` workload, `4,992` logged SQL queries, and `73 passed, 0 failed` checks on all three engines). See [benchmarks/PERFORMANCE_REPORT-sqlite.md](../benchmarks/PERFORMANCE_REPORT-sqlite.md), [benchmarks/PERFORMANCE_REPORT-mariadb.md](../benchmarks/PERFORMANCE_REPORT-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-pgsql.md](../benchmarks/PERFORMANCE_REPORT-pgsql.md) for full tables and `EXPLAIN` output.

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

## Remote VPS Runs (20M Rows, `medium` Workload, 2 vCPU / 1.94 GB RAM)

Separate runs on a Linux VPS (`Linux 6.8.0-138-generic`, `x86_64`, `2` CPU cores, `1,935.65 MB` RAM, PHP `8.6.1`, Laravel `13.49.0`, OPcache CLI disabled, `500M` memory limit) exercised **SQLite `3.45.1`**, **MariaDB `13.0.2-MariaDB-log`**, **PostgreSQL `18.7`**, and **Redis `8.12.2`** (`phpredis`) on the same `20,046,720`-row `20m` dataset and `medium` workload (`4,992` logged SQL queries and `73 passed, 0 failed` checks on all three engines). See [benchmarks/PERFORMANCE_REPORT-vps-sqlite.md](../benchmarks/PERFORMANCE_REPORT-vps-sqlite.md), [benchmarks/PERFORMANCE_REPORT-vps-mariadb.md](../benchmarks/PERFORMANCE_REPORT-vps-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-vps-pgsql.md](../benchmarks/PERFORMANCE_REPORT-vps-pgsql.md) for full tables and `EXPLAIN` output.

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

- On native Linux disk, warm L2 `file` reads (`10.62 ms` to `11.48 ms`) beat loopback Redis (`20.20 ms` to `25.64 ms`), while L1 stayed fastest (`2.58 ms` to `2.67 ms`, `7.7x` to `9.6x` faster than Redis L2). Redis remains necessary for shared multi-worker/Octane state (these `v1.2.0` runs predated `v1.3.0`'s epoch-based cache keys, which removed the `Cache::tags()` requirement).
- On this `2` vCPU / `1.94 GB` RAM VPS, PostgreSQL `18.7` ran `'subquery'` faster than `'join'` across all three `orderByFlowField()` metrics (`sum`, `doesnt_exist`, and `distinct_sum`), reversing the `8`-core / `5.9 GB` container result. MariaDB `13.0.2` ran `'join'` faster on `doesnt_exist` (`1.87x`) and `distinct_sum` (`1.16x`), while `'subquery'` won on `sum`. Benchmark your own target host before switching global `order_by_strategy` to `'join'`.
- `flowfield:warm` (`1,000` items, `17` queries) completed far faster than under local macOS virtiofs: `4,257.02 ms` / `5,560.58 ms` on PostgreSQL `18.7`, `10,806.71 ms` / `15,282.80 ms` on SQLite `3.45.1`, and `40,992.47 ms` / `51,571.43 ms` on MariaDB `13.0.2` (with `38.0 MB` peak PHP memory on all three).
- Both the local container and VPS runs are sequential, single-process CLI benchmarks with `opcache.enable_cli=0` and loopback Redis (`127.0.0.1`). Production multi-server deployments with separate Redis networks, active OPcache, and concurrent HTTP requests should validate latency and `order_by_strategy` under realistic load in staging.

---

Previous: [Use Cases and Limitations](use-cases-and-limitations.md) · Back to [Docs Index](README.md)
