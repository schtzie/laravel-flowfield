<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Manages cache reads, writes, tag resolution, connection-scoped key generation,
 * warming, and invalidation for FlowField values.
 */
class FlowFieldCache
{
    /** @var array<class-string<Model>, array{table: string, connection: string|null}> */
    protected static array $modelMetaCache = [];

    /** @var array<string, bool> */
    protected static array $usesTagsCache = [];

    /** @var array<class-string|string, bool> */
    protected static array $usesFlowFieldsCache = [];

    /** @var array<class-string|string, bool> */
    protected static array $usesInvalidatesFlowFieldsCache = [];

    /** @var array<string, mixed> */
    protected static array $l1Cache = [];

    /**
     * Tracks pending Laravel 10 withFlowFields() fallback registrations per event dispatcher
     * across all models so request resets clear pending fields without stacking listeners.
     *
     * @var WeakMap<object, array<class-string, array{fields: array<int, string>, onlyMissing: bool}|null>>|null
     */
    protected static ?WeakMap $retrievedFallbackState = null;

    private const CACHE_MISS = '__flowfield_miss__';

    /**
     * Check whether a model instance or class string is a concrete Eloquent Model using HasFlowFields.
     *
     * @param  Model|class-string  $model
     * @return bool
     */
    public static function usesFlowFields(Model|string $model): bool
    {
        $class = is_string($model) ? $model : $model::class;

        if (isset(static::$usesFlowFieldsCache[$class])) {
            return static::$usesFlowFieldsCache[$class];
        }

        if (is_string($model) && (! class_exists($model) || ! is_subclass_of($model, Model::class))) {
            return static::$usesFlowFieldsCache[$class] = false;
        }

        return static::$usesFlowFieldsCache[$class] = in_array(HasFlowFields::class, class_uses_recursive($model), true);
    }

    /**
     * Check whether a model instance or class string is a concrete Eloquent Model using InvalidatesFlowFields.
     *
     * @param  Model|string  $model
     * @return bool
     */
    public static function usesInvalidatesFlowFields(Model|string $model): bool
    {
        $class = is_string($model) ? $model : $model::class;

        if (isset(static::$usesInvalidatesFlowFieldsCache[$class])) {
            return static::$usesInvalidatesFlowFieldsCache[$class];
        }

        if (is_string($model) && (! class_exists($model) || ! is_subclass_of($model, Model::class))) {
            return static::$usesInvalidatesFlowFieldsCache[$class] = false;
        }

        return static::$usesInvalidatesFlowFieldsCache[$class] = in_array(InvalidatesFlowFields::class, class_uses_recursive($model), true);
    }

    /**
     * Clear memoized model metadata, trait checks, tag-support flags, and the L1 in-request cache
     * (useful for runtime config switches, multi-tenant switching, or tests).
     *
     * @return void
     */
    public static function resetMemoizedState(): void
    {
        static::$modelMetaCache = [];
        static::$usesTagsCache = [];
        static::$usesFlowFieldsCache = [];
        static::$usesInvalidatesFlowFieldsCache = [];
        static::$l1Cache = [];
        static::clearPendingRetrievedFallbacks();
    }

    /**
     * Clear only the in-request L1 cache while keeping immutable trait and model metadata warm.
     *
     * @return void
     */
    public static function flushL1(): void
    {
        static::$l1Cache = [];
    }

    /**
     * Record pending Laravel 10 retrieved-fallback fields for a dispatcher and model class.
     *
     * Returns true when a listener still needs to be registered on the dispatcher.
     *
     * @param  object  $dispatcher
     * @param  class-string<Model>  $modelClass
     * @param  array<int, string>  $fields
     * @param  bool  $onlyMissing
     * @return bool
     */
    public static function recordRetrievedFallback(
        object $dispatcher,
        string $modelClass,
        array $fields,
        bool $onlyMissing = false,
    ): bool {
        static::$retrievedFallbackState ??= new WeakMap;
        $state = static::$retrievedFallbackState[$dispatcher] ?? [];
        $alreadyRegistered = array_key_exists($modelClass, $state);
        $state[$modelClass] = [
            'fields' => $fields,
            'onlyMissing' => $onlyMissing,
        ];
        static::$retrievedFallbackState[$dispatcher] = $state;

        return ! $alreadyRegistered;
    }

