<?php

namespace Schtzie\FlowField;

use Illuminate\Support\ServiceProvider;
use Schtzie\FlowField\Console\Commands\FlowFieldFlushCommand;
use Schtzie\FlowField\Console\Commands\FlowFieldWarmCommand;

/**
 * Registers default FlowField configuration, the publishable config tag,
 * and Artisan cache management commands when running in the console.
 */
class FlowFieldServiceProvider extends ServiceProvider
{
    /**
     * Merge package defaults into the application's flowfield config namespace.
     */
    /**
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/flowfield.php', 'flowfield');
    }

    /**
     * Publish config/flowfield.php under 'flowfield-config' and register warm/flush commands in console mode.
     *
     * @return void
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/flowfield.php' => config_path('flowfield.php'),
            ], 'flowfield-config');

            $this->commands([
                FlowFieldWarmCommand::class,
                FlowFieldFlushCommand::class,
            ]);
        }
    }
}
