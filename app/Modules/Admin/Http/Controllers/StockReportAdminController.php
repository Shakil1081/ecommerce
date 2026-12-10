<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Inventory\Actions\BuildStockReportQueryAction;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockReportAdminController extends Controller
{
    public function index(Request $request, BuildStockReportQueryAction $buildQuery): Response
    {
        $filters = $this->filters($request);
        $query = $buildQuery($filters);
        $summary = $buildQuery->summarize(clone $query);

        $rows = $query
            ->orderByRaw("FIELD(stock_status, 'out', 'low', 'ok')")
            ->orderBy('p.name')
            ->orderBy('v.sku')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (object $row): array => $this->formatRow($row));

        return Inertia::render('Admin/Analytics/StockReport', [
            'rows' => $rows,
            'summary' => $summary,
            'filters' => $filters,
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
            'warehouses' => Warehouse::query()->orderByDesc('is_primary')->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    public function export(Request $request, BuildStockReportQueryAction $buildQuery): StreamedResponse
    {
        $query = $buildQuery($this->filters($request))
            ->orderByRaw("FIELD(stock_status, 'out', 'low', 'ok')")
            ->orderBy('p.name')
            ->orderBy('v.sku');

        $filename = 'stock-report-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Bangla text correctly
            fputcsv($out, [
                'Product', 'Variant', 'SKU', 'Category', 'Brand',
                'In Store (On Hand)', 'Reserved', 'Available', 'On Open Orders', 'With Courier', 'Delivered', 'Returned', 'Damaged', 'Low Stock Threshold', 'Status',
                'Unit Cost (BDT)', 'Unit Price (BDT)', 'Stock Value at Cost (BDT)', 'Stock Value at Price (BDT)',
            ]);

            foreach ($query->cursor() as $raw) {
                $row = $this->formatRow($raw);
                fputcsv($out, [
                    $this->csvSafe($row['product_name']),
                    $this->csvSafe($row['variant_label']),
                    $this->csvSafe((string) $row['sku']),
                    $this->csvSafe((string) $row['category_name']),
                    $this->csvSafe((string) $row['brand_name']),
                    $row['physical_qty'],
                    $row['reserved_qty'],
                    $row['available_qty'],
                    $row['on_order_qty'],
                    $row['with_courier_qty'],
                    $row['delivered_qty'],
                    $row['returned_qty'],
                    $row['damaged_qty'],
                    $row['low_stock_threshold'],
                    $row['stock_status'],
                    $row['purchase_cost_bdt'],
                    $row['selling_price_bdt'],
                    $row['cost_value_bdt'],
                    $row['retail_value_bdt'],
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array{search: ?string, status: string, category_id: ?int, brand_id: ?int, warehouse_id: ?int}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(BuildStockReportQueryAction::STATUSES)],
            'category_id' => ['nullable', 'integer'],
            'brand_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
        ]);

        return [
            'search' => $validated['search'] ?? null,
            'status' => $validated['status'] ?? 'all',
            'category_id' => isset($validated['category_id']) ? (int) $validated['category_id'] : null,
            'brand_id' => isset($validated['brand_id']) ? (int) $validated['brand_id'] : null,
            'warehouse_id' => isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRow(object $row): array
    {
        $attributes = is_string($row->attributes) ? json_decode($row->attributes, true) : $row->attributes;
        $variantLabel = is_array($attributes) && $attributes !== []
            ? implode(' / ', array_map('strval', array_values($attributes)))
            : 'Default';

        $physical = (int) $row->physical_qty;
        $cost = (string) ($row->purchase_cost_bdt ?? '0');
        $price = (string) ($row->selling_price_bdt ?? '0');

        return [
            'variant_id' => $row->variant_id,
            'product_id' => $row->product_id,
            'product_name' => $row->product_name,
            'variant_label' => $variantLabel,
            'sku' => $row->sku,
            'category_name' => $row->category_name,
            'brand_name' => $row->brand_name,
            'physical_qty' => $physical,
            'reserved_qty' => (int) $row->reserved_qty,
            'available_qty' => (int) $row->available_qty,
            'on_order_qty' => (int) $row->on_order_qty,
            'with_courier_qty' => (int) $row->with_courier_qty,
            'delivered_qty' => (int) $row->delivered_qty,
            'returned_qty' => (int) $row->returned_qty,
            'damaged_qty' => (int) $row->damaged_qty,
            'low_stock_threshold' => (int) $row->low_stock_threshold,
            'stock_status' => $row->stock_status,
            'purchase_cost_bdt' => bcadd($cost, '0', 2),
            'selling_price_bdt' => bcadd($price, '0', 2),
            'cost_value_bdt' => bcmul($cost, (string) $physical, 2),
            'retail_value_bdt' => bcmul($price, (string) $physical, 2),
        ];
    }

    /**
     * Stop spreadsheet formula injection from product names typed by staff.
     */
    private function csvSafe(string $value): string
    {
        return in_array(substr($value, 0, 1), ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
