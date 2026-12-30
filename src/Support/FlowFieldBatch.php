<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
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
                static::propagateRelayTargets($modelClass, $id, $effectiveConnection, $db);
            }

            return;
        }

        if ($hasFlowFields) {
            static::dispatchInvalidation($modelClass, $id, $effectiveConnection, $db);
        }

        if ($propagate && $canPropagate) {
            static::defer(static function () use ($modelClass, $id, $effectiveConnection, $db): void {
                static::propagateRelayTargets($modelClass, $id, $effectiveConnection, $db);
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
        $entries = static::$pending;
        $flusher = static::$flusher;

        static::$pending = [];
        static::$propagated = [];
        static::$flusher = null;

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
     * Propagate direct/multi-hop parent targets for a pure-relay or InvalidatesFlowFields model
     * recorded via FlowFieldBatch::record() / recordMany().
     *
     * @param  class-string<Model>  $modelClass
     * @param  int|string  $id
     * @param  ?string  $connection
     * @param  ?ConnectionInterface  $db
     * @return void
     */
    protected static function propagateRelayTargets(
        string $modelClass,
        int|string $id,
        ?string $connection,
        ?ConnectionInterface $db,
    ): void {
        $rawMaxDepth = config('flowfield.max_invalidation_depth', 5);
        $maxDepth = max(0, is_numeric($rawMaxDepth) ? (int) $rawMaxDepth : 5);

        if ($maxDepth === 0) {
            return;
        }

        $instance = new $modelClass;
        if ($connection !== null) {
            $instance->setConnection($connection);
        }

        if (! method_exists($instance, 'propagateAncestorsFromBatch')) {
            return;
        }

        $instance->propagateAncestorsFromBatch($modelClass, $id, $connection, $db ?? DB::connection($connection), 1);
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
