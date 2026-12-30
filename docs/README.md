← Back to [README](../README.md) · [Docs Index](README.md)

# Documentation

Complete usage guides, reference tables, and benchmark results for Laravel FlowField. Start with [Getting Started](getting-started.md) if you are adding FlowFields to a model for the first time.

## Reading Order

1. **Getting Started**: install the package, declare attributes, wire invalidation, and run manual or Artisan operations.
2. **Core Features**: reference every `#[FlowField]` parameter, aggregate method, `ofMany` selector, and `where` operator.
3. **Queries and API Resources**: batch-load fields on lists, sort queries, and serialize metrics inside `JsonResource`.
4. **Relationships and Invalidation**: inspect relationship support, polymorphic rules, multi-hop propagation, and pivot handling.
5. **Production and Tuning**: configure cache stores, tune performance settings, run under Octane, review limitations, and inspect benchmarks.

## Guides

| Guide | Covers |
|---|---|
| [Getting Started](getting-started.md) | Installation, Quick Start, `calcFlowFields()`, `flushFlowFields()`, `getFlowFieldDefinitions()`, `FlowFieldCache`, and Artisan commands (`flowfield:list`, `flowfield:warm` with `--missing` / `--chunk`, `flowfield:flush`) |
| [Attributes and Filtering](attributes-and-filtering.md) | `#[FlowField]` attribute reference, aggregate methods, `lookup`, `ofMany`, `where` operators (including `ilike` omission rationale and date ranges), `distinct`, `ttl: 0`, and `getFlowFieldValues()` |
| [Queries and API Resources](queries-and-api-resources.md) | `withFlowFields()`, `withFlowFieldsIfMissing()`, `orderByFlowField()`, `JsonResource` examples (single model, `withFlowFields()`, `collection()` override, `ResourceCollection` unwrapping), allowlisted metrics, and serialization notes |
| [Relationships and Invalidation](relationships-and-invalidation.md) | Polymorphic relations, `morphFlowFieldTargets`, 11-relationship support matrix, `chaperone()`, dot-notation limitations, `InvalidatesFlowFields`, `FlowFieldBatch`, and pivot invalidation |
| [Configuration and Octane](configuration-and-octane.md) | `config/flowfield.php`, `cache.epoch_ttl`, `model_paths`, `cache.batch_size` tuning guide, recommended performance settings and `.env` baseline, cache key format, Laravel Octane (FrankenPHP, Swoole non-coroutine and coroutine, RoadRunner), and Queue Workers / Horizon |
| [Use Cases and Limitations](use-cases-and-limitations.md) | ERP, inventory, SaaS, and polymorphic content examples, plus known package limitations |
| [Benchmarks](benchmarks.md) | Benchmark CLI flags (`--concurrency`, `--no-redis`, opt-in DynamoDB/MongoDB), SQLite 20M-row query-reduction report, `v1.2.0` (`concurrency = 1`) multi-DB comparisons, and `v1.3.0` chunking and concurrency results |

---

Next: [Getting Started](getting-started.md)
