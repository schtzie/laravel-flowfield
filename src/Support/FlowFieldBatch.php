<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Buffers and deduplicates FlowField cache invalidations triggered during bulk writes
 * or mass query operations, flushing them once after the outermost defer() completes.
 */
class FlowFieldBatch
{
    /** @var int */
    protected static int $depth = 0;

    /** @var array<string, array{class: class-string<Model>, id: int|string, connection: string|null, db: ConnectionInterface|null}> */
    protected static array $pending = [];

    /** @var array<string, array{class: class-string<Model>, id: int|string, connection: string|null, db: ConnectionInterface|null, depth: int}> */
    protected static array $pendingPropagation = [];

    /** @var array<string, int> */
    protected static array $propagated = [];

    /** @var ?callable */
    protected static $flusher = null;

    /**
     * Execute a callback while buffering and deduplicating FlowField invalidations.
     *
     * Supports nested calls, resets internal batch state, and preserves any exception
     * thrown by the callback even if flushing in finally also throws.
     *
     * @param  callable  $callback
     * @param  callable(string, int|string, ?string, ?ConnectionInterface): void|null  $flusher
     * @return mixed
     */
    public static function defer(callable $callback, ?callable $flusher = null): mixed
    {
        if (static::$depth === 0 && $flusher !== null) {
            static::$flusher = $flusher;
        }

        static::$depth++;
        $callbackException = null;

        try {
            return $callback();
        } catch (Throwable $e) {
            $callbackException = $e;

            throw $e;
        } finally {
            static::$depth--;

            if (static::$depth === 0) {
                try {
                    static::flushPending();
                } catch (Throwable $flushException) {
                    if ($callbackException === null) {
                        throw $flushException;
                    }

                    // Avoid leaking SQL statements or bound serialized cache values from QueryException.
                    $safeMessage = $flushException instanceof QueryException
                        ? 'Database cache store query failed (SQLSTATE '.$flushException->getCode().').'
                        : substr($flushException->getMessage(), 0, 256);

                    Log::warning('FlowField batch flush failed while unwinding callback exception.', [
                        'exception_class' => $flushException::class,
                        'exception' => $safeMessage,
                    ]);
                }
            }
        }
    }

    /**
     * Indicate whether an active FlowFieldBatch::defer() scope is currently buffering invalidations.
     *
     * @return bool
     */
    public static function isActive(): bool
    {
        return static::$depth > 0;
    }

    /**
     * Mark a propagation target with its minimum visited depth in the current defer() scope.
     *
     * Allows re-walking when a later path reaches the same node at a strictly shallower depth.
     *
     * @internal
     *
     * @param  string  $visitKey
     * @param  int  $depth
     * @return bool
     */
    public static function claimPropagation(string $visitKey, int $depth = 0): bool
    {
        if (isset(static::$propagated[$visitKey]) && $depth >= static::$propagated[$visitKey]) {
            return false;
        }

        static::$propagated[$visitKey] = $depth;

        return true;
    }

    /**
     * Record a target model and record ID for invalidation.
     *
     * Inside defer(), entries are deduplicated and flushed when the outermost scope exits.
     * Outside defer(), the target is invalidated immediately (or after commit on $db).
     * Pure-relay InvalidatesFlowFields models are also accepted for ancestor propagation.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?ConnectionInterface  $db
     * @return void
     */
    public static function record(
        string $modelClass,
        int|string $id,
        ?string $connection = null,
        ?ConnectionInterface $db = null,
        bool $propagate = true,
    ): void {
        $hasFlowFields = FlowFieldCache::usesFlowFields($modelClass);
        $canPropagate = FlowFieldCache::usesInvalidatesFlowFields($modelClass);

        if (! $hasFlowFields && ! $canPropagate) {
            return;
        }

        $defaultConn = config('database.default');
        $effectiveConnection = $connection
            ?? static::resolveDefaultModelConnection($modelClass)
            ?? (is_string($defaultConn) ? $defaultConn : null);

        if (static::isActive()) {
            if ($hasFlowFields) {
                $key = $modelClass."\0".($effectiveConnection ?? '')."\0".$id;
                static::$pending[$key] = [
                    'class' => $modelClass,
                    'id' => $id,
                    'connection' => $effectiveConnection,
                    'db' => $db,
                ];
            }

            if ($propagate && $canPropagate) {
                static::queuePropagation($modelClass, $id, $effectiveConnection, $db, 1);
            }

            return;
        }

        if ($hasFlowFields) {
            static::dispatchInvalidation($modelClass, $id, $effectiveConnection, $db);
        }

        if ($propagate && $canPropagate) {
            static::defer(static function () use ($modelClass, $id, $effectiveConnection, $db): void {
                static::queuePropagation($modelClass, $id, $effectiveConnection, $db, 1);
            });
        }
    }

