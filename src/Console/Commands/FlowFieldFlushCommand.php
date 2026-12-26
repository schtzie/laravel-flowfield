<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Database\Eloquent\Collection;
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
        $modelClass = $this->argument('model');
        $id = $this->option('id');

        if ($modelClass) {
            return $this->flushModel($modelClass, $id);
        }

        if ($id !== null && $id !== '') {
            $this->error('You must specify a model when using --id.');

            return self::FAILURE;
        }

        $models = $this->discoverModels();

        if (empty($models)) {
            $this->info('No models with HasFlowFields trait found.');

            return self::SUCCESS;
        }

        $exitCode = self::SUCCESS;

        foreach ($models as $model) {
            if ($this->flushModel($model, null) !== self::SUCCESS) {
                $exitCode = self::FAILURE;
            }
        }

        if ($exitCode === self::SUCCESS) {
            $this->info('All FlowField caches flushed.');
        }

        return $exitCode;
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

        if ($id !== null && $id !== '') {
            FlowFieldCache::invalidateAll($modelClass, $id);
            $this->info("Flushed FlowFields for {$modelClass} #{$id}.");

            return self::SUCCESS;
        }

        $this->info("Flushing FlowFields for {$modelClass}...");

        $keyName = (new $modelClass)->getKeyName();

        $modelClass::query()->select($keyName)->chunkById(200, function (Collection $records) use ($modelClass): void {
            foreach ($records as $record) {
                FlowFieldCache::invalidateAll($modelClass, $record->getKey(), $record->getConnectionName());
            }
        });

        $this->info("Flushed all FlowField caches for {$modelClass}.");

        return self::SUCCESS;
    }
}