    /**
     * Fetch pending Laravel 10 retrieved-fallback fields for a dispatcher and model class.
     *
     * @param  object  $dispatcher
     * @param  class-string<Model>  $modelClass
     * @return array{fields: array<int, string>, onlyMissing: bool}|null
     */
    public static function getPendingRetrievedFallback(object $dispatcher, string $modelClass): ?array
    {
        if (static::$retrievedFallbackState === null) {
            return null;
        }

        return static::$retrievedFallbackState[$dispatcher][$modelClass] ?? null;
    }

    /**
     * Clear pending Laravel 10 retrieved-fallback fields while keeping registration keys
     * so subsequent requests do not stack duplicate listeners.
     *
     * @return void
     */
    public static function clearPendingRetrievedFallbacks(): void
    {
        if (static::$retrievedFallbackState === null) {
            return;
        }

        foreach (static::$retrievedFallbackState as $dispatcher => $state) {
            foreach (array_keys($state) as $modelClass) {
                $state[$modelClass] = null;
            }
            static::$retrievedFallbackState[$dispatcher] = $state;
        }
    }

    /**
     * Read a cached FlowField value for a model without triggering recalculation.
     *
     * Checks the L1 in-request cache before the configured cache store.
     * When flowfield.fail_open is enabled, cache errors are logged and null is returned.
     *
     * @param  Model  $model
     * @param  string  $field
     * @return mixed
     */
    public static function get(Model $model, string $field): mixed
    {
        $key = static::buildKey($model, $field);

        try {
            $value = static::readFromCache($model, $key);

            return $value === self::CACHE_MISS ? null : $value;
        } catch (Throwable $e) {
            return static::handleCacheFailure('get', $e, $key, null);
        }
    }

    /**
     * Resolve an effective cache TTL (falling back to config), rejecting negative or non-integer values.
     *
     * @param  ?int  $ttl
     * @return ?int
     */
    public static function resolveTtl(?int $ttl = null): ?int
    {
        $resolved = $ttl ?? config('flowfield.cache.ttl');

        if ($resolved === null) {
            return null;
        }

        if (! is_int($resolved) || $resolved < 0) {
            throw new InvalidArgumentException(
                'Invalid FlowField cache TTL. Expected a non-negative integer or null.'
            );
        }

        return $resolved;
    }

    /**
     * Store a FlowField value in cache and L1, skipping writes when the resolved TTL is 0.
     *
     * @param  Model  $model
     * @param  string  $field
     * @param  mixed  $value
     * @param  ?int  $ttl
     * @return void
     */
    public static function put(Model $model, string $field, mixed $value, ?int $ttl = null): void
    {
        $resolvedTtl = static::resolveTtl($ttl);

        if ($resolvedTtl === 0) {
            return;
        }

        $key = static::buildKey($model, $field);

        try {
            $store = static::taggedStore($model);

            if ($resolvedTtl === null) {
                $store->forever($key, $value);
            } else {
                $store->put($key, $value, $resolvedTtl);
            }

            static::setL1($key, $value);
        } catch (Throwable $e) {
            unset(static::$l1Cache[$key]);
            static::handleCacheFailure('put', $e, $key);
        }
    }

    /**
     * Return a cached FlowField value or compute and store it on miss; bypasses cache when TTL is 0.
     *
     * Uses a sentinel value so cached null, false, and 0 results count as cache hits.
     * When flowfield.fail_open is enabled, cache read errors log a warning and fall back to live SQL.
     *
     * @param  Model  $model
     * @param  string  $field
     * @param  FlowFieldDefinition  $definition
     * @return mixed
     */
    public static function remember(Model $model, string $field, FlowFieldDefinition $definition): mixed
    {
        if (static::resolveTtl($definition->ttl) === 0) {
            return FlowFieldCalculator::calculate($model, $definition);
        }

        $key = static::buildKey($model, $field);

        try {
            $value = static::readFromCache($model, $key);
        } catch (Throwable $e) {
            static::handleCacheFailure('remember', $e, $key);

            return FlowFieldCalculator::calculate($model, $definition);
        }

        if ($value !== self::CACHE_MISS) {
            return $value;
        }

        $value = FlowFieldCalculator::calculate($model, $definition);

        static::put($model, $field, $value, $definition->ttl);

        return $value;
    }

