<?php

namespace Schtzie\FlowField;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Schtzie\FlowField\Console\Commands\FlowFieldFlushCommand;
use Schtzie\FlowField\Console\Commands\FlowFieldListCommand;
use Schtzie\FlowField\Console\Commands\FlowFieldWarmCommand;
use Schtzie\FlowField\Listeners\ResetFlowFieldState;

/**
 * Registers default FlowField configuration, the publishable config tag,
 * and Artisan cache management commands when running in the console.
 */
class FlowFieldServiceProvider extends ServiceProvider
{
    /**
     * Merge package defaults into the application's flowfield config namespace.
     *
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
                FlowFieldListCommand::class,
            ]);
        }

        $this->registerOctaneListeners();
    }

    /**
     * Register ResetFlowFieldState on Laravel Octane lifecycle events when Octane is installed.
     *
     * @return void
     */
    protected function registerOctaneListeners(): void
    {
        $events = [
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\TaskReceived',
            'Laravel\Octane\Events\TickReceived',
            'Laravel\Octane\Events\OperationTerminated',
        ];

        $dispatcher = $this->app->make(Dispatcher::class);

        foreach ($events as $event) {
            if (class_exists($event)) {
                $dispatcher->listen($event, ResetFlowFieldState::class);
            }
        }
    }
}
