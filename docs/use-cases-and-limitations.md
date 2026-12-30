← Back to [README](../README.md) · [Docs Index](README.md)

# Use Cases and Limitations

Real-world model examples for ERP, inventory, SaaS, and content platforms, followed by known constraints.

## Real-World Use Cases

### ERP: Customer Ledger

Track customer balance, positive invoiced totals, active non-voided entry counts, latest transaction type, and a no-cache live balance on one model:

```php
class Customer extends Model
{
    use HasFlowFields;

    public function ledgerEntries() { return $this->hasMany(LedgerEntry::class); }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount')]
    protected function balance(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount',
        where: ['amount' => ['>', 0]])]
    protected function totalInvoiced(): Attribute { ... }

    #[FlowField(method: 'count', relation: 'ledgerEntries', where: ['voided_at' => null])]
    protected function activeEntryCount(): Attribute { ... }

    #[FlowField(method: 'lookup', relation: 'ledgerEntries', column: 'type', ofMany: 'latest')]
    protected function lastTransactionType(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'ledgerEntries', column: 'amount', ttl: 0)]
    protected function liveBalance(): Attribute { ... }
}
```

### Inventory: Item Ledger Entry

Derive on-hand stock quantity, total received purchases, distinct movement types, and mid-size batch counts directly from stock movements:

```php
class Item extends Model
{
    use HasFlowFields;

    public function stockMovements() { return $this->hasMany(StockMovement::class); }

    #[FlowField(method: 'sum', relation: 'stockMovements', column: 'quantity')]
    protected function inventoryQuantity(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'stockMovements', column: 'quantity',
        where: ['movement_type' => 'purchase'])]
    protected function totalReceived(): Attribute { ... }

    #[FlowField(method: 'count', relation: 'stockMovements', column: 'movement_type', distinct: true)]
    protected function distinctMovementTypeCount(): Attribute { ... }

    #[FlowField(method: 'count', relation: 'stockMovements',
        where: ['quantity' => ['between', 1, 100]])]
    protected function smallBatchMovementCount(): Attribute { ... }
}
```

### SaaS: Tenant Metrics

Expose user counts, paid revenue, overdue invoice flags, and latest invoice status across multiple child relations on a tenant model:

```php
class Tenant extends Model
{
    use HasFlowFields;

    public function users()    { return $this->hasMany(User::class); }
    public function invoices() { return $this->hasMany(Invoice::class); }

    #[FlowField(method: 'count', relation: 'users')]
    protected function userCount(): Attribute { ... }

    #[FlowField(method: 'sum', relation: 'invoices', column: 'amount',
        where: ['status' => 'paid'])]
    protected function totalRevenue(): Attribute { ... }

    #[FlowField(method: 'exists', relation: 'invoices', where: ['status' => 'overdue'])]
    protected function hasOverdueInvoices(): Attribute { ... }

    #[FlowField(method: 'lookup', relation: 'invoices', column: 'status', ofMany: 'latest')]
    protected function latestInvoiceStatus(): Attribute { ... }
}
```

### Content Platform: Polymorphic Comments

Keep comment counts and average ratings isolated per parent type (`Post` vs `Video`) and invalidate both parents automatically when a comment is reassigned:

```php
class Post extends Model
{
    use HasFlowFields;

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute { ... }

    #[FlowField(method: 'avg', relation: 'comments', column: 'rating')]
    protected function averageRating(): Attribute { ... }
}

class Video extends Model
{
    use HasFlowFields;

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    #[FlowField(method: 'count', relation: 'comments')]
    protected function commentCount(): Attribute { ... }
}

class Comment extends Model
{
    use InvalidatesFlowFields;

    protected array $morphFlowFieldTargets = ['commentable'];

    public function commentable()
    {
        return $this->morphTo();
    }
}

$post->comment_count;  // 12
$video->comment_count; // 3 (isolated per morph type)

$comment->update(['commentable_type' => Video::class, 'commentable_id' => $video->id]);
// Invalidates both Post and Video after commit
```

## Limitations

