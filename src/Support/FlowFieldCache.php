<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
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

    /** @var array<string, bool> */
    protected static array $relationBaseWheresCache = [];

    /** @var array<string, array<int, array{cacheKey: string, fk: string, morphType: ?string}>> */
    protected static array $localRelationPointersCache = [];

    /** @var array<string, mixed> */
    protected static array $l1Cache = [];

    /** @var array<string, float> */
    protected static array $l1ExpiresAt = [];

    /** @var array<string, string> */
    protected static array $l1RootEpochs = [];

    /** @var array<string, float> */
    protected static array $l1RootEpochExpiresAt = [];

    /** @var array<string, string> */
    protected static array $l1EntityEpochs = [];

    /** @var array<string, float> */
    protected static array $l1EntityEpochExpiresAt = [];

    /** @var bool */
    protected static bool $lastOperationFailed = false;

    /**
     * Tracks pending Laravel 10 withFlowFields() fallback registrations per event dispatcher
     * across all models so request resets clear pending fields without stacking listeners.
     *
     * @var WeakMap<object, array<class-string, array{fields: array<int, string>, onlyMissing: bool}|null>>|null
     */
    protected static ?WeakMap $retrievedFallbackState = null;

    private const CACHE_MISS = '__flowfield_miss__';

    /**
     * Default TTL (5 years in seconds) for lazy atomic epoch initialization.
     * Satisfies DynamoDB >= 4y expectation, avoids forever() double-offset bugs,
     * and stays under signed 32-bit DatabaseStore expiration limits until 2033.
     */
    private const DEFAULT_EPOCH_TTL = 157_680_000;

    private const EPOCH_INIT_MAX_ATTEMPTS = 3;

    private const PHP_FQCN_REGEX = '/\A\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*\z/';

    /**
     * Check whether a string has valid PHP FQCN syntax before calling class_exists().
     *
     * @internal
     *
     * @param  string  $class
     * @return bool
     */
    public static function isValidClassNameSyntax(string $class): bool
    {
        return preg_match(self::PHP_FQCN_REGEX, $class) === 1;
    }

    /**
     * Check whether a model instance or class string is a concrete Eloquent Model using HasFlowFields.
     *
     * Only caches positive results so untrusted invalid class strings cannot grow static memory.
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

        if (is_string($model)) {
            $isAnonymous = str_contains($model, "@anonymous\0");

            if ((! $isAnonymous && ! static::isValidClassNameSyntax($model))
                || ! class_exists($model, ! $isAnonymous)
                || ! is_subclass_of($model, Model::class)
                || (new ReflectionClass($model))->isAbstract()
            ) {
                return false;
            }
        }

        $uses = in_array(HasFlowFields::class, class_uses_recursive($model), true);

        if ($uses) {
            static::$usesFlowFieldsCache[$class] = true;
        }

        return $uses;
    }

    /**
     * Check whether a model instance or class string is a concrete Eloquent Model using InvalidatesFlowFields.
     *
     * Only caches positive results so untrusted invalid class strings cannot grow static memory.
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

        if (is_string($model)) {
            $isAnonymous = str_contains($model, "@anonymous\0");

            if ((! $isAnonymous && ! static::isValidClassNameSyntax($model))
                || ! class_exists($model, ! $isAnonymous)
                || ! is_subclass_of($model, Model::class)
                || (new ReflectionClass($model))->isAbstract()
            ) {
                return false;
            }
        }

        $uses = in_array(InvalidatesFlowFields::class, class_uses_recursive($model), true);

        if ($uses) {
            static::$usesInvalidatesFlowFieldsCache[$class] = true;
        }

        return $uses;
    }

    /**
     * Get or store memoized relation base-where presence checks.
     *
     * @internal
     *
     * @param  string  $cacheKey
     * @param  callable(): bool  $resolver
     * @return bool
     */
    public static function memoizeRelationHasBaseWheres(string $cacheKey, callable $resolver): bool
    {
        if (array_key_exists($cacheKey, static::$relationBaseWheresCache)) {
            return static::$relationBaseWheresCache[$cacheKey];
        }

        return static::$relationBaseWheresCache[$cacheKey] = $resolver();
    }

    /**
     * Get or store memoized BelongsTo/MorphTo local relation pointer metadata per model class.
     *
     * @internal
     *
     * @param  string  $modelClass
     * @param  callable(): array<int, array{cacheKey: string, fk: string, morphType: ?string}>  $resolver
     * @return array<int, array{cacheKey: string, fk: string, morphType: ?string}>
     */
    public static function memoizeLocalRelationPointers(string $modelClass, callable $resolver): array
    {
        if (array_key_exists($modelClass, static::$localRelationPointersCache)) {
            return static::$localRelationPointersCache[$modelClass];
        }

        return static::$localRelationPointersCache[$modelClass] = $resolver();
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
        static::$relationBaseWheresCache = [];
        static::$localRelationPointersCache = [];
        static::$lastOperationFailed = false;
        FlowFieldCalculator::resetMemoizedState();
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
        static::$l1ExpiresAt = [];
        static::$l1RootEpochs = [];
        static::$l1RootEpochExpiresAt = [];
        static::$l1EntityEpochs = [];
        static::$l1EntityEpochExpiresAt = [];
    }

    /**
     * Report whether the most recent cache operation failed under fail_open mode.
     *
     * @internal
     *
     * @return bool
     */
    public static function lastOperationFailed(): bool
    {
        return static::$lastOperationFailed;
    }

    /**
     * Reset the internal fail_open failure marker before a sequence of cache calls.
     *
     * @internal
     *
     * @return void
     */
    public static function resetLastOperationFailure(): void
    {
        static::$lastOperationFailed = false;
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
        static::$lastOperationFailed = false;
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

        if (is_string($resolved) && ctype_digit($resolved)) {
            $parsed = static::parseDigitString($resolved);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        if (! is_int($resolved) || $resolved < 0) {
            throw new InvalidArgumentException(
                'Invalid FlowField cache TTL. Expected a non-negative integer or null.'
            );
        }

        return $resolved;
    }

    /**
     * Resolve optional flowfield.cache.epoch_ttl, validating strictly positive integers
     * (or digit strings >= 1) and clamping to DEFAULT_EPOCH_TTL (5 years).
     *
     * @return ?int
     */
    public static function resolveEpochTtl(): ?int
    {
        $raw = config('flowfield.cache.epoch_ttl');

        if ($raw === null) {
            return null;
        }

        if (is_string($raw) && ctype_digit($raw)) {
            $parsed = static::parseDigitString($raw);
            if ($parsed === null) {
                return self::DEFAULT_EPOCH_TTL;
            }
            $raw = $parsed;
        }

        if (! is_int($raw) || $raw < 1) {
            throw new InvalidArgumentException(
                'Invalid FlowField cache epoch_ttl. Expected a positive integer or null.'
            );
        }

        return min($raw, self::DEFAULT_EPOCH_TTL);
    }

    /**
     * Parse a digit-only string as a non-negative int, returning null on integer overflow.
     *
     * @param  string  $raw
     * @return ?int
     */
    protected static function parseDigitString(string $raw): ?int
    {
        $trimmed = ltrim($raw, '0');
        if ($trimmed === '') {
            return 0;
        }

        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT);

        return is_int($parsed) && $parsed >= 0 ? $parsed : null;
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
        static::$lastOperationFailed = false;
        $resolvedTtl = static::resolveTtl($ttl);

        if ($resolvedTtl === 0) {
            return;
        }

        static::resolveEpochTtl();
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
            static::setL1($key, $value, $resolvedTtl);
        } catch (Throwable $e) {
            if ($key !== null) {
                static::unsetL1($key);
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
        static::$lastOperationFailed = false;
        $resolvedTtl = static::resolveTtl($definition->ttl);

        if ($resolvedTtl === 0) {
            return FlowFieldCalculator::calculate($model, $definition);
        }

        static::resolveEpochTtl();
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
                $value = static::readFromCache($key, $resolvedTtl);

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
                $rootEpoch = static::createEpochIfMissing($rootEpochKey, true);
            }

            if ($entityEpoch === null) {
                $createdEntityEpoch = static::tryCreateEpochAtomically($entityEpochKey, false);

                if ($createdEntityEpoch === null) {
                    // Another writer initialized or rotated the entity epoch during SQL; skip stale write.
                    return $value;
                }

                $entityEpoch = $createdEntityEpoch;
            }

            $key = static::formatKey($rootEpoch, $entityEpoch, $prefix, $conn, $tbl, $encodedId, $field);

            static::writeToStore($key, $value, $resolvedTtl);
            static::setL1($key, $value, $resolvedTtl);
        } catch (Throwable $e) {
            if ($key !== null) {
                static::unsetL1($key);
            }
            static::handleCacheFailure('put', $e, $key ?? $fallbackKey);
        }

        return $value;
    }

    /**
     * Read multiple FlowFields for one model in a single epoch multi-get, one value multi-get,
     * and coalesced calculateMany() on misses, returning values keyed by definition name.
     *
     * @internal
     *
     * @param  Model  $model
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @return array<string, mixed>
     */
    public static function rememberMany(Model $model, array $definitions): array
    {
        static::$lastOperationFailed = false;

        if ($definitions === []) {
            return [];
        }

        $results = [];
        /** @var array<string, FlowFieldDefinition> $liveDefinitions */
        $liveDefinitions = [];
        /** @var array<string, FlowFieldDefinition> $cacheableDefinitions */
        $cacheableDefinitions = [];
        /** @var array<string, ?int> $resolvedTtls */
        $resolvedTtls = [];

        foreach ($definitions as $name => $definition) {
            $ttl = static::resolveTtl($definition->ttl);

            if ($ttl === 0) {
                $liveDefinitions[$name] = $definition;
            } else {
                $cacheableDefinitions[$name] = $definition;
                $resolvedTtls[$name] = $ttl;
            }
        }

        if ($liveDefinitions !== []) {
            $computedLive = FlowFieldCalculator::calculateMany($model, $liveDefinitions);
            foreach ($computedLive as $name => $value) {
                $results[$name] = $value;
            }
        }

        if ($cacheableDefinitions === []) {
            return static::orderResults($definitions, $results);
        }

        static::resolveEpochTtl();
        $id = static::requireModelKey($model);
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts(
            $model::class,
            $id,
            $model->getConnectionName() ?? static::defaultConnectionName(),
            $model->getTable(),
        );
        $rootEpochKey = static::rootEpochKeyFor($prefix);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
        $readFailed = false;
        $rootEpoch = null;
        $entityEpoch = null;

        try {
            $epochs = static::readManyEpochs($rootEpochKey, [$entityEpochKey]);
            $rootEpoch = $epochs['root'];
            $entityEpoch = $epochs['entities'][$entityEpochKey] ?? null;
        } catch (Throwable $e) {
            static::handleCacheFailure('rememberMany', $e, "{$prefix}:{$conn}:{$tbl}:{$encodedId}");
            $readFailed = true;
        }

        /** @var array<string, Model> $keyModels */
        $keyModels = [];
        /** @var array<string, ?int> $keyTtls */
        $keyTtls = [];
        /** @var array<string, string> $fieldKeys */
        $fieldKeys = [];

        if (! $readFailed && $rootEpoch !== null && $entityEpoch !== null) {
            foreach ($cacheableDefinitions as $name => $definition) {
                $key = static::formatKey(
                    $rootEpoch,
                    $entityEpoch,
                    $prefix,
                    $conn,
                    $tbl,
                    $encodedId,
                    $definition->getCacheKeyName(),
                );
                $keyModels[$key] = $model;
                $keyTtls[$key] = $resolvedTtls[$name] ?? null;
                $fieldKeys[$name] = $key;
            }
        }

        $cachedValues = $keyModels === []
            ? []
            : static::readManyFromCache($keyModels, $readFailed, $keyTtls);

        /** @var array<string, FlowFieldDefinition> $missingDefinitions */
        $missingDefinitions = [];

        foreach ($cacheableDefinitions as $name => $definition) {
            $key = $fieldKeys[$name] ?? null;

            if ($key !== null && array_key_exists($key, $cachedValues) && $cachedValues[$key] !== self::CACHE_MISS) {
                $results[$name] = $cachedValues[$key];
            } else {
                $missingDefinitions[$name] = $definition;
            }
        }

        if ($missingDefinitions === []) {
            return static::orderResults($definitions, $results);
        }

        $computedMissing = FlowFieldCalculator::calculateMany($model, $missingDefinitions);
        foreach ($computedMissing as $name => $value) {
            $results[$name] = $value;
        }

        if ($readFailed) {
            return static::orderResults($definitions, $results);
        }

        /** @var array<string, array{ttl: ?int, items: array<string, mixed>}> $ttlGroups */
        $ttlGroups = [];

        try {
            if ($rootEpoch === null) {
                $rootEpoch = static::createEpochIfMissing($rootEpochKey, true);
            }

            if ($entityEpoch === null) {
                $createdEntityEpoch = static::tryCreateEpochAtomically($entityEpochKey, false);

                if ($createdEntityEpoch === null) {
                    return static::orderResults($definitions, $results);
                }

                $entityEpoch = $createdEntityEpoch;
            }

            foreach ($missingDefinitions as $name => $definition) {
                $ttl = $resolvedTtls[$name] ?? null;
                $bucketKey = $ttl === null ? 'forever' : (string) $ttl;
                $key = static::formatKey(
                    $rootEpoch,
                    $entityEpoch,
                    $prefix,
                    $conn,
                    $tbl,
                    $encodedId,
                    $definition->getCacheKeyName(),
                );
                $ttlGroups[$bucketKey]['ttl'] = $ttl;
                $ttlGroups[$bucketKey]['items'][$key] = $computedMissing[$name];
            }

            foreach ($ttlGroups as $group) {
                static::putManyChunked($group['items'], $group['ttl']);

                foreach ($group['items'] as $key => $value) {
                    static::setL1($key, $value, $group['ttl']);
                }
            }
        } catch (Throwable $e) {
            foreach ($ttlGroups as $group) {
                foreach (array_keys($group['items']) as $key) {
                    static::unsetL1($key);
                }
            }
            static::handleCacheFailure('put', $e, "{$prefix}:{$conn}:{$tbl}:{$encodedId}");
        }

        return static::orderResults($definitions, $results);
    }

    /**
     * Reorder computed results to match the requested definition key order.
     *
     * @param  array<string, FlowFieldDefinition>  $definitions
     * @param  array<string, mixed>  $results
     * @return array<string, mixed>
     */
    protected static function orderResults(array $definitions, array $results): array
    {
        $ordered = [];

        foreach (array_keys($definitions) as $name) {
            if (array_key_exists($name, $results)) {
                $ordered[$name] = $results[$name];
            }
        }

        return $ordered;
    }

    /**
     * Check L1 and the backing store for $key, returning CACHE_MISS on miss and populating L1 on hit.
     *
     * @param  string  $key
     * @param  ?int  $ttl
     * @return mixed
     */
    protected static function readFromCache(string $key, ?int $ttl = null): mixed
    {
        if ((bool) config('flowfield.l1_cache', true) && static::hasFreshL1($key)) {
            return static::$l1Cache[$key];
        }

        $value = static::store()->get($key, self::CACHE_MISS);

        if ($value !== self::CACHE_MISS) {
            static::setL1($key, $value, $ttl);
        }

        return $value;
    }

    /**
     * Write a value directly to the configured cache store using forever() when TTL is null,
     * throwing RuntimeException on unexpected false returns from non-DatabaseStore drivers.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @param  ?int  $resolvedTtl
     * @return void
     */
    protected static function writeToStore(string $key, mixed $value, ?int $resolvedTtl): void
    {
        $store = static::store();

        $written = $resolvedTtl === null
            ? $store->forever($key, $value)
            : $store->put($key, $value, $resolvedTtl);

        static::assertWriteSucceeded($store, $written, $key);
    }

    /**
     * Assert that a store write succeeded.
     *
     * Skips DatabaseStore false returns because MySQL/MariaDB upsert() reports 0 affected
     * rows when rewriting an identical value in the same expiration second; real SQL errors
     * throw QueryException directly.
     *
     * @param  Repository  $store
     * @param  bool  $written
     * @param  string  $key
     * @return void
     */
    protected static function assertWriteSucceeded(Repository $store, bool $written, string $key): void
    {
        if ($written) {
            return;
        }

        if ($store->getStore() instanceof DatabaseStore) {
            return;
        }

        throw new RuntimeException("FlowField cache write failed for key '{$key}'.");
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
            static::$lastOperationFailed = false;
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
                // Bypass L1 epochs so a stale in-process epoch never forgets the wrong L2 key.
                $epochs = static::readManyEpochs($rootEpochKey, [$entityEpochKey], true);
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
        static::$lastOperationFailed = false;
        if (! static::usesFlowFields($modelClass)) {
            return;
        }

        $epochTtl = static::resolveEpochTtl();
        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts($modelClass, $id, $connection);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);

        static::forgetL1Entity($prefix, $conn, $tbl, $encodedId);
        static::unsetL1EntityEpoch($entityEpochKey);

        try {
            static::rotateEpoch($entityEpochKey, false, $epochTtl);
        } catch (Throwable $e) {
            static::unsetL1EntityEpoch($entityEpochKey);
            static::handleCacheFailure('invalidateAll', $e, $entityEpochKey);
        }
    }

    /**
     * Invalidate every cached FlowField for multiple deduplicated record IDs of a model class
     * using single-pass L1 eviction and chunked putMany() epoch rotations.
     *
     * Intended for manual invalidation after mass updates, deletes, or raw SQL operations.
     *
     * @param  class-string<Model>  $modelClass
     * @param  iterable<int|string|null>  $ids
     * @param  ?string  $connection
     * @return void
     */
    public static function invalidateMany(string $modelClass, iterable $ids, ?string $connection = null): void
    {
        static::$lastOperationFailed = false;
        if (! static::usesFlowFields($modelClass)) {
            return;
        }

        $epochTtl = static::resolveEpochTtl();
        $seen = [];
        /** @var array<string, string> $epochWrites */
        $epochWrites = [];
        $prefix = static::encodeSegment(static::cachePrefix());
        $meta = static::resolveModelMeta($modelClass);
        $conn = static::encodeSegment($connection ?? $meta['connection'] ?? static::defaultConnectionName());
        $tbl = static::encodeSegment($meta['table']);
        $encodedIds = [];

        foreach ($ids as $id) {
            if (! is_int($id) && ! is_string($id)) {
                continue;
            }

            $dedupeKey = 'k:'.$id;

            if (isset($seen[$dedupeKey])) {
                continue;
            }

            $seen[$dedupeKey] = true;
            $encodedId = static::encodeSegment($id);
            $encodedIds[$encodedId] = $encodedId;
            $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
            static::unsetL1EntityEpoch($entityEpochKey);
            $epochWrites[$entityEpochKey] = static::generateEpochToken();
        }

        if ($epochWrites === []) {
            return;
        }

        static::forgetL1Entities($prefix, $conn, $tbl, $encodedIds);

        try {
            static::putManyChunked($epochWrites, $epochTtl);

            foreach ($epochWrites as $epochKey => $token) {
                static::setL1EntityEpoch($epochKey, $token, $epochTtl);
            }
        } catch (Throwable $e) {
            foreach (array_keys($epochWrites) as $epochKey) {
                static::unsetL1EntityEpoch($epochKey);
            }
            static::handleCacheFailure('invalidateMany', $e, 'batch');
        }
    }

    /**
     * Check which of the given record IDs already have an entity epoch key in L2 (read-only).
     *
     * Never creates epochs for uncached cold rows. Returns null when the backing store fails
     * under fail_open mode so callers can short-circuit cleanly.
     *
     * @internal
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<int, int|string>  $ids
     * @param  ?string  $connection
     * @return ?array<int, int|string>
     */
    public static function filterExistingEpochIds(string $modelClass, array $ids, ?string $connection = null): ?array
    {
        if ($ids === [] || ! static::usesFlowFields($modelClass)) {
            return [];
        }

        static::$lastOperationFailed = false;
        $prefix = static::encodeSegment(static::cachePrefix());
        $meta = static::resolveModelMeta($modelClass);
        $conn = static::encodeSegment($connection ?? $meta['connection'] ?? static::defaultConnectionName());
        $tbl = static::encodeSegment($meta['table']);

        /** @var array<string, int|string> $keyToId */
        $keyToId = [];

        foreach ($ids as $id) {
            $encodedId = static::encodeSegment($id);
            $keyToId[static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId)] = $id;
        }

        try {
            $fetched = static::getMultipleChunked(array_keys($keyToId), self::CACHE_MISS);
            $existing = [];

            foreach ($fetched as $epochKey => $value) {
                if (static::normalizeEpochToken($value) !== null && isset($keyToId[$epochKey])) {
                    $existing[] = $keyToId[$epochKey];
                }
            }

            return $existing;
        } catch (Throwable $e) {
            static::handleCacheFailure('readMany', $e, 'batch');

            return null;
        }
    }

    /**
     * Compute and cache all (or specified) cacheable FlowFields for a model, skipping ttl: 0 fields.
     *
     * Snapshots/initializes epochs before SQL and writes values via chunked putMany() grouped by TTL.
     *
     * @param  Model  $model
     * @param  ?array<int, string>  $fields
     * @return void
     */
    public static function warm(Model $model, ?array $fields = null): void
    {
        static::$lastOperationFailed = false;
        if (! static::usesFlowFields($model)) {
            return;
        }

        $id = static::requireModelKey($model);

        /** @var array<string, FlowFieldDefinition> $rawDefinitions */
        $rawDefinitions = $model->getFlowFieldDefinitions();
        $definitions = static::filterCacheableDefinitions($rawDefinitions, $fields);

        if (empty($definitions)) {
            return;
        }

        static::resolveEpochTtl();

        [$prefix, $conn, $tbl, $encodedId] = static::encodeEntityParts(
            $model::class,
            $id,
            $model->getConnectionName() ?? static::defaultConnectionName(),
            $model->getTable(),
        );
        $rootEpochKey = static::rootEpochKeyFor($prefix);
        $entityEpochKey = static::entityEpochKeyFor($prefix, $conn, $tbl, $encodedId);
        $fallbackKey = "{$prefix}:{$conn}:{$tbl}:{$encodedId}";

        try {
            // Snapshot/init epochs before SQL so concurrent invalidations never poison the new epoch.
            $rootEpoch = static::ensureEpoch($rootEpochKey, true);
            $entityEpoch = static::ensureEpoch($entityEpochKey, false);
        } catch (Throwable $e) {
            static::handleCacheFailure('put', $e, $fallbackKey);

            return;
        }

        $values = FlowFieldCalculator::calculateMany($model, $definitions);

        /** @var array<string, array{ttl: ?int, items: array<string, mixed>}> $ttlGroups */
        $ttlGroups = [];

        foreach ($definitions as $name => $definition) {
            $resolvedTtl = static::resolveTtl($definition->ttl);
            $bucketKey = $resolvedTtl === null ? 'forever' : (string) $resolvedTtl;
            $key = static::formatKey(
                $rootEpoch,
                $entityEpoch,
                $prefix,
                $conn,
                $tbl,
                $encodedId,
                $definition->getCacheKeyName(),
            );
            $ttlGroups[$bucketKey]['ttl'] = $resolvedTtl;
            $ttlGroups[$bucketKey]['items'][$key] = $values[$name];
        }

        try {
            foreach ($ttlGroups as $group) {
                static::putManyChunked($group['items'], $group['ttl']);

                foreach ($group['items'] as $key => $value) {
                    static::setL1($key, $value, $group['ttl']);
                }
            }
        } catch (Throwable $e) {
            foreach ($ttlGroups as $group) {
                foreach (array_keys($group['items']) as $key) {
                    static::unsetL1($key);
                }
            }
            static::handleCacheFailure('put', $e, $fallbackKey);
        }
    }

    /**
     * Check L1 and the backing store for multiple epoch-qualified keys using chunked
     * PSR-16 getMultiple() calls, never storing CACHE_MISS in L1/L2.
     *
     * @param  array<string, Model>  $keyModels
     * @param  bool  $readFailed
     * @param  array<string, ?int>  $keyTtls
     * @return array<string, mixed>
     */
    protected static function readManyFromCache(array $keyModels, bool &$readFailed = false, array $keyTtls = []): array
    {
        $results = [];
        $remaining = [];
        $useL1 = (bool) config('flowfield.l1_cache', true);

        foreach ($keyModels as $key => $model) {
            if ($useL1 && static::hasFreshL1($key)) {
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
                    static::setL1($fetchedKey, $value, $keyTtls[$fetchedKey] ?? null);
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
     * Fetch keys from the backing store via PSR-16 getMultiple() in deduplicated chunks bounded by
     * flowfield.cache.batch_size (capped at 100 on DynamoDB's BatchGetItem limit).
     *
     * Note: Laravel's DynamoDbStore::many() does not expose or retry UnprocessedKeys.
     *
     * @param  array<int, int|string>  $keys
     * @param  mixed  $default
     * @return array<string, mixed>
     */
    protected static function getMultipleChunked(array $keys, mixed $default): array
    {
        if ($keys === []) {
            return [];
        }

        $unique = [];

        foreach ($keys as $key) {
            $keyStr = (string) $key;
            $unique['k:'.$keyStr] = $keyStr;
        }

        $store = static::store();
        $chunkSize = $store->getStore() instanceof DynamoDbStore
            ? min(static::cacheBatchSize(), 100)
            : static::cacheBatchSize();
        $results = [];

        foreach (array_chunk(array_values($unique), $chunkSize) as $chunk) {
            foreach ($store->getMultiple($chunk, $default) as $fetchedKey => $value) {
                if (is_string($fetchedKey) || is_int($fetchedKey)) {
                    $results[(string) $fetchedKey] = $value;
                }
            }
        }

        return $results;
    }

    /**
     * Write multiple key-value pairs via putMany() in chunks bounded by store limits:
     * DynamoDB BatchWriteItem max 25 items, DatabaseStore max 250 rows (SQLite var budget).
     *
     * Note: Laravel's DynamoDbStore::putMany() does not expose or retry UnprocessedItems.
     *
     * @param  array<string, mixed>  $values
     * @param  ?int  $ttl
     * @return void
     */
    protected static function putManyChunked(array $values, ?int $ttl): void
    {
        if ($values === []) {
            return;
        }

        $store = static::store();
        $rawStore = $store->getStore();
        $batchSize = static::cacheBatchSize();
        $chunkSize = match (true) {
            $rawStore instanceof DynamoDbStore => min($batchSize, 25),
            $rawStore instanceof DatabaseStore => min($batchSize, 250),
            default => $batchSize,
        };

        foreach (array_chunk($values, $chunkSize, true) as $chunk) {
            if ($store instanceof \Illuminate\Cache\Repository) {
                $written = $store->putMany($chunk, $ttl);
                static::assertWriteSucceeded($store, $written, 'batch');
            } else {
                foreach ($chunk as $key => $value) {
                    static::writeToStore($key, $value, $ttl);
                }
            }
        }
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

        static::resolveEpochTtl();
        $prefix = static::encodeSegment(static::cachePrefix());
        $rootEpochKey = static::rootEpochKeyFor($prefix);

        /** @var array<int, array{0: string, 1: string, 2: string, 3: string}> $entityPartsByIdx */
        $entityPartsByIdx = [];
        /** @var array<int, string> $entityEpochKeysByIdx */
        $entityEpochKeysByIdx = [];
        /** @var array<string, string> $uniqueEntityEpochKeys */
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
            static::$lastOperationFailed = false;
            $batchRootEpoch = null;
            /** @var array<string, string> $batchEntityEpochs */
            $batchEntityEpochs = [];

            try {
                // Snapshot/init all epochs before SQL so concurrent invalidations never poison new epochs.
                $epochs = static::readManyEpochs($rootEpochKey, array_values($uniqueEntityEpochKeys));
                $batchRootEpoch = $epochs['root'] ?? static::createEpochIfMissing($rootEpochKey, true);

                foreach ($uniqueEntityEpochKeys as $entityEpochKey) {
                    $batchEntityEpochs[$entityEpochKey] = $epochs['entities'][$entityEpochKey]
                        ?? static::createEpochIfMissing($entityEpochKey, false);
                }
            } catch (Throwable $e) {
                static::handleCacheFailure('put', $e, 'batch');

                return;
            }

            $batchValues = FlowFieldCalculator::calculateBatch($list, $definitions);

            /** @var array<string, array{ttl: ?int, items: array<string, mixed>}> $ttlGroups */
            $ttlGroups = [];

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

                    $resolvedTtl = static::resolveTtl($definition->ttl);
                    $bucketKey = $resolvedTtl === null ? 'forever' : (string) $resolvedTtl;
                    $key = static::formatKey(
                        $batchRootEpoch,
                        $batchEntityEpochs[$entityEpochKey],
                        $parts[0],
                        $parts[1],
                        $parts[2],
                        $parts[3],
                        $definition->getCacheKeyName(),
                    );
                    $ttlGroups[$bucketKey]['ttl'] = $resolvedTtl;
                    $ttlGroups[$bucketKey]['items'][$key] = $values[$name];
                }
            }

            try {
                foreach ($ttlGroups as $group) {
                    static::putManyChunked($group['items'], $group['ttl']);

                    foreach ($group['items'] as $key => $value) {
                        static::setL1($key, $value, $group['ttl']);
                    }
                }
            } catch (Throwable $e) {
                foreach ($ttlGroups as $group) {
                    foreach (array_keys($group['items']) as $key) {
                        static::unsetL1($key);
                    }
                }
                static::handleCacheFailure('put', $e, 'batch');
            }

            return;
        }

        static::$lastOperationFailed = false;
        $readFailed = false;
        $rootEpoch = null;
        /** @var array<string, string|null> $entityEpochs */
        $entityEpochs = [];

        try {
            $epochs = static::readManyEpochs($rootEpochKey, array_values($uniqueEntityEpochKeys));
            $rootEpoch = $epochs['root'];
            $entityEpochs = $epochs['entities'];

            // Re-check dropped root epoch before SQL batching to avoid wasted recomputation on DynamoDB UnprocessedKeys.
            if ($rootEpoch === null) {
                $rootEpoch = static::ensureEpoch($rootEpochKey, true);
            }
        } catch (Throwable $e) {
            static::handleCacheFailure('readMany', $e, 'batch');

            return;
        }

        /** @var array<string, Model> $keyModels */
        $keyModels = [];
        /** @var array<string, ?int> $keyTtls */
        $keyTtls = [];
        /** @var array<int, array<string, string|null>> $modelFieldKeys */
        $modelFieldKeys = [];

        foreach ($entityPartsByIdx as $idx => $parts) {
            $entityEpochKey = $entityEpochKeysByIdx[$idx];
            $entityEpoch = $entityEpochs[$entityEpochKey] ?? null;

            foreach ($definitions as $name => $definition) {
                if ($entityEpoch === null) {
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
                $keyTtls[$key] = static::resolveTtl($definition->ttl);
                $modelFieldKeys[$idx][$name] = $key;
            }
        }

        $cachedValues = empty($keyModels)
            ? []
            : static::readManyFromCache($keyModels, $readFailed, $keyTtls);

        // Short-circuit immediately on read failure: 0 SQL queries and 0 cache writes.
        if ($readFailed) {
            return;
        }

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
        /** @var array<string, string|false> $createdEntityEpochs */
        $createdEntityEpochs = [];
        /** @var array<string, array{ttl: ?int, items: array<string, mixed>}> $ttlGroups */
        $ttlGroups = [];

        foreach ($signatureGroups as $group) {
            $groupModels = $group['models'];
            $groupIndices = $group['indices'];
            $groupDefinitions = [];

            foreach ($group['names'] as $name) {
                $groupDefinitions[$name] = $definitions[$name];
            }

            $batchValues = FlowFieldCalculator::calculateBatch($groupModels, $groupDefinitions);

            try {
                foreach ($groupIndices as $pos => $idx) {
                    $model = $groupModels[$pos];
                    $pk = $model->getKey();
                    if (! is_int($pk) && ! is_string($pk)) {
                        continue;
                    }

                    $values = $batchValues[(string) $pk] ?? [];
                    $parts = $entityPartsByIdx[$idx];
                    $entityEpochKey = $entityEpochKeysByIdx[$idx];
                    $entityEpoch = $batchEntityEpochs[$entityEpochKey] ?? null;

                    if ($entityEpoch === null) {
                        if (! array_key_exists($entityEpochKey, $createdEntityEpochs)) {
                            $createdEntityEpochs[$entityEpochKey] = static::tryCreateEpochAtomically($entityEpochKey, false) ?? false;
                        }

                        if ($createdEntityEpochs[$entityEpochKey] === false) {
                            // Another writer created/rotated the entity epoch during SQL; skip stale write.
                            continue;
                        }

                        $entityEpoch = $createdEntityEpochs[$entityEpochKey];
                        $batchEntityEpochs[$entityEpochKey] = $entityEpoch;
                    }

                    foreach ($groupDefinitions as $name => $definition) {
                        if (! array_key_exists($name, $values)) {
                            continue;
                        }

                        $resolvedTtl = static::resolveTtl($definition->ttl);
                        $bucketKey = $resolvedTtl === null ? 'forever' : (string) $resolvedTtl;
                        $key = static::formatKey(
                            $batchRootEpoch,
                            $entityEpoch,
                            $parts[0],
                            $parts[1],
                            $parts[2],
                            $parts[3],
                            $definition->getCacheKeyName(),
                        );
                        $ttlGroups[$bucketKey]['ttl'] = $resolvedTtl;
                        $ttlGroups[$bucketKey]['items'][$key] = $values[$name];
                    }
                }
            } catch (Throwable $e) {
                static::handleCacheFailure('put', $e, 'batch');

                return;
            }
        }

        try {
            foreach ($ttlGroups as $group) {
                static::putManyChunked($group['items'], $group['ttl']);

                foreach ($group['items'] as $key => $value) {
                    static::setL1($key, $value, $group['ttl']);
                }
            }
        } catch (Throwable $e) {
            foreach ($ttlGroups as $group) {
                foreach (array_keys($group['items']) as $key) {
                    static::unsetL1($key);
                }
            }
            static::handleCacheFailure('put', $e, 'batch');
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
        static::$lastOperationFailed = false;
        $epochTtl = static::resolveEpochTtl();
        $rootEpochKey = static::rootEpochKeyFor(static::encodeSegment(static::cachePrefix()));
        static::flushL1();

        try {
            static::rotateEpoch($rootEpochKey, true, $epochTtl);
        } catch (Throwable $e) {
            static::unsetL1RootEpoch($rootEpochKey);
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
     * Return a valid epoch token matching [A-Za-z0-9._-] (max 64 bytes), or null if absent/invalid.
     *
     * @param  mixed  $value
     * @return ?string
     */
    protected static function normalizeEpochToken(mixed $value): ?string
    {
        if (! is_string($value)
            || $value === ''
            || strlen($value) > 64
            || $value === self::CACHE_MISS
            || preg_match('/\A[A-Za-z0-9._-]+\z/', $value) !== 1
        ) {
            return null;
        }

        return $value;
    }

    /**
     * Read the root epoch and multiple entity epochs using chunked getMultiple() calls.
     *
     * Honors L1 epoch caches unless $bypassL1 is true, in which case L2 is read and
     * L1 is refreshed (or evicted if L2 returned missing/invalid). Never writes missing epochs.
     *
     * @param  string  $rootEpochKey
     * @param  array<int, string>  $entityEpochKeys
     * @param  bool  $bypassL1
     * @return array{root: ?string, entities: array<string, ?string>}
     */
    protected static function readManyEpochs(string $rootEpochKey, array $entityEpochKeys, bool $bypassL1 = false): array
    {
        $useL1 = ! $bypassL1 && (bool) config('flowfield.l1_cache', true);
        $rootEpoch = null;
        /** @var array<string, ?string> $entities */
        $entities = [];
        /** @var array<int, string> $missing */
        $missing = [];

        if ($useL1 && static::hasFreshL1Epoch($rootEpochKey, true)) {
            $rootEpoch = static::$l1RootEpochs[$rootEpochKey];
        } else {
            $missing[] = $rootEpochKey;
        }

        foreach ($entityEpochKeys as $entityKey) {
            if ($useL1 && static::hasFreshL1Epoch($entityKey, false)) {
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
        $epochTtl = static::resolveEpochTtl();

        foreach ($missing as $requestedKey) {
            $token = array_key_exists($requestedKey, $fetched)
                ? static::normalizeEpochToken($fetched[$requestedKey])
                : null;

            if ($token === null) {
                if ($bypassL1) {
                    if ($requestedKey === $rootEpochKey) {
                        static::unsetL1RootEpoch($requestedKey);
                    } else {
                        static::unsetL1EntityEpoch($requestedKey);
                    }
                }

                continue;
            }

            if ($requestedKey === $rootEpochKey) {
                $rootEpoch = $token;
                static::setL1Epoch($rootEpochKey, $token, true, $epochTtl);
            } else {
                $entities[$requestedKey] = $token;
                static::setL1Epoch($requestedKey, $token, false, $epochTtl);
            }
        }

        return ['root' => $rootEpoch, 'entities' => $entities];
    }

    /**
     * Fetch an epoch token from L1/L2, or atomically initialize a fresh token if absent.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @return string
     */
    protected static function ensureEpoch(string $epochKey, bool $isRoot): string
    {
        $useL1 = (bool) config('flowfield.l1_cache', true);

        if ($useL1 && static::hasFreshL1Epoch($epochKey, $isRoot)) {
            return $isRoot
                ? static::$l1RootEpochs[$epochKey]
                : static::$l1EntityEpochs[$epochKey];
        }

        $token = static::normalizeEpochToken(static::store()->get($epochKey, self::CACHE_MISS));

        if ($token !== null) {
            static::setL1Epoch($epochKey, $token, $isRoot, static::resolveEpochTtl());

            return $token;
        }

        return static::createEpochIfMissing($epochKey, $isRoot);
    }

    /**
     * Atomically initialize an epoch key with store()->add() using a positive finite TTL,
     * retrying add() -> get() on eventual-consistency null reads before throwing.
     *
     * Never falls back to unconditional forever()/put() rotation.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @return string
     */
    protected static function createEpochIfMissing(string $epochKey, bool $isRoot): string
    {
        $store = static::store();
        $configuredTtl = static::resolveEpochTtl();
        $ttl = $configuredTtl ?? self::DEFAULT_EPOCH_TTL;

        for ($attempt = 0; $attempt < self::EPOCH_INIT_MAX_ATTEMPTS; $attempt++) {
            $token = static::generateEpochToken();

            if ($store->add($epochKey, $token, $ttl)) {
                static::setL1Epoch($epochKey, $token, $isRoot, $ttl);

                return $token;
            }

            $existing = static::normalizeEpochToken($store->get($epochKey, self::CACHE_MISS));

            if ($existing !== null) {
                static::setL1Epoch($epochKey, $existing, $isRoot, $configuredTtl);

                return $existing;
            }
        }

        throw new RuntimeException("Failed to initialize FlowField epoch key '{$epochKey}' atomically.");
    }

    /**
     * Attempt a single atomic store()->add() for an entity epoch absent before SQL.
     *
     * Returns the newly created token on success, or null if another writer won the race
     * so the caller skips writing potentially stale post-SQL values under the winner's epoch.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @return ?string
     */
    protected static function tryCreateEpochAtomically(string $epochKey, bool $isRoot): ?string
    {
        $store = static::store();
        $ttl = static::resolveEpochTtl() ?? self::DEFAULT_EPOCH_TTL;
        $token = static::generateEpochToken();

        if (! $store->add($epochKey, $token, $ttl)) {
            return null;
        }

        static::setL1Epoch($epochKey, $token, $isRoot, $ttl);

        return $token;
    }

    /**
     * Unconditionally write a fresh random epoch token (for invalidateAll()/flush()),
     * honoring flowfield.cache.epoch_ttl when configured.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @param  ?int  $epochTtl
     * @return string
     */
    protected static function rotateEpoch(string $epochKey, bool $isRoot, ?int $epochTtl = null): string
    {
        $store = static::store();
        $token = static::generateEpochToken();
        $ttl = $epochTtl ?? static::resolveEpochTtl();

        $written = $ttl === null
            ? $store->forever($epochKey, $token)
            : $store->put($epochKey, $token, $ttl);

        static::assertWriteSucceeded($store, $written, $epochKey);
        static::setL1Epoch($epochKey, $token, $isRoot, $ttl);

        return $token;
    }

    /**
     * Percent-encode '%', ':', PSR-16 reserved chars ({}()/\@), and ASCII control/space
     * bytes (0x00-0x20, 0x7F) so keys stay safe across Memcached and strict PSR-16 stores.
     *
     * @internal
     *
     * @param  int|string  $segment
     * @return string
     */
    public static function encodeSegment(int|string $segment): string
    {
        $value = (string) $segment;

        if (preg_match('/[%:{}()\/\\\\@\x00-\x20\x7f]/', $value) !== 1) {
            return $value;
        }

        return (string) preg_replace_callback(
            '/[%:{}()\/\\\\@\x00-\x20\x7f]/',
            static fn (array $matches): string => sprintf('%%%02X', ord($matches[0])),
            $value,
        );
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
        if ($exception instanceof InvalidArgumentException) {
            throw $exception;
        }

        static::$lastOperationFailed = true;

        if (! config('flowfield.fail_open', false)) {
            throw $exception;
        }

        // Avoid leaking SQL statements or bound serialized cache values from QueryException.
        $safeMessage = $exception instanceof QueryException
            ? 'Database cache store query failed (SQLSTATE '.$exception->getCode().').'
            : substr($exception->getMessage(), 0, 256);

        Log::warning("FlowField cache {$operation} failed; falling back (fail_open enabled).", [
            'key' => $key,
            'store' => config('flowfield.cache.store'),
            'exception_class' => $exception::class,
            'exception' => $safeMessage,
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
     * @return int<1, max>
     */
    protected static function l1MaxEntries(): int
    {
        $rawMax = config('flowfield.l1_max_entries', 500);

        return max(1, is_numeric($rawMax) ? (int) $rawMax : 500);
    }

    /**
     * Return current wall-clock time in seconds (compatible with Carbon::setTestNow()).
     *
     * @return float
     */
    protected static function nowSeconds(): float
    {
        return Carbon::now()->getPreciseTimestamp(3) / 1000;
    }

    /**
     * Check whether an entry exists in a bounded L1 map and has not exceeded its finite TTL.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $map
     * @param  array<string, float>  $expires
     * @param  string  $key
     * @return bool
     */
    protected static function hasFreshInMap(array &$map, array &$expires, string $key): bool
    {
        if (! array_key_exists($key, $map)) {
            return false;
        }

        if (isset($expires[$key]) && static::nowSeconds() >= $expires[$key]) {
            unset($map[$key], $expires[$key]);

            return false;
        }

        return true;
    }

    /**
     * Check whether an L1 value entry exists and has not exceeded its finite TTL.
     *
     * @param  string  $key
     * @return bool
     */
    protected static function hasFreshL1(string $key): bool
    {
        return static::hasFreshInMap(static::$l1Cache, static::$l1ExpiresAt, $key);
    }

    /**
     * Check whether an L1 epoch entry exists and has not exceeded its finite TTL.
     *
     * @param  string  $epochKey
     * @param  bool  $isRoot
     * @return bool
     */
    protected static function hasFreshL1Epoch(string $epochKey, bool $isRoot): bool
    {
        return $isRoot
            ? static::hasFreshInMap(static::$l1RootEpochs, static::$l1RootEpochExpiresAt, $epochKey)
            : static::hasFreshInMap(static::$l1EntityEpochs, static::$l1EntityEpochExpiresAt, $epochKey);
    }

    /**
     * Remove an entry and its expiration timestamp from the L1 value cache.
     *
     * @param  string  $key
     * @return void
     */
    protected static function unsetL1(string $key): void
    {
        unset(static::$l1Cache[$key], static::$l1ExpiresAt[$key]);
    }

    /**
     * Remove a root epoch token and its expiration timestamp from L1.
     *
     * @param  string  $epochKey
     * @return void
     */
    protected static function unsetL1RootEpoch(string $epochKey): void
    {
        unset(static::$l1RootEpochs[$epochKey], static::$l1RootEpochExpiresAt[$epochKey]);
    }

    /**
     * Remove an entity epoch token and its expiration timestamp from L1.
     *
     * @param  string  $epochKey
     * @return void
     */
    protected static function unsetL1EntityEpoch(string $epochKey): void
    {
        unset(static::$l1EntityEpochs[$epochKey], static::$l1EntityEpochExpiresAt[$epochKey]);
    }

    /**
     * Store an entry in a bounded FIFO L1 map with optional finite TTL expiration.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $map
     * @param  array<string, float>  $expires
     * @param  string  $key
     * @param  TValue  $value
     * @param  ?int  $ttl
     * @return void
     */
    protected static function storeInBoundedL1(array &$map, array &$expires, string $key, mixed $value, ?int $ttl = null): void
    {
        if (! (bool) config('flowfield.l1_cache', true)) {
            return;
        }

        $maxEntries = static::l1MaxEntries();

        if (! array_key_exists($key, $map) && count($map) >= $maxEntries) {
            $oldestKey = array_key_first($map);

            if ($oldestKey !== null) {
                unset($map[$oldestKey], $expires[$oldestKey]);
            }
        }

        $map[$key] = $value;

        if ($ttl !== null && $ttl > 0) {
            $expires[$key] = static::nowSeconds() + $ttl;
        } else {
            unset($expires[$key]);
        }
    }

    /**
     * Store a value in the bounded L1 cache, evicting the oldest entry in O(1) when full.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @param  ?int  $ttl
     * @return void
     */
    protected static function setL1(string $key, mixed $value, ?int $ttl = null): void
    {
        static::storeInBoundedL1(static::$l1Cache, static::$l1ExpiresAt, $key, $value, $ttl);
    }

    /**
     * Store a root or entity epoch token in its bounded L1 epoch map.
     *
     * @param  string  $epochKey
     * @param  string  $token
     * @param  bool  $isRoot
     * @param  ?int  $ttl
     * @return void
     */
    protected static function setL1Epoch(string $epochKey, string $token, bool $isRoot, ?int $ttl = null): void
    {
        if ($isRoot) {
            static::setL1RootEpoch($epochKey, $token, $ttl);
        } else {
            static::setL1EntityEpoch($epochKey, $token, $ttl);
        }
    }

    /**
     * Store a root epoch token in the bounded L1 root epoch map.
     *
     * @param  string  $epochKey
     * @param  string  $token
     * @param  ?int  $ttl
     * @return void
     */
    protected static function setL1RootEpoch(string $epochKey, string $token, ?int $ttl = null): void
    {
        static::storeInBoundedL1(static::$l1RootEpochs, static::$l1RootEpochExpiresAt, $epochKey, $token, $ttl);
    }

    /**
     * Store an entity epoch token in the bounded L1 entity epoch map.
     *
     * @param  string  $epochKey
     * @param  string  $token
     * @param  ?int  $ttl
     * @return void
     */
    protected static function setL1EntityEpoch(string $epochKey, string $token, ?int $ttl = null): void
    {
        static::storeInBoundedL1(static::$l1EntityEpochs, static::$l1EntityEpochExpiresAt, $epochKey, $token, $ttl);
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
        static::forgetL1Entities($prefix, $conn, $tbl, [$encodedId => $encodedId]);
    }

    /**
     * Remove all L1 cache entries belonging to any of the given pre-encoded entity IDs in a single pass.
     *
     * @param  string  $prefix
     * @param  string  $conn
     * @param  string  $tbl
     * @param  array<int|string, string>  $encodedIds
     * @return void
     */
    protected static function forgetL1Entities(string $prefix, string $conn, string $tbl, array $encodedIds): void
    {
        if ($encodedIds === [] || static::$l1Cache === []) {
            return;
        }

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
                && isset($encodedIds[$parts[4]])
            ) {
                static::unsetL1($cachedKey);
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
                static::unsetL1($cachedKey);
            }
        }
    }
}
