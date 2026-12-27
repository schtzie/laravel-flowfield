← Back to [README](../README.md) · [Docs Index](README.md)

# Benchmarks

Measure query counts, wall-clock latency, CPU time, peak memory, and cache behavior across real datasets with the repeatable harness under `benchmarks/`.

## Running the Harness

The harness supports **SQLite**, **MariaDB**, and **PostgreSQL** databases alongside **array**, **file**, and **Redis** (`phpredis`) cache stores. Run it with:

```bash
php benchmarks/run.php --driver=sqlite --scale=medium
php benchmarks/run.php --driver=mariadb --scale=medium
php benchmarks/run.php --driver=pgsql --scale=medium
php benchmarks/run.php --driver=sqlite --scale=small --fresh-seed
```

The canonical seed dataset is locked to the `20m` profile (`20,046,720` rows) and persisted in `benchmarks/datasets/` (SQLite snapshot plus JSON manifests for SQLite, MariaDB, and PostgreSQL; gitignored). MariaDB and PostgreSQL reuse persistent databases named `flowfield_bench_seed_20m` by default.

Available flags:

- `--driver=DRIVER`: `sqlite`, `mariadb`, or `pgsql` (default: `sqlite`)
- `--scale=SCALE`: workload profile run against the cached `20m` dataset: `small`, `medium`, or `20m` (default: `medium`)
- `--seed-dir=PATH`: persistent `20m` seed cache directory (default: `benchmarks/datasets`)
- `--seed-db=NAME`: persistent `20m` database name for MariaDB and PostgreSQL (default: `flowfield_bench_seed_20m`; `--database=NAME` aliases this flag)
- `--fresh-seed`: rebuild the cached `20m` dataset from scratch
- `--host`, `--port`, `--username`, `--password`: database connection overrides
- `--redis-host`, `--redis-port`, `--redis-db` (default: `15` to stay isolated from DB `0`), `--redis-password`, `--no-redis`: Redis cache options
- `--keep-db`: kept for compatibility; cached `20m` seed databases are always preserved
- `--help`: print usage and exit

When Redis is reachable, the runner verifies tagged single-field invalidation, root-tag flush isolation, batched writes, relationship writes, custom `MorphPivot` writes, and Artisan commands against the live Redis server, then clears DB `15` on exit.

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

## SQLite, MariaDB, PostgreSQL, and Redis (20M Rows, `medium` Workload)

Cross-database verification runs against **SQLite `3.54.1`**, **MariaDB `12.3.4-MariaDB-ubu2404`**, **PostgreSQL `18.6`**, and **Redis `7.4.12`** (`phpredis`) on the cached `20m` seed dataset (`20,046,720` rows, `cache hit`, `medium` workload, `4,992` logged SQL queries, and `73 passed, 0 failed` checks on all three engines). See [benchmarks/PERFORMANCE_REPORT-sqlite.md](../benchmarks/PERFORMANCE_REPORT-sqlite.md), [benchmarks/PERFORMANCE_REPORT-mariadb.md](../benchmarks/PERFORMANCE_REPORT-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-pgsql.md](../benchmarks/PERFORMANCE_REPORT-pgsql.md) for full tables and `EXPLAIN` output.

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

---

Previous: [Use Cases and Limitations](use-cases-and-limitations.md) · Back to [Docs Index](README.md)
