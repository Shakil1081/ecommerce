<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Providers;

use App\Modules\Inventory\Commands\ReleaseExpiredReservationsCommand;
use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Observers\InventoryStockObserver;
use App\Modules\Inventory\Services\StockMovementContext;
use Illuminate\Support\ServiceProvider;

final class InventoryServiceProvider extends ServiceProvider
{
    /**
     * Register any module services.
     */
    public function register(): void
    {
        $this->app->scoped(StockMovementContext::class);
    }

    /**
     * Bootstrap any module services.
     */
    public function boot(): void
    {
        InventoryStock::observe(InventoryStockObserver::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                ReleaseExpiredReservationsCommand::class,
            ]);
        }
    }
}
