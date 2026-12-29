<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Schtzie\FlowField\Concerns\HasFlowFields;
use Schtzie\FlowField\Concerns\InvalidatesFlowFields;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Manages cache reads, writes, epoch-based key generation, connection-scoped key
 * encoding, warming, and invalidation for FlowField values across all cache stores.
 */
class FlowFieldCache
{
    /** @var array<class-string<Model>, array{table: string, connection: string|null}> */
    protected static array $modelMetaCache = [];

    /** @var array<class-string|string, bool> */
    protected static array $usesFlowFieldsCache = [];

    /** @var array<class-string|string, bool> */
    protected static array $usesInvalidatesFlowFieldsCache = [];

    /** @var array<string, mixed> */
    protected static array $l1Cache = [];

    /** @var array<string, string> */
    protected static array $l1RootEpochs = [];

    /** @var array<string, string> */
    protected static array $l1EntityEpochs = [];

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
     * @param  Model|class-string  $model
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
     * Clear memoized model metadata, trait checks, cached epoch tokens, and the L1 in-request cache
     * (useful for runtime config switches, multi-tenant switching, or tests).
     *
     * @return void
     */
    public static function resetMemoizedState(): void
    {
        static::$modelMetaCache = [];
        static::$usesFlowFieldsCache = [];
        static::$usesInvalidatesFlowFieldsCache = [];
        static::flushL1();
        static::clearPendingRetrievedFallbacks();
    }

    /**
     * Clear only the in-request L1 cache and cached epoch tokens while keeping immutable
     * trait and model metadata warm.
     *
     * @return void
     */
    public static function flushL1(): void
    {
        static::$l1Cache = [];
        static::$l1RootEpochs = [];
        static::$l1EntityEpochs = [];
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
     * Checks L1 epoch and value caches before the backing cache store.
     * Never writes epoch keys on a miss. When flowfield.fail_open is enabled,
     * cache errors are logged and null is returned.
     *
     * @param  Model  $model
     * @param  string  $field
     * @return mixed
     */
    public static function get(Model $model, string $field): mixed
    {
        $id = static::requireModelKey($model);
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts(
            $model::class,
            $id,
            $model->getConnectionName() ?? static::defaultConnectionName(),
            $model->getTable(),
        );
        $fallbackKey = "{$prefix}:{$conn}:{$tbl}:{$encodedId}:".static::encodeSegment($field);
        $rootEpochKey = static::rootEpochKeyFor($prefix);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
        $key = null;

        try {
            $epochs = static::readManyEpochs($rootEpochKey, [$entityEpochKey]);
            $rootEpoch = $epochs['root'];
            $entityEpoch = $epochs['entities'][$entityEpochKey] ?? null;

            if ($rootEpoch === null || $entityEpoch === null) {
                return null;
            }

            $key = static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);
            $value = static::readFromCache($key);

            return $value === self::CACHE_MISS ? null : $value;
        } catch (Throwable $e) {
            return static::handleCacheFailure('get', $e, $key ?? $fallbackKey, null);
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
     * Store a FlowField value in cache and L1 under the current root and entity epochs,
     * skipping reads and writes completely when the resolved TTL is 0.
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

        $id = static::requireModelKey($model);
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts(
            $model::class,
            $id,
            $model->getConnectionName() ?? static::defaultConnectionName(),
            $model->getTable(),
        );
        $fallbackKey = "{$prefix}:{$conn}:{$tbl}:{$encodedId}:".static::encodeSegment($field);
        $rootEpochKey = static::rootEpochKeyFor($prefix);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
        $key = null;

        try {
            $rootEpoch = static::ensureEpoch($rootEpochKey, true);
            $entityEpoch = static::ensureEpoch($entityEpochKey, false);
            $key = static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);

            static::writeToStore($key, $value, $resolvedTtl);
            static::setL1($key, $value);
        } catch (Throwable $e) {
            if ($key !== null) {
                unset(static::$l1Cache[$key]);
            }
            static::handleCacheFailure('put', $e, $key ?? $fallbackKey);
        }
    }

