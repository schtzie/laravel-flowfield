<?php

namespace Schtzie\FlowField\Listeners;

use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;

/**
 * Resets per-request/per-job FlowField state at Laravel Octane and Queue boundaries.
 *
 * Keeps immutable trait and model metadata caches warm while clearing L1 values,
 * pending Laravel 10 retrieved-fallback lists, and (when safe) buffered batch state.
 */
final class ResetFlowFieldState
{
    /**
     * Clear request/job-scoped FlowField caches and pending batch state.
     *
     * On the sync queue driver or inside an active FlowFieldBatch::defer() scope,
     * batch state is preserved so outer request/defer buffers are never discarded.
     *
     * @param  mixed  $event
     * @return void
     */
    public function handle(mixed $event = null): void
    {
        FlowFieldCache::flushL1();
        FlowFieldCache::clearPendingRetrievedFallbacks();

        if (is_object($event) && property_exists($event, 'connectionName') && is_string($event->connectionName)) {
            $driver = config("queue.connections.{$event->connectionName}.driver");

            if ($driver === 'sync' || $event->connectionName === 'sync') {
                return;
            }
        }

        if (FlowFieldBatch::isActive() && is_object($event) && str_starts_with($event::class, 'Illuminate\\Queue\\Events\\')) {
            return;
        }

        FlowFieldBatch::reset();
    }
}
