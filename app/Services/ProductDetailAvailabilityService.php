<?php

namespace App\Services;

use App\Services\Inventory\ExternalInventoryProvider;
use App\Services\Inventory\InventorySourceResolver;
use App\Services\Inventory\LocalInventoryProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProductDetailAvailabilityService
{
    public function __construct(
        private readonly InventorySourceResolver $resolver,
        private readonly ExternalInventoryProvider $externalProvider,
        private readonly LocalInventoryProvider $localProvider,
        private readonly StorefrontProductPricingService $pricing,
        private readonly ?StorefrontPromotionResolver $promotionResolver = null,
    ) {}

    public function forCountryAndSlug(string $countryCode, string $slug, ?string $storeCode = null, string $scope = 'product_detail', ?string $checkoutType = null, bool $includeFulfillmentAlternatives = false): ?array
    {
        $country = $this->resolveCountry($countryCode);
        $productId = $this->extractProductId($slug);

        if (! $country || ! $productId) {
            return null;
        }

        $product = DB::table('stj_producto_pais as pp')
            ->join('stj_productos as p', 'p.pro_id', '=', 'pp.ppa_producto')
            ->where('pp.ppa_pais', $country->pai_id)
            ->where('pp.ppa_estado', 'ACTIVO')
            ->where('p.pro_estatus', 'ACTIVO')
            ->where('p.pro_id', $productId)
            ->select([
                'p.pro_id',
                'p.pro_codigo',
                'p.pro_nombre',
                'p.pro_tallas',
            ])
            ->first();

        if (! $product) {
            return null;
        }

        $countryCode = strtolower((string) $country->pai_codigo);
        $storeCodes = $this->inventoryStoreCodes((int) $country->pai_id, $countryCode);
        $requestedStoreCode = trim((string) $storeCode);
        $requestedStoreIsValid = $requestedStoreCode !== '' && DB::table('stj_tiendas')
            ->where('tie_pais', $country->pai_id)
            ->where('tie_codigo', $requestedStoreCode)
            ->exists();
        $activeStoreCode = $requestedStoreIsValid
            ? $requestedStoreCode
            : trim((string) config("inventory.default_store_by_country.{$countryCode}", ''));
        $storeCodes = collect($storeCodes)->map(fn ($code) => (string) $code)->push($activeStoreCode)->filter()->unique()->values()->all();

        if ($storeCodes === [] || $activeStoreCode === '') {
            return [
                'product' => $this->normalizeProduct($product),
                'inventorySource' => [
                    'configuredSource' => null,
                    'usedSource' => null,
                    'fallbackSource' => null,
                    'fallbackTriggered' => false,
                ],
                'activeStore' => null,
                'sizes' => $this->buildEmptySizes((string) $product->pro_tallas, (int) $country->pai_id, (int) $product->pro_id, (string) $product->pro_codigo, $checkoutType, null),
                'message' => 'No hay configuracion de tiendas para este pais.',
            ];
        }

        $rule = $scope === 'cart_store_change'
            ? $this->resolver->resolveStoreChange($countryCode)
            : $this->resolver->resolve($countryCode, $scope);
        $providerResult = $this->fetchAvailability(
            (int) $country->pai_id,
            $countryCode,
            $storeCodes,
            (string) $product->pro_codigo,
            (string) $rule['source'],
            $rule['fallback_source'] ?? null,
        );

        $storeNames = $this->storeNamesByCode((int) $country->pai_id, $storeCodes);
        $allowedStoreCodes = array_map(fn (int|string $code) => (string) $code, array_keys($storeNames));
        $providerResult['rows'] = collect($providerResult['rows'] ?? [])
            ->filter(fn (array $row) => in_array(trim((string) ($row['codTienda'] ?? '')), $allowedStoreCodes, true))
            ->values()
            ->all();
        $activeStore = [
            'code' => $activeStoreCode,
            'name' => $this->normalizeStoreName(
                $countryCode,
                $activeStoreCode,
                $storeNames[$activeStoreCode] ?? null,
                $checkoutType,
            ),
        ];
        $sharedDeliveryStore = $includeFulfillmentAlternatives
            ? $this->sharedDeliveryStore((int) $country->pai_id, $countryCode)
            : null;

        return [
            'product' => $this->normalizeProduct($product),
            'inventorySource' => [
                'configuredSource' => $rule['source'],
                'usedSource' => $providerResult['used_source'],
                'fallbackSource' => $rule['fallback_source'] ?? null,
                'fallbackTriggered' => (bool) $providerResult['fallback_triggered'],
            ],
            'activeStore' => $activeStore,
            'sizes' => $this->buildSizes(
                (string) $product->pro_tallas,
                $providerResult['rows'],
                $activeStoreCode,
                $countryCode,
                $storeNames,
                (int) $country->pai_id,
                (int) $product->pro_id,
                (string) $product->pro_codigo,
                $checkoutType,
                $includeFulfillmentAlternatives,
                $sharedDeliveryStore,
            ),
            'message' => $providerResult['ok']
                ? null
                : ($providerResult['error'] ?? 'No se pudo consultar la disponibilidad del producto.'),
        ];
    }

    private function fetchAvailability(
        int $countryId,
        string $countryCode,
        array $storeCodes,
        string $productCode,
        string $source,
        ?string $fallbackSource,
    ): array {
        $result = $this->callProvider($source, $countryId, $countryCode, $storeCodes, $productCode);

        if ($result['ok'] || ! $fallbackSource) {
            return [
                ...$result,
                'used_source' => $source,
                'fallback_triggered' => false,
            ];
        }

        $fallbackResult = $this->callProvider($fallbackSource, $countryId, $countryCode, $storeCodes, $productCode);

        return [
            ...$fallbackResult,
            'used_source' => $fallbackResult['ok'] ? $fallbackSource : $source,
            'fallback_triggered' => $fallbackResult['ok'],
        ];
    }

    private function callProvider(
        string $source,
        int $countryId,
        string $countryCode,
        array $storeCodes,
        string $productCode,
    ): array {
        return match ($source) {
            'external_api' => $this->externalProvider->fetchProductDetailAvailability($countryId, $countryCode, $storeCodes, $productCode),
            'local_inventory' => $this->localProvider->fetchProductDetailAvailability($countryId, $storeCodes, $productCode),
            default => [
                'ok' => false,
                'rows' => [],
                'source' => $source,
                'error' => "Fuente de inventario no soportada: {$source}",
            ],
        };
    }

    private function buildSizes(string $declaredSizes, array $rows, string $activeStoreCode, string $countryCode, array $storeNames, int $countryId, int $productId, string $sku, ?string $checkoutType, bool $includeFulfillmentAlternatives = false, ?array $sharedDeliveryStore = null): array
    {
        $orderedSizes = collect(explode(',', $declaredSizes))
            ->map(fn ($size) => trim($size))
            ->filter()
            ->values();

        $inventorySizes = collect($rows)
            ->pluck('talla')
            ->map(fn ($size) => trim((string) $size))
            ->filter();

        $sizes = $orderedSizes
            ->merge($inventorySizes)
            ->unique()
            ->values();

        return $sizes
            ->map(function (string $size) use ($rows, $activeStoreCode, $countryCode, $storeNames, $countryId, $productId, $sku, $checkoutType, $includeFulfillmentAlternatives, $sharedDeliveryStore) {
                $sizeRows = collect($rows)->filter(fn (array $row) => trim((string) $row['talla']) === $size);
                $activeRow = $sizeRows->first(fn (array $row) => trim((string) $row['codTienda']) === $activeStoreCode);
                $activeQuantity = max(0, (int) ($activeRow['existencia'] ?? 0));

                $alternativeStores = $includeFulfillmentAlternatives
                    ? $this->fulfillmentAlternatives($sizeRows, $activeStoreCode, $countryCode, $storeNames, $checkoutType, $sharedDeliveryStore)
                    : $sizeRows
                        ->filter(fn (array $row) => trim((string) $row['codTienda']) !== $activeStoreCode && (int) $row['existencia'] > 0)
                        ->map(fn (array $row) => [
                            'code' => trim((string) $row['codTienda']),
                            'name' => $this->normalizeStoreName($countryCode, (string) $row['codTienda'], $storeNames[$row['codTienda']] ?? null),
                            'quantity' => (int) $row['existencia'],
                        ])
                        ->values()
                        ->all();

                return [
                    'size' => $size,
                    'quantityInActiveStore' => $activeQuantity,
                    'availableInActiveStore' => $activeQuantity > 0,
                    'availableElsewhere' => count($alternativeStores) > 0,
                    'alternativeStores' => $alternativeStores,
                    'totalQuantity' => (int) $sizeRows->sum(fn (array $row) => max(0, (int) $row['existencia'])),
                    'pricing' => $this->commercialPricing($countryId, $productId, $sku, $size, $checkoutType, $activeStoreCode),
                ];
            })
            ->values()
            ->all();
    }

    private function buildEmptySizes(string $declaredSizes, int $countryId, int $productId, string $sku, ?string $checkoutType, ?string $storeCode): array
    {
        return collect(explode(',', $declaredSizes))
            ->map(fn ($size) => trim($size))
            ->filter()
            ->values()
            ->map(fn (string $size) => [
                'size' => $size,
                'quantityInActiveStore' => 0,
                'availableInActiveStore' => false,
                'availableElsewhere' => false,
                'alternativeStores' => [],
                'totalQuantity' => 0,
                'pricing' => $this->commercialPricing($countryId, $productId, $sku, $size, $checkoutType, $storeCode),
            ])
            ->all();
    }

    private function commercialPricing(int $countryId, int $productId, string $sku, string $size, ?string $checkoutType, ?string $storeCode): array
    {
        $pricing = $this->pricing->resolve($countryId, $productId, $sku, $size, now());
        if (! ($pricing['ok'] ?? false) || ! array_key_exists('precio_regular', $pricing)) {
            return $pricing;
        }

        $resolver = $this->promotionResolver ?? app(StorefrontPromotionResolver::class);
        $resolution = $resolver->resolve([
            'channel' => 'WEB',
            'platform' => 'WEB',
            'countryId' => $countryId,
            'checkoutType' => in_array(strtoupper(trim((string) $checkoutType)), ['T', 'TIENDA'], true) ? 'TIENDA' : 'DOMICILIO',
            'storeCode' => $storeCode,
            'at' => now(),
            'includeUntriggered' => true,
            'lines' => [[
                'key' => $size,
                'productId' => $productId,
                'quantity' => 1,
                'unitPrice' => $pricing['precio_regular'],
            ]],
        ]);
        $line = $resolution['lines'][0] ?? null;
        $promotion = $line['promotion'] ?? null;

        if (! $line || ! $promotion) {
            return $pricing;
        }

        return [
            ...$pricing,
            'descuento' => (string) ($line['discount'] ?? '0.00'),
            'descuento_porcentaje' => number_format((float) ($promotion['discountPercentage'] ?? 0), 2, '.', ''),
            'precio_final' => (string) ($line['finalTotal'] ?? $pricing['precio_regular']),
            'promocion' => $promotion['displayLabel'] ?? $promotion['commercialName'] ?? $promotion['name'] ?? null,
            'promotion' => $promotion,
        ];
    }

    private function normalizeProduct(object $product): array
    {
        return [
            'id' => (int) $product->pro_id,
            'sku' => trim((string) $product->pro_codigo),
            'name' => trim((string) $product->pro_nombre),
            'slug' => Str::slug((string) $product->pro_nombre).'-'.$product->pro_id,
        ];
    }

    private function resolveCountry(string $countryCode): ?object
    {
        return DB::table('stj_paises')
            ->select(['pai_id', 'pai_codigo'])
            ->where('pai_codigo', strtoupper($countryCode))
            ->first();
    }

    private function extractProductId(string $slug): ?int
    {
        if (! preg_match('/-(\d+)$/', $slug, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private function storeNamesByCode(int $countryId, array $storeCodes): array
    {
        return DB::table('stj_tiendas')
            ->where('tie_pais', $countryId)
            ->whereIn('tie_codigo', $storeCodes)
            ->pluck('tie_nombre', 'tie_codigo')
            ->map(fn ($name) => trim((string) $name))
            ->all();
    }

    private function inventoryStoreCodes(int $countryId, string $countryCode): array
    {
        $domicilioCode = trim((string) config("inventory.domicilio_store_by_country.{$countryCode}", ''));
        $query = DB::table('stj_tiendas')->where('tie_pais', $countryId);

        if (Schema::hasColumn('stj_tiendas', 'tie_productos')) {
            $query->where(function ($scope) use ($domicilioCode) {
                $scope->where('tie_productos', 1);
                if ($domicilioCode !== '') {
                    $scope->orWhere('tie_codigo', $domicilioCode);
                }
            });
        }

        return $query->pluck('tie_codigo')
            ->map(fn ($code) => trim((string) $code))
            ->when($domicilioCode !== '', fn ($codes) => $codes->push($domicilioCode))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeStoreName(string $countryCode, string $storeCode, ?string $storeName, ?string $checkoutType = null): string
    {
        $domicilioCode = config("inventory.domicilio_store_by_country.{$countryCode}");
        $isStorePickup = in_array(strtoupper(trim((string) $checkoutType)), ['T', 'TIENDA'], true);

        if (! $isStorePickup && $domicilioCode && trim($storeCode) === trim((string) $domicilioCode)) {
            return 'Domicilio';
        }

        return trim((string) ($storeName ?: $storeCode));
    }

    private function fulfillmentAlternatives($sizeRows, string $activeStoreCode, string $countryCode, array $storeNames, ?string $checkoutType, ?array $sharedDeliveryStore): array
    {
        $isStorePickup = in_array(strtoupper(trim((string) $checkoutType)), ['T', 'TIENDA'], true);
        $domicilioCode = trim((string) config("inventory.domicilio_store_by_country.{$countryCode}", ''));

        return $sizeRows
            ->filter(fn (array $row) => (int) ($row['existencia'] ?? 0) > 0)
            ->flatMap(function (array $row) use ($activeStoreCode, $countryCode, $storeNames, $isStorePickup, $domicilioCode, $sharedDeliveryStore): array {
                $code = trim((string) ($row['codTienda'] ?? ''));
                $quantity = (int) ($row['existencia'] ?? 0);
                if ($code !== $domicilioCode) {
                    return $code === $activeStoreCode ? [] : [[
                        'code' => $code,
                        'name' => $this->normalizeStoreName($countryCode, $code, $storeNames[$code] ?? null, 'TIENDA'),
                        'quantity' => $quantity,
                        'fulfillmentType' => 'TIENDA',
                    ]];
                }

                $alternatives = [];
                if (! ($activeStoreCode === $code && ! $isStorePickup)) {
                    $alternatives[] = [
                        'code' => $code,
                        'name' => 'Domicilio',
                        'quantity' => $quantity,
                        'fulfillmentType' => 'DOMICILIO',
                    ];
                }
                if ($sharedDeliveryStore !== null && ! ($activeStoreCode === $code && $isStorePickup)) {
                    $alternatives[] = [
                        'code' => $code,
                        'name' => $sharedDeliveryStore['name'],
                        'quantity' => $quantity,
                        'fulfillmentType' => 'TIENDA',
                    ];
                }

                return $alternatives;
            })
            ->values()
            ->all();
    }

    /** @return array{code: string, name: string}|null */
    private function sharedDeliveryStore(int $countryId, string $countryCode): ?array
    {
        $domicilioCode = trim((string) config("inventory.domicilio_store_by_country.{$countryCode}", ''));
        if ($domicilioCode === '') {
            return null;
        }

        $query = DB::table('stj_tiendas')
            ->where('tie_pais', $countryId)
            ->where('tie_codigo', $domicilioCode);
        if (Schema::hasColumn('stj_tiendas', 'tie_productos')) {
            $query->where('tie_productos', 1);
        }

        $name = trim((string) $query->value('tie_nombre'));

        return $name !== '' ? ['code' => $domicilioCode, 'name' => $name] : null;
    }
}