    /**
     * Return a cached FlowField value or compute and store it on miss; bypasses cache when TTL is 0.
     *
     * Uses a sentinel value so cached null, false, and 0 results count as cache hits in L1
     * (and 0 / false in L2). When flowfield.fail_open is enabled, cache read errors log a warning
     * and fall back to live SQL without writing back to the failing store.
     *
     * @param  Model  $model
     * @param  string  $field
     * @param  FlowFieldDefinition  $definition
     * @return mixed
     */
    public static function remember(Model $model, string $field, FlowFieldDefinition $definition): mixed
    {
        $resolvedTtl = static::resolveTtl($definition->ttl);

        if ($resolvedTtl === 0) {
            return FlowFieldCalculator::calculate($model, $definition);
        }

        $id = static::requireModelKey($model);
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts(
            $model::class,
            $id,
            $model->getConnectionName() ?? static::defaultConnectionName(),
            $model->getTable(),
        );
        $fallbackKey = "{$prefix}:{$conn}:{$tbl}:{$encodedId}:".static::encodeSegment($field);
        $rootEpochKey = static::rootEpochKeyFor($prefix);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
        $key = null;
        $rootEpoch = null;
        $entityEpoch = null;

        try {
            $epochs = static::readManyEpochs($rootEpochKey, [$entityEpochKey]);
            $rootEpoch = $epochs['root'];
            $entityEpoch = $epochs['entities'][$entityEpochKey] ?? null;

            if ($rootEpoch !== null && $entityEpoch !== null) {
                $key = static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);
                $value = static::readFromCache($key);

                if ($value !== self::CACHE_MISS) {
                    return $value;
                }
            }
        } catch (Throwable $e) {
            static::handleCacheFailure('remember', $e, $key ?? $fallbackKey);

            return FlowFieldCalculator::calculate($model, $definition);
        }

        $value = FlowFieldCalculator::calculate($model, $definition);

        try {
            if ($rootEpoch === null) {
                $rootEpoch = static::persistNewEpoch($rootEpochKey, true);
            }

            if ($entityEpoch === null) {
                $entityEpoch = static::persistNewEpoch($entityEpochKey, false);
            }

            $key = static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);

