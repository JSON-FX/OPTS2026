<?php

namespace App\Providers;

use App\Models\User;
use App\Services\EndorsementService;
use App\Services\ProcurementBusinessRules;
use App\Services\ReferenceNumberService;
use App\Services\WorkflowService;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ReferenceNumberService::class, function ($app) {
            /** @var DatabaseManager $databaseManager */
            $databaseManager = $app->make(DatabaseManager::class);

            return new ReferenceNumberService($databaseManager->connection());
        });

        $this->app->singleton(ProcurementBusinessRules::class);

        $this->app->singleton(WorkflowService::class);

        $this->app->singleton(EndorsementService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('process-transactions', fn (User $user): bool => $user->canProcessTransactions());
        Gate::define('administer-opts', fn (User $user): bool => $user->canAdminister());

        Vite::prefetch(concurrency: 3);
    }
}
