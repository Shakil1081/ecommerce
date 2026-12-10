<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Builds the stock report query: one row per product variant, with physical,
 * reserved and available stock summed across warehouses (or one warehouse).
 *
 * Status rules: "out" when available <= 0, "low" when available <= the
 * variant's low_stock_threshold (default 5), otherwise "ok".
 */
final class BuildStockReportQueryAction
{
    public const STATUSES = ['all', 'ok', 'low', 'out'];

    /**
     * @param  array{search?: ?string, status?: ?string, category_id?: int|string|null, brand_id?: int|string|null, warehouse_id?: int|string|null}  $filters
     */
    public function __invoke(array $filters): Builder
    {
        $warehouseId = $filters['warehouse_id'] ?? null;

        $stock = DB::table('inventory_stocks')
            ->select('product_variant_id')
            ->selectRaw('SUM(physical_quantity) AS physical_qty')
            ->selectRaw('SUM(reserved_quantity) AS reserved_qty')
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->groupBy('product_variant_id');

        // Units per order stage, net of anything already returned. Cancelled orders are ignored.
        $open = "o.status IN ('pending','confirmed','processing','picked_and_packed')";
        $transit = "o.status IN ('handed_to_courier','out_for_delivery')";
        $net = 'GREATEST(oi.quantity - oi.returned_quantity, 0)';
        $orderStages = DB::table('order_items AS oi')
            ->join('orders AS o', 'o.id', '=', 'oi.order_id')
            ->where('o.status', '!=', 'cancelled')
            ->select('oi.product_variant_id')
            ->selectRaw("SUM(CASE WHEN {$open} THEN {$net} ELSE 0 END) AS on_order_qty")
            ->selectRaw("SUM(CASE WHEN {$transit} THEN {$net} ELSE 0 END) AS with_courier_qty")
            ->selectRaw("SUM(CASE WHEN o.status = 'delivered' THEN {$net} ELSE 0 END) AS delivered_qty")
            ->selectRaw('SUM(oi.returned_quantity) AS returned_qty')
            ->groupBy('oi.product_variant_id');

        $damaged = DB::table('stock_movements')
            ->where('type', 'damaged')
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->select('product_variant_id')
            ->selectRaw('SUM(-physical_change) AS damaged_qty')
            ->groupBy('product_variant_id');

        $available = 'GREATEST(COALESCE(s.physical_qty, 0) - COALESCE(s.reserved_qty, 0), 0)';
        $threshold = 'COALESCE(v.low_stock_threshold, 5)';

        $query = DB::table('product_variants AS v')
            ->join('products AS p', 'p.id', '=', 'v.product_id')
            ->leftJoin('categories AS c', 'c.id', '=', 'p.category_id')
            ->leftJoin('brands AS b', 'b.id', '=', 'p.brand_id')
            ->leftJoinSub($stock, 's', fn (JoinClause $join) => $join->on('s.product_variant_id', '=', 'v.id'))
            ->leftJoinSub($orderStages, 'st', fn (JoinClause $join) => $join->on('st.product_variant_id', '=', 'v.id'))
            ->leftJoinSub($damaged, 'dm', fn (JoinClause $join) => $join->on('dm.product_variant_id', '=', 'v.id'))
            ->select([
                'v.id AS variant_id',
                'p.id AS product_id',
                'p.name AS product_name',
                'v.sku',
                'v.attributes',
                'c.name AS category_name',
                'b.name AS brand_name',
                'v.purchase_cost_bdt',
                'v.selling_price_bdt',
            ])
            ->selectRaw('COALESCE(s.physical_qty, 0) AS physical_qty')
            ->selectRaw('COALESCE(s.reserved_qty, 0) AS reserved_qty')
            ->selectRaw("{$available} AS available_qty")
            ->selectRaw('COALESCE(st.on_order_qty, 0) AS on_order_qty')
            ->selectRaw('COALESCE(st.with_courier_qty, 0) AS with_courier_qty')
            ->selectRaw('COALESCE(st.delivered_qty, 0) AS delivered_qty')
            ->selectRaw('COALESCE(st.returned_qty, 0) AS returned_qty')
            ->selectRaw('COALESCE(dm.damaged_qty, 0) AS damaged_qty')
            ->selectRaw("{$threshold} AS low_stock_threshold")
            ->selectRaw("CASE WHEN {$available} <= 0 THEN 'out' WHEN {$available} <= {$threshold} THEN 'low' ELSE 'ok' END AS stock_status");

        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['search'])).'%';
            $query->where(fn ($q) => $q->where('p.name', 'like', $term)
                ->orWhere('v.sku', 'like', $term)
                ->orWhere('v.barcode_ean', 'like', $term));
        }

        if (! empty($filters['category_id'])) {
            $query->where('p.category_id', $filters['category_id']);
        }

        if (! empty($filters['brand_id'])) {
            $query->where('p.brand_id', $filters['brand_id']);
        }

        match ($filters['status'] ?? 'all') {
            'out' => $query->whereRaw("{$available} <= 0"),
            'low' => $query->whereRaw("{$available} > 0 AND {$available} <= {$threshold}"),
            'ok' => $query->whereRaw("{$available} > {$threshold}"),
            default => null,
        };

        return $query;
    }

    /**
     * Totals over the same filtered rows: unit counts and stock value at cost and at retail.
     *
     * @return array{variants: int, physical_units: int, available_units: int, reserved_units: int, with_courier_units: int, delivered_units: int, returned_units: int, damaged_units: int, low_count: int, out_count: int, cost_value_bdt: string, retail_value_bdt: string}
     */
    public function summarize(Builder $query): array
    {
        $row = DB::query()->fromSub($query, 'r')
            ->selectRaw('COUNT(*) AS variants')
            ->selectRaw('COALESCE(SUM(physical_qty), 0) AS physical_units')
            ->selectRaw('COALESCE(SUM(available_qty), 0) AS available_units')
            ->selectRaw('COALESCE(SUM(reserved_qty), 0) AS reserved_units')
            ->selectRaw('COALESCE(SUM(with_courier_qty), 0) AS with_courier_units')
            ->selectRaw('COALESCE(SUM(delivered_qty), 0) AS delivered_units')
            ->selectRaw('COALESCE(SUM(returned_qty), 0) AS returned_units')
            ->selectRaw('COALESCE(SUM(damaged_qty), 0) AS damaged_units')
            ->selectRaw("COALESCE(SUM(CASE WHEN stock_status = 'low' THEN 1 ELSE 0 END), 0) AS low_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN stock_status = 'out' THEN 1 ELSE 0 END), 0) AS out_count")
            ->selectRaw('ROUND(COALESCE(SUM(physical_qty * COALESCE(purchase_cost_bdt, 0)), 0), 2) AS cost_value_bdt')
            ->selectRaw('ROUND(COALESCE(SUM(physical_qty * COALESCE(selling_price_bdt, 0)), 0), 2) AS retail_value_bdt')
            ->first();

        return [
            'variants' => (int) $row->variants,
            'physical_units' => (int) $row->physical_units,
            'available_units' => (int) $row->available_units,
            'reserved_units' => (int) $row->reserved_units,
            'with_courier_units' => (int) $row->with_courier_units,
            'delivered_units' => (int) $row->delivered_units,
            'returned_units' => (int) $row->returned_units,
            'damaged_units' => (int) $row->damaged_units,
            'low_count' => (int) $row->low_count,
            'out_count' => (int) $row->out_count,
            'cost_value_bdt' => (string) $row->cost_value_bdt,
            'retail_value_bdt' => (string) $row->retail_value_bdt,
        ];
    }
}
