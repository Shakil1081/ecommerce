<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Inventory\Services\StockMovementContext;
use App\Modules\Order\Models\Order;
use Illuminate\Support\Facades\DB;

final class CommitStockReservationAction
{
    /**
     * Commit active stock reservations upon order dispatch, fulfilling reserved stock and decrementing physical count.
     */
    public function __invoke(Order $order): void
    {
        app(StockMovementContext::class)->run('shipped', function () use ($order) {
            DB::transaction(function () use ($order): void {
                $reservations = StockReservation::query()
                    ->where('order_id', $order->id)
                    ->where('status', StockReservation::STATUS_RESERVED)
                    ->lockForUpdate()
                    ->get();

                foreach ($reservations as $reservation) {
                    /** @var InventoryStock|null $stock */
                    $stock = InventoryStock::query()
                        ->where('warehouse_id', $reservation->warehouse_id)
                        ->where('product_variant_id', $reservation->product_variant_id)
                        ->lockForUpdate()
                        ->first();

                    if ($stock) {
                        // One save so the stock ledger records the shipment as a single movement.
                        $stock->reserved_quantity -= min($stock->reserved_quantity, $reservation->quantity);
                        $stock->physical_quantity -= min($stock->physical_quantity, $reservation->quantity);
                        $stock->save();
                    }

                    $reservation->update([
                        'status' => StockReservation::STATUS_COMMITTED,
                    ]);
                }
            });

        }, $order->id, $order->order_number);
    }
}