    /**
     * Record multiple target record IDs of a model class for deduplicated invalidation.
     *
     * @param  class-string<Model>  $modelClass
     * @param  iterable<int|string|null>  $ids
     * @param  ?string  $connection
     * @param  ?ConnectionInterface  $db
     * @return void
     */
    public static function recordMany(
        string $modelClass,
        iterable $ids,
        ?string $connection = null,
        ?ConnectionInterface $db = null,
    ): void {
        if (! FlowFieldCache::usesFlowFields($modelClass) && ! FlowFieldCache::usesInvalidatesFlowFields($modelClass)) {
            return;
        }

        $uniqueIds = FlowFieldCalculator::dedupeScalarKeys(
            array_values(array_filter(
                is_array($ids) ? $ids : iterator_to_array($ids, false),
                static fn (mixed $id): bool => is_int($id) || is_string($id),
            ))
        );

        if (empty($uniqueIds)) {
            return;
        }

        if (static::isActive()) {
            foreach ($uniqueIds as $id) {
                static::record($modelClass, $id, $connection, $db);
            }

            return;
        }

        static::defer(static function () use ($modelClass, $uniqueIds, $connection, $db): void {
            foreach ($uniqueIds as $id) {
                static::record($modelClass, $id, $connection, $db);
            }
        });
    }

    /**
     * Reset batch depth, queued invalidations, propagation dedup set, and custom flusher
     * (useful for Octane, queue workers, or tests).
     *
     * @return void
     */
    public static function reset(): void
    {
        static::$depth = 0;
        static::$pending = [];
        static::$pendingPropagation = [];
        static::$propagated = [];
        static::$flusher = null;
    }

    /**
     * Drain and dispatch all queued invalidations, clearing state before invoking callbacks.
     *
     * @return void
     */
    protected static function flushPending(): void
    {
        $entries = [];
        $flusher = null;

        try {
            static::expandPendingPropagation();
        } finally {
            $entries = static::$pending;
            $flusher = static::$flusher;

            static::$pending = [];
            static::$pendingPropagation = [];
            static::$propagated = [];
            static::$flusher = null;
        }

        if ($flusher !== null) {
            foreach ($entries as $entry) {
                $flusher($entry['class'], $entry['id'], $entry['connection'], $entry['db']);
            }

            return;
        }

        /** @var array<string, array{class: class-string<Model>, connection: string|null, db: ConnectionInterface|null, ids: array<int, int|string>}> $groups */
        $groups = [];
        $defaultConnection = config('database.default');
        $defaultConnStr = is_string($defaultConnection) ? $defaultConnection : null;

        foreach ($entries as $entry) {
            $effectiveConnection = $entry['connection']
                ?? static::resolveDefaultModelConnection($entry['class'])
                ?? $defaultConnStr;
            $dbGroupKey = $entry['db'] !== null
                ? 'obj:'.spl_object_id($entry['db'])
                : 'conn:'.($effectiveConnection ?? '');
            $groupKey = $dbGroupKey."\0".$entry['class']."\0".($effectiveConnection ?? '');

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'class' => $entry['class'],
                    'connection' => $effectiveConnection,
                    'db' => $entry['db'],
                    'ids' => [],
                ];
            }