    /**
     * Check L1 and the backing store for $key, returning CACHE_MISS on miss and populating L1 on hit.
     *
     * @param  Model  $model
     * @param  string  $key
     * @return mixed
     */
    protected static function readFromCache(Model $model, string $key): mixed
    {
        if ((bool) config('flowfield.l1_cache', true) && array_key_exists($key, static::$l1Cache)) {
            return static::$l1Cache[$key];
        }

        $value = static::taggedStore($model)->get($key, self::CACHE_MISS);

        if ($value !== self::CACHE_MISS) {
            static::setL1($key, $value);
        }

        return $value;
    }

    /**
     * Invalidate one FlowField key (respecting tags when enabled) or all fields when $field is null.
     *
     * When flowfield.fail_open is enabled, cache driver errors are logged and suppressed.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $field
     * @param  ?string  $connection
     * @return void
     */
    public static function invalidate(string $modelClass, int|string $id, ?string $field = null, ?string $connection = null): void
    {
        if ($field !== null) {
            if (! static::usesFlowFields($modelClass)) {
                return;
            }

            $key = static::buildKeyFromParts($modelClass, $id, $field, $connection);
            unset(static::$l1Cache[$key]);

            try {
                if (static::usesTags()) {
                    static::taggedStoreFor($modelClass, $id, $connection)->forget($key);

                    return;
                }

                static::store()->forget($key);
            } catch (Throwable $e) {
                static::handleCacheFailure('invalidate', $e, $key);
            }

            return;
        }

        static::invalidateAll($modelClass, $id, $connection);
    }

    /**
     * Invalidate every cached FlowField belonging to the given model class and record ID.
     *
     * When flowfield.fail_open is enabled, cache driver errors are logged and suppressed.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @return void
     */
    public static function invalidateAll(string $modelClass, int|string $id, ?string $connection = null): void
    {
        if (! static::usesFlowFields($modelClass)) {
            return;
        }

        $tag = static::buildTag($modelClass, $id, $connection);
        static::forgetL1Prefix($tag.':');

        if (static::usesTags()) {
            try {
                /** @var TaggedCache $tagged */
                $tagged = static::store()->tags([$tag]);
                $tagged->flush();
            } catch (Throwable $e) {
                static::handleCacheFailure('invalidateAll', $e, $tag);
            }

            return;
        }

        /** @var array<string, FlowFieldDefinition> $definitions */
        $definitions = (new $modelClass)->getFlowFieldDefinitions();

        foreach ($definitions as $definition) {
            $key = static::buildKeyFromParts($modelClass, $id, $definition->getCacheKeyName(), $connection);

            try {
                static::store()->forget($key);
            } catch (Throwable $e) {
                static::handleCacheFailure('invalidateAll', $e, $key);
            }
        }
    }

    /**
     * Invalidate every cached FlowField for multiple deduplicated record IDs of a model class.
     *
     * Intended for manual invalidation after mass updates, deletes, or raw SQL operations.
     *
     * @param  class-string<Model>  $modelClass
     * @param  iterable<int|string>  $ids
     * @param  ?string  $connection
     * @return void
     */
    public static function invalidateMany(string $modelClass, iterable $ids, ?string $connection = null): void
    {
        if (! static::usesFlowFields($modelClass)) {
            return;
        }

        $seen = [];

        foreach ($ids as $id) {
            if ($id === null) {
                continue;
            }

            $dedupeKey = (string) $id;

            if (isset($seen[$dedupeKey])) {
                continue;
            }

            $seen[$dedupeKey] = true;
            static::invalidateAll($modelClass, $id, $connection);
        }
    }

