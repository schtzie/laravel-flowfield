<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /** @var ?callable */
    protected static $flusher = null;

    /**
     * Execute a callback while buffering and deduplicating FlowField invalidations.
     *
     * Supports nested calls and resets internal batch state even if the callback throws.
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

        try {
            return $callback();
        } finally {
            static::$depth--;

            if (static::$depth === 0) {
                static::flushPending();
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
     * Record a target model and record ID for invalidation.
     *
     * Inside defer(), entries are deduplicated and flushed when the outermost scope exits.
     * Outside defer(), the target is invalidated immediately (or after commit on $db).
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
    ): void {
        if (! FlowFieldCache::usesFlowFields($modelClass)) {
            return;
        }

        if (static::isActive()) {
            $key = $modelClass.':'.($connection ?? '').':'.$id;
            static::$pending[$key] = [
                'class' => $modelClass,
                'id' => $id,
                'connection' => $connection,
                'db' => $db,
            ];

            return;
        }

        static::dispatchInvalidation($modelClass, $id, $connection, $db);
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
        if (! FlowFieldCache::usesFlowFields($modelClass)) {
            return;
        }

        $uniqueIds = [];
        $seen = [];

        foreach ($ids as $id) {
            if (! is_int($id) && ! is_string($id)) {
                continue;
            }

            $dedupeKey = (string) $id;

            if (isset($seen[$dedupeKey])) {
                continue;
            }

            $seen[$dedupeKey] = true;
            $uniqueIds[] = $id;
        }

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
     * Reset batch depth, queued invalidations, and custom flusher (useful for Octane or tests).
     *
     * @return void
     */
    public static function reset(): void
    {
        static::$depth = 0;
        static::$pending = [];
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
        static::$flusher = null;

        if ($flusher !== null) {
            foreach ($entries as $entry) {
                $flusher($entry['class'], $entry['id'], $entry['connection'], $entry['db']);
            }

            return;
        }

        /** @var array<string, array{class: class-string<Model>, connection: string|null, db: ConnectionInterface|null, ids: array<int, int|string>}> $groups */
        $groups = [];

        foreach ($entries as $entry) {
            $dbGroupKey = $entry['db'] !== null
                ? 'obj:'.spl_object_id($entry['db'])
                : 'conn:'.($entry['connection'] ?? '');
            $groupKey = $dbGroupKey."\0".$entry['class']."\0".($entry['connection'] ?? '');

            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'class' => $entry['class'],
                    'connection' => $entry['connection'],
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
            $ids = array_values(array_unique($group['ids'], SORT_REGULAR));

            $conn->afterCommit(static function () use ($modelClass, $ids, $connection): void {
                FlowFieldCache::invalidateMany($modelClass, $ids, $connection);

                if (! (bool) config('flowfield.auto_warm', false)) {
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
            FlowFieldCache::invalidateAll($modelClass, $id, $connection);

            if (config('flowfield.auto_warm', false)) {
                $parent = $modelClass::find($id);

                if ($parent instanceof Model) {
                    FlowFieldCache::warm($parent);
                }
            }
        });
    }
}
