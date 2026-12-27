<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldDefinition;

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
        $rawField = $this->option('field');
        $field = is_string($rawField) ? $rawField : null;

        return $this->runForModels(
            fn (string $model, ?string $id): int => $this->warmModel($model, $id, $field),
        );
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

        /** @var class-string<Model> $modelClass */
        /** @var Model $instance */
        $instance = new $modelClass;
        /** @var array<string, FlowFieldDefinition> $definitions */
        $definitions = $instance->getFlowFieldDefinitions();
        $hasField = $field !== null && $field !== '';

        if ($hasField) {
            if (! isset($definitions[$field])) {
                $this->error("FlowField '{$field}' does not exist on {$modelClass}.");

                return self::FAILURE;
            }

            if (FlowFieldCache::resolveTtl($definitions[$field]->ttl) === 0) {
                $this->info("Skipped no-cache FlowField '{$field}' (ttl: 0) on {$modelClass}.");

                return self::SUCCESS;
            }
        }

        $fields = $hasField ? [$field] : null;

        /** @var Builder<Model> $query */
        $query = $instance->newQuery();

        if ($id !== null && $id !== '') {
            $model = $query->find($id);

            if (! $model instanceof Model) {
                $this->error("Record {$id} not found in {$modelClass}.");

                return self::FAILURE;
            }

            FlowFieldCache::warm($model, $fields);
            $this->info("Warmed FlowFields for {$modelClass} #{$id}.");

            return self::SUCCESS;
        }

        $this->info("Warming FlowFields for {$modelClass}...");

        $total = $query->count();
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->chunkById(200, function (Collection $records) use ($bar, $fields): void {
            FlowFieldCache::warmBatch($records, $fields);
            $bar->advance($records->count());
        });

        $bar->finish();
        $this->newLine();
        $this->info('Done.');

        return self::SUCCESS;
    }
}
