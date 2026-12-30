<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Schtzie\FlowField\Support\FlowFieldCache;
use Schtzie\FlowField\Support\FlowFieldCalculator;
use Schtzie\FlowField\Support\FlowFieldDefinition;

/**
 * Lists declared FlowField definitions, resolved runtime defaults, and configuration/deprecation warnings.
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
            $instance = new $class;
            /** @var array<string, FlowFieldDefinition> $definitions */
            $definitions = $instance->getFlowFieldDefinitions();
            $defaultStrategy = config('flowfield.order_by_strategy');
            $globalStrategy = is_string($defaultStrategy) ? $defaultStrategy : 'subquery';
            $seenCacheKeys = [];
            $connectionName = $instance->getConnectionName() ?? (is_string(config('database.default')) ? config('database.default') : 'default');
            $tableName = $instance->getTable();
            $keyName = $instance->getKeyName();
            $prefix = is_string(config('flowfield.cache.prefix')) ? config('flowfield.cache.prefix') : 'flowfield';

            foreach ($definitions as $name => $definition) {
                $cacheKey = $definition->getCacheKeyName();
                $fieldWarnings = $this->collectWarnings(
                    $class,
                    $name,
                    $definition,
                    $seenCacheKeys,
                    $keyName,
                    $prefix,
                    $connectionName,
                    $tableName,
                );
                $seenCacheKeys[$cacheKey][] = $name;
                array_push($warnings, ...$fieldWarnings);

                $effectiveStrategy = ($definition->method === 'lookup' || $definition->ofMany !== null)
                    ? 'subquery'
                    : ($definition->orderByStrategy ?? $globalStrategy);

                $rows[] = [
                    'model' => $class,
                    'field' => $name,
                    'method' => $definition->method,
                    'relation' => $definition->relation,
                    'column' => $definition->column,
                    'distinct' => $definition->distinct,
                    'of_many' => $definition->ofMany,
                    'ttl' => FlowFieldCache::resolveTtl($definition->ttl),
                    'order_by_strategy' => $effectiveStrategy,
                    'cache_key' => $cacheKey,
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
     * Collect configuration and v2.0-deferred definition warnings without throwing on model boot.
     *
     * @param  string  $modelClass
     * @param  string  $fieldName
     * @param  FlowFieldDefinition  $definition
     * @param  array<string, array<int, string>>  $seenCacheKeys
     * @param  string  $keyName
     * @param  string  $prefix
     * @param  string  $connectionName
     * @param  string  $tableName
     * @return array<int, string>
     */
    protected function collectWarnings(
        string $modelClass,
        string $fieldName,
        FlowFieldDefinition $definition,
        array $seenCacheKeys = [],
        string $keyName = 'id',
        string $prefix = 'flowfield',
        string $connectionName = 'default',
        string $tableName = '',
    ): array {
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

        if ($definition->method === 'count' && $definition->distinct && $definition->column === '*') {
            $warnings[] = "[warning] {$modelClass}.{$fieldName}: 'count' with 'distinct: true' and column '*' is ignored because COUNT(DISTINCT *) is invalid SQL; specify an explicit column name.";
        }

        $cacheKey = $definition->getCacheKeyName();
        if (isset($seenCacheKeys[$cacheKey])) {
            $colliding = implode(', ', $seenCacheKeys[$cacheKey]);
            $warnings[] = "[warning] {$modelClass}.{$fieldName}: duplicate cacheKey '{$cacheKey}' collides with field(s): {$colliding}.";
        }

        if (! method_exists($modelClass, $definition->relation)) {
            $warnings[] = "[warning] {$modelClass}.{$fieldName}: relation method '{$definition->relation}()' does not exist on {$modelClass}.";
        }

        if ($definition->ofMany !== null) {
            try {
                FlowFieldCalculator::resolveOfManyColumns($definition->ofMany, $definition->column, $keyName);
            } catch (InvalidArgumentException $e) {
                $warnings[] = "[warning] {$modelClass}.{$fieldName}: invalid ofMany selector ({$e->getMessage()}).";
            }
        }

        // Conservative worst-case encoded key estimate (17-char epochs + 36-char UUID id + separators).
        $estimatedLength = strlen(FlowFieldCache::encodeSegment($prefix))
            + 1 + 17
            + 1 + strlen(FlowFieldCache::encodeSegment($connectionName))
            + 1 + strlen(FlowFieldCache::encodeSegment($tableName))
            + 1 + 36
            + 1 + 17
            + 1 + strlen(FlowFieldCache::encodeSegment($cacheKey));
        if ($estimatedLength > 220) {
            $warnings[] = "[warning] {$modelClass}.{$fieldName}: estimated cache key length ({$estimatedLength} bytes) exceeds 220 bytes and may hit Memcached's 250-byte limit.";
        }

        return $warnings;
    }
}
