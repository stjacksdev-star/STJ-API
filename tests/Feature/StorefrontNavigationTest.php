<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveStorefrontVisitor;
use App\Services\ProductListAvailabilityService;
use App\Services\StorefrontCatalogService;
use App\Services\StorefrontNavigationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class StorefrontNavigationTest extends TestCase
{
    private string $snapshot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ResolveStorefrontVisitor::class);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->snapshot = storage_path('app/storefront/navigation/zz.json');
        File::delete($this->snapshot);
        Cache::flush();
        $this->createSchema();
        $this->seedData();
    }

    protected function tearDown(): void
    {
        File::delete($this->snapshot);
        parent::tearDown();
    }

    public function test_it_builds_a_versioned_country_snapshot_from_active_products(): void
    {
        DB::table('stj_productos')->insert(['pro_id' => 4, 'pro_codigo' => 'P-4', 'pro_nombre' => 'Pijama', 'pro_categoria' => 5, 'pro_sub_categoria' => 20, 'pro_estatus' => 'ACTIVO']);
        DB::table('stj_producto_pais')->insert(['ppa_id' => 4, 'ppa_pais' => 99, 'ppa_producto' => 4, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now()]);

        $payload = app(StorefrontNavigationService::class)->build('zz');

        $this->assertSame(2, $payload['version']);
        $this->assertSame('zz', $payload['country']);
        $this->assertFileExists($this->snapshot);
        $this->assertSame(['girls', 'accessories'], array_column($payload['groups'], 'key'));
        $this->assertSame(3, $payload['groups'][0]['productCount']);
        $this->assertSame(['Pijamas', 'Vestidos'], array_column($payload['groups'][0]['segments'][0]['subcategories'], 'label'));
        $this->assertTrue($payload['groups'][0]['segments'][0]['subcategories'][0]['isNew']);
    }

    public function test_endpoint_returns_cache_headers_and_honors_etag(): void
    {
        app(StorefrontNavigationService::class)->build('zz');

        $response = $this->getJson('/api/storefront/navigation/zz')
            ->assertOk()
            ->assertJsonPath('data.groups.0.key', 'girls')
            ->assertHeader('Cache-Control');

        $etag = $response->headers->get('ETag');
        $this->withHeader('If-None-Match', $etag)->get('/api/storefront/navigation/zz')->assertStatus(304);
    }

    public function test_venezuela_is_a_supported_storefront_country(): void
    {
        DB::table('stj_paises')->insert(['pai_id' => 8, 'pai_codigo' => 'VE', 'pai_nombre' => 'Venezuela']);

        $this->assertContains('ve', app(StorefrontNavigationService::class)->supportedCountryCodes());
    }

    public function test_catalog_can_filter_by_stable_subcategory_id(): void
    {
        DB::table('stj_productos')->insert(['pro_id' => 4, 'pro_codigo' => 'P-4', 'pro_nombre' => 'Pijama', 'pro_categoria' => 5, 'pro_sub_categoria' => 20, 'pro_estatus' => 'ACTIVO']);
        DB::table('stj_producto_pais')->insert(['ppa_id' => 4, 'ppa_pais' => 99, 'ppa_producto' => 4, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now(), 'ppa_precio' => 20]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn(['availabilityBySku' => [], 'activeStoreCode' => null, 'usedSource' => 'test']);

        $result = (new StorefrontCatalogService($availability))->forCountry('zz', null, ['group' => 'girls', 'subcategory' => 10]);

        $this->assertSame([1, 2], array_column($result['products'], 'id'));
        $this->assertSame(10, $result['filters']['active']['subcategory']);
    }

    public function test_catalog_can_filter_multiple_subcategories_from_different_groups(): void
    {
        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn(['availabilityBySku' => [], 'activeStoreCode' => null, 'usedSource' => 'test']);

        $result = (new StorefrontCatalogService($availability))->forCountry('zz', null, ['subcategories' => '10,30']);

        $this->assertSame([1, 2, 5], array_column($result['products'], 'id'));
        $this->assertSame([10, 30], $result['filters']['active']['subcategories']);
    }

    public function test_catalog_accessories_filter_uses_only_configured_additional_subcategories(): void
    {
        DB::table('stj_categorias')->insert([
            'cat_id' => 10, 'cat_codigo' => 'RopaInteriorAccesorios', 'cat_nombre' => 'Ropa Interior y Accesorios',
            'cat_si_sub_otras' => 1, 'cat_sub_otras' => '30',
        ]);
        DB::table('stj_sub_categorias')->insert(['sca_id' => 40, 'sca_nombre' => 'Cajas']);
        DB::table('stj_productos')->insert(['pro_id' => 6, 'pro_codigo' => 'P-6', 'pro_nombre' => 'Caja', 'pro_categoria' => 10, 'pro_sub_categoria' => 40, 'pro_estatus' => 'ACTIVO']);
        DB::table('stj_producto_pais')->insert(['ppa_id' => 6, 'ppa_pais' => 99, 'ppa_producto' => 6, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now()]);

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn(['availabilityBySku' => [], 'activeStoreCode' => null, 'usedSource' => 'test']);

        $result = (new StorefrontCatalogService($availability))->forCountry('zz');
        $accessories = collect($result['filters']['filterGroups'])->firstWhere('key', 'accessories');

        $this->assertSame(['Mochilas'], array_column($accessories['subcategories'], 'label'));
        $this->assertNotContains('Cajas', array_column($accessories['subcategories'], 'label'));
    }

    public function test_newest_catalog_only_includes_products_activated_for_the_country_in_the_last_30_days(): void
    {
        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->once()->andReturn([
            'availabilityBySku' => [],
            'activeStoreCode' => null,
            'usedSource' => 'test',
        ]);

        $result = (new StorefrontCatalogService($availability))->forCountry('zz', null, [
            'group' => 'girls',
            'sort' => 'newest',
        ]);

        $this->assertSame([1], array_column($result['products'], 'id'));
        $this->assertSame(1, $result['search']['total']);
        $this->assertSame(1, $result['pagination']['total']);
    }

    public function test_web_catalog_combines_available_sizes_and_characters_before_pagination(): void
    {
        DB::table('stj_productos')->where('pro_id', 1)->update(['pro_personaje' => 'Bluey', 'pro_tallas' => '8']);
        DB::table('stj_productos')->where('pro_id', 2)->update(['pro_personaje' => '  BLUEY  ']);
        DB::table('stj_productos')->where('pro_id', 5)->update(['pro_personaje' => 'Spidey']);

        foreach (range(6, 30) as $id) {
            DB::table('stj_productos')->insert([
                'pro_id' => $id, 'pro_codigo' => "P-{$id}", 'pro_categoria' => 5, 'pro_sub_categoria' => 10,
                'pro_estatus' => 'ACTIVO', 'pro_personaje' => $id === 30 ? 'Bluey' : null,
            ]);
            DB::table('stj_producto_pais')->insert([
                'ppa_id' => $id, 'ppa_pais' => 99, 'ppa_producto' => $id, 'ppa_estado' => 'ACTIVO',
            ]);
        }

        $availability = Mockery::mock(ProductListAvailabilityService::class);
        $availability->shouldReceive('summarize')->times(3)
            ->with('zz', Mockery::on(fn ($products) => in_array(['pro_codigo' => 'P-30'], $products, true)), '019')
            ->andReturn([
                'availabilityBySku' => [
                    'P-2' => ['availableSizes' => ['4'], 'hasStock' => true],
                    'P-5' => ['availableSizes' => ['8'], 'hasStock' => true],
                    'P-30' => ['availableSizes' => ['8'], 'hasStock' => true],
                ],
                'activeStoreCode' => '019',
                'usedSource' => 'test',
            ]);
        $this->instance(ProductListAvailabilityService::class, $availability);

        $this->getJson('/api/storefront/catalog/zz?facets=1&store=019&characters[]=bluey')
            ->assertOk()
            ->assertJsonPath('data.filters.facets.sizes', [
                ['value' => '4', 'label' => '4'],
                ['value' => '8', 'label' => '8'],
            ]);

        $this->getJson('/api/storefront/catalog/zz?facets=1&store=019&sizes%5B0%5D=8&characters%5B0%5D=bluey&page=2')
            ->assertOk()
            ->assertJsonPath('data.search.total', 1)
            ->assertJsonPath('data.pagination.currentPage', 1)
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.id', 30);

        $this->getJson('/api/storefront/catalog/zz?facets=1&store=019&sizes%5B0%5D=4&sizes%5B1%5D=8&characters%5B0%5D=bluey')
            ->assertOk()
            ->assertJsonPath('data.filters.active.sizes', ['4', '8'])
            ->assertJsonPath('data.search.total', 2)
            ->assertJsonPath('data.products.0.id', 2)
            ->assertJsonPath('data.products.1.id', 30);
    }

    private function createSchema(): void
    {
        Schema::create('stj_paises', function (Blueprint $table) {
            $table->id('pai_id');
            $table->string('pai_codigo');
            $table->string('pai_nombre');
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
            $table->unsignedBigInteger('pro_categoria');
            $table->unsignedBigInteger('pro_sub_categoria');
            $table->string('pro_estatus');
            $table->string('pro_codigo')->nullable();
            $table->string('pro_nombre')->nullable();
            $table->text('pro_descripcion')->nullable();
            $table->string('pro_marca')->nullable();
            $table->string('pro_tags')->nullable();
            $table->string('pro_personaje')->nullable();
            $table->string('pro_oc_categoria')->nullable();
            $table->string('pro_tallas')->nullable();
            $table->string('pro_thumbs')->nullable();
            $table->string('pro_denim_fit')->nullable();
            $table->dateTime('pro_registro')->nullable();
        });
        Schema::create('stj_producto_pais', function (Blueprint $table) {
            $table->id('ppa_id');
            $table->unsignedBigInteger('ppa_pais');
            $table->unsignedBigInteger('ppa_producto');
            $table->string('ppa_estado');
            $table->dateTime('ppa_fecha_activo')->nullable();
            $table->decimal('ppa_precio')->default(10);
            $table->boolean('ppa_es_popular')->default(false);
        });
    }

    private function seedData(): void
    {
        DB::table('stj_paises')->insert(['pai_id' => 99, 'pai_codigo' => 'ZZ', 'pai_nombre' => 'Pruebas']);
        DB::table('stj_categorias')->insert([
            ['cat_id' => 5, 'cat_codigo' => 'Ninas', 'cat_nombre' => 'Niñas'],
            ['cat_id' => 30, 'cat_codigo' => 'Otros', 'cat_nombre' => 'Otros'],
        ]);
        DB::table('stj_sub_categorias')->insert([
            ['sca_id' => 10, 'sca_nombre' => 'Vestidos'],
            ['sca_id' => 20, 'sca_nombre' => 'Pijamas'],
            ['sca_id' => 30, 'sca_nombre' => 'Mochilas'],
        ]);
        DB::table('stj_productos')->insert([
            ['pro_id' => 1, 'pro_codigo' => 'P-1', 'pro_nombre' => 'Vestido uno', 'pro_categoria' => 5, 'pro_sub_categoria' => 10, 'pro_estatus' => 'ACTIVO'],
            ['pro_id' => 2, 'pro_codigo' => 'P-2', 'pro_nombre' => 'Vestido dos', 'pro_categoria' => 5, 'pro_sub_categoria' => 10, 'pro_estatus' => 'ACTIVO'],
            ['pro_id' => 3, 'pro_codigo' => 'P-3', 'pro_nombre' => 'Pijama inactivo', 'pro_categoria' => 5, 'pro_sub_categoria' => 20, 'pro_estatus' => 'INACTIVO'],
            ['pro_id' => 5, 'pro_codigo' => 'P-5', 'pro_nombre' => 'Mochila', 'pro_categoria' => 30, 'pro_sub_categoria' => 30, 'pro_estatus' => 'ACTIVO'],
        ]);
        DB::table('stj_producto_pais')->insert([
            ['ppa_id' => 1, 'ppa_pais' => 99, 'ppa_producto' => 1, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now()->subDay()],
            ['ppa_id' => 2, 'ppa_pais' => 99, 'ppa_producto' => 2, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now()->subDays(45)],
            ['ppa_id' => 3, 'ppa_pais' => 99, 'ppa_producto' => 3, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now()],
            ['ppa_id' => 5, 'ppa_pais' => 99, 'ppa_producto' => 5, 'ppa_estado' => 'ACTIVO', 'ppa_fecha_activo' => now()],
        ]);
    }
}
