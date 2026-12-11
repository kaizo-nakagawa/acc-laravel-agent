<?php

namespace Acc\Agent;

use Acc\Agent\Commands\FlushCommand;
use Acc\Agent\Commands\InstallCommand;
use Acc\Agent\Commands\SyncConfigCommand;
use Acc\Agent\Commands\TestCommand;
use Acc\Agent\Http\ApplyControl;
use Acc\Agent\Http\RecordRoute;
use Acc\Agent\Listeners\RecordAuthEvents;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/acc.php', 'acc');

        $this->app->singleton(Spool::class, fn ($app) => new Spool(
            $app['config']['acc.spool_path'],
            (int) $app['config']['acc.spool_max_bytes'],
        ));
        $this->app->singleton(Scrubber::class, fn ($app) => new Scrubber($app['config']['acc.scrub']));
        $this->app->singleton(Transport::class, fn ($app) => new Transport($app->make(Factory::class), $app['config']['acc']));
        $this->app->singleton(RemoteConfig::class, fn ($app) => new RemoteConfig(
            $app->make(Transport::class),
            $app->make('cache.store'),
        ));
        $this->app->singleton(Agent::class, fn ($app) => new Agent(
            $app,
            $app->make(Spool::class),
            $app->make(Scrubber::class),
            $app->make(Transport::class),
            $app['config']['acc'],
        ));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/acc.php' => config_path('acc.php')], 'acc-config');
        $this->loadViewsFrom(resource_path('views/vendor/acc'), 'acc');

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, TestCommand::class, FlushCommand::class, SyncConfigCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('acc:flush')->everyMinute()->withoutOverlapping(5)->runInBackground();
            $schedule->command('acc:sync-config')->everyThirtySeconds()->withoutOverlapping(1);
        });

        // Maintenance and redirects keep working from the cached config even
        // with recording turned off.
        if ($this->app['config']['acc.control.enabled'] && $this->app->bound(Kernel::class)) {
            $this->app->make(Kernel::class)->prependMiddleware(ApplyControl::class);
        }

        $config = $this->app['config']['acc'];
        if (! $config['enabled']) {
            return;
        }

        if ($config['record']['errors']) {
            $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler) {
                if (method_exists($handler, 'reportable')) {
                    $handler->reportable(function (Throwable $e) {
                        $this->app->make(Agent::class)->captureException($e);
                    });
                }
            });
        }

        if ($config['record']['auth']) {
            Event::subscribe(RecordAuthEvents::class);
        }

        if ($config['record']['routes'] && $this->app->bound(Kernel::class)) {
            $this->app->make(Kernel::class)->pushMiddleware(RecordRoute::class);
        }

        $this->app->terminating(function () {
            $agent = $this->app->make(Agent::class);
            if ($agent->shouldSendNow()) {
                $agent->flush();
            }
        });
    }
}
