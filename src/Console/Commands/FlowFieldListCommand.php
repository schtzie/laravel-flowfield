<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Database\Eloquent\Model;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldDefinition;

/**
 * Lists declared FlowField definitions, resolved runtime defaults, and v2.0 deprecation warnings.
 */
class FlowFieldListCommand extends BaseFlowFieldCommand
{
    protected $signature = 'flowfield:list
                            {model? : Optional model class to inspect}
                            {--json : Output definitions and warnings as JSON}';

    protected $description = 'List declared FlowField definitions and configuration warnings';

    /**
     * Execute flowfield:list for one model argument or all discovered HasFlowFields models.
     *
     * @return int
     */
    public function handle(): int
    {
        $rawModel = $this->argument('model');
        $modelClass = is_string($rawModel) && $rawModel !== '' ? $rawModel : null;

        if ($modelClass !== null) {
            if (! $this->validateModelClass($modelClass)) {
                return self::FAILURE;
            }

            /** @var array<int, class-string<Model>> $models */
            $models = [$modelClass];
        } else {
            $models = $this->discoverModels();
        }

        $rows = [];
        $warnings = [];

        foreach ($models as $class) {
            /** @var array<string, FlowFieldDefinition> $definitions */
            $definitions = (new $class)->getFlowFieldDefinitions();
            $defaultStrategy = config('flowfield.order_by_strategy');
            $globalStrategy = is_string($defaultStrategy) ? $defaultStrategy : 'subquery';

            foreach ($definitions as $name => $definition) {
                $fieldWarnings = $this->collectWarnings($class, $name, $definition);
                array_push($warnings, ...$fieldWarnings);

                $rows[] = [
                    'model' => $class,
                    'field' => $name,
                    'method' => $definition->method,
                    'relation' => $definition->relation,
                    'column' => $definition->column,
                    'distinct' => $definition->distinct,
                    'of_many' => $definition->ofMany,
                    'ttl' => FlowFieldCache::resolveTtl($definition->ttl),
                    'order_by_strategy' => $definition->orderByStrategy ?? $globalStrategy,
                    'cache_key' => $definition->getCacheKeyName(),
                    'where' => $definition->where,
                    'warnings' => $fieldWarnings,
                ];
            }
        }

        if ((bool) $this->option('json')) {
            $encoded = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $this->line($encoded !== false ? $encoded : '[]');

            return self::SUCCESS;
        }

        if (empty($rows)) {
            $this->info('No FlowField definitions found.');

            return self::SUCCESS;
        }

        $tableRows = array_map(static function (array $row): array {
            $ofMany = $row['of_many'];
            $ofManyLabel = is_array($ofMany)
                ? json_encode($ofMany)
                : (is_string($ofMany) ? $ofMany : '-');

            return [
                $row['model'],
                $row['field'],
                $row['method'],
                $row['relation'],
                $row['column'],
                $row['distinct'] ? 'yes' : 'no',
                $ofManyLabel !== false ? $ofManyLabel : '-',
                $row['ttl'] === null ? 'forever' : (string) $row['ttl'],
                $row['order_by_strategy'],
                $row['cache_key'],
                empty($row['where']) ? '-' : (string) json_encode($row['where']),
            ];
        }, $rows);

        $this->table(
            ['Model', 'Field', 'Method', 'Relation', 'Column', 'Distinct', 'OfMany', 'TTL', 'OrderBy', 'CacheKey', 'Where'],
            $tableRows,
        );

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }

    /**
     * Collect v2.0-deferred definition warnings without throwing on model boot in v1.3.0.
     *
     * @param  string  $modelClass
     * @param  string  $fieldName
     * @param  FlowFieldDefinition  $definition
     * @return array<int, string>
     */
    protected function collectWarnings(string $modelClass, string $fieldName, FlowFieldDefinition $definition): array
    {
        $warnings = [];

        if ($definition->method === 'lookup' && $definition->column === '*') {
            $warnings[] = "[v2.0 deprecation] {$modelClass}.{$fieldName}: 'lookup' with column '*' will be rejected in v2.0; specify an explicit column name.";
        }

        if ($definition->distinct && in_array($definition->method, ['min', 'max', 'exists', 'doesnt_exist', 'lookup'], true)) {
            $warnings[] = "[v2.0 deprecation] {$modelClass}.{$fieldName}: 'distinct: true' is ignored on method '{$definition->method}' and will be rejected in v2.0.";
        }

        if (in_array($definition->method, ['sum', 'avg', 'average'], true) && $definition->column === '*') {
            $warnings[] = "[v2.0 deprecation] {$modelClass}.{$fieldName}: method '{$definition->method}' with column '*' is deprecated and will be rejected in v2.0; specify a numeric column name.";
        }

        return $warnings;
    }
}