    /**
     * Compute and cache all (or specified) cacheable FlowFields for a model, skipping ttl: 0 fields.
     *
     * @param  Model  $model
     * @param  ?array<int, string>  $fields
     * @return void
     */
    public static function warm(Model $model, ?array $fields = null): void
    {
        if (! static::usesFlowFields($model)) {
            return;
        }

        static::requireModelKey($model);

        /** @var array<string, FlowFieldDefinition> $rawDefinitions */
        $rawDefinitions = $model->getFlowFieldDefinitions();
        $definitions = static::filterCacheableDefinitions($rawDefinitions, $fields);

        if (empty($definitions)) {
            return;
        }

        $values = FlowFieldCalculator::calculateMany($model, $definitions);

        foreach ($definitions as $name => $definition) {
            static::put($model, $definition->getCacheKeyName(), $values[$name], $definition->ttl);
        }
    }

    /**
     * Check L1 and the backing store for multiple keys using PSR-16 getMultiple(),
     * scoping tagged reads per model entity and never storing CACHE_MISS in L1/L2.
     *
     * @param  array<string, Model>  $keyModels
     * @param  bool  $readFailed
     * @return array<string, mixed>
     */
    protected static function readManyFromCache(array $keyModels, bool &$readFailed = false): array
    {
        $results = [];
        $remaining = [];
        $useL1 = (bool) config('flowfield.l1_cache', true);

        foreach ($keyModels as $key => $model) {
            if ($useL1 && array_key_exists($key, static::$l1Cache)) {
                $results[$key] = static::$l1Cache[$key];

                continue;
            }

            $remaining[$key] = $model;
        }

        if (empty($remaining)) {
            return $results;
        }

        $storeGroups = [];

        if (static::usesTags()) {
            foreach ($remaining as $key => $model) {
                $tag = static::buildTag(
                    $model::class,
                    static::requireModelKey($model),
                    $model->getConnectionName() ?? static::defaultConnectionName(),
                    $model->getTable(),
                );
                $storeGroups[$tag]['model'] = $model;
                $storeGroups[$tag]['keys'][] = $key;
            }
        } else {
            $firstModel = reset($remaining);
            $storeGroups['__untagged__'] = [
                'model' => $firstModel,
                'keys' => array_keys($remaining),
            ];
        }

        foreach ($storeGroups as $group) {
            /** @var array<int, string> $keys */
            $keys = $group['keys'];

            if ($readFailed) {
                foreach ($keys as $key) {
                    $results[$key] = self::CACHE_MISS;
                }

                continue;
            }

            try {
                $targetStore = static::usesTags()
                    ? static::taggedStore($group['model'])
                    : static::store();

                $fetched = $targetStore->getMultiple($keys, self::CACHE_MISS);

                $seen = [];

                foreach ($fetched as $fetchedKey => $value) {
                    if (! is_string($fetchedKey)) {
                        continue;
                    }

                    $seen[$fetchedKey] = true;
                    $results[$fetchedKey] = $value;

                    if ($value !== self::CACHE_MISS) {
                        static::setL1($fetchedKey, $value);
                    }
                }

                foreach ($keys as $key) {
                    if (! isset($seen[$key])) {
                        $results[$key] = self::CACHE_MISS;
                    }
                }
            } catch (Throwable $e) {
                static::handleCacheFailure('readMany', $e, 'batch');
                $readFailed = true;

                foreach ($keys as $key) {
                    $results[$key] = self::CACHE_MISS;
                }
            }
        }

        return $results;
    }

