<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Observers;

use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\StockMovementContext;
use Illuminate\Support\Facades\Auth;

/**
 * Writes a stock_movements row for every change to physical or reserved stock.
 */
final class InventoryStockObserver
{
    public function __construct(private readonly StockMovementContext $context) {}

    public function created(InventoryStock $stock): void
    {
        $this->record($stock, (int) $stock->physical_quantity, (int) $stock->reserved_quantity);
    }

    public function updated(InventoryStock $stock): void
    {
        $physicalChange = (int) $stock->physical_quantity - (int) $stock->getOriginal('physical_quantity');
        $reservedChange = (int) $stock->reserved_quantity - (int) $stock->getOriginal('reserved_quantity');

        $this->record($stock, $physicalChange, $reservedChange);
    }

    private function record(InventoryStock $stock, int $physicalChange, int $reservedChange): void
    {
        if ($physicalChange === 0 && $reservedChange === 0) {
            return;
        }

        $ctx = $this->context->current();

        StockMovement::create([
            'warehouse_id' => $stock->warehouse_id,
            'product_variant_id' => $stock->product_variant_id,
            'order_id' => $ctx['order_id'],
            'type' => $ctx['type'],
            'physical_change' => $physicalChange,
            'reserved_change' => $reservedChange,
            'physical_after' => (int) $stock->physical_quantity,
            'reserved_after' => (int) $stock->reserved_quantity,
            'reference' => $ctx['reference'],
            'note' => $ctx['note'],
            'user_id' => Auth::id(),
        ]);
    }
}
