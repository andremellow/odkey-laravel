<?php

namespace Odkey\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Odkey\Laravel\Console\InstallCommand;
use Odkey\Laravel\Console\PersonCommand;
use Odkey\Laravel\Console\RegisterCommand;
use Odkey\Laravel\Console\RegisterLinkedCommand;
use Odkey\Laravel\Console\SyncCommand;
use Odkey\Laravel\Http\Middleware\RequireApproval;

class OdkeyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/odkey.php', 'odkey');

        // One instance per app: a package that also uses odkey (installed in the same app) shares it.
        $this->app->singleton(Odkey::class, fn ($app) => new Odkey(
            $app->make(Factory::class),
            $app['cache']->store($app['config']->get('odkey.cache_store')),
            $app['encrypter'],
            $app['config']->get('odkey'),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'odkey');
        $this->app->make(Router::class)->aliasMiddleware('odkey.approve', RequireApproval::class);

        if (config('odkey.routes.enabled')) {
            Route::prefix(config('odkey.routes.prefix'))
                ->middleware(config('odkey.routes.middleware'))
                ->name('odkey.')
                ->group(__DIR__.'/../routes/odkey.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, RegisterCommand::class, PersonCommand::class, RegisterLinkedCommand::class, SyncCommand::class]);
            // Only an app installed with a code runs it. A failure here must not stop the app's other tasks.
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('odkey:sync')
                ->everyMinute()->withoutOverlapping(10)->onOneServer()
                ->when(fn () => rescue(fn () => $this->app->make(Odkey::class)->isConnected(), false)));
            $this->publishes([__DIR__.'/../config/odkey.php' => config_path('odkey.php')], 'odkey-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'odkey-migrations');
        }
    }
}
