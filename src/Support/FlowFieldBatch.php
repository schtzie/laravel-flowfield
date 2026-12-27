<?php

namespace Schtzie\FlowField\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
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

        foreach ($entries as $entry) {
            if ($flusher !== null) {
                $flusher($entry['class'], $entry['id'], $entry['connection'], $entry['db']);

                continue;
            }

            static::dispatchInvalidation($entry['class'], $entry['id'], $entry['connection'], $entry['db']);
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
