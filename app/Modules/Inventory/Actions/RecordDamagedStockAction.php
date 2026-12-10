<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\StockMovementContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes off damaged units: they leave physical stock and are logged in the
 * stock ledger as "damaged". Only unreserved (available) units can be written
 * off, so pending orders keep their stock.
 */
final class RecordDamagedStockAction
{
    public function __invoke(
        int $warehouseId,
        string $variantId,
        int $quantity,
        ?string $note = null,
        ?int $orderId = null,
        ?string $reference = null,
    ): InventoryStock {
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Damaged quantity must be at least 1.']);
        }

        return app(StockMovementContext::class)->run(StockMovement::TYPE_DAMAGED, function () use ($warehouseId, $variantId, $quantity): InventoryStock {
            return DB::transaction(function () use ($warehouseId, $variantId, $quantity): InventoryStock {
                /** @var InventoryStock|null $stock */
                $stock = InventoryStock::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_variant_id', $variantId)
                    ->lockForUpdate()
                    ->first();

                $available = $stock ? max(0, $stock->physical_quantity - $stock->reserved_quantity) : 0;

                if ($stock === null || $quantity > $available) {
                    throw ValidationException::withMessages([
                        'quantity' => "Only {$available} available unit(s) in this warehouse can be marked damaged.",
                    ]);
                }

                $stock->physical_quantity -= $quantity;
                $stock->save();

                return $stock;
            });
        }, $orderId, $reference, $note);
    }
}
