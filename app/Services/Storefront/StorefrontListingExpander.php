<?php

namespace App\Services\Storefront;

use App\Models\Product;
use App\Models\ProductPosUnit;
use App\Models\StoreSetting;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StorefrontListingExpander
{
    /**
     * Check if split selling units is globally enabled.
     */
    public function enabled(): bool
    {
        return StoreSetting::getBool('split_selling_units_in_listing', true);
    }

    /**
     * Get the configured behavior for out-of-stock packaging units.
     * Values: 'show_out_of_stock' | 'hide'
     */
    public function outOfStockBehavior(): string
    {
        return StoreSetting::get('split_unit_out_of_stock_behavior', 'show_out_of_stock');
    }

    /**
     * Eager loading definition for storefront product queries.
     */
    public function eagerLoad(): array
    {
        if (!$this->enabled()) {
            return [];
        }

        return [
            'posUnits' => function ($q) {
                $q->where('unit_kind', 'additional')
                  ->where('is_enabled_online', true)
                  ->where('show_in_listing', true)
                  ->where('synced_standard_price', '>', 0)
                  ->where('quantity_in_base_units', '>', 1)
                  ->orderBy('sort_order')
                  ->orderBy('id');
            }
        ];
    }

    /**
     * Paginate a filtered storefront Product query directly at the SQL level
     * using a UNION ALL of base product cards and eligible split selling-unit cards.
     *
     * When splitting is disabled in Admin Settings, falls back cleanly to standard
     * single-table Eloquent pagination with zero extra joins or overhead.
     */
    public function paginateQuery(
        EloquentBuilder $filteredQuery,
        int $perPage = 24,
        ?string $searchTerm = null,
        string $sort = 'default',
        ?string $collection = null,
        array $relations = ['category', 'brand:id,name,slug,logo']
    ): LengthAwarePaginator {
        if (!$this->enabled()) {
            $fallback = clone $filteredQuery;
            $this->applyStandardEloquentSorting($fallback, $sort, $collection);

            return $fallback->with($relations)->paginate($perPage)->withQueryString();
        }

        $page = max(1, (int) Paginator::resolveCurrentPage('page'));
        $searchNormalized = $searchTerm ? trim($searchTerm) : null;
        $outOfStockRule = $this->outOfStockBehavior();

        // Build base & unit slot queries (without sort SELECTs first so COUNT(*) is fast)
        $baseSlotQuery = $this->buildBaseSlotQuery($filteredQuery, $searchNormalized);
        $unitSlotQuery = $this->buildUnitSlotQuery($filteredQuery, $searchNormalized, $outOfStockRule);

        // UNION ALL preserves all rows, so total = count(base) + count(units) without materializing a temp union table
        $total = (clone $baseSlotQuery)->count() + (clone $unitSlotQuery)->count();

        if ($total === 0) {
            return (new ConcreteLengthAwarePaginator(
                collect(),
                0,
                $perPage,
                $page,
                ['path' => Paginator::resolveCurrentPath()]
            ))->withQueryString();
        }

        // Attach aligned SELECT columns and outer ORDER BY for the requested sort mode
        $this->selectSlotColumns($baseSlotQuery, false, $sort, $collection);
        $this->selectSlotColumns($unitSlotQuery, true, $sort, $collection);

        $unionQuery = $baseSlotQuery->unionAll($unitSlotQuery);

        $orderedQuery = DB::query()->fromSub($unionQuery, 'storefront_listings');
        $this->applyUnionSorting($orderedQuery, $sort, $collection);

        // Fetch ONLY the exact page slice (e.g. 16 rows) from MySQL
        $slotRows = $orderedQuery
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get(['product_id', 'unit_id']);

        $items = $this->hydrateSlots($slotRows, $relations);

        return (new ConcreteLengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath()]
        ))->withQueryString();
    }

    /**
     * Split a search query into normalized tokens (supports multi-word searches like "Coca-Cola Carton"
     * and tolerates extra spaces in product names like "Peak Yoghurt   1Liter").
     *
     * @return array<int, string>
     */
    public function tokenizeSearch(?string $searchTerm): array
    {
        if ($searchTerm === null) {
            return [];
        }

        $trimmed = trim($searchTerm);
        if ($trimmed === '') {
            return [];
        }

        $tokens = preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique($tokens)), 0, 8);
    }

    /**
     * Apply storefront search filtering to a Product query so products match when all search
     * words appear across the product name, brand name, or any eligible split selling unit.
     */
    public function applySearchFilter(EloquentBuilder $query, string $searchTerm): void
    {
        $tokens = $this->tokenizeSearch($searchTerm);
        if (empty($tokens)) {
            return;
        }

        foreach ($tokens as $token) {
            $like = '%' . $token . '%';
            $query->where(function ($q) use ($like) {
                $q->where('products.name', 'like', $like)
                  ->orWhereHas('brand', fn ($bq) => $bq->where('name', 'like', $like))
                  ->orWhereHas('posUnits', function ($uq) use ($like) {
                      $uq->where('unit_kind', 'additional')
                         ->where('is_enabled_online', true)
                         ->where('show_in_listing', true)
                         ->where('synced_standard_price', '>', 0)
                         ->where('quantity_in_base_units', '>', 1)
                         ->where(function ($sub) use ($like) {
                             $sub->where('online_label', 'like', $like)
                                 ->orWhere('unit_name', 'like', $like);
                         });
                  });
            });
        }
    }

    /**
     * Build the base-product half of the UNION ALL slot query.
     */
    protected function buildBaseSlotQuery(EloquentBuilder $filteredQuery, ?string $searchTerm): QueryBuilder
    {
        $query = (clone $filteredQuery)->toBase();
        $query->columns = null;
        $query->orders = null;

        $tokens = $this->tokenizeSearch($searchTerm);
        if (!empty($tokens)) {
            $query->where(function ($outer) use ($tokens) {
                $outer->where(function ($parentAllTokens) use ($tokens) {
                    foreach ($tokens as $token) {
                        $like = '%' . $token . '%';
                        $parentAllTokens->where(function ($q) use ($like) {
                            $q->where('products.name', 'like', $like)
                              ->orWhereExists(function ($bq) use ($like) {
                                  $bq->select(DB::raw(1))
                                     ->from('brands')
                                     ->whereColumn('brands.id', 'products.brand_id')
                                     ->where('brands.name', 'like', $like);
                              });
                        });
                    }
                })->orWhereNotExists(function ($uq) {
                    $uq->select(DB::raw(1))
                       ->from('product_pos_units')
                       ->whereColumn('product_pos_units.product_id', 'products.id')
                       ->where('product_pos_units.unit_kind', 'additional')
                       ->where('product_pos_units.is_enabled_online', true)
                       ->where('product_pos_units.show_in_listing', true)
                       ->where('product_pos_units.synced_standard_price', '>', 0)
                       ->where('product_pos_units.quantity_in_base_units', '>', 1);
                });
            });
        }

        return $query;
    }

    /**
     * Build the split selling-unit half of the UNION ALL slot query.
     */
    protected function buildUnitSlotQuery(
        EloquentBuilder $filteredQuery,
        ?string $searchTerm,
        string $outOfStockRule
    ): QueryBuilder {
        $query = (clone $filteredQuery)->toBase();
        $query->columns = null;
        $query->orders = null;

        $query->join('product_pos_units', 'product_pos_units.product_id', '=', 'products.id')
              ->where('product_pos_units.unit_kind', 'additional')
              ->where('product_pos_units.is_enabled_online', true)
              ->where('product_pos_units.show_in_listing', true)
              ->where('product_pos_units.synced_standard_price', '>', 0)
              ->where('product_pos_units.quantity_in_base_units', '>', 1);

        if ($outOfStockRule === 'hide') {
            $query->whereRaw(
                "NOT (products.inventory_source = 'pos' AND products.pos_sync_status IN ('missing_pos_item', 'inactive_pos_item', 'mapping_sync_failed')) " .
                "AND FLOOR(COALESCE(products.stock, 0) / GREATEST(1, product_pos_units.quantity_in_base_units)) > 0"
            );
        }

        $tokens = $this->tokenizeSearch($searchTerm);
        if (!empty($tokens)) {
            foreach ($tokens as $token) {
                $like = '%' . $token . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('products.name', 'like', $like)
                      ->orWhereExists(function ($bq) use ($like) {
                          $bq->select(DB::raw(1))
                             ->from('brands')
                             ->whereColumn('brands.id', 'products.brand_id')
                             ->where('brands.name', 'like', $like);
                      })
                      ->orWhereRaw(
                          "COALESCE(NULLIF(TRIM(product_pos_units.online_label), ''), product_pos_units.unit_name) LIKE ?",
                          [$like]
                      );
                });
            }
        }

        return $query;
    }

    /**
     * Attach matching SELECT columns to each branch of the UNION ALL query.
     */
    protected function selectSlotColumns(QueryBuilder $query, bool $isUnit, string $sort, ?string $collection): void
    {
        $selects = [
            'products.id as product_id',
            DB::raw($isUnit ? 'product_pos_units.id as unit_id' : 'NULL as unit_id'),
            DB::raw($isUnit ? '1 as is_unit' : '0 as is_unit'),
            DB::raw($isUnit ? 'COALESCE(product_pos_units.sort_order, 0) as unit_sort_order' : '0 as unit_sort_order'),
        ];

        $effectiveSort = $this->resolveEffectiveSort($sort, $collection);

        switch ($effectiveSort) {
            case 'name_asc':
            case 'name_desc':
                $selects[] = 'products.name as sort_name';
                break;

            case 'price_asc':
            case 'price_desc':
                $selects[] = DB::raw(
                    $isUnit
                        ? 'product_pos_units.synced_standard_price as sort_price'
                        : 'COALESCE(NULLIF(products.discount_price, 0), products.price) as sort_price'
                );
                break;

            case 'popular':
                $selects[] = DB::raw('COALESCE((SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.product_id = products.id), 0) as sort_sales');
                break;

            case 'featured':
                $selects[] = DB::raw('COALESCE(products.is_featured, 0) as sort_featured');
                $selects[] = 'products.created_at as sort_created_at';
                break;

            case 'flash_sales':
                $selects[] = DB::raw("CASE WHEN products.special_price_to IS NOT NULL THEN products.special_price_to ELSE '9999-12-31 23:59:59' END as sort_flash_end");
                break;

            case 'latest':
                $selects[] = 'products.created_at as sort_created_at';
                break;

            case 'default_recommended':
                $selects[] = DB::raw(
                    $isUnit
                        ? "CASE WHEN NOT (products.inventory_source = 'pos' AND products.pos_sync_status IN ('missing_pos_item', 'inactive_pos_item', 'mapping_sync_failed')) AND FLOOR(COALESCE(products.stock, 0) / GREATEST(1, product_pos_units.quantity_in_base_units)) > 0 THEN 1 ELSE 0 END as sort_in_stock"
                        : 'CASE WHEN COALESCE(products.stock, 0) > 0 THEN 1 ELSE 0 END as sort_in_stock'
                );
                $selects[] = DB::raw('COALESCE(products.is_featured, 0) as sort_featured');
                $selects[] = DB::raw(
                    $isUnit
                        ? '0 as sort_discounted'
                        : 'CASE WHEN (COALESCE(products.discount_price, 0) > 0 OR COALESCE(products.special_price, 0) > 0) THEN 1 ELSE 0 END as sort_discounted'
                );
                $selects[] = DB::raw(
                    $isUnit
                        ? "CASE WHEN ((product_pos_units.image IS NOT NULL AND product_pos_units.image != '') OR (products.image IS NOT NULL AND products.image != '')) THEN 1 ELSE 0 END as sort_has_image"
                        : "CASE WHEN (products.image IS NOT NULL AND products.image != '') THEN 1 ELSE 0 END as sort_has_image"
                );
                $selects[] = DB::raw('COALESCE((SELECT SUM(oi.quantity) FROM order_items oi WHERE oi.product_id = products.id), 0) as sort_sales');
                break;

            case 'newest':
            default:
                // product_id is already selected
                break;
        }

        $query->select($selects);
    }

    /**
     * Apply deterministic outer ORDER BY on the combined UNION ALL subquery.
     */
    protected function applyUnionSorting(QueryBuilder $query, string $sort, ?string $collection): void
    {
        $effectiveSort = $this->resolveEffectiveSort($sort, $collection);

        switch ($effectiveSort) {
            case 'name_asc':
                $query->orderBy('sort_name', 'asc');
                break;
            case 'name_desc':
                $query->orderBy('sort_name', 'desc');
                break;
            case 'price_asc':
                $query->orderBy('sort_price', 'asc');
                break;
            case 'price_desc':
                $query->orderBy('sort_price', 'desc');
                break;
            case 'popular':
                $query->orderBy('sort_sales', 'desc');
                break;
            case 'featured':
                $query->orderBy('sort_featured', 'desc')
                      ->orderBy('sort_created_at', 'desc');
                break;
            case 'flash_sales':
                $query->orderBy('sort_flash_end', 'asc');
                break;
            case 'latest':
                $query->orderBy('sort_created_at', 'desc');
                break;
            case 'default_recommended':
                $query->orderBy('sort_in_stock', 'desc')
                      ->orderBy('sort_featured', 'desc')
                      ->orderBy('sort_discounted', 'desc')
                      ->orderBy('sort_has_image', 'desc')
                      ->orderBy('sort_sales', 'desc');
                break;
            case 'newest':
            default:
                break;
        }

        // Strict deterministic tie-breaker guarantees zero skipped or duplicated cards across pages
        $query->orderBy('product_id', 'desc')
              ->orderBy('is_unit', 'asc')
              ->orderBy('unit_sort_order', 'asc')
              ->orderBy('unit_id', 'asc');
    }

    /**
     * Apply equivalent sorting directly on a standard Eloquent Product query
     * when split selling units is disabled in Admin Settings.
     */
    protected function applyStandardEloquentSorting(EloquentBuilder $query, string $sort, ?string $collection): void
    {
        $effectiveSort = $this->resolveEffectiveSort($sort, $collection);

        switch ($effectiveSort) {
            case 'name_asc':
                $query->orderBy('name', 'asc')->orderBy('id', 'desc');
                break;
            case 'name_desc':
                $query->orderBy('name', 'desc')->orderBy('id', 'desc');
                break;
            case 'price_asc':
                $query->orderByRaw('COALESCE(NULLIF(discount_price, 0), price) ASC')->orderBy('id', 'desc');
                break;
            case 'price_desc':
                $query->orderByRaw('COALESCE(NULLIF(discount_price, 0), price) DESC')->orderBy('id', 'desc');
                break;
            case 'newest':
                $query->latest('id');
                break;
            case 'popular':
                $query->withSum('orderItems', 'quantity')
                      ->orderByDesc('order_items_sum_quantity')
                      ->orderByDesc('id');
                break;
            case 'featured':
                $query->orderByDesc('is_featured')->latest()->orderByDesc('id');
                break;
            case 'flash_sales':
                $query->orderByRaw("CASE WHEN special_price_to IS NOT NULL THEN special_price_to ELSE '9999-12-31 23:59:59' END ASC")
                      ->orderByDesc('id');
                break;
            case 'latest':
                $query->latest()->orderByDesc('id');
                break;
            case 'default_recommended':
            default:
                $query->withSum('orderItems', 'quantity')
                      ->orderByRaw('CASE WHEN stock > 0 THEN 1 ELSE 0 END DESC')
                      ->orderByDesc('is_featured')
                      ->orderByRaw('CASE WHEN (discount_price > 0 OR special_price > 0) THEN 1 ELSE 0 END DESC')
                      ->orderByRaw('CASE WHEN (image IS NOT NULL AND image != "") THEN 1 ELSE 0 END DESC')
                      ->orderByDesc('order_items_sum_quantity')
                      ->orderByDesc('id');
                break;
        }
    }

    /**
     * Normalize requested sort + collection into a single effective sort key.
     */
    protected function resolveEffectiveSort(string $sort, ?string $collection): string
    {
        switch ($sort) {
            case 'name_asc':
            case 'name_desc':
            case 'price_asc':
            case 'price_desc':
            case 'newest':
                return $sort;
            case 'popular':
            case 'best_selling':
                return 'popular';
        }

        if ($collection === 'best-sellers' || $collection === 'best_sellers') {
            return 'popular';
        }
        if ($collection === 'featured') {
            return 'featured';
        }
        if ($collection === 'flash-sales' || $collection === 'flash_sales' || $collection === 'flash_sale') {
            return 'flash_sales';
        }
        if (in_array($collection, ['new-arrivals', 'new_arrivals', 'most-searched', 'most_searched'], true)) {
            return 'latest';
        }

        return 'default_recommended';
    }

    /**
     * Hydrate the exact page slice of (product_id, unit_id) slots into Product card models.
     */
    protected function hydrateSlots(Collection $slotRows, array $relations): Collection
    {
        if ($slotRows->isEmpty()) {
            return collect();
        }

        $productIds = $slotRows->pluck('product_id')->unique()->values()->all();
        $unitIds = $slotRows->pluck('unit_id')->filter()->unique()->values()->all();

        $productsById = Product::whereIn('id', $productIds)
            ->with($relations)
            ->get()
            ->keyBy('id');

        $unitsById = !empty($unitIds)
            ? ProductPosUnit::whereIn('id', $unitIds)->get()->keyBy('id')
            : collect();

        $cards = collect();

        foreach ($slotRows as $slot) {
            $product = $productsById->get($slot->product_id);
            if (!$product) {
                continue;
            }

            if (empty($slot->unit_id)) {
                $cards->push($this->buildBaseProductCard(clone $product));
                continue;
            }

            $unit = $unitsById->get($slot->unit_id);
            if (!$unit) {
                continue;
            }

            $unitLabel = trim($unit->online_label ?: $unit->unit_name);
            $multiplier = max(1.0, (float) $unit->quantity_in_base_units);
            $isPosUnsynced = $product->inventory_source === 'pos'
                && in_array($product->pos_sync_status, ['missing_pos_item', 'inactive_pos_item', 'mapping_sync_failed'], true);
            $unitStock = $isPosUnsynced ? 0 : (int) floor((int) $product->stock / $multiplier);

            $cards->push($this->buildUnitProductCard($product, $unit, $unitStock, $multiplier, $unitLabel));
        }

        return $cards->values();
    }

    /**
     * Expand a paginator's product collection into base and unit cards.
     */
    public function expandPaginator(LengthAwarePaginator $paginator, ?string $searchTerm = null): LengthAwarePaginator
    {
        if (!$this->enabled()) {
            return $paginator;
        }

        $expandedCollection = $this->expand($paginator->getCollection(), $searchTerm);
        $paginator->setCollection($expandedCollection);

        return $paginator;
    }

    /**
     * Expand a collection and limit total output count (for carousels / widgets).
     */
    public function expandAndLimit(iterable $products, int $limit, ?string $searchTerm = null): Collection
    {
        $collection = $products instanceof Collection ? $products : collect($products);

        if (!$this->enabled()) {
            return $collection->take($limit)->values();
        }

        return $this->expand($collection, $searchTerm)->take($limit)->values();
    }

    /**
     * Main expansion logic: transforms a collection of Product models into
     * an expanded collection containing base product cards and individual selling unit cards.
     */
    public function expand(iterable $products, ?string $searchTerm = null): Collection
    {
        $collection = $products instanceof Collection ? $products : collect($products);

        if (!$this->enabled() || $collection->isEmpty()) {
            return $collection->values();
        }

        $searchTokens = array_map(fn ($t) => mb_strtolower($t), $this->tokenizeSearch($searchTerm));
        $outOfStockRule   = $this->outOfStockBehavior();

        $results = collect();

        foreach ($collection as $product) {
            if (!$product instanceof Product) {
                $results->push($product);
                continue;
            }

            // If product expiry tracking is enabled and product has expired, exclude if configured
            if ($product->isExpired() && StoreSetting::getBool('hide_expired_products_on_storefront', true)) {
                continue;
            }

            // Determine if parent matches all search tokens directly (across name + brand)
            $parentHaystack = mb_strtolower($product->name . ' ' . ($product->brand?->name ?? ''));
            $parentMatched = empty($searchTokens)
                || collect($searchTokens)->every(fn ($tok) => str_contains($parentHaystack, $tok));

            $listableUnits = $product->posUnits 
                ? $product->posUnits->filter(function ($u) {
                    return $u->unit_kind === 'additional'
                        && $u->is_enabled_online
                        && $u->show_in_listing
                        && (float) $u->synced_standard_price > 0
                        && (float) $u->quantity_in_base_units > 1;
                })
                : collect();

            // 1. Base Product Card
            // If search was specifically for a unit name (and didn't match product name), base card may be excluded
            if ($parentMatched || $listableUnits->isEmpty()) {
                $baseCard = $this->buildBaseProductCard($product);
                $results->push($baseCard);
            }

            // 2. Unit Cards
            if ($listableUnits->isNotEmpty()) {
                foreach ($listableUnits as $unit) {
                    $unitLabel = trim($unit->online_label ?: $unit->unit_name);
                    $unitHaystack = $parentHaystack . ' ' . mb_strtolower($unitLabel);

                    // If searching and combined parent+unit text doesn't match all tokens, skip
                    if (!empty($searchTokens) && !collect($searchTokens)->every(fn ($tok) => str_contains($unitHaystack, $tok))) {
                        continue;
                    }

                    $multiplier = max(1.0, (float) $unit->quantity_in_base_units);
                    
                    // Stock calculation
                    $isPosUnsynced = $product->inventory_source === 'pos' 
                        && in_array($product->pos_sync_status, ['missing_pos_item', 'inactive_pos_item', 'mapping_sync_failed'], true);

                    $unitStock = $isPosUnsynced ? 0 : (int) floor((int) $product->stock / $multiplier);

                    // Out of stock behavior
                    if ($unitStock <= 0 && $outOfStockRule === 'hide') {
                        continue;
                    }

                    $unitCard = $this->buildUnitProductCard($product, $unit, $unitStock, $multiplier, $unitLabel);
                    $results->push($unitCard);
                }
            }
        }

        return $results->values();
    }

    /**
     * Build standard representation for base product card.
     */
    protected function buildBaseProductCard(Product $product): Product
    {
        $product->listing_key     = 'p' . $product->id;
        $product->is_unit_listing = false;
        $product->unit_id         = null;
        $product->unit_label      = null;
        $product->unit_multiplier = 1.0;
        $product->url_query       = [];

        return $product;
    }

    /**
     * Build cloned Product representation for a specific selling unit card.
     */
    protected function buildUnitProductCard(
        Product $parent, 
        ProductPosUnit $unit, 
        int $derivedStock, 
        float $multiplier, 
        string $unitLabel
    ): Product {
        // Clone parent product model so all accessors, category, brand, and relations remain intact
        $card = clone $parent;

        $multStr = rtrim(rtrim(number_format($multiplier, 2, '.', ''), '0'), '.');

        // Formulate friendly title (avoid repeating multiplier if label already has e.g. "x5" or "(24 Units)")
        $hasCountInLabel = preg_match('/(\bx\d+|\b\d+\s*(units|pcs|pieces|bottles|packs|cans|tins)\b)/i', $unitLabel);
        if ($hasCountInLabel) {
            $formattedTitle = "{$parent->name} {$unitLabel}";
        } else {
            $formattedTitle = "{$parent->name} {$unitLabel} x{$multStr}";
        }

        $unitPrice = (float) $unit->synced_standard_price;

        // Custom attributes for the unit card
        $card->listing_key     = "p{$parent->id}-u{$unit->id}";
        $card->is_unit_listing = true;
        $card->unit_id         = $unit->id;
        $card->unit_label      = $unitLabel;
        $card->unit_multiplier = $multiplier;
        $card->url_query       = ['unit' => $unit->id];

        // Override core display attributes
        $card->name            = $formattedTitle;
        $card->price           = $unitPrice;
        $card->effective_price = $unitPrice;
        $card->discount_price  = null;
        $card->special_price   = null;
        $card->is_on_flash_sale= false;
        $card->stock           = $derivedStock;

        // Image fallback: unit custom photo -> parent thumbnail -> empty
        if (!empty($unit->image)) {
            $card->image = $unit->image;
        }

        return $card;
    }
}

