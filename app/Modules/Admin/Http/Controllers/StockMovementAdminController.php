<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Actions\RecordDamagedStockAction;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockMovementAdminController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        $movements = $this->query($filters)
            ->paginate(50)
            ->withQueryString()
            ->through(fn (StockMovement $m): array => $this->formatRow($m));

        $totals = $this->query($filters)->reorder()
            ->selectRaw('COALESCE(SUM(CASE WHEN physical_change > 0 THEN physical_change ELSE 0 END), 0) AS units_in')
            ->selectRaw('COALESCE(SUM(CASE WHEN physical_change < 0 THEN -physical_change ELSE 0 END), 0) AS units_out')
            ->first();

        return Inertia::render('Admin/Analytics/StockMovements', [
            'movements' => $movements,
            'totals' => [
                'units_in' => (int) ($totals->units_in ?? 0),
                'units_out' => (int) ($totals->units_out ?? 0),
            ],
            'filters' => $filters,
            'types' => StockMovement::TYPES,
            'warehouses' => Warehouse::query()->orderByDesc('is_primary')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Write off damaged units of one variant in one warehouse.
     */
    public function recordDamage(Request $request, RecordDamagedStockAction $recordDamaged): RedirectResponse
    {
        $validated = $request->validate([
            'variant_id' => ['required', 'string', 'exists:product_variants,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $recordDamaged(
            (int) $validated['warehouse_id'],
            $validated['variant_id'],
            (int) $validated['quantity'],
            $validated['note'] ?? null,
        );

        return back()->with('success', "{$validated['quantity']} unit(s) written off as damaged.");
    }

    public function export(Request $request): StreamedResponse
    {
        $query = $this->query($this->filters($request));

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Date', 'Type', 'Product', 'Variant', 'SKU', 'Warehouse', 'Order', 'Reference', 'In Store Change', 'Reserved Change', 'In Store After', 'Reserved After', 'Note', 'By']);

            foreach ($query->lazy(500) as $movement) {
                $r = $this->formatRow($movement);
                fputcsv($out, [
                    $r['created_at'], $r['type_label'], $this->csvSafe($r['product_name']), $this->csvSafe($r['variant_label']),
                    $this->csvSafe((string) $r['sku']), $r['warehouse'], $r['order_number'], $this->csvSafe((string) $r['reference']),
                    $r['physical_change'], $r['reserved_change'], $r['physical_after'], $r['reserved_after'],
                    $this->csvSafe((string) $r['note']), $r['user'],
                ]);
            }

            fclose($out);
        }, 'stock-movements-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array{search: ?string, type: ?string, warehouse_id: ?int, variant_id: ?string, date_from: ?string, date_to: ?string}  $filters
     * @return Builder<StockMovement>
     */
    private function query(array $filters): Builder
    {
        return StockMovement::query()
            ->with(['variant.product:id,name', 'warehouse:id,name', 'order:id,order_number', 'user:id,name'])
            ->when($filters['type'], fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['warehouse_id'], fn (Builder $q, int $id) => $q->where('warehouse_id', $id))
            ->when($filters['variant_id'], fn (Builder $q, string $id) => $q->where('product_variant_id', $id))
            ->when($filters['date_from'], fn (Builder $q, string $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($filters['date_to'], fn (Builder $q, string $d) => $q->where('created_at', '<=', $d.' 23:59:59'))
            ->when($filters['search'], function (Builder $q, string $search): void {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->where(fn (Builder $w) => $w
                    ->whereHas('variant', fn (Builder $v) => $v->where('sku', 'like', $term)
                        ->orWhereHas('product', fn (Builder $p) => $p->where('name', 'like', $term)))
                    ->orWhereHas('order', fn (Builder $o) => $o->where('order_number', 'like', $term))
                    ->orWhere('reference', 'like', $term));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * @return array{search: ?string, type: ?string, warehouse_id: ?int, variant_id: ?string, date_from: ?string, date_to: ?string}
     */
    private function filters(Request $request): array
    {
        $v = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(StockMovement::TYPES))],
            'warehouse_id' => ['nullable', 'integer'],
            'variant_id' => ['nullable', 'string', 'max:40'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return [
            'search' => isset($v['search']) ? trim($v['search']) : null,
            'type' => $v['type'] ?? null,
            'warehouse_id' => isset($v['warehouse_id']) ? (int) $v['warehouse_id'] : null,
            'variant_id' => $v['variant_id'] ?? null,
            'date_from' => $v['date_from'] ?? null,
            'date_to' => $v['date_to'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRow(StockMovement $m): array
    {
        $attributes = $m->variant?->attributes;
        $variantLabel = is_array($attributes) && $attributes !== []
            ? implode(' / ', array_map('strval', array_values($attributes)))
            : 'Default';

        return [
            'id' => $m->id,
            'created_at' => $m->created_at?->format('Y-m-d H:i'),
            'type' => $m->type,
            'type_label' => StockMovement::TYPES[$m->type] ?? $m->type,
            'product_id' => $m->variant?->product_id,
            'product_name' => (string) ($m->variant?->product?->name ?? 'Deleted product'),
            'variant_label' => $variantLabel,
            'sku' => $m->variant?->sku,
            'warehouse' => $m->warehouse?->name,
            'order_id' => $m->order_id,
            'order_number' => $m->order?->order_number,
            'reference' => $m->reference,
            'physical_change' => $m->physical_change,
            'reserved_change' => $m->reserved_change,
            'physical_after' => $m->physical_after,
            'reserved_after' => $m->reserved_after,
            'note' => $m->note,
            'user' => $m->user?->name ?? 'System',
        ];
    }

    private function csvSafe(string $value): string
    {
        return in_array(substr($value, 0, 1), ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
