<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Models;

use App\Models\User;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Order\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only stock ledger row. Written by InventoryStockObserver; never edited.
 */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_OPENING = 'opening_balance';

    public const TYPE_RECEIVED = 'received';

    public const TYPE_RESERVED = 'reserved';

    public const TYPE_RELEASED = 'released';

    public const TYPE_SHIPPED = 'shipped';

    public const TYPE_RETURNED = 'returned';

    public const TYPE_DAMAGED = 'damaged';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const TYPE_STOCK_SET = 'stock_set';

    public const TYPES = [
        self::TYPE_OPENING => 'Opening balance',
        self::TYPE_RECEIVED => 'Received (purchase)',
        self::TYPE_RESERVED => 'Reserved for order',
        self::TYPE_RELEASED => 'Reservation released',
        self::TYPE_SHIPPED => 'Shipped to courier',
        self::TYPE_RETURNED => 'Returned',
        self::TYPE_DAMAGED => 'Damaged / written off',
        self::TYPE_ADJUSTMENT => 'Stock adjustment',
        self::TYPE_STOCK_SET => 'Stock set on product form',
    ];

    protected $fillable = [
        'warehouse_id',
        'product_variant_id',
        'order_id',
        'type',
        'physical_change',
        'reserved_change',
        'physical_after',
        'reserved_after',
        'reference',
        'note',
        'user_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'physical_change' => 'integer',
            'reserved_change' => 'integer',
            'physical_after' => 'integer',
            'reserved_after' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
