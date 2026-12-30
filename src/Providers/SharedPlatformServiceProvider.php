<?php

declare(strict_types=1);

namespace Maya\Platform\Providers;

use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\ServiceProvider;
use Maya\Platform\Console\Commands\ApplyMayaAppsViews;
use Maya\Platform\Console\Commands\GenerateSeedersFromDatabase;

class SharedPlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 2).'/config/maya-views.php', 'maya-views');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // Los que vacían la base. No DB::prohibitDestructiveCommands(): bloquearía también
            // migrate:rollback, que hace falta para volver atrás un despliegue.
            FreshCommand::prohibit($this->app->isProduction());
            WipeCommand::prohibit($this->app->isProduction());

            $this->commands([
                GenerateSeedersFromDatabase::class,
                ApplyMayaAppsViews::class,
            ]);
        }
    }
}
