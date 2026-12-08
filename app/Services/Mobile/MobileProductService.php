<?php

namespace App\Services\Mobile;

use App\Services\Inventory\ExternalInventoryProvider;
use App\Services\ProductDetailAvailabilityService;
use App\Services\ProductListAvailabilityService;
use App\Services\StorefrontProductPromotionPresenter;
use App\Support\ProductInventoryFacets;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileProductService
{
    private const DENIM_CONTAINER_PARENT_CATEGORY_IDS = [
        18 => [],
        19 => [3, 5],
        20 => [4, 6],
    ];
    /** @var array{channel: string, checkoutType: string, platform?: string} */
    private array $promotionContext = ['channel' => 'APP', 'checkoutType' => 'DOMICILIO'];

    private const RELATED_GENDERS = [
        'TEEN CHICOS' => ['TEEN CHICOS', 'CABALLEROS JUVENIL', 'CABALLERO', 'CABALLERO JUVENI', 'CABALLEROS'],
        'CABALLEROS JUVENIL' => ['TEEN CHICOS', 'CABALLEROS JUVENIL', 'CABALLERO', 'CABALLERO JUVENI', 'CABALLEROS'],
        'CABALLERO' => ['TEEN CHICOS', 'CABALLEROS JUVENIL', 'CABALLERO', 'CABALLERO JUVENI', 'CABALLEROS'],
        'CABALLERO JUVENI' => ['TEEN CHICOS', 'CABALLEROS JUVENIL', 'CABALLERO', 'CABALLERO JUVENI', 'CABALLEROS'],
        'CABALLEROS' => ['TEEN CHICOS', 'CABALLEROS JUVENIL', 'CABALLERO', 'CABALLERO JUVENI', 'CABALLEROS'],
        'TEEN CHICAS' => ['TEEN CHICAS', 'DAMAS JUVENIL', 'DAMAS'],
        'DAMAS JUVENIL' => ['TEEN CHICAS', 'DAMAS JUVENIL', 'DAMAS'],
        'DAMAS' => ['TEEN CHICAS', 'DAMAS JUVENIL', 'DAMAS'],
        'BEBOS' => ['BEBOS', 'NIÑOS', 'TODDLERS NIÑOS', 'TODDLERNIÑOS', 'TODDLER NIÑOS'],
        'NIÑOS' => ['BEBOS', 'NIÑOS', 'TODDLERS NIÑOS', 'TODDLERNIÑOS', 'TODDLER NIÑOS'],
        'TODDLERS NIÑOS' => ['BEBOS', 'NIÑOS', 'TODDLERS NIÑOS', 'TODDLERNIÑOS', 'TODDLER NIÑOS'],
        'TODDLERNIÑOS' => ['BEBOS', 'NIÑOS', 'TODDLERS NIÑOS', 'TODDLERNIÑOS', 'TODDLER NIÑOS'],
        'TODDLER NIÑOS' => ['BEBOS', 'NIÑOS', 'TODDLERS NIÑOS', 'TODDLERNIÑOS', 'TODDLER NIÑOS'],
        'BEBAS' => ['BEBAS', 'NIÑAS', 'TODDLERS NIÑAS', 'TODDLER NIÑAS'],
        'NIÑAS' => ['BEBAS', 'NIÑAS', 'TODDLERS NIÑAS', 'TODDLER NIÑAS'],
        'TODDLERS NIÑAS' => ['BEBAS', 'NIÑAS', 'TODDLERS NIÑAS', 'TODDLER NIÑAS'],
        'TODDLER NIÑAS' => ['BEBAS', 'NIÑAS', 'TODDLERS NIÑAS', 'TODDLER NIÑAS'],
    ];

    public function __construct(
        private readonly ProductListAvailabilityService $availability,
        private readonly ProductDetailAvailabilityService $detailAvailability,
        private readonly ExternalInventoryProvider $externalInventory,
        private readonly StorefrontProductPromotionPresenter $promotionPresenter,
    ) {}

    public function usePromotionContext(?string $checkoutType, ?string $platform = null): self
    {
        $checkout = strtoupper(trim((string) $checkoutType));
        $platform = strtoupper(trim((string) $platform));
        if (in_array($checkout, ['T', 'TIENDA'], true)) {
            $checkout = 'TIENDA';
        } elseif (in_array($checkout, ['', 'D', 'DOMICILIO'], true)) {
            $checkout = 'DOMICILIO';
        } else {
            throw ValidationException::withMessages(['tipoServicio' => 'La modalidad debe ser Domicilio o Tienda.']);
        }
        if ($platform !== '' && ! in_array($platform, ['IOS', 'ANDROID'], true)) {
            throw ValidationException::withMessages(['plataforma' => 'La plataforma debe ser IOS o ANDROID.']);
        }

        $this->promotionContext = array_filter([
            'channel' => 'APP',
            'checkoutType' => $checkout,
            'platform' => $platform !== '' ? $platform : null,
        ], fn ($value) => $value !== null);

        return $this;
    }

    public function barcode(int $countryId, string $barcode, string $storeCode): array
    {
        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        if (! $country) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages(['codigoTienda' => 'La tienda no pertenece al pais seleccionado.']);
        }

        $result = $this->externalInventory->fetchBarcode(
            $countryId,
            strtolower((string) $country->pai_codigo),
            trim($barcode),
        );
        if (! ($result['ok'] ?? false)) {
            throw ValidationException::withMessages([
                'codigo' => (string) ($result['error'] ?? 'No se pudo consultar el codigo de barras.'),
            ]);
        }

        $source = is_array($result['data'] ?? null) ? $result['data'] : [];
        $sku = trim((string) ($source['estilo'] ?? ''));
        if ($sku === '') {
            return ['resultado' => false, 'mensaje' => 'No encontramos un producto para ese codigo.', 'availability' => []];
        }

        $product = DB::table('stj_productos as p')
            ->join('stj_producto_pais as pp', 'pp.ppa_producto', '=', 'p.pro_id')
            ->where('p.pro_codigo', $sku)
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->first(['p.pro_id', 'p.pro_nombre', 'p.pro_codigo']);
        if (! $product) {
            return ['resultado' => false, 'mensaje' => 'El producto no esta disponible para el pais seleccionado.', 'availability' => []];
        }

        $storeColumns = ['tie_codigo'];
        if (Schema::hasColumn('stj_tiendas', 'tie_nombre')) {
            $storeColumns[] = 'tie_nombre';
        }
        $countryStores = DB::table('stj_tiendas')
            ->where('tie_pais', $countryId)
            ->get($storeColumns)
            ->keyBy(fn (object $store) => trim((string) $store->tie_codigo));
        $rows = collect(is_array($source['datos'] ?? null) ? $source['datos'] : [])
            ->map(function (array $row) {
                return [
                    'storeCode' => trim((string) ($row['codTienda'] ?? '')),
                    'storeName' => trim((string) ($row['tienda'] ?? '')),
                    'size' => trim((string) ($row['talla'] ?? '')),
                    'quantity' => max(0, (int) ($row['existencia'] ?? 0)),
                ];
            })
            ->filter(fn (array $row) => $row['storeCode'] !== '' && $row['size'] !== '' && $countryStores->has($row['storeCode']))
            ->groupBy('storeCode')
            ->map(function ($rows, string $code) use ($countryStores, $storeCode): array {
                $store = $countryStores->get($code);

                return [
                    'storeCode' => $code,
                    'storeName' => trim((string) ($store->tie_nombre ?? $rows->first()['storeName'] ?? '')),
                    'selected' => $code === $storeCode,
                    'sizes' => $rows->map(fn (array $row) => [
                        'size' => $row['size'],
                        'quantity' => min(4, $row['quantity']),
                        'quantityLabel' => $row['quantity'] > 4 ? '4+' : (string) $row['quantity'],
                    ])->values()->all(),
                ];
            })
            ->sortByDesc('selected')
            ->values()
            ->all();

        return [
            'resultado' => true,
            'mensaje' => '',
            'productId' => (int) $product->pro_id,
            'url' => rtrim((string) config('mobile.legacy_product_image_url'), '/').'/'.$sku.'.jpg',
            'titulo' => (string) $product->pro_nombre,
            'nombre' => trim((string) ($source['nombre'] ?? $product->pro_nombre)),
            'estilo' => 'SKU: '.$sku,
            'sku' => $sku,
            'availability' => $rows,
        ];
    }

    public function forCategory(int $countryId, int $categoryId, string $storeCode): array
    {
        [$country, $category, $storeCode] = $this->validatedContext(
            $countryId,
            $categoryId,
            $storeCode,
            'categoryId',
            'codigoTienda',
        );

        $query = $this->productQuery($countryId);
        $this->applyCategory($query, $category, []);
        $query->orderByDesc('p.pro_id')
            ->orderByDesc('p.pro_nombre');

        $products = $this->getProducts($query);
        $availability = $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        return $products
            ->filter(fn (object $product) => (bool) ($bySku[trim((string) $product->pro_codigo)]['hasStock'] ?? false))
            ->map(fn (object $product) => $this->legacyProduct($product, $bySku, $commercial->get((int) $product->pro_id), true))
            ->values()
            ->all();
    }

    public function search(int $countryId, string $text, string $storeCode, ?int $categoryId = null): array
    {
        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        if (! $country) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages(['codigoTienda' => 'La tienda no pertenece al pais seleccionado.']);
        }

        $terms = collect(preg_split('/\s+/', Str::ascii(mb_strtolower(trim($text), 'UTF-8'))) ?: [])
            ->map(fn (string $term) => preg_replace('/[^a-z0-9._-]+/', '', $term) ?: '')
            ->reject(fn (string $term) => $term === '' || in_array($term, ['a', 'la', 'el', 'de', 'para'], true))
            ->map(fn (string $term) => mb_strlen($term) > 4 ? mb_substr($term, 0, -1) : $term)
            ->unique()
            ->values();

        if ($terms->isEmpty()) {
            return [];
        }

        $hasTags = Schema::hasColumn('stj_productos', 'pro_tags');
        $query = $this->productQuery($countryId);
        if ($categoryId !== null) {
            $category = DB::table('stj_categorias')->where('cat_id', $categoryId)
                ->first(['cat_id', 'cat_si_sub_otras', 'cat_sub_otras', 'cat_marca']);
            if (! $category) {
                throw ValidationException::withMessages(['categoryId' => 'Categoria no encontrada.']);
            }
            $this->applyCategory($query, $category, []);
            $query->where('pp.ppa_precio', '>=', 0.99);
        }

        $query->where(function (Builder $search) use ($terms, $hasTags) {
            foreach ($terms as $term) {
                $pattern = '%'.$term.'%';
                $search->orWhereRaw('LOWER(p.pro_nombre) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(p.pro_codigo) LIKE ?', [$pattern]);
                if ($hasTags) {
                    $search->orWhereRaw('LOWER(p.pro_tags) LIKE ?', [$pattern]);
                }
            }
        })
            ->orderByDesc('p.pro_id');

        $products = $this->getProducts($query, 100);
        $availability = $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        return $products
            ->filter(fn (object $product) => (bool) ($bySku[trim((string) $product->pro_codigo)]['hasStock'] ?? false))
            ->take(13)
            ->map(fn (object $product) => $this->legacyProduct($product, $bySku, $commercial->get((int) $product->pro_id), true))
            ->values()
            ->all();
    }

    public function detail(int $countryId, int $productId, string $storeCode): array
    {
        if (! DB::table('stj_paises')->where('pai_id', $countryId)->exists()) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages(['codigoTienda' => 'La tienda no pertenece al pais seleccionado.']);
        }

        $product = DB::table('stj_productos as p')
            ->join('stj_producto_pais as pp', 'pp.ppa_producto', '=', 'p.pro_id')
            ->join('stj_categorias as c', 'c.cat_id', '=', 'p.pro_categoria')
            ->join('stj_sub_categorias as sc', 'sc.sca_id', '=', 'p.pro_sub_categoria')
            ->where('p.pro_id', $productId)
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->first([
                'p.pro_id', 'p.pro_nombre', 'p.pro_descripcion', 'p.pro_categoria',
                'p.pro_sub_categoria', 'c.cat_nombre', 'sc.sca_nombre', 'pp.ppa_precio',
            ]);

        if (! $product) {
            throw ValidationException::withMessages(['product' => 'Producto no encontrado para el pais seleccionado.']);
        }

        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        $resolved = $this->commercial(collect([$product]), $country, $storeCode)->get($productId);
        $promotion = $resolved['promotion'] ?? null;
        $regularPrice = (float) $product->ppa_precio;
        $finalPrice = (float) ($resolved['finalTotal'] ?? $regularPrice);

        return [
            'id' => $product->pro_id,
            'nombre' => mb_convert_case(mb_strtolower((string) $product->pro_nombre, 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
            'preciov2' => number_format($finalPrice, 2, '.', ''),
            'precio' => number_format($regularPrice, 2, '.', ''),
            'precioCD' => number_format($finalPrice, 2, '.', ''),
            'descuento' => $this->resolvedDiscountPercentage($resolved),
            'origen' => (string) ($promotion['origin'] ?? ''),
            'sello' => (string) ($promotion['logoUrl'] ?? ''),
            'ppa_promo_nombre' => (string) ($promotion['displayLabel'] ?? ''),
            'descripcion' => str_replace('-', '<br/>-', (string) $product->pro_descripcion),
            'categoria' => (int) $product->pro_categoria,
            'subCategoria' => (int) $product->pro_sub_categoria,
            'categoriaTxt' => (string) $product->cat_nombre,
            'subCategoriaTxt' => (string) $product->sca_nombre,
            'Domicilio' => true,
            'Tienda' => true,
        ];
    }

    public function sizes(int $countryId, string $sku, string $storeCode): array
    {
        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        if (! $country) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages(['codigoTienda' => 'La tienda no pertenece al pais seleccionado.']);
        }

        $product = DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_codigo', trim($sku))
            ->first(['p.pro_id']);
        if (! $product) {
            throw ValidationException::withMessages(['sku' => 'Producto no encontrado para el pais seleccionado.']);
        }

        $availability = $this->detailAvailability->forCountryAndSlug(
            strtolower((string) $country->pai_codigo),
            'mobile-product-'.(int) $product->pro_id,
            $storeCode,
            'product_detail',
        );
        if (! $availability) {
            throw ValidationException::withMessages(['sku' => 'No se pudo resolver la disponibilidad del producto.']);
        }

        $sizes = collect($availability['sizes'] ?? []);

        return [
            'records' => $sizes
                ->filter(fn (array $size) => (bool) ($size['availableInActiveStore'] ?? false))
                ->map(fn (array $size) => ['talla' => (string) $size['size']])
                ->values()
                ->all(),
            'records2' => $sizes
                ->map(fn (array $size) => ['talla' => (string) $size['size']])
                ->values()
                ->all(),
            'disp' => $this->availabilityTable($availability),
        ];
    }

    public function suggestions(int $countryId, int $productId, string $storeCode): array
    {
        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        if (! $country) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages(['codigoTienda' => 'La tienda no pertenece al pais seleccionado.']);
        }

        $seed = DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_id', $productId)
            ->first(['p.pro_id', 'p.pro_oc_personaje', 'p.pro_oc_genero']);
        if (! $seed) {
            throw ValidationException::withMessages(['product' => 'Producto no encontrado para el pais seleccionado.']);
        }

        $query = $this->productQuery($countryId)
            ->where('p.pro_id', '<>', $productId)
            ->where('p.pro_oc_personaje', (string) $seed->pro_oc_personaje);
        $genders = self::RELATED_GENDERS[strtoupper(trim((string) $seed->pro_oc_genero))] ?? [];
        if ($genders !== []) {
            $query->whereIn('p.pro_oc_genero', $genders);
        }

        $products = $query->inRandomOrder()->limit(30)->get([
            'p.pro_id', 'p.pro_codigo', 'p.pro_nombre', 'p.pro_descripcion', 'p.pro_marca', 'p.pro_oc_marca',
            'p.pro_categoria', 'p.pro_sub_categoria', 'p.pro_tallas', 'c.cat_nombre', 'sc.sca_nombre',
            'pp.ppa_precio',
        ]);
        $availability = $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        $popular = $products
            ->filter(fn (object $product) => (bool) ($bySku[trim((string) $product->pro_codigo)]['hasStock'] ?? false))
            ->take(10)
            ->map(function (object $product) use ($bySku, $commercial): array {
                $sku = trim((string) $product->pro_codigo);
                $resolved = $commercial->get((int) $product->pro_id);
                $promotion = $resolved['promotion'] ?? null;
                $regularPrice = (float) $product->ppa_precio;
                $finalPrice = (float) ($resolved['finalTotal'] ?? $regularPrice);
                $discountPercentage = $this->resolvedDiscountPercentage($resolved);

                return [
                    'id' => $product->pro_id,
                    'sku' => $sku,
                    'nombre' => $product->pro_nombre,
                    'precio' => number_format($regularPrice, 2, '.', ''),
                    'precioCD' => number_format($finalPrice, 2, '.', ''),
                    'descuento' => $discountPercentage,
                    'origen' => (string) ($promotion['origin'] ?? ''),
                    'sello' => (string) ($promotion['logoUrl'] ?? ''),
                    'ppa_promo_nombre' => (string) ($promotion['displayLabel'] ?? ''),
                    'pro_id' => $product->pro_id,
                    'pro_codigo' => $sku,
                    'pro_nombre' => $product->pro_nombre,
                    'pro_descripcion' => $product->pro_descripcion,
                    'pro_marca' => $this->normalizeBrand($product),
                    'pro_oc_marca' => $this->normalizeBrand($product),
                    'pro_categoria' => $product->pro_categoria,
                    'pro_sub_categoria' => $product->pro_sub_categoria,
                    'pro_tallas' => $product->pro_tallas,
                    'cat_nombre' => $product->cat_nombre,
                    'sca_nombre' => $product->sca_nombre,
                    'foto' => rtrim((string) config('mobile.legacy_product_image_url'), '/').'/'.rawurlencode($sku).'.jpg?'.rawurlencode((string) $product->pro_nombre),
                    'ppa_precio' => $product->ppa_precio,
                    'ppa_descuento' => $discountPercentage,
                    'ppa_origen_descuento' => (string) ($promotion['origin'] ?? ''),
                    'ppa_promo_logo' => (string) ($promotion['logoUrl'] ?? ''),
                    'ppa_tipo_descuento' => $promotion['type'] ?? null,
                    'ppa_precio_tienda' => number_format($finalPrice, 2, '.', ''),
                    'availableSizes' => $bySku[$sku]['availableSizes'] ?? [],
                    'hasStock' => true,
                ];
            })
            ->values()
            ->all();

        return ['populares' => $popular, 'resultado' => true];
    }

    public function photos(int $countryId, int $productId): array
    {
        if (! DB::table('stj_paises')->where('pai_id', $countryId)->exists()) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $product = DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_id', $productId)
            ->first(['p.pro_id', 'p.pro_nombre']);
        if (! $product) {
            throw ValidationException::withMessages(['product' => 'Producto no encontrado para el pais seleccionado.']);
        }

        $imageUrl = (string) config('mobile.legacy_product_image_url');

        return DB::table('stj_productos_fotos')
            ->where('pfo_producto', $productId)
            ->orderBy('pfo_orden')
            ->get(['pfo_url'])
            ->map(fn (object $photo): array => [
                'foto' => $imageUrl.'/'.ltrim((string) $photo->pfo_url, '/').'?'.(string) $product->pro_nombre,
            ])
            ->values()
            ->all();
    }

    public function favoriteStatus(int $countryId, int $productId, int $userId): array
    {
        if (! DB::table('stj_paises')->where('pai_id', $countryId)->exists()) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $productExists = DB::table('stj_producto_pais')
            ->where('ppa_pais', $countryId)
            ->where('ppa_producto', $productId)
            ->where('ppa_estado', 'ACTIVO')
            ->exists();
        if (! $productExists) {
            throw ValidationException::withMessages(['product' => 'Producto no encontrado para el pais seleccionado.']);
        }

        $isNewFavorite = Schema::hasTable('stj_favoritos') && DB::table('stj_favoritos')
            ->where('fav_pais', $countryId)
            ->where('fav_usuario', $userId)
            ->where('fav_producto', $productId)
            ->exists();
        $legacyState = Schema::hasTable('stj_hearts')
            ? DB::table('stj_hearts')
                ->where('hea_pais', $countryId)
                ->where('hea_usuario', $userId)
                ->where('hea_producto', $productId)
                ->orderByDesc('hea_id')
                ->value('hea_estado')
            : null;
        $favorite = $isNewFavorite || strtoupper(trim((string) $legacyState)) === 'ACTIVO';

        return [
            'resultado' => true,
            'favorito' => $favorite,
            'estado' => $favorite ? 'ACTIVO' : 'INACTIVO',
        ];
    }

    public function setFavorite(
        int $countryId,
        int $productId,
        int $userId,
        string $state,
        string $platform,
        array $legacyData = [],
    ): array {
        if (! DB::table('stj_paises')->where('pai_id', $countryId)->exists()) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $product = DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_id', $productId)
            ->first(['p.pro_id', 'p.pro_categoria', 'p.pro_sub_categoria']);
        if (! $product) {
            throw ValidationException::withMessages(['producto' => 'Producto no encontrado para el pais seleccionado.']);
        }

        $origin = strtoupper(trim($platform));
        if (! in_array($origin, ['IOS', 'ANDROID'], true)) {
            $origin = 'MOBILE';
        }

        DB::transaction(function () use ($countryId, $productId, $userId, $state, $origin, $legacyData, $product): void {
            if (Schema::hasTable('stj_favoritos')) {
                $key = [
                    'fav_pais' => $countryId,
                    'fav_usuario' => $userId,
                    'fav_producto' => $productId,
                ];
                if ($state === 'ACTIVO') {
                    $favorite = DB::table('stj_favoritos')->where($key);
                    if ($favorite->exists()) {
                        $favorite->update(['fav_origen' => $origin, 'fav_updated_at' => now()]);
                    } else {
                        DB::table('stj_favoritos')->insert($key + [
                            'fav_visitante' => null,
                            'fav_origen' => $origin,
                            'fav_created_at' => now(),
                            'fav_updated_at' => now(),
                        ]);
                    }
                } else {
                    DB::table('stj_favoritos')->where($key)->delete();
                }
            }

            // stj_favoritos is authoritative. Only use the legacy table as a fallback
            // on installations where the new table has not been created yet.
            if (! Schema::hasTable('stj_favoritos') && Schema::hasTable('stj_hearts')) {
                $key = [
                    'hea_pais' => $countryId,
                    'hea_usuario' => $userId,
                    'hea_producto' => $productId,
                ];
                $values = ['hea_estado' => $state];
                $optional = [
                    'hea_categoria' => $legacyData['categoria'] ?? $product->pro_categoria,
                    'hea_sub_categoria' => $legacyData['subCategoria'] ?? $product->pro_sub_categoria,
                ];
                foreach ($optional as $column => $value) {
                    if (Schema::hasColumn('stj_hearts', $column)) {
                        $values[$column] = $value;
                    }
                }

                if ($state === 'ACTIVO') {
                    DB::table('stj_hearts')->updateOrInsert($key, $values);
                } else {
                    DB::table('stj_hearts')->where($key)->update(['hea_estado' => 'INACTIVO']);
                }
            }
        });

        return [
            'resultado' => true,
            'mensaje' => 'Favorito actualizado.',
            'estado' => $state,
            'favorito' => $state === 'ACTIVO',
        ];
    }

    public function favorites(int $countryId, int $userId, string $storeCode): array
    {
        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        if (! $country) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages(['codigoTienda' => 'La tienda no pertenece al pais seleccionado.']);
        }

        $productIds = collect();
        if (Schema::hasTable('stj_favoritos')) {
            $productIds = DB::table('stj_favoritos')
                ->where('fav_pais', $countryId)
                ->where('fav_usuario', $userId)
                ->orderByDesc('fav_updated_at')
                ->orderByDesc('fav_id')
                ->pluck('fav_producto');
        }
        if (Schema::hasTable('stj_hearts')) {
            $legacyIds = DB::table('stj_hearts')
                ->where('hea_pais', $countryId)
                ->where('hea_usuario', $userId)
                ->where('hea_estado', 'ACTIVO')
                ->orderByDesc('hea_id')
                ->pluck('hea_producto');
            $productIds = $productIds->concat($legacyIds);
        }
        $productIds = $productIds->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($productIds->isEmpty()) {
            return [];
        }

        $productsById = $this->getProducts(
            $this->productQuery($countryId)->whereIn('p.pro_id', $productIds->all())
        )->keyBy(fn (object $product) => (int) $product->pro_id);
        $products = $productIds->map(fn (int $id) => $productsById->get($id))->filter()->values();
        $availability = $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        return $products->map(function (object $product) use ($bySku, $commercial): array {
            $item = $this->legacyProduct($product, $bySku, $commercial->get((int) $product->pro_id));
            $item['favorito'] = true;

            return $item;
        })->all();
    }

    private function availabilityTable(array $availability): string
    {
        $sizes = collect($availability['sizes'] ?? []);
        if ($sizes->isEmpty()) {
            return '';
        }

        $activeStore = $availability['activeStore'] ?? null;
        $stores = collect();
        if (is_array($activeStore) && trim((string) ($activeStore['code'] ?? '')) !== '') {
            $stores->put((string) $activeStore['code'], [
                'name' => (string) ($activeStore['name'] ?? $activeStore['code']),
                'active' => true,
                'quantities' => [],
            ]);
        }

        foreach ($sizes as $size) {
            $sizeName = (string) ($size['size'] ?? '');
            if ($activeStore) {
                $row = $stores->get((string) $activeStore['code']);
                $row['quantities'][$sizeName] = (int) ($size['quantityInActiveStore'] ?? 0);
                $stores->put((string) $activeStore['code'], $row);
            }
            foreach ($size['alternativeStores'] ?? [] as $alternative) {
                $code = (string) ($alternative['code'] ?? '');
                if ($code === '') {
                    continue;
                }
                $row = $stores->get($code, [
                    'name' => (string) ($alternative['name'] ?? $code),
                    'active' => false,
                    'quantities' => [],
                ]);
                $row['quantities'][$sizeName] = (int) ($alternative['quantity'] ?? 0);
                $stores->put($code, $row);
            }
        }

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<div class="tabs"><div class="tab"><div class="content"><table class="tbDisp" style="width:90%;margin:1em auto 2em;font-size:0.9em;"><thead><tr><td>Tienda</td>';
        foreach ($sizes as $size) {
            $html .= '<td>'.$escape((string) $size['size']).'</td>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($stores as $store) {
            $html .= '<tr'.($store['active'] ? ' style="background-color:yellow;"' : '').'><td>'.$escape($store['name']).'</td>';
            foreach ($sizes as $size) {
                $quantity = max(0, (int) ($store['quantities'][(string) $size['size']] ?? 0));
                $html .= '<td>'.($quantity > 4 ? '4+' : $quantity).'</td>';
            }
            $html .= '</tr>';
        }

        return $html.'</tbody></table></div></div></div>';
    }

    public function filter(int $countryId, array $filters): array
    {
        [$country, $category, $storeCode] = $this->validatedContext(
            $countryId,
            (int) $filters['categoria'],
            (string) $filters['tienda'],
        );

        $query = $this->productQuery($countryId)->where('pp.ppa_precio', '>', 0.99);

        $this->applyCategory($query, $category, $filters);
        $this->applyDenimFit($query, trim((string) ($filters['fit'] ?? '')));
        $this->applyPriceAndSizeFilters($query, $filters);

        // Compatibilidad temporal: las versiones publicadas de la app no envian
        // page/perPage y esperan el listado legado, limitado y solo con existencia.
        $usesPagination = array_key_exists('page', $filters) || array_key_exists('perPage', $filters);
        $withInventoryFacets = $usesPagination && ($filters['withInventoryFacets'] ?? false);
        $filterOptions = [];
        if ($usesPagination) {
            $filterOptions = $this->catalogFilterOptions(clone $query);
            $this->applyCatalogFilters($query, $filters);
        }
        $this->applySort($query, (string) ($filters['ordenamiento'] ?? 'Más recientes'));

        $availability = null;
        if ($usesPagination) {
            $page = max(1, (int) ($filters['page'] ?? 1));
            $perPage = max(1, min(100, (int) ($filters['perPage'] ?? 48)));
            if ($withInventoryFacets) {
                $query->orderBy('p.pro_id');
                $candidates = (clone $query)->get(['p.pro_id', 'p.pro_codigo', 'p.pro_personaje']);
                $availability = ['availabilityBySku' => [], 'availabilityRows' => []];
                foreach ($candidates->chunk(250) as $batch) {
                    $summary = $this->summarize($country, $batch, $storeCode);
                    $availability['availabilityBySku'] += $summary['availabilityBySku'] ?? [];
                    array_push($availability['availabilityRows'], ...($summary['availabilityRows'] ?? []));
                }

                [$facets, $matches] = ProductInventoryFacets::filter(
                    $candidates,
                    $availability['availabilityBySku'],
                    $filters['sizes'] ?? [],
                    $filters['characters'] ?? [],
                );
                $filterOptions += $facets;
            }

            $total = $withInventoryFacets ? $matches->count() : (clone $query)->count('p.pro_id');
            $lastPage = max(1, (int) ceil($total / $perPage));
            $currentPage = min($page, $lastPage);
            if ($withInventoryFacets) {
                $pageProducts = $matches->forPage($currentPage, $perPage);
                $query->whereIn('p.pro_id', $pageProducts->pluck('pro_id'));
                $pageSkus = $pageProducts->pluck('pro_codigo')->map(fn ($sku) => trim((string) $sku))->flip();
                $availability['availabilityRows'] = array_values(array_filter(
                    $availability['availabilityRows'],
                    fn (array $row) => $pageSkus->has(trim((string) $row['estilo'])),
                ));
            } else {
                $query->forPage($currentPage, $perPage);
            }

            $products = $this->getProducts($query);
        } else {
            $products = $this->getProducts($query, $countryId === 1 ? 150 : 100);
        }

        $availability ??= $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        $records = $products;
        if (! $usesPagination) {
            $records = $records->filter(
                fn (object $product) => (bool) ($bySku[trim((string) $product->pro_codigo)]['hasStock'] ?? false)
            );
        }

        $response = [
            'records' => $records
                ->map(fn (object $product) => $this->legacyProduct($product, $bySku, $commercial->get((int) $product->pro_id)))
                ->values()
                ->all(),
            'existenciaTalla' => $availability['availabilityRows'] ?? [],
        ];

        if ($usesPagination) {
            $response['pagination'] = [
                'currentPage' => $currentPage,
                'lastPage' => $lastPage,
                'perPage' => $perPage,
                'total' => $total,
            ];
            $response['category'] = [
                'id' => (int) $category->cat_id,
                'name' => (string) $category->cat_nombre,
            ];
            $response['filters'] = $filterOptions;
        }

        return $response;
    }

    public function filterJackCo(int $countryId, array $filters): array
    {
        [$country, $category, $storeCode] = $this->validatedContext(
            $countryId,
            (int) $filters['categoria'],
            (string) $filters['codigoTienda'],
            'categoria',
            'codigoTienda',
        );

        $query = $this->productQuery($countryId)
            ->where('pp.ppa_precio', '>', 0.99)
            ->where('p.pro_marca', 'JACK & CO');
        $this->applyCategoryScope($query, $category, $filters);
        $this->applyPriceAndSizeFilters($query, $filters);
        $this->applySort($query, (string) ($filters['ordenamiento'] ?? 'Más recientes'));

        $products = $this->getProducts($query);
        $availability = $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        return $products
            ->filter(fn (object $product) => (bool) ($bySku[trim((string) $product->pro_codigo)]['hasStock'] ?? false))
            ->map(function (object $product) use ($bySku, $commercial): array {
                $item = $this->legacyProduct($product, $bySku, $commercial->get((int) $product->pro_id));
                $item['sello'] = 'https://stjacks.com/img/v2/icons/Icon%20awesome-tag.svg';

                return $item;
            })
            ->values()
            ->all();
    }

    public function filterBasikos(int $countryId, array $filters): array
    {
        [$country, $category, $storeCode] = $this->validatedContext(
            $countryId,
            (int) $filters['categoria'],
            (string) $filters['codigoTienda'],
            'categoria',
            'codigoTienda',
        );

        $query = $this->productQuery($countryId)
            ->where('pp.ppa_precio', '>=', 0.99)
            ->whereIn('p.pro_marca', ['BASICS', 'BASIKOS']);
        $this->applyCategoryScope($query, $category, $filters);
        $this->applyPriceAndSizeFilters($query, $filters);
        $this->applySort($query, (string) ($filters['ordenamiento'] ?? 'Más recientes'));

        $products = $this->getProducts($query);
        $availability = $this->summarize($country, $products, $storeCode);
        $bySku = $availability['availabilityBySku'] ?? [];
        $commercial = $this->commercial($products, $country, $storeCode);

        return $products
            ->filter(fn (object $product) => (bool) ($bySku[trim((string) $product->pro_codigo)]['hasStock'] ?? false))
            ->map(function (object $product) use ($bySku, $commercial): array {
                $item = $this->legacyProduct($product, $bySku, $commercial->get((int) $product->pro_id));
                $item['sello'] = 'https://stjacks.com/img/v2/icons/Icon%20awesome-tag.svg';

                return $item;
            })
            ->values()
            ->all();
    }

    private function productQuery(int $countryId): Builder
    {
        return DB::table('stj_productos as p')
            ->join('stj_producto_pais as pp', 'pp.ppa_producto', '=', 'p.pro_id')
            ->join('stj_categorias as c', 'c.cat_id', '=', 'p.pro_categoria')
            ->join('stj_sub_categorias as sc', 'sc.sca_id', '=', 'p.pro_sub_categoria')
            ->where('pp.ppa_pais', $countryId)
            ->where('pp.ppa_estado', 'ACTIVO');
    }

    private function getProducts(Builder $query, ?int $limit = null)
    {
        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get([
            'p.pro_id', 'p.pro_codigo', 'p.pro_nombre', 'p.pro_descripcion', 'p.pro_marca',
            'p.pro_oc_marca', 'p.pro_categoria', 'p.pro_sub_categoria', 'p.pro_tallas', 'p.pro_denim_fit', 'c.cat_nombre', 'sc.sca_nombre',
            'pp.ppa_precio',
        ]);
    }

    private function summarize(object $country, $products, string $storeCode): array
    {
        return $this->availability->summarize(
            strtolower((string) $country->pai_codigo),
            $products->map(fn (object $product) => ['pro_codigo' => $product->pro_codigo])->all(),
            $storeCode,
        );
    }

    private function commercial($products, object $country, string $storeCode)
    {
        return $this->promotionPresenter->resolve(
            collect($products),
            (int) $country->pai_id,
            (string) $country->pai_codigo,
            [
                ...$this->promotionContext,
                'storeCode' => trim($storeCode),
            ],
        );
    }

    private function validatedContext(
        int $countryId,
        int $categoryId,
        string $storeCode,
        string $categoryField = 'categoria',
        string $storeField = 'tienda',
    ): array {
        $country = DB::table('stj_paises')->where('pai_id', $countryId)->first(['pai_id', 'pai_codigo']);
        if (! $country) {
            throw ValidationException::withMessages(['countryId' => 'Pais no soportado.']);
        }

        $storeCode = trim($storeCode);
        if (! DB::table('stj_tiendas')->where('tie_pais', $countryId)->where('tie_codigo', $storeCode)->exists()) {
            throw ValidationException::withMessages([$storeField => 'La tienda no pertenece al pais seleccionado.']);
        }

        $category = DB::table('stj_categorias')->where('cat_id', $categoryId)
            ->first(['cat_id', 'cat_nombre', 'cat_si_sub_otras', 'cat_sub_otras', 'cat_marca']);
        if (! $category) {
            throw ValidationException::withMessages([$categoryField => 'Categoria no encontrada.']);
        }

        return [$country, $category, $storeCode];
    }

    private function applyCategory(Builder $query, object $category, array $filters): void
    {
        $categoryId = (int) $category->cat_id;
        $isDenimContainer = array_key_exists($categoryId, self::DENIM_CONTAINER_PARENT_CATEGORY_IDS);
        $denimParentCategoryIds = self::DENIM_CONTAINER_PARENT_CATEGORY_IDS[$categoryId] ?? [];

        if ($isDenimContainer) {
            $subcategoryIds = collect(explode(',', (string) $category->cat_sub_otras))
                ->map(fn (string $id) => (int) trim($id))->filter()->unique()->all();

            $query->where(function (Builder $scope) use ($category, $subcategoryIds, $denimParentCategoryIds) {
                $scope->where('p.pro_categoria', (int) $category->cat_id);
                if ($subcategoryIds !== []) {
                    $scope->orWhere(function (Builder $additional) use ($subcategoryIds, $denimParentCategoryIds) {
                        $additional->whereIn('p.pro_sub_categoria', $subcategoryIds);
                        if ($denimParentCategoryIds !== []) {
                            $additional->whereIn('p.pro_categoria', $denimParentCategoryIds);
                        }
                    });
                }
            });

            return;
        }

        if ((bool) $category->cat_si_sub_otras) {
            $subcategoryIds = collect(explode(',', (string) $category->cat_sub_otras))
                ->map(fn (string $id) => (int) trim($id))->filter()->unique()->all();
            $brand = strtoupper(trim((string) ($category->cat_marca ?: 'ST JACKS')));
            $query->whereIn('p.pro_sub_categoria', $subcategoryIds);

            in_array($brand, ['BASICS', 'BASIKOS'], true)
                ? $query->whereIn(DB::raw('UPPER(TRIM(p.pro_marca))'), ['BASICS', 'BASIKOS'])
                : $query->whereRaw('UPPER(TRIM(p.pro_marca)) = ?', [$brand]);
        } else {
            $query->where('p.pro_categoria', (int) $category->cat_id);
            $subcategory = trim((string) ($filters['scat'] ?? $filters['sub_id'] ?? ''));
            if ($subcategory !== '') {
                ctype_digit($subcategory)
                    ? $query->where('p.pro_sub_categoria', (int) $subcategory)
                    : $query->where('sc.sca_nombre', $subcategory);
            }
        }
    }

    private function applyDenimFit(Builder $query, string $fit): void
    {
        if ($fit === '') {
            return;
        }

        $query->whereNotNull('p.pro_denim_fit')
            ->whereRaw("TRIM(p.pro_denim_fit) <> ''")
            ->where('p.pro_denim_fit', $fit);
    }

    private function applyCategoryScope(Builder $query, object $category, array $filters): void
    {
        if ((bool) $category->cat_si_sub_otras) {
            $subcategoryIds = collect(explode(',', (string) $category->cat_sub_otras))
                ->map(fn (string $id) => (int) trim($id))->filter()->unique()->all();
            $query->whereIn('p.pro_sub_categoria', $subcategoryIds);
        } else {
            $query->where('p.pro_categoria', (int) $category->cat_id);
            $subcategory = trim((string) ($filters['scat'] ?? ''));
            if ($subcategory !== '') {
                $query->where('p.pro_sub_categoria', (int) $subcategory);
            }
        }
    }

    private function applyPriceAndSizeFilters(Builder $query, array $filters): void
    {
        if (($filters['min'] ?? '') !== '' && ($filters['min'] ?? null) !== null) {
            $query->where('pp.ppa_precio', '>=', (float) $filters['min']);
        }
        if (($filters['max'] ?? '') !== '' && ($filters['max'] ?? null) !== null) {
            $query->where('pp.ppa_precio', '<=', (float) $filters['max']);
        }
        if (trim((string) ($filters['talla'] ?? '')) !== '') {
            $query->where('p.pro_tallas', 'like', '%'.trim((string) $filters['talla']).'%');
        }
    }

    private function catalogFilterOptions(Builder $query): array
    {
        return [
            'genders' => $this->catalogOptions(clone $query, 'c.cat_nombre', 'cat_nombre'),
            'categories' => $this->catalogOptions(clone $query, 'sc.sca_nombre', 'sca_nombre'),
            'brands' => $this->catalogOptions(clone $query, 'p.pro_marca', 'pro_marca'),
        ];
    }

    private function catalogOptions(Builder $query, string $column, string $alias): array
    {
        return $query
            ->whereNotNull($column)
            ->whereRaw("TRIM({$column}) <> ''")
            ->select([$column, DB::raw('COUNT(DISTINCT p.pro_id) as total')])
            ->groupBy($column)
            ->orderBy($column)
            ->get()
            ->map(fn (object $row) => [
                'value' => trim((string) $row->{$alias}),
                'label' => trim((string) $row->{$alias}),
                'count' => (int) $row->total,
            ])
            ->values()
            ->all();
    }

    private function applyCatalogFilters(Builder $query, array $filters): void
    {
        foreach ([
            'filterGender' => 'c.cat_nombre',
            'filterCategory' => 'sc.sca_nombre',
            'filterBrand' => 'p.pro_marca',
        ] as $filter => $column) {
            $value = trim((string) ($filters[$filter] ?? ''));
            if ($value !== '') {
                $query->whereRaw("UPPER(TRIM({$column})) = ?", [mb_strtoupper($value, 'UTF-8')]);
            }
        }
    }

    private function applySort(Builder $query, string $sort): void
    {
        match (Str::ascii($sort)) {
            'Alfabeticamente: A-Z' => $query->orderBy('p.pro_nombre'),
            'Alfabeticamente: Z-A' => $query->orderByDesc('p.pro_nombre'),
            'Precio: Menor a Mayor' => $query->orderBy('pp.ppa_precio'),
            'Precio: Mayor a Menor' => $query->orderByDesc('pp.ppa_precio'),
            'Mas antiguos' => $query->orderBy('p.pro_id'),
            default => $query->orderByDesc('p.pro_id'),
        };
    }

    private function legacyProduct(object $product, array $availabilityBySku, ?array $commercial = null, bool $includeSeal = false): array
    {
        $price = (float) $product->ppa_precio;
        $promotion = $commercial['promotion'] ?? null;
        $discount = $this->resolvedDiscountPercentage($commercial);
        $discountedPrice = (float) ($commercial['finalTotal'] ?? $price);
        $sku = trim((string) $product->pro_codigo);

        return [
            'id' => $product->pro_id,
            'sku' => $sku,
            'marca' => $this->normalizeBrand($product),
            'nombre' => mb_convert_case(mb_strtolower((string) $product->pro_nombre, 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
            'precio' => number_format($price, 2, '.', ''),
            'descuento' => $discount,
            'origen' => (string) ($promotion['origin'] ?? ''),
            'sello' => $includeSeal ? (string) ($promotion['logoUrl'] ?? '') : '',
            'precioCD' => number_format($discountedPrice, 2, '.', ''),
            'descripcion' => str_replace('-', '<br/>-', (string) $product->pro_descripcion),
            'categoria' => $product->pro_categoria,
            'subCategoria' => $product->pro_sub_categoria,
            'subCategoriaTxt' => (string) $product->sca_nombre,
            'categoriaTxt' => (string) $product->cat_nombre,
            'foto' => config('mobile.legacy_product_image_url').'/'.$sku.'.jpg?'.(string) $product->pro_nombre,
            'envioGratis' => 'NO',
            'Domicilio' => true,
            'Tienda' => true,
            'ppa_promo_nombre' => (string) ($promotion['displayLabel'] ?? $promotion['commercialName'] ?? ''),
            'pro_tallas_list' => $product->pro_tallas ? explode(',', (string) $product->pro_tallas) : [],
            'availableSizes' => $availabilityBySku[$sku]['availableSizes'] ?? [],
            'hasStock' => (bool) ($availabilityBySku[$sku]['hasStock'] ?? false),
        ];
    }

    private function normalizeBrand(object $product): string
    {
        foreach ([$product->pro_oc_marca ?? '', $product->pro_marca ?? ''] as $brand) {
            $key = str_replace(['.', "'", ' '], '', strtoupper(trim((string) $brand)));
            if ($key === 'STJACKS') {
                return "ST. JACK'S";
            }
            if (in_array($key, ['BASIKOS', 'BASICS'], true)) {
                return 'BASIKOS';
            }
            if (in_array($key, ['JACK&CO', 'JACKCO'], true)) {
                return 'JACK & CO';
            }
        }

        return '';
    }

    private function resolvedDiscountPercentage(?array $commercial): float
    {
        $configured = $commercial['promotion']['discountPercentage'] ?? null;
        if ($configured !== null) {
            return round((float) $configured);
        }

        $base = (float) ($commercial['baseTotal'] ?? 0);
        $discount = (float) ($commercial['discount'] ?? 0);

        return $base > 0 && $discount > 0
            ? round(($discount / $base) * 100)
            : 0.0;
    }
}
