<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Cache\TaggableStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use LogicException;
use Schtzie\FlowField\Concerns\HasFlowFields;

class FlowFieldCache
{
    /** @var array<class-string<Model>, array{table: string, connection: string|null}> */
    protected static array $modelMetaCache = [];

    /** @var array<string, bool> */
    protected static array $usesTagsCache = [];

    private const CACHE_MISS = '__flowfield_miss__';

    public static function usesFlowFields(Model|string $model): bool
    {
        if (is_string($model) && (! class_exists($model) || ! is_subclass_of($model, Model::class))) {
            return false;
        }

        return in_array(HasFlowFields::class, class_uses_recursive($model), true);
    }

    public static function resetMemoizedState(): void
    {
        static::$modelMetaCache = [];
        static::$usesTagsCache = [];
    }

    public static function get(Model $model, string $field): mixed
    {
        $key = static::buildKey($model, $field);

        return static::taggedStore($model)->get($key);
    }

    public static function put(Model $model, string $field, mixed $value, ?int $ttl = null): void
    {
        // ttl: 0 = no-cache mode — never store, always compute fresh
        if ($ttl === 0) {
            return;
        }

        $key = static::buildKey($model, $field);
        $ttl = $ttl ?? config('flowfield.cache.ttl');
        $store = static::taggedStore($model);

        if ($ttl === null) {
            $store->forever($key, $value);
        } else {
            $store->put($key, $value, $ttl);
        }
    }

    public static function remember(Model $model, string $field, FlowFieldDefinition $definition): mixed
    {
        // ttl: 0 = no-cache mode — always calculate fresh, skip cache entirely
        if ($definition->ttl === 0) {
            return FlowFieldCalculator::calculate($model, $definition);
        }

        $key = static::buildKey($model, $field);
        $value = static::taggedStore($model)->get($key, static::CACHE_MISS);

        if ($value !== static::CACHE_MISS) {
            return $value;
        }

        $value = FlowFieldCalculator::calculate($model, $definition);

        static::put($model, $field, $value, $definition->ttl);

        return $value;
    }

    public static function invalidate(string $modelClass, int|string $id, ?string $field = null, ?string $connection = null): void
    {
        if ($field !== null) {
            if (! static::usesFlowFields($modelClass)) {
                return;
            }

            $key = static::buildKeyFromParts($modelClass, $id, $field, $connection);

            if (static::usesTags()) {
                static::taggedStoreForParts($modelClass, $id, $connection)->forget($key);

                return;
            }

            static::store()->forget($key);

            return;
        }

        static::invalidateAll($modelClass, $id, $connection);
    }

    public static function invalidateAll(string $modelClass, int|string $id, ?string $connection = null): void
    {
        if (! static::usesFlowFields($modelClass)) {
            return;
        }

        if (static::usesTags()) {
            $tag = static::buildTag($modelClass, $id, $connection);
            Cache::store(static::storeName())->tags([$tag])->flush();

            return;
        }

        $definitions = (new $modelClass)->getFlowFieldDefinitions();

        foreach ($definitions as $definition) {
            $key = static::buildKeyFromParts($modelClass, $id, $definition->getCacheKeyName(), $connection);
            static::store()->forget($key);
        }
    }

    public static function warm(Model $model, ?array $fields = null): void
    {
        if (! static::usesFlowFields($model)) {
            return;
        }

        $definitions = $model->getFlowFieldDefinitions();

        foreach ($definitions as $definition) {
            if ($fields !== null && ! in_array($definition->name, $fields, true)) {
                continue;
            }

            if ($definition->ttl === 0) {
                continue;
            }

            $value = FlowFieldCalculator::calculate($model, $definition);
            static::put($model, $definition->getCacheKeyName(), $value, $definition->ttl);
        }
    }

    public static function flush(): void
    {
        if (static::usesTags()) {
            Cache::store(static::storeName())->tags([static::rootTag()])->flush();

            return;
        }

        throw new LogicException(
            'FlowFieldCache::flush() requires a tag-capable cache store with tag_based enabled. '
            .'Use flowfield:flush to invalidate model records individually on untagged stores.'
        );
    }

    public static function buildKey(Model $model, string $field): string
    {
        return static::buildKeyFromParts(
            $model::class,
            static::requireModelKey($model),
            $field,
            $model->getConnectionName() ?? config('database.default', 'default'),
            $model->getTable(),
        );
    }

    public static function buildKeyFromParts(
        string $modelClass,
        int|string $id,
        string $field,
        ?string $connection = null,
        ?string $table = null,
    ): string {
        return static::buildTag($modelClass, $id, $connection, $table).':'.static::encodeSegment($field);
    }

    public static function buildTag(
        string $modelClass,
        int|string $id,
        ?string $connection = null,
        ?string $table = null,
    ): string {
        $prefix = static::encodeSegment((string) config('flowfield.cache.prefix', 'flowfield'));
        $conn = static::encodeSegment($connection ?? static::resolveConnectionName($modelClass));
        $tbl = static::encodeSegment($table ?? static::resolveTableName($modelClass));
        $encodedId = static::encodeSegment($id);

        return "{$prefix}:{$conn}:{$tbl}:{$encodedId}";
    }

    protected static function rootTag(): string
    {
        $prefix = static::encodeSegment((string) config('flowfield.cache.prefix', 'flowfield'));

        return "{$prefix}:all";
    }

    protected static function encodeSegment(int|string $segment): string
    {
        return str_replace(['%', ':'], ['%25', '%3A'], (string) $segment);
    }

    protected static function requireModelKey(Model $model): int|string
    {
        $key = $model->getKey();

        if ($key === null) {
            throw new InvalidArgumentException(
                'FlowField cache requires a persisted model with a non-null primary key for '.$model::class.'.'
            );
        }

        return $key;
    }

    /**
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

    protected static function resolveTableName(string $modelClass): string
    {
        return static::resolveModelMeta($modelClass)['table'];
    }

    protected static function resolveConnectionName(string $modelClass): string
    {
        return static::resolveModelMeta($modelClass)['connection'] ?? (string) config('database.default', 'default');
    }

    protected static function taggedStore(Model $model): Repository
    {
        if (static::usesTags()) {
            $tag = static::buildTag(
                $model::class,
                static::requireModelKey($model),
                $model->getConnectionName() ?? config('database.default', 'default'),
                $model->getTable(),
            );

            return Cache::store(static::storeName())->tags([static::rootTag(), $tag]);
        }

        return static::store();
    }

    protected static function taggedStoreForParts(string $modelClass, int|string $id, ?string $connection = null): Repository
    {
        $tag = static::buildTag($modelClass, $id, $connection);

        return Cache::store(static::storeName())->tags([static::rootTag(), $tag]);
    }

    protected static function store(): Repository
    {
        return Cache::store(static::storeName());
    }

    protected static function storeName(): ?string
    {
        return config('flowfield.cache.store');
    }

    protected static function usesTags(): bool
    {
        $storeName = static::storeName();
        $tagBased = (bool) config('flowfield.tag_based', true);
        $cacheKey = ($storeName ?? '__default__').':'.($tagBased ? '1' : '0');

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
}