    /**
     * Compute and cache FlowFields for a collection of same-class models in batched GROUP BY queries.
     *
     * When $onlyMissing is true, L1 and L2 are checked first via readManyFromCache() so already-warm
     * fields (including 0 and false) skip SQL recalculation and cache writes.
     *
     * @param  iterable<int, Model>  $models
     * @param  ?array<int, string>  $fields
     * @param  bool  $onlyMissing
     * @return void
     */
    public static function warmBatch(iterable $models, ?array $fields = null, bool $onlyMissing = false): void
    {
        $list = [];

        foreach ($models as $model) {
            if ($model instanceof Model) {
                $list[] = $model;
            }
        }

        if (empty($list) || ! static::usesFlowFields($list[0])) {
            return;
        }

        /** @var array<string, FlowFieldDefinition> $rawDefinitions */
        $rawDefinitions = $list[0]->getFlowFieldDefinitions();
        $definitions = static::filterCacheableDefinitions($rawDefinitions, $fields);

        if (empty($definitions)) {
            return;
        }

        if (! $onlyMissing) {
            $batchValues = FlowFieldCalculator::calculateBatch($list, $definitions);

            foreach ($list as $model) {
                $pk = $model->getKey();
                if (! is_int($pk) && ! is_string($pk)) {
                    continue;
                }
                $modelKey = (string) $pk;
                $values = $batchValues[$modelKey] ?? [];

                foreach ($definitions as $name => $definition) {
                    if (array_key_exists($name, $values)) {
                        static::put($model, $definition->getCacheKeyName(), $values[$name], $definition->ttl);
                    }
                }
            }

            return;
        }

        $keyModels = [];
        $modelFieldKeys = [];

        foreach ($list as $idx => $model) {
            $pk = $model->getKey();
            if (! is_int($pk) && ! is_string($pk)) {
                continue;
            }

            foreach ($definitions as $name => $definition) {
                $key = static::buildKey($model, $definition->getCacheKeyName());
                $keyModels[$key] = $model;
                $modelFieldKeys[$idx][$name] = $key;
            }
        }

        if (empty($keyModels)) {
            return;
        }

        $readFailed = false;
        $cachedValues = static::readManyFromCache($keyModels, $readFailed);

        $signatureGroups = [];

        foreach ($modelFieldKeys as $idx => $fieldKeys) {
            $missingNames = [];

            foreach ($fieldKeys as $name => $key) {
                if (($cachedValues[$key] ?? self::CACHE_MISS) === self::CACHE_MISS) {
                    $missingNames[] = $name;
                }
            }

            if (empty($missingNames)) {
                continue;
            }

            $signature = implode("\0", $missingNames);
            $signatureGroups[$signature]['names'] = $missingNames;
            $signatureGroups[$signature]['models'][] = $list[$idx];
        }

        if (empty($signatureGroups)) {
            return;
        }

        foreach ($signatureGroups as $group) {
            $groupModels = $group['models'];
            $groupDefinitions = [];

            foreach ($group['names'] as $name) {
                $groupDefinitions[$name] = $definitions[$name];
            }

            $batchValues = FlowFieldCalculator::calculateBatch($groupModels, $groupDefinitions);

            // Avoid N x F failing writes/warnings when the backing store already failed readManyFromCache().
            if ($readFailed) {
                continue;
            }

            foreach ($groupModels as $model) {
                $pk = $model->getKey();
                if (! is_int($pk) && ! is_string($pk)) {
                    continue;
                }

                $values = $batchValues[(string) $pk] ?? [];

                foreach ($groupDefinitions as $name => $definition) {
                    if (array_key_exists($name, $values)) {
                        static::put($model, $definition->getCacheKeyName(), $values[$name], $definition->ttl);
                    }
                }
            }
        }
    }

    /**
     * Filter definitions to the requested names and drop no-cache (ttl: 0) entries.
     *
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @param  ?array<int, string>  $fields
     * @return array<string, FlowFieldDefinition>
     */
    protected static function filterCacheableDefinitions(array $definitions, ?array $fields): array
    {
        $filtered = [];

        foreach ($definitions as $name => $definition) {
            if ($fields !== null && ! in_array($name, $fields, true)) {
                continue;
            }

            if (static::resolveTtl($definition->ttl) === 0) {
                continue;
            }

            $filtered[$name] = $definition;
        }

        return $filtered;
    }

    /**
     * Flush all FlowField entries via the root tag on tag-capable stores;
     * throws LogicException on untagged stores to avoid wiping unrelated app cache.
     *
     * @return void
     */
    public static function flush(): void
    {
        if (! static::usesTags()) {
            throw new LogicException(
                'FlowFieldCache::flush() requires a tag-capable cache store with tag_based enabled. '
                .'Use flowfield:flush to invalidate model records individually on untagged stores.'
            );
        }

        $tag = static::encodeSegment(static::cachePrefix()).':all';
        static::$l1Cache = [];

        try {
            /** @var TaggedCache $tagged */
            $tagged = static::store()->tags([$tag]);
            $tagged->flush();
        } catch (Throwable $e) {
            static::handleCacheFailure('flush', $e, $tag);
        }
    }

