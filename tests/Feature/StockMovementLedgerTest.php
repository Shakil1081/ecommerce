<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Common\Models\BangladeshDistrict;
use App\Modules\Common\Models\BangladeshDivision;
use App\Modules\Inventory\Actions\CommitStockReservationAction;
use App\Modules\Inventory\Actions\ReserveStockForOrderAction;
use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Order\Actions\ReturnOrderItemsAction;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockMovementLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Warehouse::create(['name' => 'Central', 'code' => 'CEN-01', 'is_active' => true, 'is_primary' => true]);
        $category = Category::create(['name' => 'Bags', 'slug' => 'bags', 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Tote', 'slug' => 'tote']);
        $this->variant = ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'TOTE-1', 'attributes' => ['color' => 'Black'],
            'purchase_cost_bdt' => 1000, 'selling_price_bdt' => 1800, 'is_active' => true,
        ]);
    }

    public function test_order_lifecycle_writes_labelled_movements_with_running_balance(): void
    {
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->variant->id, 'physical_quantity' => 10, 'reserved_quantity' => 0]);
        $order = $this->order(3);

        app(ReserveStockForOrderAction::class)($order);
        app(CommitStockReservationAction::class)($order);
        $order->update(['status' => Order::STATUS_DELIVERED]);
        app(ReturnOrderItemsAction::class)($order->fresh(), [$order->items()->first()->id => 1], null, 'Damaged');

        $rows = StockMovement::query()->orderBy('id')->get(['type', 'physical_change', 'reserved_change', 'physical_after', 'reserved_after', 'order_id']);

        $this->assertSame(
            [
                ['adjustment', 10, 0, 10, 0, null],
                ['reserved', 0, 3, 10, 3, $order->id],
                ['shipped', -3, -3, 7, 0, $order->id],
                ['returned', 1, 0, 8, 0, $order->id],
            ],
            $rows->map(fn ($r) => [$r->type, $r->physical_change, $r->reserved_change, $r->physical_after, $r->reserved_after, $r->order_id])->all()
        );
    }

    public function test_stock_report_breaks_units_down_by_order_status(): void
    {
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->variant->id, 'physical_quantity' => 20, 'reserved_quantity' => 2]);
        $this->order(2, Order::STATUS_CONFIRMED);
        $this->order(4, Order::STATUS_HANDED_TO_COURIER);
        $delivered = $this->order(5, Order::STATUS_DELIVERED);
        $delivered->items()->first()->update(['returned_quantity' => 1]);
        $this->order(9, Order::STATUS_CANCELLED);

        $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-report')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.physical_qty', 20)
                ->where('rows.data.0.reserved_qty', 2)
                ->where('rows.data.0.available_qty', 18)
                ->where('rows.data.0.on_order_qty', 2)
                ->where('rows.data.0.with_courier_qty', 4)
                ->where('rows.data.0.delivered_qty', 4)
                ->where('rows.data.0.returned_qty', 1)
                ->where('summary.with_courier_units', 4)
                ->where('summary.delivered_units', 4)
                ->where('summary.returned_units', 1));
    }

    public function test_movements_page_filters_by_item(): void
    {
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->variant->id, 'physical_quantity' => 5, 'reserved_quantity' => 0]);

        $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-movements?variant_id='.$this->variant->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Analytics/StockMovements')
                ->has('movements.data', 1)
                ->where('movements.data.0.sku', 'TOTE-1')
                ->where('totals.units_in', 5));

        $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-movements/export')
            ->assertOk();
    }

    public function test_damaged_return_units_are_restocked_then_written_off(): void
    {
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->variant->id, 'physical_quantity' => 10, 'reserved_quantity' => 0]);
        $order = $this->order(3);
        app(ReserveStockForOrderAction::class)($order);
        app(CommitStockReservationAction::class)($order);
        $order->update(['status' => Order::STATUS_DELIVERED]);
        $line = $order->items()->first();

        $this->actingAsStaffWith(['orders.view', 'orders.edit'])
            ->post("/admin/orders/{$order->id}/return-items", ['items' => [$line->id => 3], 'damaged' => [$line->id => 2]])
            ->assertSessionHasNoErrors();

        // 7 after shipping, +3 returned, -2 damaged.
        $this->assertSame(8, InventoryStock::query()->where('product_variant_id', $this->variant->id)->value('physical_quantity'));
        $this->assertDatabaseHas('stock_movements', ['type' => 'damaged', 'physical_change' => -2, 'order_id' => $order->id]);

        $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-report')
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.damaged_qty', 2)
                ->where('summary.damaged_units', 2));
    }

    public function test_staff_can_write_off_damaged_stock_but_not_reserved_units(): void
    {
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->variant->id, 'physical_quantity' => 5, 'reserved_quantity' => 3]);
        $payload = ['variant_id' => $this->variant->id, 'warehouse_id' => $this->warehouse->id, 'note' => 'Water damage'];

        $staff = $this->actingAsStaffWith(['inventory.view', 'inventory.adjust']);

        $staff->post('/admin/analytics/stock-movements/damage', $payload + ['quantity' => 3])
            ->assertSessionHasErrors('quantity');

        $staff->post('/admin/analytics/stock-movements/damage', $payload + ['quantity' => 2])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, InventoryStock::query()->where('product_variant_id', $this->variant->id)->value('physical_quantity'));
        $this->assertDatabaseHas('stock_movements', ['type' => 'damaged', 'physical_change' => -2, 'note' => 'Water damage']);

        $this->actingAsStaffWith(['inventory.view'])
            ->post('/admin/analytics/stock-movements/damage', $payload + ['quantity' => 1])
            ->assertForbidden();
    }

    public function test_movements_page_requires_inventory_permission(): void
    {
        $this->actingAsStaffWith(['orders.view'])
            ->get('/admin/analytics/stock-movements')
            ->assertForbidden();
    }

    private function order(int $qty, string $status = Order::STATUS_CONFIRMED): Order
    {
        $division = BangladeshDivision::query()->firstOrCreate(['name_en' => 'Dhaka'], ['name_bn' => 'ঢাকা']);
        $district = BangladeshDistrict::query()->firstOrCreate(['name_en' => 'Dhaka'], ['division_id' => $division->id, 'name_bn' => 'ঢাকা']);

        $order = Order::create([
            'order_number' => 'ORD-LEDGER-'.uniqid(),
            'status' => $status,
            'payment_status' => Order::PAYMENT_PENDING,
            'payment_method' => 'cash_on_delivery',
            'customer_name' => 'Test Customer',
            'customer_phone' => '01712345678',
            'division_id' => $division->id,
            'district_id' => $district->id,
            'delivery_zone' => 'inside_dhaka',
            'delivery_address' => 'Mirpur-10, Dhaka',
            'subtotal_bdt' => 1800 * $qty,
            'discount_amount_bdt' => 0,
            'shipping_fee_bdt' => 70,
            'total_bdt' => 1800 * $qty + 70,
            'advance_paid_bdt' => 0,
            'payable_cod_amount_bdt' => 1800 * $qty + 70,
            'fraud_risk_score' => 10,
            'fraud_risk_level' => 'low',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->variant->product_id,
            'product_variant_id' => $this->variant->id,
            'product_name' => 'Tote',
            'sku' => 'TOTE-1',
            'quantity' => $qty,
            'unit_price_bdt' => 1800,
            'subtotal_bdt' => 1800 * $qty,
        ]);

        return $order;
    }
}
