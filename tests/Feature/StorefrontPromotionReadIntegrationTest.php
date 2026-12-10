<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveStorefrontVisitor;
use App\Services\ProductListAvailabilityService;
use App\Services\StorefrontCatalogService;
use App\Services\StorefrontProductService;
use App\Services\StorefrontPromotionLandingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class StorefrontPromotionReadIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        config()->set('promotions.timezone', 'America/El_Salvador');
        $this->createSchema();
        $this->seedData();
    }

    public function test_promotion_landing_uses_resolver_instead_of_global_product_country_fields(): void
    {
        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $result = app(StorefrontPromotionLandingService::class)->find('SV', 10, [
            'page' => 1,
            'perPage' => 24,
            'checkoutType' => 'DOMICILIO',
        ]);

        $this->assertNotNull($result);
        $this->assertSame(10, $result['products'][0]['promotion']['id']);
        $this->assertSame('Promoción válida para compras a domicilio y en todas nuestras tiendas', $result['promotion']['scope']['headline']);
        $this->assertSame(75.0, $result['products'][0]['price']);
        $this->assertSame(100.0, $result['products'][0]['previousPrice']);
        $this->assertSame(25.0, $result['products'][0]['discountPercentage']);
        $this->assertSame('25% de descuento', $result['products'][0]['badge']);
        $this->assertNotSame('GLOBAL INCORRECTO', $result['products'][0]['promoName']);
    }

    public function test_promotion_landing_propagates_the_commercial_channel_to_the_resolver(): void
    {
        DB::table('stj_promociones')->where('prm_id', 10)->update(['prm_origen' => 'APP']);
        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);
        $service = app(StorefrontPromotionLandingService::class);

        $mobile = $service->find('SV', 10, [
            'checkoutType' => 'DOMICILIO',
            'channel' => 'APP',
            'platform' => 'ANDROID',
        ]);
        $web = $service->find('SV', 10, [
            'checkoutType' => 'DOMICILIO',
            'channel' => 'WEB',
            'platform' => 'WEB',
        ]);

        $this->assertSame(10, $mobile['products'][0]['promotion']['id']);
        $this->assertSame(75.0, $mobile['products'][0]['price']);
        $this->assertNull($web);

        $this->withoutMiddleware(ResolveStorefrontVisitor::class)
            ->getJson('/api/storefront/promotion/sv/10')
            ->assertNotFound()
            ->assertJsonPath('message', 'La promocion no existe o no esta activa para el pais seleccionado.');
    }

    public function test_mobile_promotion_endpoint_preserves_the_complete_landing_contract(): void
    {
        DB::table('stj_promociones')->where('prm_id', 10)->update(['prm_origen' => 'APP']);
        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [
                'SKU100' => ['availableSizes' => ['4', '6'], 'hasStock' => true, 'totalQuantity' => 3],
            ],
            'activeStoreCode' => '57',
            'usedSource' => 'local',
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $this->getJson('/api/mobile/v1/catalog/promotions/10?countryId=1&codigoTienda=57&tipoServicio=Domicilio&plataforma=ANDROID&page=1&perPage=12')
            ->assertOk()
            ->assertJsonPath('promotion.id', 10)
            ->assertJsonPath('products.0.promotion.origin', 'APP')
            ->assertJsonPath('products.0.availableSizes', ['4', '6'])
            ->assertJsonPath('filters.active.sort', 'featured')
            ->assertJsonMissingPath('filters.sizes')
            ->assertJsonMissingPath('filters.characters')
            ->assertJsonPath('pagination.perPage', 12)
            ->assertJsonPath('availability.activeStoreCode', '57')
            ->assertJsonPath('records.0.pro_id', 100)
            ->assertJsonPath('records.0.precio', '100.00')
            ->assertJsonPath('records.0.precioCD', '75.00')
            ->assertJsonPath('records.0.descuento', 25)
            ->assertJsonPath('records.0.availableSizes', ['4', '6']);
    }

    public function test_mobile_promotion_facets_filter_participants_before_pagination(): void
    {
        DB::table('stj_promociones')->where('prm_id', 10)->update(['prm_origen' => 'APP']);
        DB::table('stj_tiendas')->insert([
            'tie_id' => 57, 'tie_pais' => 1, 'tie_codigo' => '57', 'tie_nombre' => 'Domicilio',
        ]);
        DB::table('stj_productos')->where('pro_id', 100)->update(['pro_personaje' => 'Bluey']);
        DB::table('stj_productos')->insert([
            ['pro_id' => 101, 'pro_codigo' => 'SKU101', 'pro_nombre' => 'Participante',
                'pro_categoria' => 1, 'pro_estatus' => 'ACTIVO', 'pro_personaje' => 'Lilo&Stitch', 'pro_registro' => '2026-01-01 10:00:00'],
            ['pro_id' => 102, 'pro_codigo' => 'SKU102', 'pro_nombre' => 'Fuera de la promocion',
                'pro_categoria' => 1, 'pro_estatus' => 'ACTIVO', 'pro_personaje' => 'Spidey', 'pro_registro' => '2026-01-01 10:00:00'],
        ]);
        DB::table('stj_producto_pais')->insert([
            ['ppa_pais' => 1, 'ppa_producto' => 101, 'ppa_estado' => 'ACTIVO', 'ppa_precio' => 100],
            ['ppa_pais' => 1, 'ppa_producto' => 102, 'ppa_estado' => 'ACTIVO', 'ppa_precio' => 100],
        ]);
        DB::table('stj_promociones_producto')->insert([
            'ppr_promocion' => 10, 'ppr_producto' => 101, 'ppr_descuento' => 25,
        ]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->times(3)
            ->with('sv', Mockery::on(fn ($products) => collect($products)->pluck('pro_codigo')->sort()->values()->all() === ['SKU100', 'SKU101']), '57')
            ->andReturn([
                'availabilityBySku' => [
                    'SKU100' => ['availableSizes' => ['4'], 'hasStock' => true, 'totalQuantity' => 1],
                    'SKU101' => ['availableSizes' => ['08'], 'hasStock' => true, 'totalQuantity' => 2],
                ],
                'activeStoreCode' => '57',
                'usedSource' => 'local_inventory',
            ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $url = '/api/mobile/v1/catalog/promotions/10?countryId=1&codigoTienda=57&tipoServicio=Domicilio&plataforma=ANDROID'
            .'&perPage=1&sort=newest&withInventoryFacets=1';

        $this->getJson($url.'&sizes%5B%5D=4&sizes%5B%5D=08')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('records.0.pro_id', 100)
            ->assertJsonFragment(['value' => '08', 'label' => '08'])
            ->assertJsonMissing(['value' => 'spidey']);

        $this->getJson($url.'&sizes%5B%5D=4&sizes%5B%5D=08&characters%5B%5D=lilo%26stitch')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('records.0.pro_id', 101)
            ->assertJsonPath('records.0.precioCD', '75.00');

        $this->getJson($url.'&sizes%5B%5D=6')
            ->assertOk()
            ->assertJsonPath('pagination.total', 0)
            ->assertJsonCount(0, 'records');
    }

    public function test_catalog_ignores_stale_product_country_promotion_labels(): void
    {
        DB::table('stj_producto_pais')
            ->where('ppa_producto', 100)
            ->where('ppa_pais', 1)
            ->update(['ppa_precio' => 22.95]);
        DB::table('stj_promociones')->where('prm_id', 10)->update(['prm_estado' => 'FINALIZADA']);
        DB::table('stj_promociones_horario')->where('pho_promocion', 10)->update([
            'pho_fin' => now()->subMinute(),
            'pho_estado' => 'FINALIZADO',
        ]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $result = app(StorefrontCatalogService::class)->forCountry('SV');
        $product = collect($result['products'])->firstWhere('id', 100);

        $this->assertNotNull($product);
        $this->assertSame(22.95, $product['price']);
        $this->assertNull($product['previousPrice']);
        $this->assertNull($product['promotion']);
        $this->assertSame('', $product['promoName']);
        $this->assertNotSame('GLOBAL INCORRECTO', $product['badge']);
    }

    public function test_catalog_paginates_all_products_in_a_gender_group(): void
    {
        DB::table('stj_categorias')->insert([
            'cat_id' => 2,
            'cat_nombre' => 'Niños',
        ]);

        $products = [];
        $countryProducts = [];

        foreach (range(1, 25) as $position) {
            $productId = 2000 + $position;
            $products[] = [
                'pro_id' => $productId,
                'pro_codigo' => "BOYS-{$position}",
                'pro_nombre' => "Producto niños {$position}",
                'pro_categoria' => 2,
                'pro_estatus' => 'ACTIVO',
                'pro_registro' => now()->subSeconds($position),
            ];
            $countryProducts[] = [
                'ppa_id' => 2000 + $position,
                'ppa_pais' => 1,
                'ppa_producto' => $productId,
                'ppa_estado' => 'ACTIVO',
                'ppa_precio' => 10 + $position,
                'ppa_es_popular' => 0,
            ];
        }

        DB::table('stj_productos')->insert($products);
        DB::table('stj_producto_pais')->insert($countryProducts);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->twice()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $firstPage = app(StorefrontCatalogService::class)->forCountry('SV', null, ['group' => 'boys']);
        $secondPage = app(StorefrontCatalogService::class)->forCountry('SV', null, ['group' => 'boys', 'page' => 2]);

        $this->assertCount(24, $firstPage['products']);
        $this->assertCount(1, $secondPage['products']);
        $this->assertSame(25, $firstPage['search']['total']);
        $this->assertSame([
            'currentPage' => 2,
            'lastPage' => 2,
            'perPage' => 24,
            'total' => 25,
        ], $secondPage['pagination']);
        $this->assertEmpty(
            array_intersect(
                collect($firstPage['products'])->pluck('id')->all(),
                collect($secondPage['products'])->pluck('id')->all(),
            )
        );
    }

    public function test_denim_catalog_requires_a_fit_and_uses_its_header(): void
    {
        DB::table('stj_categorias')->insert([
            'cat_id' => 18,
            'cat_codigo' => 'Denim',
            'cat_nombre' => 'Denim',
            'cat_header' => 'https://stj-assets.sfo3.cdn.digitaloceanspaces.com/marcas/denim/banner.jpg',
            'cat_descripcion' => 'Encuentra tu fit',
            'cat_orden' => 18,
            'cat_si_sub_otras' => 1,
            'cat_sub_otras' => '81, 82',
        ]);
        DB::table('stj_sub_categorias')->insert(['sca_id' => 81, 'sca_nombre' => 'Wide leg']);
        $product = [
            'pro_id' => 1800,
            'pro_codigo' => 'DENIM-001',
            'pro_nombre' => 'Pantalon wide leg',
            'pro_marca' => 'ST JACKS',
            'pro_oc_categoria' => 'Pantalones',
            'pro_categoria' => 1,
            'pro_sub_categoria' => 81,
            'pro_denim_fit' => 'Wideleg',
            'pro_estatus' => 'ACTIVO',
            'pro_registro' => now(),
        ];
        $countryProduct = [
            'ppa_id' => 1800,
            'ppa_pais' => 1,
            'ppa_producto' => 1800,
            'ppa_estado' => 'ACTIVO',
            'ppa_precio' => 29.95,
        ];
        foreach ([[1800, 1, 'Wideleg'], [1801, 1, null], [1802, 1, ''], [1803, 18, '   ']] as [$id, $categoryId, $fit]) {
            DB::table('stj_productos')->insert(array_replace($product, [
                'pro_id' => $id,
                'pro_codigo' => "DENIM-{$id}",
                'pro_categoria' => $categoryId,
                'pro_denim_fit' => $fit,
            ]));
            DB::table('stj_producto_pais')->insert(array_replace($countryProduct, ['ppa_id' => $id, 'ppa_producto' => $id]));
        }

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $result = app(StorefrontCatalogService::class)->forCountry('SV', null, ['category' => 'Denim']);

        $this->assertSame([1800], collect($result['products'])->pluck('id')->all());
        $this->assertSame('Denim', $result['categoryHero']['title']);
        $this->assertSame('https://stj-assets.sfo3.cdn.digitaloceanspaces.com/marcas/denim/banner.jpg', $result['categoryHero']['image']);
    }

    public function test_gendered_denim_container_limits_shared_subcategories_to_its_parent_categories(): void
    {
        DB::table('stj_categorias')->insert([
            ['cat_id' => 3, 'cat_codigo' => 'ToddlerNinas', 'cat_nombre' => 'Toddler Niñas', 'cat_header' => null, 'cat_si_sub_otras' => 0, 'cat_sub_otras' => null],
            ['cat_id' => 4, 'cat_codigo' => 'ToddlerNinos', 'cat_nombre' => 'Toddler Niños', 'cat_header' => null, 'cat_si_sub_otras' => 0, 'cat_sub_otras' => null],
            ['cat_id' => 5, 'cat_codigo' => 'Ninas', 'cat_nombre' => 'Niñas', 'cat_header' => null, 'cat_si_sub_otras' => 0, 'cat_sub_otras' => null],
            ['cat_id' => 6, 'cat_codigo' => 'Ninos', 'cat_nombre' => 'Niños', 'cat_header' => null, 'cat_si_sub_otras' => 0, 'cat_sub_otras' => null],
            ['cat_id' => 19, 'cat_codigo' => 'DenimNinas', 'cat_nombre' => 'Denim Niñas', 'cat_header' => 'https://cdn.test/denim-ninas.jpg', 'cat_si_sub_otras' => 1, 'cat_sub_otras' => '81'],
            ['cat_id' => 20, 'cat_codigo' => 'DenimNinos', 'cat_nombre' => 'Denim Niños', 'cat_header' => 'https://cdn.test/denim-ninos.jpg', 'cat_si_sub_otras' => 1, 'cat_sub_otras' => '81'],
        ]);
        DB::table('stj_sub_categorias')->insert(['sca_id' => 81, 'sca_nombre' => 'Denim']);

        $products = [
            [1901, 3, 'Wideleg'], [1902, 5, 'Cargo'], [2001, 4, 'Cargo'], [2002, 6, 'Jogger'],
            [1903, 5, null], [1904, 19, ''], [2003, 6, ''], [2004, 20, '   '],
        ];
        foreach ($products as [$productId, $categoryId, $fit]) {
            DB::table('stj_productos')->insert([
                'pro_id' => $productId,
                'pro_codigo' => "DENIM-{$productId}",
                'pro_nombre' => "Producto {$productId}",
                'pro_categoria' => $categoryId,
                'pro_sub_categoria' => 81,
                'pro_denim_fit' => $fit,
                'pro_estatus' => 'ACTIVO',
                'pro_registro' => now(),
            ]);
            DB::table('stj_producto_pais')->insert([
                'ppa_id' => $productId,
                'ppa_pais' => 1,
                'ppa_producto' => $productId,
                'ppa_estado' => 'ACTIVO',
                'ppa_precio' => 29.95,
            ]);
        }

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->times(4)->andReturn([
            'availabilityBySku' => [], 'activeStoreCode' => null, 'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $girls = app(StorefrontCatalogService::class)->forCountry('SV', null, ['category' => 'DenimNinas']);
        $boys = app(StorefrontCatalogService::class)->forCountry('SV', null, ['category' => 'DenimNinos']);
        $widelegGirls = app(StorefrontCatalogService::class)->forCountry('SV', null, ['category' => 'DenimNinas', 'fit' => 'Wideleg']);
        $joggerBoys = app(StorefrontCatalogService::class)->forCountry('SV', null, ['category' => 'DenimNinos', 'fit' => 'Jogger']);

        $this->assertEqualsCanonicalizing([1901, 1902], collect($girls['products'])->pluck('id')->all());
        $this->assertSame('https://cdn.test/denim-ninas.jpg', $girls['categoryHero']['image']);
        $this->assertEqualsCanonicalizing([2001, 2002], collect($boys['products'])->pluck('id')->all());
        $this->assertSame('https://cdn.test/denim-ninos.jpg', $boys['categoryHero']['image']);
        $this->assertSame([1901], collect($widelegGirls['products'])->pluck('id')->all());
        $this->assertSame('Wideleg', $widelegGirls['filters']['active']['fit']);
        $this->assertSame([2002], collect($joggerBoys['products'])->pluck('id')->all());
    }

    public function test_country_wide_fixed_percentage_landing_does_not_order_by_the_percentage_as_a_column(): void
    {
        DB::table('stj_promociones')->insert([
            'prm_id' => 11,
            'prm_pais' => 1,
            'prm_origen' => 'WEB',
            'prm_nombre' => 'Promoción general',
            'prm_nombre_comercial' => 'Promoción general',
            'prm_modalidad' => 'PROGRAMADO',
            'prm_tipo' => 'TODO',
            'prm_estado' => 'EN-PROCESO',
            'prm_tipo_promocion' => 'DESCUENTO',
            'prm_restriccion' => null,
            'prm_porcentaje' => 20,
            'prm_precio' => null,
            'prm_tipo_checkout' => 'TODO',
            'prm_alcance_tienda' => 'TODAS',
            'prm_aplica' => 'TODO',
            'prm_encabezado' => null,
        ]);
        DB::table('stj_promociones_horario')->insert([
            'pho_id' => 11,
            'pho_tipo' => 'NORMAL',
            'pho_promocion' => 11,
            'pho_inicio' => now()->subDay(),
            'pho_fin' => now()->addDay(),
            'pho_estado' => 'ACTIVO',
        ]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $result = app(StorefrontPromotionLandingService::class)->find('SV', 11, [
            'sort' => 'discount_desc',
            'checkoutType' => 'DOMICILIO',
        ]);

        $this->assertNotNull($result);
        $this->assertSame(80.0, $result['products'][0]['price']);
        $this->assertSame(20.0, $result['products'][0]['discountPercentage']);
    }

    public function test_default_sort_prioritizes_local_stock_for_the_selected_store_before_pagination(): void
    {
        DB::table('stj_tiendas')->insert([
            'tie_id' => 57,
            'tie_pais' => 1,
            'tie_codigo' => '57',
            'tie_nombre' => 'Domicilio',
            'tie_productos' => 0,
        ]);
        DB::table('stj_productos')->insert([
            'pro_id' => 101,
            'pro_codigo' => 'SKU101',
            'pro_nombre' => 'Producto disponible',
            'pro_categoria' => 1,
            'pro_marca' => 'ST JACKS',
            'pro_oc_genero' => 'NIÑA',
            'pro_estatus' => 'ACTIVO',
            'pro_registro' => '2026-01-01 10:00:00',
        ]);
        DB::table('stj_producto_pais')->insert([
            'ppa_id' => 2,
            'ppa_pais' => 1,
            'ppa_producto' => 101,
            'ppa_estado' => 'ACTIVO',
            'ppa_precio' => 100,
        ]);
        DB::table('stj_promociones_producto')->insert([
            'ppr_promocion' => 10,
            'ppr_producto' => 101,
            'ppr_descuento' => 10,
        ]);
        DB::table('stj_inventario')->insert([
            [
                'inv_pais' => 1,
                'inv_tienda' => '57',
                'inv_codigo' => 'SKU100',
                'inv_talla' => '4',
                'inv_cantidad' => 1,
            ],
            [
                'inv_pais' => 1,
                'inv_tienda' => '57',
                'inv_codigo' => 'SKU101',
                'inv_talla' => '4',
                'inv_cantidad' => 2,
            ],
        ]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')
            ->once()
            ->with('sv', Mockery::on(fn (array $products) => $products[0]->pro_codigo === 'SKU101'), '57')
            ->andReturn([
                'availabilityBySku' => [
                    'SKU101' => ['availableSizes' => ['4'], 'hasStock' => true, 'totalQuantity' => 2],
                ],
                'activeStoreCode' => '57',
                'usedSource' => 'local_inventory',
            ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);

        $result = app(StorefrontPromotionLandingService::class)->find('SV', 10, [
            'page' => 1,
            'perPage' => 1,
            'checkoutType' => 'DOMICILIO',
            'storeCode' => '57',
        ]);

        $this->assertSame('SKU101', $result['products'][0]['sku']);
        $this->assertTrue($result['products'][0]['hasStock']);
        $this->assertSame('featured', $result['filters']['active']['sort']);
        $this->assertSame(2, $result['pagination']['total']);
    }

    public function test_selected_store_landing_exposes_participants_and_context_warnings(): void
    {
        DB::table('stj_promociones')->where('prm_id', 10)->update([
            'prm_tipo_checkout' => 'TODO',
            'prm_alcance_tienda' => 'SELECCIONADAS',
        ]);
        DB::table('stj_tiendas')->insert([
            ['tie_id' => 2, 'tie_pais' => 1, 'tie_codigo' => '018', 'tie_nombre' => 'Las Cascadas', 'tie_direccion' => 'Centro comercial', 'tie_horario' => 'Lunes a domingo'],
            ['tie_id' => 3, 'tie_pais' => 1, 'tie_codigo' => '003', 'tie_nombre' => 'Otra tienda', 'tie_direccion' => null, 'tie_horario' => null],
        ]);
        DB::table('stj_promociones_tienda')->insert(['prt_promocion' => 10, 'prt_tienda' => 2]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->times(3)->andReturn([
            'availabilityBySku' => [], 'activeStoreCode' => null, 'usedSource' => null,
        ]);
        $this->app->instance(ProductListAvailabilityService::class, $availability);
        $service = app(StorefrontPromotionLandingService::class);

        $home = $service->find('SV', 10, ['checkoutType' => 'DOMICILIO']);
        $wrongStore = $service->find('SV', 10, ['checkoutType' => 'TIENDA', 'storeCode' => '003']);
        $rightStore = $service->find('SV', 10, ['checkoutType' => 'TIENDA', 'storeCode' => '018']);

        $this->assertSame('Promoción válida en tiendas seleccionadas', $home['promotion']['scope']['headline']);
        $this->assertSame('Válida en 1 tienda', $home['promotion']['scope']['storeCountLabel']);
        $this->assertSame('Esta promoción está disponible únicamente para compras en tiendas físicas.', $home['promotion']['scope']['contextMessage']);
        $this->assertSame('Esta promoción no aplica en la tienda seleccionada.', $wrongStore['promotion']['scope']['contextMessage']);
        $this->assertTrue($rightStore['promotion']['scope']['eligibleForCurrentContext']);
        $this->assertSame('Las Cascadas', $rightStore['promotion']['scope']['stores'][0]['name']);
    }

    public function test_pdp_uses_resolver_and_returns_structured_promotion(): void
    {
        $result = app(StorefrontProductService::class)->forCountryAndSlug(
            'SV',
            'producto-prueba-100',
            ['checkoutType' => 'DOMICILIO'],
        );

        $this->assertNotNull($result);
        $this->assertSame(75.0, $result['product']['price']);
        $this->assertSame(100.0, $result['product']['previousPrice']);
        $this->assertSame(25.0, $result['product']['discountPercentage']);
        $this->assertSame('25% de descuento', $result['product']['badge']);
        $this->assertSame(10, $result['product']['promotion']['id']);
        $this->assertSame('25% de descuento', $result['product']['promotion']['benefitLabel']);
    }

    public function test_predictive_search_finds_products_by_category_and_character(): void
    {
        $this->withoutMiddleware(ResolveStorefrontVisitor::class);

        $this->getJson('/api/storefront/search/SV?q=pijama')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 100)
            ->assertJsonPath('data.items.0.gender', 'Pijamas')
            ->assertJsonPath('data.items.0.imageUrl', 'https://stj-assets.sfo3.cdn.digitaloceanspaces.com/images/p100/producto.jpg');

        DB::table('stj_productos')->where('pro_id', 100)->update(['pro_personaje' => 'Mickey Mouse']);

        $this->getJson('/api/storefront/search/SV?q=mickey')
            ->assertOk()
            ->assertJsonPath('data.items.0.slug', 'producto-prueba-100');
    }

    public function test_predictive_search_requires_three_characters(): void
    {
        $this->withoutMiddleware(ResolveStorefrontVisitor::class);

        $this->getJson('/api/storefront/search/SV?q=pi')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
    }

    public function test_search_ignores_connectors_and_translates_customer_gender_terms(): void
    {
        $this->withoutMiddleware(ResolveStorefrontVisitor::class);
        DB::table('stj_categorias')->insert(['cat_id' => 2, 'cat_nombre' => 'Caballeros']);
        DB::table('stj_productos')->insert([
            'pro_id' => 101,
            'pro_codigo' => 'SKU101',
            'pro_nombre' => 'Pantalones clásicos',
            'pro_marca' => 'ST JACKS',
            'pro_categoria' => 2,
            'pro_estatus' => 'ACTIVO',
            'pro_registro' => '2026-08-01 10:00:00',
        ]);
        DB::table('stj_producto_pais')->insert([
            'ppa_id' => 2,
            'ppa_pais' => 1,
            'ppa_producto' => 101,
            'ppa_estado' => 'ACTIVO',
            'ppa_precio' => 35,
            'ppa_es_popular' => 0,
        ]);

        $this->getJson('/api/storefront/search/SV?q=pantalones%20para%20hombres')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 101)
            ->assertJsonPath('data.items.0.gender', 'Caballeros');

        $this->getJson('/api/storefront/search/SV?q=pantalones%20de%20adultos')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 101);
    }

    public function test_generic_adolescent_intent_searches_both_teen_categories(): void
    {
        $this->withoutMiddleware(ResolveStorefrontVisitor::class);
        DB::table('stj_categorias')->insert([
            ['cat_id' => 3, 'cat_nombre' => 'Teen Chicos'],
            ['cat_id' => 4, 'cat_nombre' => 'Teen Chicas'],
        ]);
        DB::table('stj_productos')->insert([
            ['pro_id' => 102, 'pro_codigo' => 'SKU102', 'pro_nombre' => 'Camiseta juvenil azul', 'pro_marca' => 'ST JACKS', 'pro_categoria' => 3, 'pro_estatus' => 'ACTIVO', 'pro_registro' => '2026-08-02 10:00:00'],
            ['pro_id' => 103, 'pro_codigo' => 'SKU103', 'pro_nombre' => 'Camiseta juvenil rosa', 'pro_marca' => 'ST JACKS', 'pro_categoria' => 4, 'pro_estatus' => 'ACTIVO', 'pro_registro' => '2026-08-03 10:00:00'],
        ]);
        DB::table('stj_producto_pais')->insert([
            ['ppa_id' => 3, 'ppa_pais' => 1, 'ppa_producto' => 102, 'ppa_estado' => 'ACTIVO', 'ppa_precio' => 20, 'ppa_es_popular' => 0],
            ['ppa_id' => 4, 'ppa_pais' => 1, 'ppa_producto' => 103, 'ppa_estado' => 'ACTIVO', 'ppa_precio' => 20, 'ppa_es_popular' => 0],
        ]);

        $response = $this->getJson('/api/storefront/search/SV?q=ropa%20para%20adolescentes')->assertOk();

        $this->assertEqualsCanonicalizing([102, 103], collect($response->json('data.items'))->pluck('id')->all());
    }

    public function test_spanish_garment_words_find_english_product_names_with_other_intents(): void
    {
        $this->withoutMiddleware(ResolveStorefrontVisitor::class);
        DB::table('stj_categorias')->insert(['cat_id' => 2, 'cat_nombre' => 'Caballeros']);
        DB::table('stj_productos')->insert([
            'pro_id' => 104,
            'pro_codigo' => 'SKU104',
            'pro_nombre' => 'T-SHIRT SPIDERMAN DARK',
            'pro_marca' => 'ST JACKS',
            'pro_categoria' => 2,
            'pro_personaje' => 'SPIDERMAN',
            'pro_estatus' => 'ACTIVO',
            'pro_registro' => '2026-08-04 10:00:00',
        ]);
        DB::table('stj_producto_pais')->insert([
            'ppa_id' => 5,
            'ppa_pais' => 1,
            'ppa_producto' => 104,
            'ppa_estado' => 'ACTIVO',
            'ppa_precio' => 18,
            'ppa_es_popular' => 0,
        ]);

        $this->getJson('/api/storefront/search/SV?q=camisas%20para%20hombres')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 104)
            ->assertJsonPath('data.items.0.gender', 'Caballeros');

        $this->getJson('/api/storefront/search/SV?q=camisas%20de%20spiderman')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 104);
    }

    public function test_catalog_uses_the_same_extended_search_scope(): void
    {
        DB::table('stj_productos')->where('pro_id', 100)->update(['pro_personaje' => 'Mickey Mouse']);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => null,
        ]);

        $result = (new StorefrontCatalogService($availability))->forCountry('SV', 'mickey');

        $this->assertSame([100], collect($result['products'])->pluck('id')->all());
        $this->assertSame('mickey', $result['search']['query']);
    }

    private function seedData(): void
    {
        DB::table('stj_paises')->insert([
            'pai_id' => 1,
            'pai_codigo' => 'SV',
        ]);
        DB::table('stj_categorias')->insert([
            'cat_id' => 1,
            'cat_nombre' => 'Pijamas',
        ]);
        DB::table('stj_productos')->insert([
            'pro_id' => 100,
            'pro_codigo' => 'SKU100',
            'pro_nombre' => 'Producto prueba',
            'pro_descripcion' => 'Descripción',
            'pro_marca' => 'ST JACKS',
            'pro_oc_genero' => 'NIÑA',
            'pro_oc_categoria' => 'Pijamas',
            'pro_oc_coleccion' => '',
            'pro_personaje' => '',
            'pro_tags' => '',
            'pro_tallas' => '4,6',
            'pro_thumbs' => 'producto.jpg',
            'pro_categoria' => 1,
            'pro_sub_categoria' => null,
            'pro_estatus' => 'ACTIVO',
            'pro_registro' => '2026-07-29 10:00:00',
        ]);
        DB::table('stj_producto_pais')->insert([
            'ppa_id' => 1,
            'ppa_pais' => 1,
            'ppa_producto' => 100,
            'ppa_estado' => 'ACTIVO',
            'ppa_precio' => 100,
            'ppa_descuento' => 5,
            'ppa_promo_nombre' => 'GLOBAL INCORRECTO',
            'ppa_es_popular' => 0,
        ]);
        DB::table('stj_promociones')->insert([
            'prm_id' => 10,
            'prm_pais' => 1,
            'prm_origen' => 'WEB',
            'prm_nombre' => 'Promoción resolver',
            'prm_nombre_comercial' => 'Promoción resolver',
            'prm_modalidad' => 'PROGRAMADO',
            'prm_tipo' => 'SKU',
            'prm_estado' => 'EN-PROCESO',
            'prm_tipo_promocion' => 'DESCUENTO-SKU',
            'prm_restriccion' => null,
            'prm_porcentaje' => null,
            'prm_precio' => null,
            'prm_tipo_checkout' => 'TODO',
            'prm_alcance_tienda' => 'TODAS',
            'prm_aplica' => 'TODO',
            'prm_encabezado' => null,
        ]);
        DB::table('stj_promociones_horario')->insert([
            'pho_id' => 10,
            'pho_tipo' => 'NORMAL',
            'pho_promocion' => 10,
            'pho_inicio' => now()->subDay(),
            'pho_fin' => now()->addDay(),
            'pho_estado' => 'ACTIVO',
        ]);
        DB::table('stj_promociones_producto')->insert([
            'ppr_promocion' => 10,
            'ppr_producto' => 100,
            'ppr_descuento' => 25,
            'ppr_precio' => null,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('stj_paises', function (Blueprint $table) {
            $table->id('pai_id');
            $table->string('pai_codigo');
        });
        Schema::create('stj_tiendas', function (Blueprint $table) {
            $table->id('tie_id');
            $table->unsignedBigInteger('tie_pais');
            $table->string('tie_codigo');
            $table->string('tie_nombre');
            $table->string('tie_direccion')->nullable();
            $table->text('tie_horario')->nullable();
            $table->boolean('tie_productos')->default(true);
        });
        Schema::create('stj_categorias', function (Blueprint $table) {
            $table->id('cat_id');
            $table->string('cat_codigo')->nullable();
            $table->string('cat_nombre');
            $table->string('cat_header')->nullable();
            $table->text('cat_descripcion')->nullable();
            $table->integer('cat_orden')->nullable();
            $table->boolean('cat_si_sub_otras')->default(false);
            $table->text('cat_sub_otras')->nullable();
        });
        Schema::create('stj_sub_categorias', function (Blueprint $table) {
            $table->id('sca_id');
            $table->string('sca_nombre');
        });
        Schema::create('stj_productos', function (Blueprint $table) {
            $table->id('pro_id');
            $table->string('pro_codigo');
            $table->string('pro_nombre');
            $table->text('pro_descripcion')->nullable();
            $table->string('pro_marca')->nullable();
            $table->string('pro_oc_genero')->nullable();
            $table->string('pro_oc_categoria')->nullable();
            $table->string('pro_oc_coleccion')->nullable();
            $table->string('pro_personaje')->nullable();
            $table->string('pro_tags')->nullable();
            $table->string('pro_tallas')->nullable();
            $table->string('pro_thumbs')->nullable();
            $table->unsignedBigInteger('pro_categoria')->nullable();
            $table->unsignedBigInteger('pro_sub_categoria')->nullable();
            $table->string('pro_denim_fit')->nullable();
            $table->string('pro_estatus');
            $table->dateTime('pro_registro')->nullable();
        });
        Schema::create('stj_productos_fotos', function (Blueprint $table) {
            $table->id('pfo_id');
            $table->unsignedBigInteger('pfo_producto');
            $table->string('pfo_url');
            $table->integer('pfo_orden');
            $table->boolean('pfo_portada');
        });
        Schema::create('stj_producto_pais', function (Blueprint $table) {
            $table->id('ppa_id');
            $table->unsignedBigInteger('ppa_pais');
            $table->unsignedBigInteger('ppa_producto');
            $table->string('ppa_estado');
            $table->decimal('ppa_precio');
            $table->decimal('ppa_descuento')->nullable();
            $table->string('ppa_promo_nombre')->nullable();
            $table->boolean('ppa_es_popular')->default(false);
        });
        Schema::create('stj_promociones', function (Blueprint $table) {
            $table->id('prm_id');
            $table->unsignedBigInteger('prm_pais');
            $table->string('prm_origen');
            $table->string('prm_nombre');
            $table->string('prm_nombre_comercial')->nullable();
            $table->string('prm_modalidad');
            $table->string('prm_tipo');
            $table->string('prm_estado');
            $table->string('prm_tipo_promocion');
            $table->string('prm_restriccion')->nullable();
            $table->decimal('prm_porcentaje')->nullable();
            $table->decimal('prm_precio')->nullable();
            $table->string('prm_tipo_checkout')->nullable();
            $table->string('prm_alcance_tienda')->nullable();
            $table->string('prm_aplica')->nullable();
            $table->string('prm_encabezado')->nullable();
        });
        Schema::create('stj_promociones_horario', function (Blueprint $table) {
            $table->id('pho_id');
            $table->string('pho_tipo');
            $table->unsignedBigInteger('pho_promocion');
            $table->dateTime('pho_inicio');
            $table->dateTime('pho_fin');
            $table->string('pho_estado');
        });
        Schema::create('stj_promociones_producto', function (Blueprint $table) {
            $table->id('ppr_id');
            $table->unsignedBigInteger('ppr_promocion');
            $table->unsignedBigInteger('ppr_producto');
            $table->decimal('ppr_descuento')->nullable();
            $table->decimal('ppr_precio')->nullable();
        });
        Schema::create('stj_promociones_tienda', function (Blueprint $table) {
            $table->id('prt_id');
            $table->unsignedBigInteger('prt_promocion');
            $table->unsignedBigInteger('prt_tienda');
        });
        Schema::create('stj_inventario', function (Blueprint $table) {
            $table->id('inv_id');
            $table->unsignedBigInteger('inv_pais');
            $table->string('inv_tienda');
            $table->string('inv_codigo');
            $table->string('inv_talla');
            $table->integer('inv_cantidad')->nullable();
        });
    }
}