    /**
     * Build the cache key for a persisted model instance using its connection and table.
     *
     * @param  Model  $model
     * @param  string  $field
     * @return string
     */
    public static function buildKey(Model $model, string $field): string
    {
        return static::buildKeyFromParts(
            $model::class,
            static::requireModelKey($model),
            $field,
            $model->getConnectionName() ?? static::defaultConnectionName(),
            $model->getTable(),
        );
    }

    /**
     * Build a cache key from explicit parts as {prefix}:{connection}:{table}:{id}:{field}.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  string  $field
     * @param  ?string  $connection
     * @param  ?string  $table
     * @return string
     */
    public static function buildKeyFromParts(
        string $modelClass,
        int|string $id,
        string $field,
        ?string $connection = null,
        ?string $table = null,
    ): string {
        return static::buildTag($modelClass, $id, $connection, $table).':'.static::encodeSegment($field);
    }

    /**
     * Build the per-entity cache tag as {prefix}:{connection}:{table}:{id}.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?string  $table
     * @return string
     */
    public static function buildTag(
        string $modelClass,
        int|string $id,
        ?string $connection = null,
        ?string $table = null,
    ): string {
        if ($connection === null || $table === null) {
            $meta = static::resolveModelMeta($modelClass);
            $connection ??= $meta['connection'];
            $table ??= $meta['table'];
        }

        $prefix = static::encodeSegment(static::cachePrefix());
        $conn = static::encodeSegment($connection ?? static::defaultConnectionName());
        $tbl = static::encodeSegment($table);
        $encodedId = static::encodeSegment($id);

        return "{$prefix}:{$conn}:{$tbl}:{$encodedId}";
    }

    /**
     * Percent-encode '%' and ':' so segment values cannot create ambiguous key boundaries.
     *
     * @param  int|string  $segment
     * @return string
     */
    protected static function encodeSegment(int|string $segment): string
    {
        $value = (string) $segment;

        if (strpbrk($value, '%:') === false) {
            return $value;
        }

        return str_replace(['%', ':'], ['%25', '%3A'], $value);
    }

    /**
     * Return the model primary key or throw if the model has not been persisted.
     *
     * @param  Model  $model
     * @return int|string
     */
    protected static function requireModelKey(Model $model): int|string
    {
        $key = $model->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new InvalidArgumentException(
                'FlowField cache requires a persisted model with a non-null int|string primary key for '.$model::class.'.'
            );
        }

