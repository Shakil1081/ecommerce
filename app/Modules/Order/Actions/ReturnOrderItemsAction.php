<?php

declare(strict_types=1);

namespace App\Modules\Order\Actions;

use App\Models\User;
use App\Modules\Inventory\Actions\RecordDamagedStockAction;
use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\StockMovementContext;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use App\Modules\Order\Models\OrderStatusHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Receives a full or partial return entered by staff (no scanner needed).
 *
 * Each returned unit goes back into physical stock and is counted on its order
 * line (order_items.returned_quantity). When every unit of the order has come
 * back, the order moves to "returned"; a partial return keeps the current status
 * and is recorded in the order's status history.
 *
 * Units reported as damaged are restocked and then written off straight away,
 * so the ledger shows both the return and the damage.
 */
final class ReturnOrderItemsAction
{
    public const RETURNABLE_STATUSES = [
        Order::STATUS_HANDED_TO_COURIER,
        Order::STATUS_OUT_FOR_DELIVERY,
        Order::STATUS_DELIVERED,
    ];

    public function __construct(
        private readonly TransitionOrderStatusAction $transition,
        private readonly RecordDamagedStockAction $recordDamaged,
    ) {}

    /**
     * @param  array<int|string, int>  $quantities  order_item id => units coming back now
     * @param  array<int|string, int>  $damaged  order_item id => how many of those units are damaged
     * @return array{units_returned: int, units_damaged: int, fully_returned: bool}
     */
    public function __invoke(Order $order, array $quantities, ?User $user = null, ?string $reason = null, array $damaged = []): array
    {
        return app(StockMovementContext::class)->run('returned', function () use ($order, $quantities, $user, $reason, $damaged) {
            return DB::transaction(function () use ($order, $quantities, $user, $reason, $damaged): array {
                /** @var Order $order */
                $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

                if (! in_array($order->status, self::RETURNABLE_STATUSES, true)) {
                    throw ValidationException::withMessages([
                        'items' => "Order {$order->order_number} is {$order->status}. Only shipped or delivered orders can be returned; cancel unshipped orders instead.",
                    ]);
                }

                $items = OrderItem::query()->where('order_id', $order->id)->lockForUpdate()->get()->keyBy('id');
                $unitsReturned = 0;
                $unitsDamaged = 0;
                $lines = [];

                foreach ($quantities as $itemId => $qty) {
                    $qty = (int) $qty;
                    if ($qty <= 0) {
                        continue;
                    }

                    /** @var OrderItem|null $item */
                    $item = $items->get((int) $itemId);
                    if ($item === null) {
                        throw ValidationException::withMessages(['items' => 'One of the selected items does not belong to this order.']);
                    }

                    $remaining = $item->quantity - $item->returned_quantity;
                    if ($qty > $remaining) {
                        throw ValidationException::withMessages([
                            'items' => "{$item->product_name} ({$item->sku}): only {$remaining} unit(s) left to return.",
                        ]);
                    }

                    $damagedQty = max(0, (int) ($damaged[$itemId] ?? 0));
                    if ($damagedQty > $qty) {
                        throw ValidationException::withMessages([
                            'items' => "{$item->product_name} ({$item->sku}): damaged units cannot be more than the {$qty} returned.",
                        ]);
                    }

                    $warehouseId = $this->restock($order, $item, $qty);

                    if ($damagedQty > 0) {
                        ($this->recordDamaged)(
                            $warehouseId,
                            (string) $item->product_variant_id,
                            $damagedQty,
                            'Damaged on return'.($reason ? ' — '.$reason : ''),
                            (int) $order->id,
                            $order->order_number,
                        );
                        $unitsDamaged += $damagedQty;
                    }

                    $item->returned_quantity += $qty;
                    $item->save();

                    $unitsReturned += $qty;
                    $lines[] = ['sku' => $item->sku, 'quantity' => $qty, 'damaged' => $damagedQty];
                }

                if ($unitsReturned === 0) {
                    throw ValidationException::withMessages(['items' => 'Choose at least one unit to return.']);
                }

                $fullyReturned = $items->every(fn (OrderItem $i): bool => $i->returned_quantity >= $i->quantity);
                $note = trim(($reason ? $reason.' — ' : '').$this->describe($lines));

                if ($fullyReturned) {
                    $this->closeReservations($order);
                    ($this->transition)($order, Order::STATUS_RETURNED, $user, $note, ['returned_items' => $lines, 'source' => 'manual']);
                } else {
                    OrderStatusHistory::create([
                        'order_id' => $order->id,
                        'from_status' => $order->status,
                        'to_status' => $order->status,
                        'changed_by_user_id' => $user?->id,
                        'reason' => 'Partial return: '.$note,
                        'metadata' => ['returned_items' => $lines, 'source' => 'manual'],
                        'created_at' => now(),
                    ]);
                }

                return ['units_returned' => $unitsReturned, 'units_damaged' => $unitsDamaged, 'fully_returned' => $fullyReturned];
            });

        }, (int) $order->id, $order->order_number, $reason);
    }

    /**
     * Put units back in the warehouse they shipped from, or the primary warehouse.
     * If the units were only reserved (never taken out), release the hold instead.
     */
    private function restock(Order $order, OrderItem $item, int $qty): int
    {
        $reservation = StockReservation::query()
            ->where('order_id', $order->id)
            ->where('product_variant_id', $item->product_variant_id)
            ->whereIn('status', [StockReservation::STATUS_RESERVED, StockReservation::STATUS_COMMITTED])
            ->first();

        $warehouseId = $reservation?->warehouse_id
            ?? Warehouse::query()->where('is_active', true)->orderByDesc('is_primary')->orderBy('id')->value('id');

        if ($warehouseId === null) {
            throw ValidationException::withMessages(['items' => 'No active warehouse exists to receive returned stock.']);
        }

        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $item->product_variant_id)
            ->lockForUpdate()
            ->first()
            ?? InventoryStock::create([
                'warehouse_id' => $warehouseId,
                'product_variant_id' => $item->product_variant_id,
                'physical_quantity' => 0,
                'reserved_quantity' => 0,
            ]);

        if ($reservation?->status === StockReservation::STATUS_RESERVED) {
            $stock->decrement('reserved_quantity', min($stock->reserved_quantity, $qty));

            return (int) $warehouseId;
        }

        $stock->increment('physical_quantity', $qty);

        return (int) $warehouseId;
    }

    /**
     * Every unit was already handled line by line in restock(), so only mark reservations finished.
     */
    private function closeReservations(Order $order): void
    {
        StockReservation::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [StockReservation::STATUS_RESERVED, StockReservation::STATUS_COMMITTED])
            ->update(['status' => StockReservation::STATUS_RELEASED]);
    }

    /**
     * @param  list<array{sku: string, quantity: int, damaged: int}>  $lines
     */
    private function describe(array $lines): string
    {
        return implode(', ', array_map(
            fn (array $l): string => "{$l['quantity']} × {$l['sku']}".($l['damaged'] > 0 ? " ({$l['damaged']} damaged)" : ''),
            $lines
        ));
    }
}
