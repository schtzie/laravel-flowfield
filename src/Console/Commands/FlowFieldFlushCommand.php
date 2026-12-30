<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Schtzie\FlowField\Support\FlowFieldCache;

/**
 * Invalidates cached FlowField entries for discovered models or a targeted model
 * and optional record ID without wiping unrelated cache store keys.
 */
class FlowFieldFlushCommand extends BaseFlowFieldCommand
{
    protected $signature = 'flowfield:flush
                            {model? : The model class to flush (e.g. App\\Models\\Customer)}
                            {--id= : Flush a specific record by ID}';

    protected $description = 'Flush cached FlowField values';

    /**
     * Execute flowfield:flush for a single model argument or all discovered App\Models classes.
     *
     * @return int
     */
    public function handle(): int
    {
        return $this->runForModels(
            fn (string $model, ?string $id): int => $this->flushModel($model, $id),
            'All FlowField caches flushed.',
        );
    }

    /**
     * Invalidate FlowField caches for one record ID or chunk through all primary keys in batches of 200.
     *
     * @param  string  $modelClass
     * @param  ?string  $id
     * @return int
     */
    protected function flushModel(string $modelClass, ?string $id): int
    {
        if (! $this->validateModelClass($modelClass)) {
            return self::FAILURE;
        }

        /** @var class-string<Model> $modelClass */
        if ($id !== null && $id !== '') {
            FlowFieldCache::invalidateAll($modelClass, $id);
            $this->info("Flushed FlowFields for {$modelClass} #{$id}.");

            return self::SUCCESS;
        }

        $this->info("Flushing FlowFields for {$modelClass}...");

        /** @var Model $instance */
        $instance = new $modelClass;
        $keyName = $instance->getKeyName();
        $connection = $instance->getConnectionName();
        $connectionName = is_string($connection) ? $connection : null;

        /** @var Builder<Model> $query */
        $query = $instance->newQuery();
        $completed = $query->select($keyName)->chunkById(200, function (Collection $records) use ($modelClass, $connectionName): bool {
            $ids = [];

            foreach ($records as $record) {
                if (! $record instanceof Model) {
                    continue;
                }

                $key = $record->getKey();
                if (is_int($key) || is_string($key)) {
                    $ids[] = $key;
                }
            }

            if ($ids === []) {
                return true;
            }

            // Read-only existence check avoids minting permanent epochs for uncached cold rows.
            $existingIds = FlowFieldCache::filterExistingEpochIds($modelClass, $ids, $connectionName);

            if ($existingIds === null) {
                return false;
            }

            if ($existingIds === []) {
                return true;
            }

            FlowFieldCache::invalidateMany($modelClass, $existingIds, $connectionName);

            return ! FlowFieldCache::lastOperationFailed();
        });

        if (! $completed) {
            $this->warn("Aborted flushing {$modelClass} due to a cache store failure.");

            return self::FAILURE;
        }

        $this->info("Flushed all FlowField caches for {$modelClass}.");

        return self::SUCCESS;
    }
}
