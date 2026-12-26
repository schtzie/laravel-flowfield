← Back to [README](../README.md) · [Docs Index](README.md)

# Benchmarks

Measure query counts, wall-clock latency, CPU time, peak memory, and cache behavior across real datasets with the repeatable harness under `benchmarks/`.

## Running the Harness

The harness supports **SQLite**, **MariaDB**, and **PostgreSQL** databases alongside **array**, **file**, and **Redis** (`phpredis`) cache stores. Run it with:

```bash
php benchmarks/run.php --driver=sqlite --scale=20m
php benchmarks/run.php --driver=mariadb --scale=medium
php benchmarks/run.php --driver=pgsql --scale=medium
```

Available flags include `--scale=small|medium|20m`, `--host`, `--port`, `--database`, `--username`, `--password`, `--keep-db`, `--redis-host`, `--redis-port`, `--redis-db` (defaults to DB `15` to stay isolated from DB `0`), `--redis-password`, `--no-redis`, and `--help`. When Redis is reachable, the runner verifies tagged single-field invalidation, root-tag flush isolation, batched writes, and Artisan commands against the live Redis server, then clears DB `15` on exit.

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

## SQLite, MariaDB, PostgreSQL, and Redis (2.27M Rows)

Cross-database verification runs against **SQLite `3.54.1`**, **MariaDB `12.3.4`**, **PostgreSQL `18.6`**, and **Redis `7.4.12`** (`phpredis 6.3.0`) on the `medium` dataset (`2,268,820` rows, `65 / 65` functional assertions passing on all three database engines). See [benchmarks/PERFORMANCE_REPORT-sqlite.md](../benchmarks/PERFORMANCE_REPORT-sqlite.md), [benchmarks/PERFORMANCE_REPORT-mariadb.md](../benchmarks/PERFORMANCE_REPORT-mariadb.md), and [benchmarks/PERFORMANCE_REPORT-pgsql.md](../benchmarks/PERFORMANCE_REPORT-pgsql.md) for full tables and `EXPLAIN` output.

| Scenario | SQLite `3.54.1` | MariaDB `12.3.4` | PostgreSQL `18.6` |
|---|---:|---:|---:|
| Total benchmark run (`65 / 65` assertions, peak RAM) | `53.09 s` (`40.50 MB`) | `69.08 s` (`40.50 MB`) | `205.40 s` (`42.50 MB`) |
| Warm L1 over Redis (`100 x 2` reads) | `6.74 ms` (`p50=0.053 ms`) | `7.96 ms` (`p50=0.061 ms`) | `6.61 ms` (`p50=0.052 ms`) |
| Warm L2 Redis tagged (`100 x 2` reads) | `83.11 ms` (`p50=0.812 ms`) | `85.06 ms` (`p50=0.819 ms`) | `76.96 ms` (`p50=0.753 ms`) |
| Warm L2 `file` untagged (`100 x 2` reads) | `198.66 ms` (`p50=1.871 ms`) | `194.76 ms` (`p50=1.840 ms`) | `191.08 ms` (`p50=1.781 ms`) |
| Cold all methods (`29` queries) | `28.12 ms` (`10.16 ms` SQL) | `229.00 ms` (`192.36 ms` SQL) | `71.89 ms` (`53.14 ms` SQL) |
| `withFlowFields()` N=100 (`102` queries) | `180.62 ms` (`33.30 ms` SQL) | `262.20 ms` (`123.17 ms` SQL) | `355.97 ms` (`215.76 ms` SQL) |
| Extended `calculateBatch()` (100 customers, BTM/HMT/HOT) | `28.41 ms` (`3` queries, `0` `pivot_`) | `42.97 ms` (`3` queries, `0` `pivot_`) | `178.63 ms` (`3` queries, `0` `pivot_`) |
| `orderByFlowField()` `sum` (`subquery` vs `join`) | `161.16 ms` vs `90.99 ms` | `686.26 ms` vs `409.51 ms` | `3,029.10 ms` vs `273.26 ms` |
| `orderByFlowField()` `doesnt_exist` (`subquery` vs `join`) | `44.14 ms` vs `76.76 ms` | `383.11 ms` vs `518.22 ms` | `3,203.92 ms` vs `205.49 ms` |
| `orderByFlowField()` `distinct_sum` (`subquery` vs `join`) | `80.27 ms` vs `147.50 ms` | `513.05 ms` vs `534.44 ms` | `3,511.11 ms` vs `3,107.09 ms` |
| `orderByFlowField()` `lookup` + `ofMany` (`latest`) | `11.15 ms` | `486.80 ms` | `278.21 ms` |
| Redis mass writes, unbatched (100 rows) | `785.73 ms` (`500` tag flushes) | `836.22 ms` (`500` tag flushes) | `953.05 ms` (`500` tag flushes) |
| Redis mass writes, `FlowFieldBatch::defer()` | `583.70 ms` (`3` tag flushes) | `581.42 ms` (`3` tag flushes) | `707.60 ms` (`3` tag flushes) |
| `flowfield:warm` (500 items, Redis vs `file`) | `1,798.94 ms` vs `7,240.22 ms` | `2,463.32 ms` vs `7,433.13 ms` | `2,534.49 ms` vs `7,124.14 ms` |
| `flowfield:flush` (500 items, Redis vs `file`) | `453.75 ms` vs `3,136.68 ms` | `381.21 ms` vs `3,089.01 ms` | `441.74 ms` vs `2,990.57 ms` |

Running strict-mode MariaDB and PostgreSQL checks also verified and guarded `FlowFieldCalculator::calculateMany()` against `BelongsToMany` pivot-column leakage in multi-aggregate `SELECT` queries, and confirmed on live Redis that single-field `flushFlowFields()` leaves sibling fields intact while `FlowFieldCache::flush()` preserves unrelated application keys. Note that single-run numbers reflect local container I/O variance at capture time.

---

Previous: [Use Cases and Limitations](use-cases-and-limitations.md) · Back to [Docs Index](README.md)
