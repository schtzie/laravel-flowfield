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
     * Discover concrete App\Models\* classes using HasFlowFields under app_path('Models').
     *
     * @return array<int, class-string<Model>>
     */
    protected function discoverModels(): array
    {
        $modelsPath = app_path('Models');

        if (! is_dir($modelsPath)) {
            return [];
        }

        $models = [];

        foreach (File::allFiles($modelsPath) as $file) {
            $className = 'App\\Models\\'.str_replace(
                ['/', '.php'],
                ['\\', ''],
                $file->getRelativePathname()
            );

            if (! class_exists($className)) {
                continue;
            }

            if (FlowFieldCache::usesFlowFields($className) && ! (new ReflectionClass($className))->isAbstract()) {
                $models[] = $className;
            }
        }

        return $models;
    }
}
