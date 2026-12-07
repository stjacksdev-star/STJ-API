<?php

namespace App\Services;

use App\Support\StorefrontImageUrl;
use App\Support\StorefrontProductExclusions;
use App\Support\StorefrontProductSearch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StorefrontCatalogService
{
    private const PRODUCTS_PER_PAGE = 24;

    private const CONTAINER_PARENT_CATEGORY_IDS = [
        19 => [3, 5],
        20 => [4, 6],
    ];

    private const GROUP_MAPPINGS = [
        'girls' => ['Niñas'],
        'boys' => ['Niños'],
        'toddlers' => ['Toddler Niñas', 'Toddler Niños'],
        'babies' => ['Bebas', 'Bebos', 'Bebes Unisex'],
        'adults' => ['Damas', 'Caballeros'],
        'teens' => ['Teen Chicas', 'Teen Chicos'],
        'accessories' => ['Ropa Interior y Accesorios', 'Cuidado Personal', 'Otros'],
    ];

    public function __construct(
        private readonly ProductListAvailabilityService $productListAvailabilityService,
        private readonly ?StorefrontProductPromotionPresenter $promotionPresenter = null,
    ) {}

    public function forCountry(string $countryCode, ?string $query = null, array $filters = []): array
    {
        $country = $this->resolveCountry($countryCode);
        $trimmedQuery = trim((string) $query);
        $activeGroup = trim((string) ($filters['group'] ?? ''));
        $activeCategory = trim((string) ($filters['category'] ?? ''));
        $activeSubcategories = $this->requestedSubcategories($filters);
        $activeSubcategory = $activeSubcategories[0] ?? 0;
        $activeFit = trim((string) ($filters['fit'] ?? ''));
        $activeSort = trim((string) ($filters['sort'] ?? 'featured'));
        $activeStore = trim((string) ($filters['store'] ?? ''));
        $requestedPage = max(1, (int) ($filters['page'] ?? 1));
        $promoOnly = filter_var($filters['promo'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $sizes = array_values(array_unique(array_filter(array_map($this->facetKey(...), $filters['sizes'] ?? []), 'strlen')));
        $characters = array_values(array_unique(array_filter(array_map($this->facetKey(...), $filters['characters'] ?? []), 'strlen')));
        $withFacets = ($filters['withFacets'] ?? false) || $sizes !== [] || $characters !== [];
        $facets = ['sizes' => [], 'characters' => []];

        if (! $country) {
            return [
                'filters' => [
                    'groups' => $this->groupFilters(),
                    'filterGroups' => [],
                    'categories' => [],
                    'sorts' => $this->sortFilters(),
                    'promotions' => $this->promotionFilters(),
                    'facets' => $facets,
                    'active' => [
                        'sizes' => $sizes,
                        'characters' => $characters,
                        'group' => $activeGroup,
                        'category' => $activeCategory,
                        'subcategory' => $activeSubcategory ?: '',
                        'subcategories' => $activeSubcategories,
                        'fit' => $activeFit,
                        'sort' => $activeSort,
                        'promo' => $promoOnly,
                    ],
                ],
                'products' => [],
                'categoryHero' => null,
                'search' => [
                    'query' => $trimmedQuery,
                    'total' => 0,
                ],
                'pagination' => [
                    'currentPage' => 1,
                    'lastPage' => 1,
                    'perPage' => self::PRODUCTS_PER_PAGE,
                    'total' => 0,
                ],
            ];
        }

        $baseQuery = DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->leftJoin('stj_categorias as c', 'c.cat_id', '=', 'p.pro_categoria')
            ->leftJoin('stj_sub_categorias as sc', 'sc.sca_id', '=', 'p.pro_sub_categoria')
            ->where('pp.ppa_pais', $country->pai_id)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_estatus', 'ACTIVO');
        StorefrontProductExclusions::apply($baseQuery, 'p');

        if ($trimmedQuery !== '') {
            StorefrontProductSearch::apply($baseQuery, $trimmedQuery);
        }

        $this->applyGroupFilter($baseQuery, $activeGroup);
        $productsQuery = clone $baseQuery;
        $this->applyCategoryFilter($productsQuery, $activeCategory);
        if ($activeSubcategories !== []) {
            $productsQuery->whereIn('p.pro_sub_categoria', $activeSubcategories);
        }
        $this->applyDenimFitFilter($productsQuery, $activeFit);
        $this->applySort($productsQuery, $activeSort);

        $productsQuery
            ->orderByDesc('pp.ppa_es_popular')
            ->orderByDesc('p.pro_registro')
            ->orderBy('p.pro_id');

        $promotionContext = ['checkoutType' => $filters['checkoutType'] ?? 'DOMICILIO', 'storeCode' => $activeStore ?: null];
        $availability = null;

        if ($withFacets) {
            $candidates = (clone $productsQuery)->get([
                'p.pro_id', 'p.pro_codigo', 'p.pro_personaje', 'pp.ppa_precio',
            ]);
            if ($promoOnly) {
                $eligiblePromotions = ($this->promotionPresenter ?? app(StorefrontProductPromotionPresenter::class))
                    ->resolve($candidates, (int) $country->pai_id, (string) $country->pai_codigo, $promotionContext);
                $candidates = $candidates->filter(fn ($product) => ($eligiblePromotions->get((int) $product->pro_id)['promotion'] ?? null) !== null);
            }

            $availability = $this->facetAvailability($country, $activeStore, $candidates);
            [$facets, $matches] = $this->filterByFacets($candidates, $availability['availabilityBySku'], $sizes, $characters);
        }

        $total = $withFacets ? $matches->count() : (clone $productsQuery)->count('p.pro_id');
        $lastPage = max(1, (int) ceil($total / self::PRODUCTS_PER_PAGE));
        $currentPage = min($requestedPage, $lastPage);

        if ($withFacets) {
            $productsQuery->whereIn('p.pro_id', $matches->forPage($currentPage, self::PRODUCTS_PER_PAGE)->pluck('pro_id'));
        } else {
            $productsQuery->forPage($currentPage, self::PRODUCTS_PER_PAGE);
        }

        $rawProducts = $productsQuery
            ->select([
                'p.pro_id',
                'p.pro_codigo',
                'p.pro_thumbs',
                'p.pro_nombre',
                'p.pro_descripcion',
                'p.pro_marca',
                'p.pro_oc_categoria',
                'p.pro_tallas',
                'pp.ppa_precio',
                'pp.ppa_es_popular',
                'sc.sca_nombre as subcategoria_nombre',
                'c.cat_nombre as categoria_nombre',
            ])
            ->get();

        $availability ??= $this->productListAvailabilityService->summarize(
            strtolower((string) $country->pai_codigo),
            $rawProducts->map(fn ($product) => ['pro_codigo' => $product->pro_codigo])->all(),
            $activeStore !== '' ? $activeStore : null,
        );

        $commercial = ($this->promotionPresenter ?? app(StorefrontProductPromotionPresenter::class))->resolve(
            $rawProducts,
            (int) $country->pai_id,
            (string) $country->pai_codigo,
            $promotionContext,
        );
        $products = $rawProducts
            ->map(function ($product) use ($country, $availability, $commercial) {
                $category = trim((string) ($product->categoria_nombre ?: $product->pro_oc_categoria ?: 'Catalogo'));
                $subcategory = trim((string) ($product->subcategoria_nombre ?: ''));
                $resolved = $commercial->get((int) $product->pro_id);
                $promotion = $resolved['promotion'] ?? null;
                $regularPrice = round((float) $product->ppa_precio, 2);
                $finalPrice = round((float) ($resolved['finalTotal'] ?? $regularPrice), 2);
                $hasDiscount = $promotion !== null
                    && (int) round($finalPrice * 100) < (int) round($regularPrice * 100);
                $badge = (string) ($promotion['displayLabel'] ?? ($product->ppa_es_popular ? 'Popular' : 'Disponible'));
                $description = trim((string) $product->pro_descripcion);
                $sku = trim((string) $product->pro_codigo);
                $availabilitySummary = $availability['availabilityBySku'][$sku] ?? null;

                if ($description === '') {
                    $description = $subcategory !== ''
                        ? "Categoria {$category} | {$subcategory}"
                        : "Categoria {$category}";
                }

                return [
                    'id' => (int) $product->pro_id,
                    'name' => trim((string) $product->pro_nombre),
                    'slug' => Str::slug((string) $product->pro_nombre).'-'.$product->pro_id,
                    'sku' => $sku,
                    'price' => $finalPrice,
                    'previousPrice' => $hasDiscount ? $regularPrice : null,
                    'discountPercentage' => $promotion['discountPercentage'] ?? null,
                    'promoName' => $promotion['displayLabel'] ?? '',
                    'promotion' => $promotion,
                    'currency' => $this->currencyForCountry(strtolower((string) $country->pai_codigo)),
                    'badge' => $badge,
                    'category' => $category,
                    'brand' => trim((string) ($product->pro_marca ?: 'ST JACKS')),
                    'description' => $description,
                    'sizes' => trim((string) ($product->pro_tallas ?: '')),
                    'availableSizes' => $availabilitySummary['availableSizes'] ?? [],
                    'hasStock' => (bool) ($availabilitySummary['hasStock'] ?? false),
                    'stockTotal' => (int) ($availabilitySummary['totalQuantity'] ?? 0),
                    'imageUrl' => StorefrontImageUrl::image((string) $product->pro_thumbs, 'p400'),
                ];
            })
            ->when($promoOnly && ! $withFacets, fn ($items) => $items->filter(fn (array $item) => $item['promotion'] !== null))
            ->values()
            ->all();

        $categories = (clone $baseQuery)
            ->select([
                'c.cat_nombre',
                DB::raw('COUNT(*) as total'),
            ])
            ->whereNotNull('c.cat_nombre')
            ->groupBy('c.cat_nombre')
            ->orderBy('c.cat_nombre')
            ->limit(12)
            ->get()
            ->map(fn ($category) => [
                'label' => trim((string) $category->cat_nombre),
                'value' => trim((string) $category->cat_nombre),
                'count' => (int) $category->total,
            ])
            ->filter(fn (array $category) => $category['label'] !== '')
            ->values()
            ->all();

        return [
            'filters' => [
                'groups' => $this->groupFilters(),
                'filterGroups' => $this->filterGroups((int) $country->pai_id),
                'categories' => $categories,
                'sorts' => $this->sortFilters(),
                'promotions' => $this->promotionFilters(),
                'facets' => $facets,
                'active' => [
                    'sizes' => $sizes,
                    'characters' => $characters,
                    'group' => $activeGroup,
                    'category' => $activeCategory,
                    'subcategory' => $activeSubcategory ?: '',
                    'subcategories' => $activeSubcategories,
                    'fit' => $activeFit,
                    'sort' => $activeSort,
                    'promo' => $promoOnly,
                ],
            ],
            'products' => $products,
            'categoryHero' => $this->categoryHero($activeGroup, $activeCategory),
            'search' => [
                'query' => $trimmedQuery,
                'total' => $total,
            ],
            'pagination' => [
                'currentPage' => $currentPage,
                'lastPage' => $lastPage,
                'perPage' => self::PRODUCTS_PER_PAGE,
                'total' => $total,
            ],
            'availability' => [
                'activeStoreCode' => $availability['activeStoreCode'] ?? null,
                'usedSource' => $availability['usedSource'] ?? null,
            ],
        ];
    }

    private function facetAvailability(object $country, string $store, Collection $products): array
    {
        $availability = ['availabilityBySku' => [], 'activeStoreCode' => null, 'usedSource' => null];
        foreach ($products->pluck('pro_codigo')->unique()->values()->chunk(250) as $codes) {
            $batch = $this->productListAvailabilityService->summarize(
                strtolower((string) $country->pai_codigo),
                $codes->map(fn ($code) => ['pro_codigo' => $code])->all(),
                $store ?: null,
            );

            $availability['availabilityBySku'] += $batch['availabilityBySku'];
            $availability['activeStoreCode'] = $batch['activeStoreCode'];
            $availability['usedSource'] = $batch['usedSource'];
        }

        return $availability;
    }

    private function filterByFacets(Collection $products, array $availability, array $sizes, array $characters): array
    {
        $sizeOptions = [];
        $characterOptions = [];
        $matches = $products->filter(function ($product) use ($availability, $sizes, $characters, &$sizeOptions, &$characterOptions) {
            $sku = trim((string) $product->pro_codigo);
            $productSizes = $availability[$sku]['availableSizes'] ?? [];
            $character = Str::squish((string) $product->pro_personaje);
            $characterKey = $this->facetKey($character);
            $matchesSize = $sizes === [] || array_intersect($sizes, array_map($this->facetKey(...), $productSizes)) !== [];
            $matchesCharacter = $characters === [] || in_array($characterKey, $characters, true);

            // Keep alternatives within each facet available when selecting several values.
            if ($matchesCharacter) {
                foreach ($productSizes as $size) {
                    $sizeOptions[$this->facetKey($size)] ??= $size;
                }
            }

            if ($matchesSize && $characterKey !== '') {
                $characterOptions[$characterKey] ??= $character;
            }

            return $matchesSize && $matchesCharacter;
        });

        return [[
            'sizes' => $this->facetOptions($sizeOptions, $sizes),
            'characters' => $this->facetOptions($characterOptions, $characters),
        ], $matches];
    }

    private function facetOptions(array $options, array $selected): array
    {
        $options += array_combine($selected, $selected);
        uasort($options, 'strnatcasecmp');

        return collect($options)->map(fn ($label, $value) => [
            'value' => (string) $value,
            'label' => $label,
        ])->values()->all();
    }

    private function facetKey(string $value): string
    {
        return Str::lower(Str::squish($value));
    }

    private function resolveCountry(string $countryCode): ?object
    {
        return DB::table('stj_paises')
            ->select(['pai_id', 'pai_codigo', 'pai_nombre'])
            ->where('pai_codigo', strtoupper($countryCode))
            ->first();
    }

    private function currencyForCountry(string $countryCode): string
    {
        return match ($countryCode) {
            'gt' => 'GTQ',
            'cr' => 'CRC',
            'do' => 'DOP',
            'hn' => 'HNL',
            've' => 'USD',
            default => 'USD',
        };
    }

    private function applyGroupFilter($query, string $group): void
    {
        $categories = self::GROUP_MAPPINGS[$group] ?? null;

        if (! $categories) {
            return;
        }

        $additionalSubcategoryIds = $this->additionalSubcategoryIds($categories);

        $query->where(function ($scope) use ($categories, $additionalSubcategoryIds) {
            $scope->whereIn('c.cat_nombre', $categories);

            if ($additionalSubcategoryIds !== []) {
                $scope->orWhereIn('p.pro_sub_categoria', $additionalSubcategoryIds);
            }
        });
    }

    /**
     * Categories may explicitly absorb products from subcategories that belong
     * to other categories. The database remains the authority for this scope.
     */
    private function additionalSubcategoryIds(array $categoryNames): array
    {
        return DB::table('stj_categorias')
            ->whereIn('cat_nombre', $categoryNames)
            ->where('cat_si_sub_otras', 1)
            ->pluck('cat_sub_otras')
            ->flatMap(function ($value) {
                return preg_split('/\s*,\s*/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            })
            ->filter(fn ($id) => ctype_digit((string) $id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function applyCategoryFilter($query, string $category): void
    {
        if ($category === '') {
            return;
        }

        $definition = $this->categoryDefinition($category);

        if (! $definition) {
            $query->where('c.cat_nombre', $category);

            return;
        }

        $additionalSubcategoryIds = $definition->cat_si_sub_otras
            ? $this->parseSubcategoryIds($definition->cat_sub_otras)
            : [];
        $parentCategoryIds = self::CONTAINER_PARENT_CATEGORY_IDS[(int) $definition->cat_id] ?? [];

        $query->where(function ($scope) use ($definition, $additionalSubcategoryIds, $parentCategoryIds) {
            $scope->where('p.pro_categoria', (int) $definition->cat_id);

            if ($additionalSubcategoryIds !== []) {
                $scope->orWhere(function ($additionalScope) use ($additionalSubcategoryIds, $parentCategoryIds) {
                    $additionalScope->whereIn('p.pro_sub_categoria', $additionalSubcategoryIds);

                    if ($parentCategoryIds !== []) {
                        $additionalScope->whereIn('p.pro_categoria', $parentCategoryIds);
                    }
                });
            }
        });
    }

    private function applySort($query, string $sort): void
    {
        match ($sort) {
            'newest' => $query
                ->whereDate('pp.ppa_fecha_activo', '>=', now()->subDays(30)->toDateString())
                ->orderByDesc('pp.ppa_fecha_activo'),
            'price_asc' => $query->orderBy('pp.ppa_precio'),
            'price_desc' => $query->orderByDesc('pp.ppa_precio'),
            default => $query
                ->orderByDesc('pp.ppa_es_popular')
                ->orderByDesc('p.pro_registro'),
        };
    }

    private function applyDenimFitFilter($query, string $fit): void
    {
        if ($fit === '') {
            return;
        }

        $query->whereNotNull('p.pro_denim_fit')
            ->whereRaw("TRIM(p.pro_denim_fit) <> ''")
            ->where('p.pro_denim_fit', $fit);
    }

    private function categoryHero(string $group, string $activeCategory = ''): ?array
    {
        $categories = self::GROUP_MAPPINGS[$group] ?? null;

        if ($activeCategory === '' && ! $categories) {
            return null;
        }

        $category = DB::table('stj_categorias')
            ->select([
                'cat_nombre',
                'cat_header',
                'cat_descripcion',
                'cat_orden',
            ])
            ->when(
                $activeCategory !== '',
                fn ($query) => $query->where(function ($scope) use ($activeCategory) {
                    $scope->where('cat_codigo', $activeCategory)
                        ->orWhere('cat_nombre', $activeCategory);
                }),
                fn ($query) => $query->whereIn('cat_nombre', $categories),
            )
            ->orderByRaw("TRIM(COALESCE(cat_header, '')) = ''")
            ->orderByRaw("TRIM(COALESCE(cat_descripcion, '')) = ''")
            ->orderByRaw('cat_orden IS NULL')
            ->orderBy('cat_orden')
            ->orderBy('cat_nombre')
            ->first();

        if (! $category) {
            return null;
        }

        return [
            'title' => trim((string) $category->cat_nombre),
            'description' => trim((string) $category->cat_descripcion),
            'image' => $this->categoryAsset($category->cat_header),
        ];
    }

    private function categoryDefinition(string $category): ?object
    {
        return DB::table('stj_categorias')
            ->where(function ($query) use ($category) {
                $query->where('cat_codigo', $category)
                    ->orWhere('cat_nombre', $category);
            })
            ->first(['cat_id', 'cat_si_sub_otras', 'cat_sub_otras']);
    }

    private function parseSubcategoryIds(mixed $value): array
    {
        return collect(preg_split('/\s*,\s*/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->filter(fn ($id) => ctype_digit((string) $id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function requestedSubcategories(array $filters): array
    {
        $selected = $this->parseSubcategoryIds($filters['subcategories'] ?? '');
        $legacy = (int) ($filters['subcategory'] ?? 0);

        if ($legacy > 0) {
            $selected[] = $legacy;
        }

        return array_values(array_unique($selected));
    }

    private function groupFilters(): array
    {
        return [
            ['value' => 'girls', 'label' => 'Ninas'],
            ['value' => 'boys', 'label' => 'Ninos'],
            ['value' => 'toddlers', 'label' => 'Toddlers'],
            ['value' => 'babies', 'label' => 'Bebes'],
            ['value' => 'adults', 'label' => 'Adultos'],
            ['value' => 'teens', 'label' => 'Juvenil'],
            ['value' => 'accessories', 'label' => 'Accesorios'],
        ];
    }

    private function filterGroups(int $countryId): array
    {
        $definitions = [
            ['key' => 'girls', 'categoryId' => 5],
            ['key' => 'boys', 'categoryId' => 6],
            ['key' => 'toddler-girls', 'categoryId' => 3],
            ['key' => 'toddler-boys', 'categoryId' => 4],
            ['key' => 'baby-girls', 'categoryId' => 1],
            ['key' => 'baby-boys', 'categoryId' => 2],
            ['key' => 'babies-unisex', 'categoryId' => 16],
            ['key' => 'women', 'categoryId' => 7],
            ['key' => 'men', 'categoryId' => 8],
            ['key' => 'teen-girls', 'categoryId' => 14],
            ['key' => 'teen-boys', 'categoryId' => 13],
        ];

        $categories = DB::table('stj_categorias')
            ->whereIn('cat_id', array_column($definitions, 'categoryId'))
            ->get(['cat_id', 'cat_codigo', 'cat_nombre'])
            ->keyBy('cat_id');

        $groups = collect($definitions)->map(function (array $definition) use ($categories, $countryId): ?array {
            $category = $categories->get($definition['categoryId']);
            if (! $category) return null;

            return [
                'key' => $definition['key'],
                'group' => $this->groupKeyForCategory((int) $category->cat_id),
                'categoryId' => (int) $category->cat_id,
                'categoryCode' => trim((string) $category->cat_codigo),
                'label' => trim((string) $category->cat_nombre),
                'subcategories' => $this->filterSubcategories($countryId, [(int) $category->cat_id]),
            ];
        })->filter()->values();

        $accessories = DB::table('stj_categorias')->where('cat_id', 10)
            ->first(['cat_id', 'cat_codigo', 'cat_nombre', 'cat_si_sub_otras', 'cat_sub_otras']);
        $accessoryIds = $accessories && $accessories->cat_si_sub_otras
            ? $this->parseSubcategoryIds($accessories->cat_sub_otras)
            : [];

        if ($accessories && $accessoryIds !== []) {
            $accessorySubcategories = collect($this->filterSubcategories($countryId, [], $accessoryIds))
                ->groupBy(fn (array $subcategory) => Str::lower(Str::ascii($subcategory['label'])))
                ->map(function ($items): array {
                    $first = $items->first();
                    return [
                        'id' => (int) $first['id'],
                        'ids' => $items->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                        'label' => $first['label'],
                        'productCount' => $items->sum('productCount'),
                    ];
                })
                ->sortBy(fn (array $subcategory) => Str::lower(Str::ascii($subcategory['label'])), SORT_NATURAL)
                ->values()
                ->all();
            $groups->push([
                'key' => 'accessories',
                'group' => 'accessories',
                'categoryId' => (int) $accessories->cat_id,
                'categoryCode' => trim((string) $accessories->cat_codigo),
                'label' => 'Accesorios',
                'subcategories' => $accessorySubcategories,
            ]);
        }

        return $groups->filter(fn (array $group) => $group['subcategories'] !== [])->values()->all();
    }

    private function filterSubcategories(int $countryId, array $categoryIds = [], array $subcategoryIds = []): array
    {
        return DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->join('stj_sub_categorias as sc', 'sc.sca_id', '=', 'p.pro_sub_categoria')
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_estatus', 'ACTIVO')
            ->when($categoryIds !== [], fn ($query) => $query->whereIn('p.pro_categoria', $categoryIds))
            ->when($subcategoryIds !== [], fn ($query) => $query->whereIn('p.pro_sub_categoria', $subcategoryIds))
            ->groupBy('sc.sca_id', 'sc.sca_nombre')
            ->orderBy('sc.sca_nombre')
            ->get(['sc.sca_id', 'sc.sca_nombre', DB::raw('COUNT(DISTINCT p.pro_id) as product_count')])
            ->map(fn (object $subcategory) => [
                'id' => (int) $subcategory->sca_id,
                'label' => trim((string) $subcategory->sca_nombre),
                'productCount' => (int) $subcategory->product_count,
            ])
            ->all();
    }

    private function groupKeyForCategory(int $categoryId): string
    {
        return match ($categoryId) {
            5 => 'girls',
            6 => 'boys',
            3, 4 => 'toddlers',
            1, 2, 16 => 'babies',
            7, 8 => 'adults',
            13, 14 => 'teens',
            9, 10 => 'accessories',
            default => '',
        };
    }

    private function sortFilters(): array
    {
        return [
            ['value' => 'featured', 'label' => 'Destacados'],
            ['value' => 'newest', 'label' => 'Novedades'],
            ['value' => 'price_asc', 'label' => 'Precio menor'],
            ['value' => 'price_desc', 'label' => 'Precio mayor'],
        ];
    }

    private function promotionFilters(): array
    {
        return [
            ['value' => '1', 'label' => 'Solo rebajas'],
        ];
    }

    private function categoryAsset(mixed $path): ?string
    {
        $path = trim((string) $path);

        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        if (str_starts_with($path, '/images/') || str_starts_with($path, 'images/')) {
            return StorefrontImageUrl::asset($path);
        }

        $baseUrl = rtrim((string) config('filesystems.disks.spaces.url'), '/')
            ?: 'https://stj-assets.sfo3.cdn.digitaloceanspaces.com';

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'categorias/')) {
            return $baseUrl.'/'.$path;
        }

        return $baseUrl.'/categorias/'.$path;
    }
}
