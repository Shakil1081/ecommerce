<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Actions\GenerateProductVariantsAction;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Inventory\Models\InventoryStock;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Inventory\Services\StockMovementContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    /**
     * Display a listing of catalog products.
     */
    public function index(Request $request): Response
    {
        $search = $request->query('search');
        $categoryId = $request->query('category_id');
        $status = $request->query('status');

        $query = Product::with(['category', 'brand', 'variants.stocks', 'media'])
            ->withCount('variants');

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%")
                    ->orWhere('hs_code', 'like', "%{$search}%")
                    ->orWhereHas('brand', function ($bq) use ($search) {
                        $bq->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('category', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('variants', function ($vq) use ($search) {
                        $vq->where('sku', 'like', "%{$search}%");
                    });
            });
        }

        if (! empty($categoryId) && $categoryId !== 'all') {
            $query->where('category_id', $categoryId);
        }

        if ($status === 'published') {
            $query->where('is_published', true);
        } elseif ($status === 'draft') {
            $query->where('is_published', false);
        }

        $products = $query->orderBy('created_at', 'desc')
            ->paginate(15)
            ->withQueryString()
            ->through(function (Product $p) {
                $thumbUrl = $p->getFirstMediaUrl('products', 'thumb_300')
                    ?: ($p->getFirstMediaUrl('products')
                    ?: ($p->getFirstMediaUrl('thumbnail')
                    ?: (! empty($p->specifications['image_url']) ? (string) $p->specifications['image_url'] : null)));

                return [
                    'id' => (string) $p->id,
                    'name' => $p->name,
                    'slug' => $p->slug,
                    'thumbnail_url' => $thumbUrl ?: null,
                    'hs_code' => $p->hs_code,
                    'origin_country' => $p->origin_country,
                    'warranty_policy' => $p->warranty_policy,
                    'category_name' => $p->category?->name ?? 'Uncategorized',
                    'brand_name' => $p->brand?->name ?? 'Generic',
                    'variants_count' => $p->variants_count,
                    'min_price_bdt' => $p->min_price_bdt,
                    'max_price_bdt' => $p->max_price_bdt,
                    'total_stock' => (int) $p->variants->sum(fn ($v) => $v->available_quantity),
                    'is_published' => $p->is_published,
                    'is_featured' => $p->is_featured,
                    'created_at' => $p->created_at?->format('Y-m-d H:i'),
                ];
            });

        $categories = Category::active()->orderBy('name')->get(['id', 'name']);

        return Inertia::render('Admin/Catalog/ProductIndex', [
            'products' => $products,
            'categories' => $categories,
            'filters' => [
                'search' => $search,
                'category_id' => $categoryId,
                'status' => $status,
            ],
        ]);
    }

    /**
     * Show the form for creating a new product.
     */
    public function create(): Response
    {
        if (Category::count() === 0) {
            Category::firstOrCreate(
                ['slug' => 'general'],
                ['name' => 'General Merchandise', 'is_active' => true, 'sort_order' => 1]
            );
            Category::firstOrCreate(
                ['slug' => 'smartphones-mobile-accessories'],
                ['name' => 'Smartphones & Mobile Accessories', 'is_active' => true, 'sort_order' => 2]
            );
            Category::firstOrCreate(
                ['slug' => 'consumer-electronics'],
                ['name' => 'Consumer Electronics', 'is_active' => true, 'sort_order' => 3]
            );
        }

        return Inertia::render('Admin/Catalog/ProductForm', [
            'product' => null,
            'categories' => Category::active()->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::active()->orderBy('name')->get(['id', 'name', 'origin_country']),
            'countries' => $this->getCountryList(),
        ]);
    }

    /**
     * Store a newly created product in storage.
     */
    public function store(Request $request, GenerateProductVariantsAction $generateAction): RedirectResponse
    {
        if ($request->input('brand_id') === '' || $request->input('brand_id') === '0' || $request->input('brand_id') === 0) {
            $request->merge(['brand_id' => null]);
        }
        if ($request->input('hs_code') === '') {
            $request->merge(['hs_code' => null]);
        }
        if ($request->input('warranty_policy') === '') {
            $request->merge(['warranty_policy' => null]);
        }
        if ($request->input('description') === '') {
            $request->merge(['description' => null]);
        }
        if ($request->input('slug') === '') {
            $request->merge(['slug' => null]);
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'category_id' => ['required', 'exists:categories,id'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'hs_code' => ['nullable', 'string', 'max:30'],
            'origin_country' => ['required', 'string', 'max:100'],
            'warranty_policy' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'specifications' => ['nullable', 'array'],
            'is_published' => ['boolean'],
            'is_featured' => ['boolean'],
            'default_selling_price' => ['required', 'numeric', 'min:0'],
            'default_purchase_cost' => ['nullable', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode_ean' => ['nullable', 'string', 'max:100'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['nullable', 'integer', 'min:0'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'image_url' => ['nullable', 'string'],
            'image' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,avif', 'max:512'],
            'gallery_images' => ['nullable', 'array'],
            'gallery_images.*' => ['file', 'mimes:jpeg,png,jpg,webp,avif', 'max:512'],
            'gallery_urls' => ['nullable', 'array'],
            'gallery_urls.*' => ['nullable', 'string'],
        ]);

        $rawSlug = ! empty($validated['slug']) ? $validated['slug'] : $validated['name'];
        $productSlug = Product::generateUniqueSlug($rawSlug);

        $product = Product::create([
            'name' => $validated['name'],
            'slug' => $productSlug,
            'category_id' => $validated['category_id'],
            'brand_id' => $validated['brand_id'] ?? null,
            'hs_code' => $validated['hs_code'] ?? null,
            'origin_country' => $validated['origin_country'],
            'warranty_policy' => $validated['warranty_policy'] ?? null,
            'description' => $validated['description'] ?? null,
            'specifications' => $validated['specifications'] ?? [],
            'is_published' => $validated['is_published'] ?? true,
            'is_featured' => $validated['is_featured'] ?? false,
            'seo_title' => $validated['seo_title'] ?? null,
            'seo_description' => $validated['seo_description'] ?? null,
        ]);

        // Attach primary image if uploaded or URL provided
        if ($request->hasFile('image')) {
            $product->addMediaFromRequest('image')->toMediaCollection('products');
        } elseif (! empty($validated['image_url'])) {
            try {
                $product->addMediaFromUrl($validated['image_url'])->toMediaCollection('products');
            } catch (\Throwable) {
                // Ignore if sandbox or network blocks external image fetch
            }
        }

        // Attach additional gallery images if uploaded
        if ($request->hasFile('gallery_images')) {
            foreach ($request->file('gallery_images') as $galleryFile) {
                if ($galleryFile && $galleryFile->isValid()) {
                    $product->addMedia($galleryFile)->toMediaCollection('products');
                }
            }
        }
        if (! empty($validated['gallery_urls']) && is_array($validated['gallery_urls'])) {
            foreach ($validated['gallery_urls'] as $galleryUrl) {
                if (! empty($galleryUrl) && filter_var($galleryUrl, FILTER_VALIDATE_URL)) {
                    try {
                        $product->addMediaFromUrl($galleryUrl)->toMediaCollection('products');
                    } catch (\Throwable) {
                        // Ignore if fetch fails
                    }
                }
            }
        }

        // Create default base variant
        $variants = $generateAction(
            $product,
            [],
            (float) $validated['default_selling_price'],
            (float) ($validated['default_purchase_cost'] ?? 0.0),
            (float) ($validated['weight_kg'] ?? 0.500)
        );

        $baseVariant = $variants->first();
        if ($baseVariant) {
            $variantUpdates = [];
            if (! empty($validated['sku'])) {
                $baseCustomSku = strtoupper($validated['sku']);
                $customSku = $baseCustomSku;
                $skuCounter = 1;
                while (ProductVariant::where('sku', $customSku)->where('id', '!=', $baseVariant->id)->exists()) {
                    $customSku = "{$baseCustomSku}-{$skuCounter}";
                    $skuCounter++;
                }
                $variantUpdates['sku'] = $customSku;
            }
            if (! empty($validated['barcode_ean'])) {
                $variantUpdates['barcode_ean'] = $validated['barcode_ean'];
            }
            if (isset($validated['compare_at_price'])) {
                $variantUpdates['compare_at_price_bdt'] = (float) $validated['compare_at_price'];
            }
            if (! empty($variantUpdates)) {
                $baseVariant->update($variantUpdates);
            }

            // Assign initial stock to primary warehouse (supports 0 or any positive integer)
            $initialStock = isset($validated['stock_quantity']) ? (int) $validated['stock_quantity'] : 0;
            $this->syncVariantStock($baseVariant, $initialStock);
        }

        return redirect()->route('admin.products.index')
            ->with('success', "Product '{$product->name}' created successfully.");
    }

    /**
     * Show the form for editing an existing product.
     */
    public function edit(Product $product): Response
    {
        $defaultVariant = $product->defaultVariant ?? $product->variants()->first();
        if ($defaultVariant) {
            $defaultVariant->loadMissing('stocks');
        }

        $mediaItems = $product->getMedia('products');
        $galleryList = [];
        if ($mediaItems->isNotEmpty()) {
            $galleryList = $mediaItems->map(fn ($m, $index) => [
                'id' => (string) $m->id,
                'file_name' => $m->file_name,
                'url' => ($m->hasGeneratedConversion('card_600') ? $m->getUrl('card_600') : null) ?: $m->getUrl(),
                'full_url' => ($m->hasGeneratedConversion('gallery_1200') ? $m->getUrl('gallery_1200') : null) ?: $m->getUrl(),
                'thumb_url' => ($m->hasGeneratedConversion('thumb_300') ? $m->getUrl('thumb_300') : null) ?: $m->getUrl(),
                'size_kb' => round($m->size / 1024),
                'is_primary' => $index === 0,
                'is_media' => true,
            ])->values()->all();
        } elseif (! empty($product->specifications['gallery_urls']) && is_array($product->specifications['gallery_urls'])) {
            $galleryList = collect($product->specifications['gallery_urls'])->map(fn ($url, $index) => [
                'id' => 'spec_'.$index,
                'file_name' => 'external-photo-'.($index + 1),
                'url' => $url,
                'full_url' => $url,
                'thumb_url' => $url,
                'size_kb' => null,
                'is_primary' => $index === 0,
                'is_media' => false,
            ])->values()->all();
        }

        $firstMedia = $product->getFirstMedia('products');
        $primaryImageUrl = '';
        if ($firstMedia) {
            $primaryImageUrl = ($firstMedia->hasGeneratedConversion('thumb_300') ? $firstMedia->getUrl('thumb_300') : null) ?: $firstMedia->getUrl();
        } else {
            $primaryImageUrl = $product->getFirstMediaUrl('thumbnail') ?: ($product->specifications['image_url'] ?? '');
        }

        return Inertia::render('Admin/Catalog/ProductForm', [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'category_id' => $product->category_id,
                'brand_id' => $product->brand_id,
                'hs_code' => $product->hs_code,
                'origin_country' => $product->origin_country,
                'warranty_policy' => $product->warranty_policy,
                'description' => $product->description,
                'specifications' => $product->specifications ?? [],
                'is_published' => $product->is_published,
                'is_featured' => $product->is_featured,
                'seo_title' => $product->seo_title,
                'seo_description' => $product->seo_description,
                'image_url' => $primaryImageUrl,
                'media_gallery' => $galleryList,
                'default_selling_price' => $defaultVariant ? (float) $defaultVariant->selling_price_bdt : 0,
                'default_purchase_cost' => $defaultVariant ? (float) $defaultVariant->purchase_cost_bdt : 0,
                'compare_at_price' => $defaultVariant ? (float) ($defaultVariant->compare_at_price_bdt ?? 0) : 0,
                'sku' => $defaultVariant?->sku ?? '',
                'barcode_ean' => $defaultVariant?->barcode_ean ?? '',
                'weight_kg' => $defaultVariant ? (float) $defaultVariant->weight_kg : 0.5,
                'stock_quantity' => $defaultVariant ? $defaultVariant->available_quantity : 0,
            ],
            'categories' => Category::active()->orderBy('name')->get(['id', 'name']),
            'brands' => Brand::active()->orderBy('name')->get(['id', 'name', 'origin_country']),
            'countries' => $this->getCountryList(),
        ]);
    }

    /**
     * Update an existing product.
     */
    public function update(Request $request, Product $product): RedirectResponse
    {
        if ($request->input('brand_id') === '' || $request->input('brand_id') === '0' || $request->input('brand_id') === 0) {
            $request->merge(['brand_id' => null]);
        }
        if ($request->input('hs_code') === '') {
            $request->merge(['hs_code' => null]);
        }
        if ($request->input('warranty_policy') === '') {
            $request->merge(['warranty_policy' => null]);
        }
        if ($request->input('description') === '') {
            $request->merge(['description' => null]);
        }
        if ($request->input('slug') === '') {
            $request->merge(['slug' => null]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'category_id' => ['required', 'exists:categories,id'],
            'brand_id' => ['nullable', 'exists:brands,id'],
            'hs_code' => ['nullable', 'string', 'max:30'],
            'origin_country' => ['required', 'string', 'max:100'],
            'warranty_policy' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'specifications' => ['nullable', 'array'],
            'is_published' => ['boolean'],
            'is_featured' => ['boolean'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'image_url' => ['nullable', 'string'],
            'default_selling_price' => ['nullable', 'numeric', 'min:0'],
            'default_purchase_cost' => ['nullable', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode_ean' => ['nullable', 'string', 'max:100'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['nullable', 'integer', 'min:0'],
            'image' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,avif', 'max:512'],
            'gallery_images' => ['nullable', 'array'],
            'gallery_images.*' => ['file', 'mimes:jpeg,png,jpg,webp,avif', 'max:512'],
            'gallery_urls' => ['nullable', 'array'],
            'gallery_urls.*' => ['nullable', 'string'],
            'deleted_media_ids' => ['nullable', 'array'],
            'deleted_media_ids.*' => ['nullable'],
        ]);

        if (! empty($validated['slug'])) {
            $validated['slug'] = Product::generateUniqueSlug($validated['slug'], (string) $product->id);
        }

        $product->update($validated);

        // Delete any marked media items
        if (! empty($validated['deleted_media_ids']) && is_array($validated['deleted_media_ids'])) {
            foreach ($validated['deleted_media_ids'] as $delId) {
                if (is_numeric($delId)) {
                    $product->media()->where('id', $delId)->delete();
                }
            }
        }

        // Handle Primary Image replacement without deleting rest of gallery
        $existingMedia = $product->getMedia('products');
        if ($request->hasFile('image')) {
            if ($existingMedia->isNotEmpty()) {
                $firstMedia = $existingMedia->first();
                $firstMedia->delete();
            }
            $product->addMediaFromRequest('image')->toMediaCollection('products');
        } elseif ($this->isNewExternalImageUrl($validated['image_url'] ?? null, $product)) {
            try {
                if ($existingMedia->isNotEmpty()) {
                    $firstMedia = $existingMedia->first();
                    $firstMedia->delete();
                }
                $product->addMediaFromUrl($validated['image_url'])->toMediaCollection('products');
            } catch (\Throwable) {
                // Ignore if sandbox or network blocks external image fetch
            }
        }

        // Attach new gallery images
        if ($request->hasFile('gallery_images')) {
            foreach ($request->file('gallery_images') as $galleryFile) {
                if ($galleryFile && $galleryFile->isValid()) {
                    $product->addMedia($galleryFile)->toMediaCollection('products');
                }
            }
        }
        if (! empty($validated['gallery_urls']) && is_array($validated['gallery_urls'])) {
            foreach ($validated['gallery_urls'] as $galleryUrl) {
                if (! empty($galleryUrl) && filter_var($galleryUrl, FILTER_VALIDATE_URL)) {
                    try {
                        $product->addMediaFromUrl($galleryUrl)->toMediaCollection('products');
                    } catch (\Throwable) {
                        // Ignore if fetch fails
                    }
                }
            }
        }

        // Update default variant if prices, sku, or stock quantity changed
        $defaultVariant = $product->defaultVariant ?? $product->variants()->first();
        if ($defaultVariant) {
            $vUpdates = [];
            if (isset($validated['default_selling_price'])) {
                $vUpdates['selling_price_bdt'] = (float) $validated['default_selling_price'];
            }
            if (isset($validated['default_purchase_cost'])) {
                $vUpdates['purchase_cost_bdt'] = (float) $validated['default_purchase_cost'];
            }
            if (isset($validated['compare_at_price'])) {
                $vUpdates['compare_at_price_bdt'] = (float) $validated['compare_at_price'];
            }
            if (! empty($validated['sku'])) {
                $vUpdates['sku'] = strtoupper($validated['sku']);
            }
            if (! empty($validated['barcode_ean'])) {
                $vUpdates['barcode_ean'] = $validated['barcode_ean'];
            }
            if (isset($validated['weight_kg'])) {
                $vUpdates['weight_kg'] = (float) $validated['weight_kg'];
            }
            if (! empty($vUpdates)) {
                $defaultVariant->update($vUpdates);
            }

            // Sync inventory stock quantity
            if (isset($validated['stock_quantity'])) {
                $this->syncVariantStock($defaultVariant, (int) $validated['stock_quantity']);
            }
        }

        return redirect()->route('admin.products.index')
            ->with('success', "Product '{$product->name}' updated successfully.");
    }

    /**
     * Delete an individual media item from a product.
     */
    public function destroyMedia(Product $product, int|string $mediaId): JsonResponse
    {
        $media = $product->media()->where('id', $mediaId)->first();
        if (! $media) {
            return response()->json(['success' => false, 'message' => 'Image not found.'], 404);
        }

        $media->delete();

        return response()->json([
            'success' => true,
            'message' => 'Gallery photo deleted successfully.',
            'remaining_count' => $product->getMedia('products')->count(),
        ]);
    }

    /**
     * Delete an existing product and its variants.
     */
    public function destroy(Product $product): RedirectResponse
    {
        $name = $product->name;
        $product->delete();

        return redirect()->route('admin.products.index')
            ->with('success', "Product '{$name}' deleted successfully.");
    }

    /**
     * Show the Matrix Variant Editor for a product.
     */
    public function matrix(Product $product): Response
    {
        $product->load(['category', 'brand', 'variants.stocks']);

        $thumbUrl = $product->getFirstMediaUrl('products', 'thumb_300')
            ?: ($product->getFirstMediaUrl('products')
            ?: ($product->getFirstMediaUrl('thumbnail')
            ?: (! empty($product->specifications['image_url']) ? (string) $product->specifications['image_url'] : null)));

        $defaultVariant = $product->defaultVariant ?? $product->variants->first();

        return Inertia::render('Admin/Catalog/ProductMatrixEditor', [
            'product' => [
                'id' => (string) $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'category_name' => $product->category?->name ?? 'Uncategorized',
                'brand_name' => $product->brand?->name ?? 'Generic',
                'thumbnail_url' => $thumbUrl ?: null,
                'default_selling_price' => $defaultVariant ? (float) $defaultVariant->selling_price_bdt : 0.0,
                'default_purchase_cost' => $defaultVariant ? (float) $defaultVariant->purchase_cost_bdt : 0.0,
                'default_weight_kg' => $defaultVariant ? (float) $defaultVariant->weight_kg : 0.5,
                'total_stock' => (int) $product->variants->sum(fn ($v) => $v->available_quantity),
                'variants' => $product->variants->map(fn (ProductVariant $v) => [
                    'id' => (string) $v->id,
                    'sku' => $v->sku,
                    'barcode_ean' => $v->barcode_ean,
                    'attributes' => $v->attributes ?? [],
                    'purchase_cost_bdt' => (float) $v->purchase_cost_bdt,
                    'selling_price_bdt' => (float) $v->selling_price_bdt,
                    'weight_kg' => (float) $v->weight_kg,
                    'stock_quantity' => (int) $v->available_quantity,
                    'is_active' => (bool) $v->is_active,
                ]),
            ],
        ]);
    }

    /**
     * Generate Cartesian product variants from submitted attribute matrix.
     */
    public function generateVariants(
        Request $request,
        Product $product,
        GenerateProductVariantsAction $action
    ): RedirectResponse {
        $validated = $request->validate([
            'attributes' => ['required', 'array', 'min:1'],
            'attributes.*' => ['required', 'array', 'min:1'],
            'selling_price_bdt' => ['required', 'numeric', 'min:0'],
            'purchase_cost_bdt' => ['nullable', 'numeric', 'min:0'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
        ]);

        $action(
            $product,
            $validated['attributes'],
            (float) $validated['selling_price_bdt'],
            (float) ($validated['purchase_cost_bdt'] ?? 0.0),
            (float) ($validated['weight_kg'] ?? 0.500)
        );

        return redirect()->route('admin.products.matrix', $product)
            ->with('success', 'Product variants generated successfully.');
    }

    /**
     * Delete an individual SKU variant.
     */
    public function deleteVariant(Product $product, ProductVariant $variant): RedirectResponse
    {
        if ($variant->product_id !== $product->id) {
            abort(404);
        }

        $sku = $variant->sku;
        $variant->delete();

        return redirect()->route('admin.products.matrix', $product)
            ->with('success', "Variant '{$sku}' deleted successfully.");
    }

    /**
     * Retrieve or automatically initialize the primary central fulfillment warehouse.
     */
    private function getOrCreatePrimaryWarehouse(): Warehouse
    {
        return Warehouse::where('is_primary', true)->first()
            ?? Warehouse::first()
            ?? Warehouse::create([
                'code' => 'DHK-CENTRAL',
                'name' => 'Dhaka Central Distribution Hub (Tejgaon)',
                'address' => 'Plot 42, Tejgaon Industrial Area, Dhaka-1208',
                'contact_number' => '+8801711000000',
                'is_primary' => true,
                'is_active' => true,
            ]);
    }

    /**
     * Synchronize inventory stock quantity for a variant in the primary warehouse.
     */
    private function syncVariantStock(ProductVariant $variant, int $quantity): void
    {
        app(StockMovementContext::class)->run('stock_set', function () use ($variant, $quantity) {
            $primaryWarehouse = $this->getOrCreatePrimaryWarehouse();

            // The form shows AVAILABLE stock, so on hand = typed amount + units still reserved
            // for pending orders. Reservations are kept so those orders cannot be oversold.
            $stock = InventoryStock::query()->firstOrNew([
                'warehouse_id' => $primaryWarehouse->id,
                'product_variant_id' => $variant->id,
            ]);
            $reserved = (int) ($stock->reserved_quantity ?? 0);
            $stock->reserved_quantity = $reserved;
            $stock->physical_quantity = max(0, $quantity) + $reserved;
            $stock->bin_location ??= 'MAIN-01';
            $stock->save();
        }, null, null, 'Stock quantity set on the product form');
    }

    /**
     * Common trading origin country list.
     *
     * @return array<int, string>
     */
    private function getCountryList(): array
    {
        return [
            'Bangladesh',
            'China',
            'United Arab Emirates',
            'United States',
            'United Kingdom',
            'Japan',
            'Germany',
            'South Korea',
            'India',
            'Thailand',
            'Vietnam',
            'Malaysia',
            'Singapore',
        ];
    }

    /**
     * True only when the admin pasted a new absolute image URL, not one of the
     * product's own media URLs (original or any conversion) sent back by the form.
     */
    private function isNewExternalImageUrl(?string $url, Product $product): bool
    {
        if ($url === null || $url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        foreach ($product->getMedia('products') as $media) {
            $ownUrls = [$media->getUrl(), $media->getFullUrl()];
            foreach (array_keys($media->generated_conversions ?? []) as $conversion) {
                $ownUrls[] = $media->getUrl($conversion);
            }
            foreach ($ownUrls as $own) {
                if ($own === $url || (string) parse_url($own, PHP_URL_PATH) === $path) {
                    return false;
                }
            }
        }

        return true;
    }
}
