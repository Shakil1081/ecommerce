<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Common\Models\BangladeshDistrict;
use App\Modules\Common\Models\BangladeshDivision;
use App\Modules\Inventory\Actions\RestockReturnedOrderAction;
use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualOrderReturnTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private ProductVariant $bag;

    private ProductVariant $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Warehouse::create(['name' => 'Central', 'code' => 'CEN-01', 'is_active' => true, 'is_primary' => true]);
        $category = Category::create(['name' => 'Bags', 'slug' => 'bags', 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Tote', 'slug' => 'tote']);

        $this->bag = ProductVariant::create(['product_id' => $product->id, 'sku' => 'BAG-1', 'attributes' => ['color' => 'Black'], 'selling_price_bdt' => 1000, 'is_active' => true]);
        $this->wallet = ProductVariant::create(['product_id' => $product->id, 'sku' => 'WAL-1', 'attributes' => ['color' => 'Tan'], 'selling_price_bdt' => 500, 'is_active' => true]);

        // Stock after the order shipped: 3 bags and 1 wallet already left the warehouse.
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->bag->id, 'physical_quantity' => 10, 'reserved_quantity' => 0]);
        InventoryStock::create(['warehouse_id' => $this->warehouse->id, 'product_variant_id' => $this->wallet->id, 'physical_quantity' => 5, 'reserved_quantity' => 0]);
    }

    public function test_partial_return_restocks_chosen_units_and_keeps_status(): void
    {
        [$order, $bagLine] = $this->shippedOrder();

        $this->actingAsStaffWith(['orders.view', 'orders.edit'])
            ->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 2], 'reason' => 'Customer refused delivery'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(Order::STATUS_DELIVERED, $order->fresh()->status);
        $this->assertSame(2, $bagLine->fresh()->returned_quantity);
        $this->assertSame(12, $this->physical($this->bag));
        $this->assertSame(5, $this->physical($this->wallet));
        $this->assertDatabaseHas('order_status_histories', ['order_id' => $order->id, 'to_status' => Order::STATUS_DELIVERED]);
    }

    public function test_returning_the_rest_marks_order_returned_without_double_restock(): void
    {
        [$order, $bagLine, $walletLine] = $this->shippedOrder();
        $staff = $this->actingAsStaffWith(['orders.view', 'orders.edit']);

        $staff->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 2]]);
        $staff->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 1, $walletLine->id => 1]])
            ->assertSessionHasNoErrors();

        $this->assertSame(Order::STATUS_RETURNED, $order->fresh()->status);
        $this->assertSame(13, $this->physical($this->bag));
        $this->assertSame(6, $this->physical($this->wallet));
        $this->assertSame(0, StockReservation::query()->where('order_id', $order->id)->where('status', '!=', StockReservation::STATUS_RELEASED)->count());
    }

    public function test_cannot_return_more_than_remaining(): void
    {
        [$order, $bagLine] = $this->shippedOrder();

        $this->actingAsStaffWith(['orders.view', 'orders.edit'])
            ->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 4]])
            ->assertSessionHasErrors('items');

        $this->assertSame(10, $this->physical($this->bag));
    }

    public function test_unshipped_order_cannot_be_returned(): void
    {
        [$order, $bagLine] = $this->shippedOrder(Order::STATUS_CONFIRMED);

        $this->actingAsStaffWith(['orders.view', 'orders.edit'])
            ->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 1]])
            ->assertSessionHasErrors('items');
    }

    public function test_full_restock_after_partial_return_skips_units_already_returned(): void
    {
        [$order, $bagLine] = $this->shippedOrder();

        $this->actingAsStaffWith(['orders.view', 'orders.edit'])
            ->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 2]]);

        // Scanner / status-button path for the rest of the parcel.
        app(RestockReturnedOrderAction::class)($order->fresh());

        $this->assertSame(13, $this->physical($this->bag));
        $this->assertSame(6, $this->physical($this->wallet));
    }

    public function test_staff_without_edit_permission_is_forbidden(): void
    {
        [$order, $bagLine] = $this->shippedOrder();

        $this->actingAsStaffWith(['orders.view'])
            ->post("/admin/orders/{$order->id}/return-items", ['items' => [$bagLine->id => 1]])
            ->assertForbidden();
    }

    /**
     * @return array{0: Order, 1: OrderItem, 2: OrderItem}
     */
    private function shippedOrder(string $status = Order::STATUS_DELIVERED): array
    {
        $division = BangladeshDivision::query()->firstOrCreate(['name_en' => 'Dhaka'], ['name_bn' => 'ঢাকা']);
        $district = BangladeshDistrict::query()->firstOrCreate(['name_en' => 'Dhaka'], ['division_id' => $division->id, 'name_bn' => 'ঢাকা']);

        $order = Order::create([
            'order_number' => 'ORD-MANUAL-RETURN',
            'status' => $status,
            'payment_status' => Order::PAYMENT_PENDING,
            'payment_method' => 'cash_on_delivery',
            'customer_name' => 'Test Customer',
            'customer_phone' => '01712345678',
            'division_id' => $division->id,
            'district_id' => $district->id,
            'delivery_zone' => 'inside_dhaka',
            'delivery_address' => 'Mirpur-10, Dhaka',
            'subtotal_bdt' => 3500,
            'discount_amount_bdt' => 0,
            'shipping_fee_bdt' => 70,
            'total_bdt' => 3570,
            'advance_paid_bdt' => 0,
            'payable_cod_amount_bdt' => 3570,
            'fraud_risk_score' => 10,
            'fraud_risk_level' => 'low',
        ]);

        $bagLine = OrderItem::create($this->line($order, $this->bag, 3, '1000'));
        $walletLine = OrderItem::create($this->line($order, $this->wallet, 1, '500'));

        foreach ([[$this->bag, 3], [$this->wallet, 1]] as [$variant, $qty]) {
            StockReservation::create([
                'order_id' => $order->id,
                'warehouse_id' => $this->warehouse->id,
                'product_variant_id' => $variant->id,
                'quantity' => $qty,
                'status' => StockReservation::STATUS_COMMITTED,
                'expires_at' => now()->addDay(),
            ]);
        }

        return [$order, $bagLine, $walletLine];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(Order $order, ProductVariant $variant, int $qty, string $price): array
    {
        return [
            'order_id' => $order->id,
            'product_id' => $variant->product_id,
            'product_variant_id' => $variant->id,
            'product_name' => 'Tote',
            'sku' => $variant->sku,
            'quantity' => $qty,
            'unit_price_bdt' => $price,
            'subtotal_bdt' => bcmul($price, (string) $qty, 4),
        ];
    }

    private function physical(ProductVariant $variant): int
    {
        return (int) InventoryStock::query()->where('product_variant_id', $variant->id)->value('physical_quantity');
    }
}
