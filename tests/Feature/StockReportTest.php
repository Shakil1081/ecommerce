<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockReportTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Warehouse::create(['name' => 'Central', 'code' => 'CEN-01', 'is_active' => true]);
        $category = Category::create(['name' => 'Bags', 'slug' => 'bags', 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Leather Tote', 'slug' => 'leather-tote']);

        $this->variant($product, 'TOTE-BLK', ['color' => 'Black'], 40, 3);   // ok: 37 available
        $this->variant($product, 'TOTE-RED', ['color' => 'Red'], 4, 0);      // low: 4 <= 5
        $this->variant($product, 'TOTE-TAN', ['color' => 'Tan'], 2, 2);      // out: 0 available
    }

    public function test_report_lists_variants_with_status_and_totals(): void
    {
        $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-report')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Analytics/StockReport')
                ->has('rows.data', 3)
                ->where('rows.data.0.sku', 'TOTE-TAN')
                ->where('rows.data.0.stock_status', 'out')
                ->where('summary.variants', 3)
                ->where('summary.physical_units', 46)
                ->where('summary.available_units', 41)
                ->where('summary.low_count', 1)
                ->where('summary.out_count', 1)
                ->where('summary.cost_value_bdt', '46000.00'));
    }

    public function test_status_filter_returns_only_low_stock(): void
    {
        $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-report?status=low')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.sku', 'TOTE-RED')
                ->where('rows.data.0.variant_label', 'Red'));
    }

    public function test_csv_export_downloads_all_rows(): void
    {
        $response = $this->actingAsStaffWith(['inventory.view'])
            ->get('/admin/analytics/stock-report/export');

        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('TOTE-BLK', $csv);
        $this->assertStringContainsString('TOTE-TAN', $csv);
        $this->assertSame(4, substr_count(trim($csv), "\n") + 1);
    }

    public function test_staff_without_inventory_permission_is_forbidden(): void
    {
        $this->actingAsStaffWith(['orders.view'])
            ->get('/admin/analytics/stock-report')
            ->assertForbidden();
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private function variant(Product $product, string $sku, array $attributes, int $physical, int $reserved): void
    {
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => $sku,
            'attributes' => $attributes,
            'purchase_cost_bdt' => 1000,
            'selling_price_bdt' => 1800,
            'is_active' => true,
        ]);

        InventoryStock::create([
            'warehouse_id' => $this->warehouse->id,
            'product_variant_id' => $variant->id,
            'physical_quantity' => $physical,
            'reserved_quantity' => $reserved,
        ]);
    }
}