            $groups[$groupKey]['ids'][] = $entry['id'];
        }

        foreach ($groups as $group) {
            $modelClass = $group['class'];
            $connection = $group['connection'];
            $conn = $group['db'] ?? DB::connection($connection);
            $ids = FlowFieldCalculator::dedupeScalarKeys($group['ids']);

            $conn->afterCommit(static function () use ($modelClass, $ids, $connection): void {
                if (! FlowFieldCache::usesFlowFields($modelClass)) {
                    return;
                }

                FlowFieldCache::invalidateMany($modelClass, $ids, $connection);

                // Short-circuit auto_warm when invalidation already failed under fail_open.
                if (FlowFieldCache::lastOperationFailed() || ! (bool) config('flowfield.auto_warm', false)) {
                    return;
                }

                $instance = new $modelClass;

                if ($connection !== null) {
                    $instance->setConnection($connection);
                }

                $keyColumn = $instance->getQualifiedKeyName();

                foreach (array_chunk($ids, 200) as $chunk) {
                    /** @var Collection<int, Model> $models */
                    $models = $instance->newQuery()->whereIn($keyColumn, $chunk)->get();

                    if ($models->isNotEmpty()) {
                        FlowFieldCache::warmBatch($models);
                    }
                }
            });
        }
    }

    /**
     * Queue a model target for batched BFS ancestor propagation on flushPending().
     *
     * Keeps the minimum depth and preserves a non-null connection instance when deduplicating.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?ConnectionInterface  $db
     * @param  int  $depth
     * @return void
     */
    protected static function queuePropagation(
        string $modelClass,
        int|string $id,
        ?string $connection,
        ?ConnectionInterface $db,
        int $depth,
    ): void {
        $key = $modelClass."\0".($connection ?? '')."\0".$id;

        if (isset(static::$pendingPropagation[$key])) {
            static::$pendingPropagation[$key]['depth'] = min(static::$pendingPropagation[$key]['depth'], $depth);
            static::$pendingPropagation[$key]['db'] ??= $db;

            return;
        }

        static::$pendingPropagation[$key] = [
            'class' => $modelClass,
            'id' => $id,
            'connection' => $connection,
            'db' => $db,
            'depth' => $depth,
        ];
    }

    /**
     * Expand buffered propagation targets wave-by-wave using chunked whereIn pointer loads,
     * eliminating N+1 SELECTs when record()/recordMany() is called in a loop inside defer().
     *
     * @return void
     */
    protected static function expandPendingPropagation(): void
    {
        $wave = static::$pendingPropagation;
        static::$pendingPropagation = [];

        if ($wave === []) {
            return;
        }

        $rawMaxDepth = config('flowfield.max_invalidation_depth', 5);
        $maxDepth = max(0, is_numeric($rawMaxDepth) ? (int) $rawMaxDepth : 5);

        if ($maxDepth === 0) {
            return;
        }

        while ($wave !== []) {
            /** @var array<string, array{class: class-string<Model>, connection: string|null, ids: array<int, int|string>, dbs: array<string, ConnectionInterface|null>, depths: array<string, int>}> $groups */
            $groups = [];

            foreach ($wave as $entry) {
                $depth = $entry['depth'];

                if ($depth > $maxDepth) {
                    continue;
                }

                $visitKey = $entry['class']."\0".($entry['connection'] ?? '')."\0".$entry['id'];

                if (! static::claimPropagation($visitKey, $depth)) {
                    continue;
                }

                $groupKey = $entry['class']."\0".($entry['connection'] ?? '');

                if (! isset($groups[$groupKey])) {
                    $groups[$groupKey] = [
                        'class' => $entry['class'],
                        'connection' => $entry['connection'],
                        'ids' => [],
                        'dbs' => [],
                        'depths' => [],
                    ];
                }

                $idKey = (string) $entry['id'];
                $groups[$groupKey]['ids'][] = $entry['id'];
                $groups[$groupKey]['dbs'][$idKey] = $entry['db'];
                $groups[$groupKey]['depths'][$idKey] = $depth;
            }

            $wave = [];

            foreach ($groups as $group) {
                $modelClass = $group['class'];
                $connection = $group['connection'];
                $instance = new $modelClass;

                if ($connection !== null) {
                    $instance->setConnection($connection);
                }

                if (! method_exists($instance, 'getFlowFieldPropagationColumns')
                    || ! method_exists($instance, 'collectDirectParentTargets')
                ) {
                    continue;
                }

                /** @var array<int, string> $columns */
                $columns = $instance->getFlowFieldPropagationColumns();
                $usesSoftDeletes = in_array(SoftDeletes::class, class_uses_recursive($modelClass), true);
                $keyColumn = $instance->getQualifiedKeyName();
                $ids = FlowFieldCalculator::dedupeScalarKeys($group['ids']);

                foreach (array_chunk($ids, 200) as $chunk) {
                    $query = $instance->newQuery();

                    if ($usesSoftDeletes) {
                        $query->withoutGlobalScope(SoftDeletingScope::class);
                    }

                    /** @var Collection<int, Model> $models */
                    $models = $query->select($columns)->whereIn($keyColumn, $chunk)->get();

                    foreach ($models as $parent) {
                        $rawParentKey = $parent->getKey();

                        if ((! is_int($rawParentKey) && ! is_string($rawParentKey))
                            || ! method_exists($parent, 'collectDirectParentTargets')
                        ) {
                            continue;
                        }

                        $parentIdKey = (string) $rawParentKey;
                        $originDb = $group['dbs'][$parentIdKey] ?? null;
                        $nextDepth = ($group['depths'][$parentIdKey] ?? 1) + 1;

                        /** @var array<int, array{0: class-string<Model>, 1: int|string}> $targets */
                        $targets = $parent->collectDirectParentTargets();

                        foreach ($targets as [$nextClass, $nextId]) {
                            $nextConnection = static::resolveDefaultModelConnection($nextClass)
                                ?? $parent->getConnectionName()
                                ?? $connection;

                            if (FlowFieldCache::usesFlowFields($nextClass)) {
                                $pendingKey = $nextClass."\0".($nextConnection ?? '')."\0".$nextId;
                                static::$pending[$pendingKey] = [
                                    'class' => $nextClass,
                                    'id' => $nextId,
                                    'connection' => $nextConnection,
                                    'db' => $originDb ?? (static::$pending[$pendingKey]['db'] ?? null),
                                ];
                            }

                            if ($nextDepth <= $maxDepth && FlowFieldCache::usesInvalidatesFlowFields($nextClass)) {
                                $nextKey = $nextClass."\0".($nextConnection ?? '')."\0".$nextId;
                                $wave[$nextKey] = [
                                    'class' => $nextClass,
                                    'id' => $nextId,
                                    'connection' => $nextConnection,
                                    'db' => $originDb ?? ($wave[$nextKey]['db'] ?? null),
                                    'depth' => $nextDepth,
                                ];
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Resolve a model class's declared default connection name or null.
     *
     * @param  class-string<Model>  $modelClass
     * @return ?string
     */
    protected static function resolveDefaultModelConnection(string $modelClass): ?string
    {
        $conn = (new $modelClass)->getConnectionName();

        return is_string($conn) ? $conn : null;
    }

    /**
     * Schedule a single cache invalidation (and optional auto_warm) after the connection commits.
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?ConnectionInterface  $db
     * @return void
     */
    protected static function dispatchInvalidation(
        string $modelClass,
        int|string $id,
        ?string $connection = null,
        ?ConnectionInterface $db = null,
    ): void {
        $conn = $db ?? DB::connection($connection);

        $conn->afterCommit(static function () use ($modelClass, $id, $connection): void {
            if (! FlowFieldCache::usesFlowFields($modelClass)) {
                return;
            }

            FlowFieldCache::invalidateAll($modelClass, $id, $connection);

            if (FlowFieldCache::lastOperationFailed() || ! config('flowfield.auto_warm', false)) {
                return;
            }

            $parent = $connection !== null
                ? $modelClass::on($connection)->find($id)
                : $modelClass::find($id);

            if ($parent instanceof Model) {
                FlowFieldCache::warm($parent);
            }
        });
    }
}
