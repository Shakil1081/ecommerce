<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\StockMovementContext;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use Illuminate\Support\Facades\DB;

final class RestockReturnedOrderAction
{
    /**
     * Restock a fully returned order back into warehouse inventory.
     *
     * Units already received through an earlier partial return
     * (order_items.returned_quantity) are skipped so they are not restocked twice.
     */
    public function __invoke(Order $order): void
    {
        app(StockMovementContext::class)->run('returned', function () use ($order) {
            DB::transaction(function () use ($order): void {
                $items = OrderItem::query()->where('order_id', $order->id)->lockForUpdate()->get();

                /** @var array<string, int> $remaining variant id => units still to restock */
                $remaining = [];
                foreach ($items as $item) {
                    $left = max(0, $item->quantity - $item->returned_quantity);
                    $remaining[$item->product_variant_id] = ($remaining[$item->product_variant_id] ?? 0) + $left;
                }

                $take = function (string $variantId, int $wanted) use (&$remaining): int {
                    $qty = min($wanted, $remaining[$variantId] ?? 0);
                    $remaining[$variantId] = ($remaining[$variantId] ?? 0) - $qty;

                    return $qty;
                };

                $reservations = StockReservation::query()
                    ->where('order_id', $order->id)
                    ->whereIn('status', [StockReservation::STATUS_COMMITTED, StockReservation::STATUS_RESERVED])
                    ->lockForUpdate()
                    ->get();

                // 1. Committed: stock left the warehouse when handed to courier, so add it back.
                $committed = $reservations->where('status', StockReservation::STATUS_COMMITTED);
                // 2. Reserved: stock never left, so just release the hold.
                $reserved = $reservations->where('status', StockReservation::STATUS_RESERVED);

                if ($committed->isNotEmpty() || $reserved->isNotEmpty()) {
                    foreach ($committed as $reservation) {
                        $qty = $take((string) $reservation->product_variant_id, (int) $reservation->quantity);
                        if ($qty > 0) {
                            $this->stockRow($reservation->warehouse_id, (string) $reservation->product_variant_id)
                                ?->increment('physical_quantity', $qty);
                        }
                        $reservation->update(['status' => StockReservation::STATUS_RELEASED]);
                    }

                    foreach ($reserved as $reservation) {
                        $qty = $take((string) $reservation->product_variant_id, (int) $reservation->quantity);
                        $stock = $this->stockRow($reservation->warehouse_id, (string) $reservation->product_variant_id);
                        if ($qty > 0 && $stock) {
                            $stock->decrement('reserved_quantity', min($stock->reserved_quantity, $qty));
                        }
                        $reservation->update(['status' => StockReservation::STATUS_RELEASED]);
                    }
                } else {
                    // 3. Fallback: no reservations recorded, restock into the primary active warehouse.
                    $warehouseId = Warehouse::query()->where('is_active', true)->orderByDesc('is_primary')->orderBy('id')->value('id');
                    if ($warehouseId !== null) {
                        foreach ($remaining as $variantId => $qty) {
                            if ($qty > 0) {
                                $this->stockRow($warehouseId, (string) $variantId)?->increment('physical_quantity', $qty);
                            }
                        }
                    }
                }

                foreach ($items as $item) {
                    if ($item->returned_quantity !== $item->quantity) {
                        $item->update(['returned_quantity' => $item->quantity]);
                    }
                }
            });

        }, $order->id, $order->order_number);
    }

    private function stockRow(int|string $warehouseId, string $variantId): ?InventoryStock
    {
        return InventoryStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $variantId)
            ->lockForUpdate()
            ->first();
    }
}