- **Eventual consistency**: there is a brief window between a database commit and cache invalidation.
- **Fail-open cache fallback is opt-in**: by default (`fail_open: false`), cache driver exceptions propagate. Enable `fail_open: true` with a finite `cache.ttl` to fall back to live SQL queries during cache outages while bounding staleness after recovery.
- **Mass queries, `*Quietly()`, and standard pivots bypass Eloquent events**: `Model::insert()`, `where()->update()`, `where()->delete()`, `where()->increment()`, `where()->decrement()`, `upsert()`, `*Quietly()`, raw SQL, and standard pivot methods without `->using(...)` (`attach()`, `detach()`, `sync()`, `toggle()`, `updateExistingPivot()`) do not trigger `InvalidatesFlowFields` automatically. Call `FlowFieldCache::invalidateMany()`, wrap writes in `FlowFieldBatch::defer()` with `FlowFieldBatch::record()`, attach a custom `Pivot` / `MorphPivot` via `->using(...)`, configure a finite `cache.ttl`, or run `flowfield:flush` / `flowfield:warm`. See [Pivot Invalidation](relationships-and-invalidation.md#pivot-invalidation) for an example.
- **Self-hosted `BelongsTo` / `MorphTo` FlowFields on child models**: changing a child model's own FK or morph-type columns (`associate()`, `dissociate()`, or direct attribute updates followed by `save()`/`update()`) automatically invalidates affected local `BelongsTo` / `MorphTo` FlowFields on the child after commit. However, updates made directly on the parent/target record (for example, renaming `$customer->name`) do not reverse-invalidate child FlowFields, nor do non-event mass queries; call `$child->flushFlowFields('field')` or set `ttl: 0` when parent edits must reflect immediately on child models.
- **In-memory cache recommended**: Redis or Memcached are suited for FlowField reads; the built-in L1 in-request cache (`l1_cache: true`) reduces repeated lookups inside one request, but file or database stores still add I/O overhead on cold reads.
- **Bounded multi-hop invalidation**: multi-hop propagation follows parent models that also use `InvalidatesFlowFields` up to `max_invalidation_depth` (default `5`), loading pointer columns (including soft-deleted intermediate records via `SoftDeletingScope` removal without re-warming deleted models).
- **Cached `null` values miss in L2**: `FlowFieldCache::put()` stores raw `null` without a wrapper sentinel, and Laravel's `Repository::get()` treats `null` as a cache miss. `null` results (for example, empty `avg`/`min`/`max`/`lookup`) hit L1 within the same request when `l1_cache` is enabled, but re-query SQL on L2 reads across requests (`0` and `false` remain cached in both L1 and L2).
- **Old-epoch keys persist until TTL expiry or eviction**: epoch-based invalidation (`invalidateAll()`, `invalidateMany()`, and `FlowFieldCache::flush()`) rotates epoch tokens in O(1) instead of scanning and deleting old keys. Pair frequent invalidations with a finite `cache.ttl` (and optional `cache.epoch_ttl`, clamped to 5 years, with `epoch_ttl >= max(value ttl)`) when memory growth matters.
- **Memcached and DatabaseStore key-length limits**: encoded keys (`{prefix}:{rootEpoch}:{connection}:{table}:{id}:{entityEpoch}:{field}`) percent-encode `%`, `:`, PSR-16 reserved characters (`{}()/\@`), and ASCII control/space bytes. Keep `cache.prefix`, table names, and `cacheKey` overrides short so keys stay under Memcached's `250`-byte limit and `DatabaseStore`'s default `255`-byte `cache.key` column limit (`flowfield:list` warns when estimated encoded length exceeds `220` bytes).
- **Pre-SQL epoch snapshotting and `REPEATABLE READ` transactions**: `warm()`, `warmBatch()`, `remember()`, and `rememberMany()` snapshot or atomically initialize epochs before SQL to avoid non-blocking race poisoning. However, inside a long-lived `REPEATABLE READ` transaction started before a concurrent writer committed and invalidated, the transaction's SQL reads the pre-commit snapshot while cache reads see the post-commit epoch. Avoid warming shared caches from long-lived `REPEATABLE READ` transactions, or flush affected records after commit.
- **DynamoDB driver quirks**: `Illuminate\Cache\DynamoDbStore::many()` uses `'ConsistentRead' => false`, does not chunk past `100` items (FlowField caps `getMultipleChunked()` at `min(batch_size, 100)` for `BatchGetItem` and `putManyChunked()` at `min(batch_size, 25)` for `BatchWriteItem`), and neither `many()` nor `putMany()` exposes or retries `UnprocessedKeys` / `UnprocessedItems` (`warmBatch(onlyMissing: true)` re-checks missing root epochs via single-key `get()`, while a dropped per-entity epoch may recompute that single model). Lazy atomic `add()` epoch initialization uses a 5-year cap (`157,680,000` seconds) to avoid `DynamoDbStore::forever()` double-offset bugs, and you should still pair DynamoDB with a finite `cache.ttl` (and optional `cache.epoch_ttl`).
- **MongoDB driver setup**: `mongodb/laravel-mongodb` requires `ext-mongodb` and a TTL index created via `createTTLIndex()` on the cache collection so expired and old-epoch documents are cleaned up automatically.
- **No cross-database relations**: FlowFields rely on standard Eloquent relationships on a single connection.
- **No dot-notation nested relations**: `relation` must name a single Eloquent relationship method (use `hasManyThrough` / `hasOneThrough` for 2 hops). See [Why Dot-Notation Relationships Are Not Supported](relationships-and-invalidation.md#why-dot-notation-relationships-are-not-supported).
- **`lookup` ordering index requirement**: `orderByFlowField()` on `lookup` / `ofMany` fields runs a correlated `ORDER BY ... LIMIT 1` subquery per parent row; add a composite index covering `(foreign_key, order_column, primary_key)` on large tables.
- **Long-running workers (Octane, Queue, Horizon)**: `ResetFlowFieldState` auto-registers on Octane lifecycle events (when `laravel/octane` is installed) and Laravel Queue lifecycle events (`Looping`, `JobProcessing`, `JobProcessed`, `JobFailed`, `JobExceptionOccurred`) to clear L1 values, L1 epochs, and pending Laravel 10 `retrieved` fallbacks per operation or job, while preserving outer `FlowFieldBatch` buffers on the `sync` queue driver or inside active `FlowFieldBatch::defer()` scopes. On Swoole coroutine mode, set `FLOWFIELD_L1_CACHE=false` and avoid `FlowFieldBatch::defer()` across coroutine yields; on multi-tenant apps switching default connections at runtime, call `FlowFieldCache::resetMemoizedState()`.

---

Previous: [Configuration and Octane](configuration-and-octane.md) · Next: [Benchmarks](benchmarks.md)