        return $key;
    }

    /**
     * Memoize and return the default table and connection names for a model class.
     *
     * @param  class-string<Model>  $modelClass
     * @return array{table: string, connection: string|null}
     */
    protected static function resolveModelMeta(string $modelClass): array
    {
        if (! isset(static::$modelMetaCache[$modelClass])) {
            $instance = new $modelClass;
            static::$modelMetaCache[$modelClass] = [
                'table' => $instance->getTable(),
                'connection' => $instance->getConnectionName(),
            ];
        }

        return static::$modelMetaCache[$modelClass];
    }

    /**
     * Return a cache repository scoped to the root and entity tags when tagging is active.
     *
     * @param  Model  $model
     * @return Repository
     */
    protected static function taggedStore(Model $model): Repository
    {
        if (static::usesTags()) {
            return static::taggedStoreFor(
                $model::class,
                static::requireModelKey($model),
                $model->getConnectionName() ?? static::defaultConnectionName(),
                $model->getTable(),
            );
        }

        return static::store();
    }

    /**
     * Return a tagged cache repository scoped to the root tag and entity tag.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?string  $table
     * @return Repository
     */
    protected static function taggedStoreFor(string $modelClass, int|string $id, ?string $connection = null, ?string $table = null): Repository
    {
        $rootTag = static::encodeSegment(static::cachePrefix()).':all';
        $tag = static::buildTag($modelClass, $id, $connection, $table);

        /** @var Repository $tagged */
        $tagged = static::store()->tags([$rootTag, $tag]);

        return $tagged;
    }

    /**
     * Return the configured untagged cache repository.
     *
     * @return Repository
     */
    protected static function store(): Repository
    {
        return Cache::store(static::configuredStoreName());
    }

    /**
     * Return the configured cache prefix as a string.
     *
     * @return string
     */
    protected static function cachePrefix(): string
    {
        $prefix = config('flowfield.cache.prefix', 'flowfield');

        return is_string($prefix) ? $prefix : 'flowfield';
    }

    /**
     * Return the configured database.default connection name as a string.
     *
     * @return string
     */
    protected static function defaultConnectionName(): string
    {
        $default = config('database.default', 'default');

        return is_string($default) ? $default : 'default';
    }

    /**
     * Return the configured cache store name or null for Laravel's default store.
     *
     * @return string|UnitEnum|null
     */
    protected static function configuredStoreName(): string|UnitEnum|null
    {
        $storeName = config('flowfield.cache.store');

        return is_string($storeName) || $storeName instanceof UnitEnum ? $storeName : null;
    }

    /**
     * Check whether tag-based caching is enabled and supported by the configured store.
     *
     * Results are memoized per store name and flag state; driver resolution failures fall back to false.
     *
     * @return bool
     */
    protected static function usesTags(): bool
    {
        $storeName = static::configuredStoreName();
        $storeKey = $storeName instanceof UnitEnum ? $storeName->name : ($storeName ?? '__default__');
        $tagBased = (bool) config('flowfield.tag_based', true);
        $cacheKey = $storeKey.':'.($tagBased ? '1' : '0');

        if (isset(static::$usesTagsCache[$cacheKey])) {
            return static::$usesTagsCache[$cacheKey];
        }

        if (! $tagBased) {
            return static::$usesTagsCache[$cacheKey] = false;
        }

        try {
            $store = Cache::store($storeName);
            $driver = $store->getStore();

            return static::$usesTagsCache[$cacheKey] = method_exists($store, 'supportsTags')
                ? ($store->supportsTags() && $driver instanceof TaggableStore)
                : $driver instanceof TaggableStore;
        } catch (\Exception) {
            return static::$usesTagsCache[$cacheKey] = false;
        }
    }

    /**
     * Handle a cache driver failure by rethrowing when fail_open is false,
     * or logging a warning and returning the fallback value when fail_open is true.
     *
     * @param  string  $operation
     * @param  Throwable  $exception
     * @param  string  $key
     * @param  mixed  $fallback
     * @return mixed
     */
    protected static function handleCacheFailure(string $operation, Throwable $exception, string $key, mixed $fallback = null): mixed
    {
        if (! config('flowfield.fail_open', false)) {
            throw $exception;
        }

        Log::warning("FlowField cache {$operation} failed; falling back (fail_open enabled).", [
            'key' => $key,
            'store' => config('flowfield.cache.store'),
            'exception' => $exception->getMessage(),
        ]);

        return $fallback;
    }

    /**
     * Store a value in the bounded L1 cache, evicting the oldest entry in O(1) when full.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return void
     */
    protected static function setL1(string $key, mixed $value): void
    {
        if (! (bool) config('flowfield.l1_cache', true)) {
            return;
        }

        $rawMax = config('flowfield.l1_max_entries', 500);
        $maxEntries = max(1, is_numeric($rawMax) ? (int) $rawMax : 500);

        if (! array_key_exists($key, static::$l1Cache) && count(static::$l1Cache) >= $maxEntries) {
            $oldestKey = array_key_first(static::$l1Cache);

            if ($oldestKey !== null) {
                unset(static::$l1Cache[$oldestKey]);
            }
        }

        static::$l1Cache[$key] = $value;
    }

    /**
     * Remove all L1 cache entries sharing the given entity tag prefix.
     *
     * @param  string  $prefix
     * @return void
     */
    protected static function forgetL1Prefix(string $prefix): void
    {
        foreach (array_keys(static::$l1Cache) as $cachedKey) {
            if (str_starts_with($cachedKey, $prefix)) {
                unset(static::$l1Cache[$cachedKey]);
            }
        }
    }
}
