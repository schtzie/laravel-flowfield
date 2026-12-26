<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Database\Eloquent\Collection;
use Schtzie\FlowField\Support\FlowFieldCache;

/**
 * Precomputes and caches FlowField values for discovered models or a targeted model,
 * record ID, and optional field name (skipping no-cache ttl: 0 fields).
 */
class FlowFieldWarmCommand extends BaseFlowFieldCommand
{
    protected $signature = 'flowfield:warm
                            {model? : The model class to warm (e.g. App\\Models\\Customer)}
                            {--id= : Warm a specific record by ID}
                            {--field= : Warm a specific field only}';

    protected $description = 'Warm FlowField cache for all or specific models';

    /**
     * Execute flowfield:warm for a single model argument or all discovered App\Models classes.
     *
     * @return int
     */
    public function handle(): int
    {
        $modelClass = $this->argument('model');
        $id = $this->option('id');
        $field = $this->option('field');

        if ($modelClass) {
            return $this->warmModel($modelClass, $id, $field);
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
            if ($this->warmModel($model, null, $field) !== self::SUCCESS) {
                $exitCode = self::FAILURE;
            }
        }

        return $exitCode;
    }

    /**
     * Validate options and warm cache entries for one record ID or chunk through the table in batches of 200.
     *
     * @param  string  $modelClass
     * @param  ?string  $id
     * @param  ?string  $field
     * @return int
     */
    protected function warmModel(string $modelClass, ?string $id, ?string $field): int
    {
        if (! $this->validateModelClass($modelClass)) {
            return self::FAILURE;
        }

        $definitions = $modelClass::getFlowFieldDefinitions();
        $hasField = $field !== null && $field !== '';

        if ($hasField) {
            if (! isset($definitions[$field])) {
                $this->error("FlowField '{$field}' does not exist on {$modelClass}.");

                return self::FAILURE;
            }

            if ($definitions[$field]->ttl === 0) {
                $this->info("Skipped no-cache FlowField '{$field}' (ttl: 0) on {$modelClass}.");

                return self::SUCCESS;
            }
        }

        $fields = $hasField ? [$field] : null;

        if ($id !== null && $id !== '') {
            $model = $modelClass::find($id);

            if (! $model) {
                $this->error("Record {$id} not found in {$modelClass}.");

                return self::FAILURE;
            }

            FlowFieldCache::warm($model, $fields);
            $this->info("Warmed FlowFields for {$modelClass} #{$id}.");

            return self::SUCCESS;
        }

        $this->info("Warming FlowFields for {$modelClass}...");

        $total = $modelClass::query()->count();
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $modelClass::query()->chunkById(200, function (Collection $records) use ($bar, $fields): void {
            foreach ($records as $record) {
                FlowFieldCache::warm($record, $fields);
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info('Done.');

        return self::SUCCESS;
    }
}