            static::writeToStore($key, $value, $resolvedTtl);
            static::setL1($key, $value);
        } catch (Throwable $e) {
            if ($key !== null) {
                unset(static::$l1Cache[$key]);
            }
            static::handleCacheFailure('put', $e, $key ?? $fallbackKey);
        }

        return $value;
    }

    /**
     * Check L1 and the backing store for $key, returning CACHE_MISS on miss and populating L1 on hit.
     *
     * @param  string  $key
     * @return mixed
     */
    protected static function readFromCache(string $key): mixed
    {
        if ((bool) config('flowfield.l1_cache', true) && array_key_exists($key, static::$l1Cache)) {
            return static::$l1Cache[$key];
        }

        $value = static::store()->get($key, self::CACHE_MISS);

        if ($value !== self::CACHE_MISS) {
            static::setL1($key, $value);
        }

        return $value;
    }

    /**
     * Write a value directly to the configured cache store using forever() when TTL is null.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @param  ?int  $resolvedTtl
     * @return void
     */
    protected static function writeToStore(string $key, mixed $value, ?int $resolvedTtl): void
    {
        $store = static::store();

        if ($resolvedTtl === null) {
            $store->forever($key, $value);

            return;
        }

        $store->put($key, $value, $resolvedTtl);
    }

    /**
     * Invalidate one FlowField key under its current epoch or rotate the entity epoch when $field is null.
     *
     * Preserves sibling fields and sibling records. When flowfield.fail_open is enabled,
     * cache driver errors are logged and suppressed.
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

            [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts($modelClass, $id, $connection);
            $encodedField = static::encodeSegment($field);
            static::forgetL1Field($prefix, $conn, $tbl, $encodedId, $encodedField);

            $fallbackKey = "{$prefix}:{$conn}:{$tbl}:{$encodedId}:{$encodedField}";
            $rootEpochKey = static::rootEpochKeyFor($prefix);
            $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
            $key = null;

            try {
                $epochs = static::readManyEpochs($rootEpochKey, [$entityEpochKey]);
                $rootEpoch = $epochs['root'];
                $entityEpoch = $epochs['entities'][$entityEpochKey] ?? null;

                if ($rootEpoch === null || $entityEpoch === null) {
                    return;
                }

                $key = static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);
                static::store()->forget($key);
            } catch (Throwable $e) {
                static::handleCacheFailure('invalidate', $e, $key ?? $fallbackKey);
            }

            return;
        }

        static::invalidateAll($modelClass, $id, $connection);
    }

    /**
     * Invalidate every cached FlowField belonging to the given model class and record ID
     * in O(1) by rotating the entity epoch token.
     *
     * Preserves sibling records and unrelated application cache keys. When flowfield.fail_open
     * is enabled, cache driver errors are logged and suppressed.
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

        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts($modelClass, $id, $connection);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);

        static::forgetL1Entity($prefix, $conn, $tbl, $encodedId);
        unset(static::$l1EntityEpochs[$entityEpochKey]);

        try {
            static::persistNewEpoch($entityEpochKey, false);
        } catch (Throwable $e) {
            unset(static::$l1EntityEpochs[$entityEpochKey]);
            static::handleCacheFailure('invalidateAll', $e, $entityEpochKey);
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
     * Check L1 and the backing store for multiple epoch-qualified keys using chunked
     * PSR-16 getMultiple() calls, never storing CACHE_MISS in L1/L2.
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

            $remaining[] = $key;
        }

        if (empty($remaining)) {
            return $results;
        }

        if ($readFailed) {
            foreach ($remaining as $key) {
                $results[$key] = self::CACHE_MISS;
            }

            return $results;
        }

        try {
            $fetched = static::getMultipleChunked($remaining, self::CACHE_MISS);
            $seen = [];

            foreach ($fetched as $fetchedKey => $value) {
                $seen[$fetchedKey] = true;
                $results[$fetchedKey] = $value;

                if ($value !== self::CACHE_MISS) {
                    static::setL1($fetchedKey, $value);
                }
            }

            foreach ($remaining as $key) {
                if (! isset($seen[$key])) {
                    $results[$key] = self::CACHE_MISS;
                }
            }
        } catch (Throwable $e) {
            static::handleCacheFailure('readMany', $e, 'batch');
            $readFailed = true;

            foreach ($remaining as $key) {
                $results[$key] = self::CACHE_MISS;
            }
        }

        return $results;
    }

    /**
     * Fetch keys from the backing store via PSR-16 getMultiple() in chunks bounded by
     * flowfield.cache.batch_size (respecting DynamoDB's 100-item BatchGetItem limit).
     *
     * @param  array<int, string>  $keys
     * @param  mixed  $default
     * @return array<string, mixed>
     */
    protected static function getMultipleChunked(array $keys, mixed $default): array
    {
        if ($keys === []) {
            return [];
        }

        $store = static::store();
        $results = [];

        foreach (array_chunk($keys, static::cacheBatchSize()) as $chunk) {
            foreach ($store->getMultiple($chunk, $default) as $fetchedKey => $value) {
                if (is_string($fetchedKey)) {
                    $results[$fetchedKey] = $value;
                }
            }
        }

        return $results;
    }

    /**
     * Compute and cache FlowFields for a collection of same-class models in batched GROUP BY queries.
     *
     * When $onlyMissing is true, root and entity epochs are fetched in chunked getMultiple() calls and
     * item keys in chunked getMultiple() calls so already-warm fields (including 0 and false, and
     * null in L1) skip SQL recalculation and cache writes.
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

        $prefix = static::encodeSegment(static::cachePrefix());
        $rootEpochKey = static::rootEpochKeyFor($prefix);

        /** @var array<int, array{0: string, 1: string, 2: string, 3: string}> $entityPartsByIdx */
        $entityPartsByIdx = [];
        /** @var array<int, string> $entityEpochKeysByIdx */
        $entityEpochKeysByIdx = [];
        /** @var array<int, string> $uniqueEntityEpochKeys */
        $uniqueEntityEpochKeys = [];

        foreach ($list as $idx => $model) {
            $pk = $model->getKey();
            if (! is_int($pk) && ! is_string($pk)) {
                continue;
            }

            $parts = static::encodeEntityParts(
                $model::class,
                $pk,
                $model->getConnectionName() ?? static::defaultConnectionName(),
                $model->getTable(),
            );
            $entityEpochKey = static::entityEpochKeyFor($parts[0], $parts[1], $parts[2], $parts[3]);
            $entityPartsByIdx[$idx] = $parts;
            $entityEpochKeysByIdx[$idx] = $entityEpochKey;
            $uniqueEntityEpochKeys[$entityEpochKey] = $entityEpochKey;
        }

        if (empty($entityPartsByIdx)) {
            return;
        }

        if (! $onlyMissing) {
            $batchValues = FlowFieldCalculator::calculateBatch($list, $definitions);
            $batchRootEpoch = null;
            /** @var array<string, string> $batchEntityEpochs */
            $batchEntityEpochs = [];

            foreach ($entityPartsByIdx as $idx => $parts) {
                $pk = $list[$idx]->getKey();
                if (! is_int($pk) && ! is_string($pk)) {
                    continue;
                }

                $values = $batchValues[(string) $pk] ?? [];
                $entityEpochKey = $entityEpochKeysByIdx[$idx];

                foreach ($definitions as $name => $definition) {
                    if (! array_key_exists($name, $values)) {
                        continue;
                    }

                    $fieldKey = $definition->getCacheKeyName();
                    $resolvedTtl = static::resolveTtl($definition->ttl);
                    $fallbackKey = "{$parts[0]}:{$parts[1]}:{$parts[2]}:{$parts[3]}:".static::encodeSegment($fieldKey);
                    $key = null;

                    try {
                        $batchRootEpoch ??= static::ensureEpoch($rootEpochKey, true);
                        $batchEntityEpochs[$entityEpochKey] ??= static::ensureEpoch($entityEpochKey, false);
                        $key = static::formatKey(
                            $batchRootEpoch,
                            $batchEntityEpochs[$entityEpochKey],
                            $parts[0],
                            $parts[1],
                            $parts[2],
                            $parts[3],
                            $fieldKey,
                        );

                        static::writeToStore($key, $values[$name], $resolvedTtl);
                        static::setL1($key, $values[$name]);
                    } catch (Throwable $e) {
                        if ($key !== null) {
                            unset(static::$l1Cache[$key]);
                        }
                        static::handleCacheFailure('put', $e, $key ?? $fallbackKey);

                        return;
                    }
                }
            }

            return;
        }

        $readFailed = false;
        $rootEpoch = null;
        /** @var array<string, string|null> $entityEpochs */
        $entityEpochs = [];

        try {
            $epochs = static::readManyEpochs($rootEpochKey, array_values($uniqueEntityEpochKeys));
            $rootEpoch = $epochs['root'];
            $entityEpochs = $epochs['entities'];
        } catch (Throwable $e) {
            static::handleCacheFailure('readMany', $e, 'batch');
            $readFailed = true;
        }

        /** @var array<string, Model> $keyModels */
        $keyModels = [];
        /** @var array<int, array<string, string|null>> $modelFieldKeys */
        $modelFieldKeys = [];

        foreach ($entityPartsByIdx as $idx => $parts) {
            $entityEpochKey = $entityEpochKeysByIdx[$idx];
            $entityEpoch = $entityEpochs[$entityEpochKey] ?? null;

            foreach ($definitions as $name => $definition) {
                if ($readFailed || $rootEpoch === null || $entityEpoch === null) {
                    $modelFieldKeys[$idx][$name] = null;

                    continue;
                }

                $key = static::formatKey(
                    $rootEpoch,
                    $entityEpoch,
                    $parts[0],
                    $parts[1],
                    $parts[2],
                    $parts[3],
                    $definition->getCacheKeyName(),
                );
                $keyModels[$key] = $list[$idx];
                $modelFieldKeys[$idx][$name] = $key;
            }
        }

        $cachedValues = empty($keyModels)
            ? []
            : static::readManyFromCache($keyModels, $readFailed);

        $signatureGroups = [];

        foreach ($modelFieldKeys as $idx => $fieldKeys) {
            $missingNames = [];

            foreach ($fieldKeys as $name => $key) {
                if ($key === null || ! array_key_exists($key, $cachedValues) || $cachedValues[$key] === self::CACHE_MISS) {
                    $missingNames[] = $name;
                }
            }

            if (empty($missingNames)) {
                continue;
            }

            $signature = implode("\0", $missingNames);
            $signatureGroups[$signature]['names'] = $missingNames;
            $signatureGroups[$signature]['models'][] = $list[$idx];
            $signatureGroups[$signature]['indices'][] = $idx;
        }

        if (empty($signatureGroups)) {
            return;
        }

        $batchRootEpoch = $rootEpoch;
        /** @var array<string, string|null> $batchEntityEpochs */
        $batchEntityEpochs = $entityEpochs;

        foreach ($signatureGroups as $group) {
            $groupModels = $group['models'];
            $groupIndices = $group['indices'];
            $groupDefinitions = [];

            foreach ($group['names'] as $name) {
                $groupDefinitions[$name] = $definitions[$name];
            }

            $batchValues = FlowFieldCalculator::calculateBatch($groupModels, $groupDefinitions);

            // Avoid N x F failing writes/warnings when the backing store already failed readManyEpochs()/readManyFromCache().
            if ($readFailed) {
                continue;
            }

            foreach ($groupIndices as $pos => $idx) {
                $model = $groupModels[$pos];
                $pk = $model->getKey();
                if (! is_int($pk) && ! is_string($pk)) {
                    continue;
                }

                $values = $batchValues[(string) $pk] ?? [];
                $parts = $entityPartsByIdx[$idx];
                $entityEpochKey = $entityEpochKeysByIdx[$idx];

                foreach ($groupDefinitions as $name => $definition) {
                    if (! array_key_exists($name, $values)) {
                        continue;
                    }

                    $fieldKey = $definition->getCacheKeyName();
                    $resolvedTtl = static::resolveTtl($definition->ttl);
                    $fallbackKey = "{$parts[0]}:{$parts[1]}:{$parts[2]}:{$parts[3]}:".static::encodeSegment($fieldKey);
                    $key = null;

                    try {
                        // Re-check root epoch via single-key get before rotating to guard against
                        // DynamoDB UnprocessedKeys drops silently invalidating the whole cluster.
                        $batchRootEpoch ??= static::ensureEpoch($rootEpochKey, true);
                        $entityEpoch = $batchEntityEpochs[$entityEpochKey] ?? null;

                        if ($entityEpoch === null) {
                            $entityEpoch = static::persistNewEpoch($entityEpochKey, false);
                            $batchEntityEpochs[$entityEpochKey] = $entityEpoch;
                        }

                        $key = static::formatKey(
                            $batchRootEpoch,
                            $entityEpoch,
                            $parts[0],
                            $parts[1],
                            $parts[2],
                            $parts[3],
                            $fieldKey,
                        );

                        static::writeToStore($key, $values[$name], $resolvedTtl);
                        static::setL1($key, $values[$name]);
                    } catch (Throwable $e) {
                        if ($key !== null) {
                            unset(static::$l1Cache[$key]);
                        }
                        static::handleCacheFailure('put', $e, $key ?? $fallbackKey);

                        return;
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
     * Flush all FlowField entries in O(1) by rotating the root epoch token.
     *
     * Works on every cache store (including file, database, array, Memcached, and Redis)
     * without using cache tags or touching unrelated application keys.
     *
     * @return void
     */
    public static function flush(): void
    {
        $rootEpochKey = static::rootEpochKeyFor(static::encodeSegment(static::cachePrefix()));
        static::flushL1();

        try {
            static::persistNewEpoch($rootEpochKey, true);
        } catch (Throwable $e) {
            unset(static::$l1RootEpochs[$rootEpochKey]);
            static::handleCacheFailure('flush', $e, $rootEpochKey);
        }
    }

    /**
     * Build the epoch-qualified cache key for a persisted model instance using its connection and table.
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
     * Build an epoch-qualified cache key from explicit parts as
     * {prefix}:{rootEpoch}:{connection}:{table}:{id}:{entityEpoch}:{field}.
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
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts($modelClass, $id, $connection, $table);
        $rootEpoch = static::ensureEpoch(static::rootEpochKeyFor($prefix), true);
        $entityEpoch = static::ensureEpoch(static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId), false);

        return static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);
    }

    /**
     * Build the stable per-entity identifier prefix as {prefix}:{connection}:{table}:{id}.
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
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts($modelClass, $id, $connection, $table);

        return "{$prefix}:{$conn}:{$tbl}:{$encodedId}";
    }

    /**
     * Resolve and percent-encode the entity key segments [prefix, connection, table, id].
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?string  $table
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    protected static function encodeEntityParts(
        string $modelClass,
        int|string $id,
        ?string $connection = null,
        ?string $table = null,
    ): array {
        if ($connection === null || $table === null) {
            $meta = static::resolveModelMeta($modelClass);
            $connection ??= $meta['connection'];
            $table ??= $meta['table'];
        }

        return [
            static::encodeSegment(static::cachePrefix()),
            static::encodeSegment($connection ?? static::defaultConnectionName()),
            static::encodeSegment($table),
            static::encodeSegment($id),
        ];
    }

    /**
     * Format an epoch-qualified cache key from pre-encoded entity segments and field name.
     *
     * @param  string  $rootEpoch
     * @param  string  $entityEpoch
     * @param  string  $prefix
     * @param  string  $conn
     * @param  string  $tbl
     * @param  string  $encodedId
     * @param  string  $field
     * @return string
     */
    protected static function formatKey(
        string $rootEpoch,
        string $entityEpoch,
        string $prefix,
        string $conn,
        string $tbl,
        string $encodedId,
        string $field,
    ): string {
        return "{$prefix}:{$rootEpoch}:{$conn}:{$tbl}:{$encodedId}:{$entityEpoch}:".static::encodeSegment($field);
    }

    /**
     * Build the cache key storing the root epoch token for an encoded prefix.
     *
     * @param  string  $encodedPrefix
     * @return string
     */
    protected static function rootEpochKeyFor(string $encodedPrefix): string
    {
        return "{$encodedPrefix}:__epoch__:root";
    }

    /**
     * Build the cache key storing the entity epoch token for pre-encoded entity segments.
     *
     * @param  string  $prefix
     * @param  string  $conn
     * @param  string  $tbl
     * @param  string  $encodedId
     * @return string
     */
    protected static function entityEpochKeyFor(string $prefix, string $conn, string $tbl, string $encodedId): string
    {
        return "{$prefix}:__epoch__:{$conn}:{$tbl}:{$encodedId}";
    }

    /**
     * Generate a cryptographically random non-numeric epoch token.
     *
     * The leading 'e' prevents PHP is_numeric() / RedisStore numeric coercion
     * when random hex digits happen to resemble integers or scientific notation.
     *
     * @return string
     */
    protected static function generateEpochToken(): string
    {
        return 'e'.bin2hex(random_bytes(8));
    }

    /**
     * Return a valid non-empty epoch token string, or null if absent/invalid.
     *
     * @param  mixed  $value
     * @return ?string
     */
    protected static function normalizeEpochToken(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || $value === self::CACHE_MISS) {
            return null;
        }

        return $value;
    }

    /**
     * Read the root epoch and multiple entity epochs using chunked getMultiple() calls.
     *
     * Honors L1 epoch caches when flowfield.l1_cache is enabled. Never writes missing epochs.
     *
     * @param  string  $rootEpochKey
     * @param  array<int, string>  $entityEpochKeys
     * @return array{root: ?string, entities: array<string, ?string>}
     */
    protected static function readManyEpochs(string $rootEpochKey, array $entityEpochKeys): array
    {
        $useL1 = (bool) config('flowfield.l1_cache', true);
        $rootEpoch = null;
        /** @var array<string, ?string> $entities */
        $entities = [];
        /** @var array<int, string> $missing */
        $missing = [];

        if ($useL1 && isset(static::$l1RootEpochs[$rootEpochKey])) {
            $rootEpoch = static::$l1RootEpochs[$rootEpochKey];
        } else {
            $missing[] = $rootEpochKey;
        }

        foreach ($entityEpochKeys as $entityKey) {
            if ($useL1 && isset(static::$l1EntityEpochs[$entityKey])) {
                $entities[$entityKey] = static::$l1EntityEpochs[$entityKey];
            } else {
                $entities[$entityKey] = null;
                $missing[] = $entityKey;
            }
        }

        if (empty($missing)) {
            return ['root' => $rootEpoch, 'entities' => $entities];
        }

        $fetched = static::getMultipleChunked($missing, self::CACHE_MISS);

        foreach ($fetched as $fetchedKey => $value) {
            $token = static::normalizeEpochToken($value);

            if ($token === null) {
                continue;
            }

            if ($fetchedKey === $rootEpochKey) {
                $rootEpoch = $token;
                static::setL1RootEpoch($rootEpochKey, $token);
            } else {
                $entities[$fetchedKey] = $token;
                static::setL1EntityEpoch($fetchedKey, $token);
            }
        }

        return ['root' => $rootEpoch, 'entities' => $entities];
    }

    /**
     * Fetch an epoch token from L1/L2, or generate and persist a fresh random token if absent.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @return string
     */
    protected static function ensureEpoch(string $epochKey, bool $isRoot): string
    {
        $useL1 = (bool) config('flowfield.l1_cache', true);

        if ($useL1) {
            $cached = $isRoot
                ? (static::$l1RootEpochs[$epochKey] ?? null)
                : (static::$l1EntityEpochs[$epochKey] ?? null);

            if ($cached !== null) {
                return $cached;
            }
        }

        $token = static::normalizeEpochToken(static::store()->get($epochKey, self::CACHE_MISS));

        if ($token !== null) {
            if ($isRoot) {
                static::setL1RootEpoch($epochKey, $token);
            } else {
                static::setL1EntityEpoch($epochKey, $token);
            }

            return $token;
        }

        return static::persistNewEpoch($epochKey, $isRoot);
    }

    /**
     * Generate a fresh random epoch token, store it forever in L2, and cache it in L1.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @return string
     */
    protected static function persistNewEpoch(string $epochKey, bool $isRoot): string
    {
        $token = static::generateEpochToken();
        static::store()->forever($epochKey, $token);

        if ($isRoot) {
            static::setL1RootEpoch($epochKey, $token);
        } else {
            static::setL1EntityEpoch($epochKey, $token);
        }

        return $token;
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
     * Return the configured cache repository.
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
     * @deprecated Cache tags were replaced by epoch-based cache keys; always returns false.
     *
     * @return bool
     */
    protected static function usesTags(): bool
    {
        return false;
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
     * Return the max key count per PSR-16 getMultiple() chunk, clamped to at least 1.
     *
     * @return int<1, max>
     */
    protected static function cacheBatchSize(): int
    {
        $rawSize = config('flowfield.cache.batch_size', 100);

        return max(1, is_numeric($rawSize) ? (int) $rawSize : 100);
    }

    /**
     * Return the bounded L1 cache capacity, clamped to at least 1.
     *
     * @return int
     */
    protected static function l1MaxEntries(): int
    {
        $rawMax = config('flowfield.l1_max_entries', 500);

        return max(1, is_numeric($rawMax) ? (int) $rawMax : 500);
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

        $maxEntries = static::l1MaxEntries();

        if (! array_key_exists($key, static::$l1Cache) && count(static::$l1Cache) >= $maxEntries) {
            $oldestKey = array_key_first(static::$l1Cache);

            if ($oldestKey !== null) {
                unset(static::$l1Cache[$oldestKey]);
            }
        }

        static::$l1Cache[$key] = $value;
    }

    /**
     * Store a root epoch token in L1 when flowfield.l1_cache is enabled.
     *
     * @param  string  $epochKey
     * @param  string  $token
     * @return void
     */
    protected static function setL1RootEpoch(string $epochKey, string $token): void
    {
        if (! (bool) config('flowfield.l1_cache', true)) {
            return;
        }

        static::$l1RootEpochs[$epochKey] = $token;
    }

    /**
     * Store an entity epoch token in the bounded L1 entity epoch map.
     *
     * @param  string  $epochKey
     * @param  string  $token
     * @return void
     */
    protected static function setL1EntityEpoch(string $epochKey, string $token): void
    {
        if (! (bool) config('flowfield.l1_cache', true)) {
            return;
        }

        $maxEntries = static::l1MaxEntries();

        if (! array_key_exists($epochKey, static::$l1EntityEpochs) && count(static::$l1EntityEpochs) >= $maxEntries) {
            $oldestKey = array_key_first(static::$l1EntityEpochs);

            if ($oldestKey !== null) {
                unset(static::$l1EntityEpochs[$oldestKey]);
            }
        }

        static::$l1EntityEpochs[$epochKey] = $token;
    }

    /**
     * Remove all L1 cache entries belonging to the given pre-encoded entity segments.
     *
     * @param  string  $prefix
     * @param  string  $conn
     * @param  string  $tbl
     * @param  string  $encodedId
     * @return void
     */
    protected static function forgetL1Entity(string $prefix, string $conn, string $tbl, string $encodedId): void
    {
        $head = $prefix.':';

        foreach (array_keys(static::$l1Cache) as $cachedKey) {
            if (! str_starts_with($cachedKey, $head)) {
                continue;
            }

            $parts = explode(':', $cachedKey);

            if (count($parts) === 7
                && $parts[0] === $prefix
                && $parts[2] === $conn
                && $parts[3] === $tbl
                && $parts[4] === $encodedId
            ) {
                unset(static::$l1Cache[$cachedKey]);
            }
        }
    }

    /**
     * Remove all L1 cache entries matching a single field of the given pre-encoded entity segments.
     *
     * @param  string  $prefix
     * @param  string  $conn
     * @param  string  $tbl
     * @param  string  $encodedId
     * @param  string  $encodedField
     * @return void
     */
    protected static function forgetL1Field(
        string $prefix,
        string $conn,
        string $tbl,
        string $encodedId,
        string $encodedField,
    ): void {
        $head = $prefix.':';

        foreach (array_keys(static::$l1Cache) as $cachedKey) {
            if (! str_starts_with($cachedKey, $head)) {
                continue;
            }

            $parts = explode(':', $cachedKey);

            if (count($parts) === 7
                && $parts[0] === $prefix
                && $parts[2] === $conn
                && $parts[3] === $tbl
                && $parts[4] === $encodedId
                && $parts[6] === $encodedField
            ) {
                unset(static::$l1Cache[$cachedKey]);
            }
        }
    }
}
