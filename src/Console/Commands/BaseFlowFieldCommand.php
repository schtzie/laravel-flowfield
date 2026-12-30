<?php

namespace Schtzie\FlowField\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use Schtzie\FlowField\Support\FlowFieldCache;

/**
 * Shared Artisan command base providing concrete HasFlowFields model validation
 * and App\Models discovery under app_path('Models').
 */
abstract class BaseFlowFieldCommand extends Command
{
    /**
     * Run a callback for the model argument or every discovered HasFlowFields model.
     *
     * @param  callable(string, ?string): int  $callback
     * @param  ?string  $successMessage
     * @return int
     */
    protected function runForModels(callable $callback, ?string $successMessage = null): int
    {
        $rawModel = $this->argument('model');
        $modelClass = is_string($rawModel) ? $rawModel : null;
        $rawId = $this->option('id');
        $id = is_string($rawId) || is_int($rawId) ? (string) $rawId : null;

        if ($modelClass !== null && $modelClass !== '') {
            return $callback($modelClass, $id);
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
            if ($callback($model, null) !== self::SUCCESS) {
                $exitCode = self::FAILURE;
            }
        }

        if ($exitCode === self::SUCCESS && $successMessage !== null) {
            $this->info($successMessage);
        }

        return $exitCode;
    }

    /**
     * Verify that the class exists, extends Model, is concrete, and uses HasFlowFields.
     *
     * @param  string  $modelClass
     * @return bool
     */
    protected function validateModelClass(string $modelClass): bool
    {
        if (! class_exists($modelClass)) {
            $this->error("Model class {$modelClass} not found.");

            return false;
        }

        if (! is_subclass_of($modelClass, Model::class) || (new ReflectionClass($modelClass))->isAbstract()) {
            $this->error("Class {$modelClass} must be a concrete Eloquent model.");

            return false;
        }

        if (! FlowFieldCache::usesFlowFields($modelClass)) {
            $this->error("Model {$modelClass} does not use the HasFlowFields trait.");

            return false;
        }

        return true;
    }

    /**
     * Discover concrete Eloquent models using HasFlowFields under configured flowfield.model_paths
     * (defaulting at runtime to App\Models under app_path('Models')).
     *
     * @return array<int, class-string<Model>>
     */
    protected function discoverModels(): array
    {
        $configuredPaths = config('flowfield.model_paths', []);
        $paths = is_array($configuredPaths) && ! empty($configuredPaths)
            ? $configuredPaths
            : ['App\\Models\\' => app_path('Models')];

        $models = [];

        foreach ($paths as $namespace => $dir) {
            if (! is_string($namespace) || ! is_string($dir) || $dir === '') {
                continue;
            }

            $realDir = realpath($dir);

            if ($realDir === false || ! is_dir($realDir)) {
                continue;
            }

            $prefix = rtrim($namespace, '\\').'\\';

            foreach (File::allFiles($realDir) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = str_replace('\\', '/', $file->getRelativePathname());
                $withoutExt = str_ends_with($relative, '.php') ? substr($relative, 0, -4) : $relative;
                $className = $prefix.str_replace('/', '\\', $withoutExt);

                if (! class_exists($className)) {
                    continue;
                }

                if (FlowFieldCache::usesFlowFields($className)
                    && is_subclass_of($className, Model::class)
                    && ! (new ReflectionClass($className))->isAbstract()
                ) {
                    $models[] = $className;
                }
            }
        }

        return array_values(array_unique($models));
    }
}
