<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockMovement;
use Closure;

/**
 * Says WHY stock is changing (type, order, reference) while an action runs, so the
 * observer can label the ledger row. Nested calls stack; the innermost one wins.
 */
final class StockMovementContext
{
    /** @var list<array{type: string, order_id: ?int, reference: ?string, note: ?string}> */
    private array $stack = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $type, Closure $callback, ?int $orderId = null, ?string $reference = null, ?string $note = null): mixed
    {
        $this->stack[] = ['type' => $type, 'order_id' => $orderId, 'reference' => $reference, 'note' => $note];

        try {
            return $callback();
        } finally {
            array_pop($this->stack);
        }
    }

    /**
     * @return array{type: string, order_id: ?int, reference: ?string, note: ?string}
     */
    public function current(): array
    {
        return $this->stack[array_key_last($this->stack)]
            ?? ['type' => StockMovement::TYPE_ADJUSTMENT, 'order_id' => null, 'reference' => null, 'note' => null];
    }
}
