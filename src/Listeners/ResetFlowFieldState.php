<?php

namespace Schtzie\FlowField\Listeners;

use Schtzie\FlowField\Support\FlowFieldBatch;
use Schtzie\FlowField\Support\FlowFieldCache;

/**
 * Resets per-request FlowField state at Laravel Octane operation boundaries.
 *
 * Keeps immutable trait and model metadata caches warm while clearing L1 values,
 * buffered batch invalidations, and pending Laravel 10 retrieved-fallback lists.
 */
final class ResetFlowFieldState
{
    /**
     * Clear request-scoped FlowField caches and pending batch state.
     *
     * @param  mixed  $event
     * @return void
     */
    public function handle(mixed $event = null): void
    {
        FlowFieldCache::flushL1();
        FlowFieldCache::clearPendingRetrievedFallbacks();
        FlowFieldBatch::reset();
    }
}
