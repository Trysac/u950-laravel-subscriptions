<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions\Laravel;

use Illuminate\Support\ServiceProvider;
use Trysac\LaravelSubscriptions\ClockInterface;
use Trysac\LaravelSubscriptions\SystemClock;

/**
 * Registers the tables, the clock and the billing:run command. The application binds its PaymentGateway.
 */
final class BillingServiceProvider extends ServiceProvider
{
    /**
     * Registers the services.
     */
    public function register(): void
    {
        $this->app->bindIf(ClockInterface::class, SystemClock::class);
    }

    /**
     * Loads the migrations and the command.
     */
    public function boot(): void
    {
        $migrations = dirname(__DIR__, 2) . '/database/migrations';
        $this->loadMigrationsFrom($migrations);
        if ($this->app->runningInConsole()) {
            $this->publishesMigrations([$migrations => $this->app->databasePath('migrations')], 'billing-migrations');
            $this->commands([RunBillingCommand::class]);
        }
    }
}
