<?php

namespace Tests\Feature;

use App\Services\StorefrontCouponResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StorefrontCouponResolverTest extends TestCase
{
    private StorefrontCouponResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->schema();
        $this->resolver = app(StorefrontCouponResolver::class);
    }

    public function test_price_coupon_reaches_target_without_changing_regular_price(): void
    {
        $this->coupon(1, ['che_tipo' => 'PRECIO'], ['cup_monto' => 10]);

        $result = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 15]]);

        $this->assertSame('15.00', $result['lines'][0]['regularUnitPrice']);
        $this->assertSame('5.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('10.00', $result['lines'][0]['finalTotal']);
        $this->assertSame(33.333333, $result['lines'][0]['effectiveDiscountPercentage']);
        $this->assertSame(33.333333, $result['lines'][0]['commercialDiscountPercentage']);
    }

    public function test_regular_coupon_does_not_apply_over_a_promotion(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'REGULAR'], ['cup_descuento' => 20]);

        $result = $this->resolve([1], [[
            'productId' => 100, 'quantity' => 1, 'unitPrice' => 100, 'promotionDiscount' => 10,
        ]]);

        $this->assertSame('NO_APLICABLE', $result['coupons'][0]['status']);
        $this->assertSame('SIN_PRODUCTOS_ELEGIBLES', $result['coupons'][0]['reasonCode']);
        $this->assertSame('90.00', $result['lines'][0]['finalTotal']);
    }

    public function test_percentage_coupons_accumulate_additively(): void
    {
        $this->coupon(1, [], ['cup_descuento' => 20]);
        $this->coupon(2, [], ['cup_descuento' => 50]);

        $result = $this->resolve([1, 2], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 100]]);

        $this->assertSame('70.00', $result['totals']['couponDiscount']);
        $this->assertSame('30.00', $result['totals']['final']);
        $this->assertCount(2, $result['lines'][0]['coupons']);
    }

    public function test_commercial_percentage_preserves_coupon_value_after_cent_rounding(): void
    {
        $this->coupon(1, [], ['cup_descuento' => 50]);

        $result = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 14.95]]);

        $this->assertSame(50.033445, $result['lines'][0]['effectiveDiscountPercentage']);
        $this->assertSame(50.0, $result['lines'][0]['commercialDiscountPercentage']);
        $this->assertSame(50.0, $result['lines'][0]['coupons'][0]['percentage']);
    }

    public function test_regular_coupons_accumulate_only_on_lines_without_promotions(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'REGULAR'], ['cup_descuento' => 20]);
        $this->coupon(2, ['che_aplica_promo' => 'REGULAR'], ['cup_descuento' => 10]);

        $result = $this->resolve([1, 2], [
            ['productId' => 100, 'quantity' => 1, 'unitPrice' => 100],
            ['productId' => 101, 'quantity' => 1, 'unitPrice' => 100, 'promotionDiscount' => 25],
        ]);

        $this->assertSame('30.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('70.00', $result['lines'][0]['finalTotal']);
        $this->assertSame('0.00', $result['lines'][1]['couponDiscount']);
        $this->assertSame('75.00', $result['lines'][1]['finalTotal']);
    }

    public function test_fixed_promotion_and_coupon_round_the_combined_discount_once(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'TODOS', 'che_descuento_extra' => 'SI'], ['cup_descuento' => 50]);
        $result = $this->resolve([1], [
            ['productId' => 100, 'quantity' => 1, 'unitPrice' => 13.95, 'promotionDiscount' => 4.19,
                'promotion' => ['type' => 'DESCUENTO', 'discountPercentage' => 30]],
            ['productId' => 101, 'quantity' => 1, 'unitPrice' => 25.95],
        ]);

        $this->assertSame(80.0, $result['lines'][0]['commercialDiscountPercentage']);
        $this->assertSame('6.97', $result['lines'][0]['couponDiscount']);
        $this->assertSame('2.79', $result['lines'][0]['finalTotal']);
        $this->assertSame(50.0, $result['lines'][1]['commercialDiscountPercentage']);
        $this->assertSame('12.97', $result['lines'][1]['finalTotal']);
        $this->assertSame('19.95', $result['coupons'][0]['discount']);
        $this->assertSame('15.76', $result['totals']['final']);
    }

    public function test_multiple_fixed_coupons_share_one_rounding_and_preserve_fractional_configuration(): void
    {
        $this->coupon(1, [], ['cup_descuento' => 30]);
        $this->coupon(2, [], ['cup_descuento' => 50]);
        $result = $this->resolve([1, 2], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 13.95]]);
        $this->assertSame(80.0, $result['lines'][0]['commercialDiscountPercentage']);
        $this->assertSame('11.16', $result['totals']['couponDiscount']);
        $this->assertSame('2.79', $result['totals']['final']);

        $this->coupon(3, [], ['cup_descuento' => 12.5]);
        $fractional = $this->resolve([3], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 13.95]]);
        $this->assertSame(12.5, $fractional['lines'][0]['commercialDiscountPercentage']);
    }

    public function test_conditional_promotion_with_extra_coupon_uses_the_allocated_percentage(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'TODOS', 'che_descuento_extra' => 'SI'], ['cup_descuento' => 20]);
        $result = $this->resolve([1], [[
            'productId' => 100, 'quantity' => 2, 'unitPrice' => 15.95, 'promotionDiscount' => 7.98,
            'promotion' => ['type' => 'CONDICION-SKU', 'restriction' => '21/2', 'discountPercentage' => 50],
        ]]);
        $this->assertSame('17.54', $result['lines'][0]['finalTotal']);
        $this->assertSame(45.015674, $result['lines'][0]['commercialDiscountPercentage']);
    }

    public function test_non_extra_coupon_replaces_fixed_promotion_without_inheriting_its_rounding(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'TODOS'], ['cup_descuento' => 50]);
        $result = $this->resolve([1], [[
            'productId' => 100, 'quantity' => 1, 'unitPrice' => 13.95, 'promotionDiscount' => 4.19,
            'promotion' => ['type' => 'DESCUENTO-SKU', 'discountPercentage' => 30],
        ]]);
        $this->assertSame('0.00', $result['lines'][0]['promotionDiscount']);
        $this->assertSame(50.0, $result['lines'][0]['commercialDiscountPercentage']);
        $this->assertSame('6.97', $result['lines'][0]['finalTotal']);
    }

    public function test_unapplied_coupon_preserves_the_fixed_promotion_percentage(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'REGULAR'], ['cup_descuento' => 50]);
        $result = $this->resolve([1], [[
            'productId' => 100, 'quantity' => 1, 'unitPrice' => 13.95, 'promotionDiscount' => 4.19,
            'promotion' => ['type' => 'DESCUENTO', 'discountPercentage' => 30],
        ]]);
        $this->assertSame('NO_APLICABLE', $result['coupons'][0]['status']);
        $this->assertSame(30.0, $result['lines'][0]['commercialDiscountPercentage']);
        $this->assertSame('9.76', $result['lines'][0]['finalTotal']);
    }

    public function test_non_extra_coupon_replaces_the_promotion_on_eligible_products(): void
    {
        $this->coupon(1, ['che_aplica_promo' => 'TODOS'], ['cup_descuento' => 20]);

        $result = $this->resolve([1], [[
            'productId' => 100, 'quantity' => 1, 'unitPrice' => 100, 'promotionDiscount' => 30,
        ]]);

        $this->assertSame('0.00', $result['lines'][0]['promotionDiscount']);
        $this->assertSame('20.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('80.00', $result['lines'][0]['finalTotal']);
        $this->assertSame(20.0, $result['lines'][0]['effectiveDiscountPercentage']);
    }

    public function test_extra_coupon_adds_its_percentage_points_to_the_promotion(): void
    {
        $this->coupon(1, [
            'che_aplica_promo' => 'TODOS', 'che_descuento_extra' => 'SI',
        ], ['cup_descuento' => 20]);

        $result = $this->resolve([1], [[
            'productId' => 100, 'quantity' => 1, 'unitPrice' => 100, 'promotionDiscount' => 30,
        ]]);

        $this->assertSame('30.00', $result['lines'][0]['promotionDiscount']);
        $this->assertSame('20.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('50.00', $result['lines'][0]['finalTotal']);
        $this->assertSame(50.0, $result['lines'][0]['effectiveDiscountPercentage']);
        $this->assertSame(50.0, $result['lines'][0]['commercialDiscountPercentage']);
    }

    public function test_discounts_can_never_reach_one_hundred_percent(): void
    {
        $this->coupon(1, [], ['cup_descuento' => 99.99]);
        $this->coupon(2, [], ['cup_descuento' => 99.99]);

        $result = $this->resolve([1, 2], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 1]]);

        $this->assertSame('0.99', $result['totals']['couponDiscount']);
        $this->assertSame('0.01', $result['totals']['final']);
        $this->assertLessThan(100, $result['lines'][0]['effectiveDiscountPercentage']);
    }

    public function test_personal_coupon_requires_matching_normalized_email(): void
    {
        $this->coupon(1, ['che_generico' => 'NO'], ['cup_correo' => 'Client@Example.com', 'cup_descuento' => 10]);

        $valid = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 20]], ['email' => ' client@example.com ']);
        $invalid = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 20]], ['email' => 'other@example.com']);

        $this->assertSame('APLICADO', $valid['coupons'][0]['status']);
        $this->assertSame('CORREO_NO_COINCIDE', $invalid['coupons'][0]['reasonCode']);
    }

    public function test_checkout_country_minimum_and_first_purchase_are_revalidated(): void
    {
        $this->coupon(1, [
            'che_checkout' => 'DOMICILIO', 'che_pais' => 1, 'che_aplica_monto_minimo' => 'SI',
            'che_monto_minimo' => 50, 'che_solo_primera_compra' => 'SI',
        ], ['cup_descuento' => 10]);

        $minimum = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 40]]);
        $purchase = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 60]], ['hasApprovedOrder' => true]);
        $store = $this->resolve([1], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 60]], ['checkoutType' => 'TIENDA']);

        $this->assertSame('MONTO_MINIMO_NO_ALCANZADO', $minimum['coupons'][0]['reasonCode']);
        $this->assertSame('PRIMERA_COMPRA_REQUERIDA', $purchase['coupons'][0]['reasonCode']);
        $this->assertSame('CHECKOUT_NO_PERMITIDO', $store['coupons'][0]['reasonCode']);
    }

    public function test_product_rule_has_precedence_over_coupon_and_header(): void
    {
        $this->coupon(1, ['che_tipo_productos' => 'PLA', 'che_descuento' => 10], ['cup_descuento' => 20]);
        DB::table('stj_cupones_producto')->insert(['cpr_cupon' => 1, 'cpr_producto' => 100, 'cpr_descuento' => 30, 'cpr_precio' => null]);

        $result = $this->resolve([1], [
            ['productId' => 100, 'quantity' => 1, 'unitPrice' => 100],
            ['productId' => 101, 'quantity' => 1, 'unitPrice' => 100],
        ]);

        $this->assertSame('30.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('0.00', $result['lines'][1]['couponDiscount']);
    }

    public function test_free_shipping_only_applies_once_for_home_delivery(): void
    {
        $this->coupon(1, ['che_tipo' => 'ENVIO_GRATIS']);
        $this->coupon(2, ['che_tipo' => 'ENVIO_GRATIS']);

        $result = $this->resolve([1, 2], [['productId' => 100, 'quantity' => 1, 'unitPrice' => 20]], ['shipping' => 4]);

        $this->assertSame('4.00', $result['totals']['shippingDiscount']);
        $this->assertSame('APLICADO', $result['coupons'][0]['status']);
        $this->assertSame('NO_APLICABLE', $result['coupons'][1]['status']);
    }

    public function test_percentage_coupon_excludes_gift_box_category(): void
    {
        $this->coupon(1, [], ['cup_descuento' => 20]);
        DB::table('stj_productos')->insert([
            ['pro_id' => 100, 'pro_categoria' => 5],
            ['pro_id' => 200, 'pro_categoria' => 17],
        ]);

        $result = $this->resolve([1], [
            ['productId' => 100, 'quantity' => 1, 'unitPrice' => 10],
            ['productId' => 200, 'quantity' => 1, 'unitPrice' => 0.25],
        ]);

        $this->assertSame('2.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('8.00', $result['lines'][0]['finalTotal']);
        $this->assertSame('0.00', $result['lines'][1]['couponDiscount']);
        $this->assertSame('0.25', $result['lines'][1]['finalTotal']);
        $this->assertSame([], $result['lines'][1]['coupons']);
        $this->assertSame('2.00', $result['totals']['couponDiscount']);
        $this->assertSame('8.25', $result['totals']['final']);
    }

    public function test_product_coupon_is_not_applicable_to_a_gift_box_only_cart(): void
    {
        $this->coupon(1, [], ['cup_descuento' => 20]);
        DB::table('stj_productos')->insert(['pro_id' => 200, 'pro_categoria' => 17]);

        $result = $this->resolve([1], [
            ['productId' => 200, 'quantity' => 1, 'unitPrice' => 0.25],
        ]);

        $this->assertSame('NO_APLICABLE', $result['coupons'][0]['status']);
        $this->assertSame('SIN_PRODUCTOS_ELEGIBLES', $result['coupons'][0]['reasonCode']);
        $this->assertSame('0.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('0.25', $result['totals']['final']);
    }

    public function test_free_shipping_coupon_still_applies_with_a_gift_box(): void
    {
        $this->coupon(1, ['che_tipo' => 'ENVIO_GRATIS']);
        DB::table('stj_productos')->insert(['pro_id' => 200, 'pro_categoria' => 17]);

        $result = $this->resolve([1], [
            ['productId' => 200, 'quantity' => 1, 'unitPrice' => 0.25],
        ], ['shipping' => 4]);

        $this->assertSame('APLICADO', $result['coupons'][0]['status']);
        $this->assertSame('0.00', $result['lines'][0]['couponDiscount']);
        $this->assertSame('4.00', $result['totals']['shippingDiscount']);
        $this->assertSame('0.25', $result['totals']['final']);
    }

    private function resolve(array $ids, array $lines, array $overrides = []): array
    {
        return $this->resolver->resolve([
            'countryId' => 1,
            'checkoutType' => 'DOMICILIO',
            'email' => 'client@example.com',
            'couponIds' => $ids,
            'at' => '2026-08-13 12:00:00',
            'shipping' => 0,
            'lines' => $lines,
            ...$overrides,
        ]);
    }

    private function coupon(int $id, array $header = [], array $detail = []): void
    {
        DB::table('stj_cupones_header')->insert([
            ...[
                'che_id' => $id, 'che_nombre' => "Cupón {$id}", 'che_tipo' => 'DESCUENTO', 'che_aplica' => 'WEB',
                'che_checkout' => 'TODO', 'che_generico' => 'SI', 'che_pais' => 1,
                'che_inicio' => '2026-08-01 00:00:00', 'che_final' => '2026-08-31 23:59:59',
                'che_monto' => 0, 'che_descuento' => 0, 'che_aplica_monto_minimo' => 'NO', 'che_monto_minimo' => 0,
                'che_descuento_extra' => 'NO',
                'che_multiple' => 'NO', 'che_aplica_promo' => 'TODOS', 'che_solo_primera_compra' => 'NO',
                'che_estado' => 'ACTIVO', 'che_tipo_productos' => 'NA',
            ],
            ...$header,
        ]);
        DB::table('stj_cupones')->insert([
            ...[
                'cup_id' => $id, 'cup_header' => $id, 'cup_codigo' => "CODE{$id}", 'cup_estado' => 'ACTIVO',
                'cup_monto' => null, 'cup_descuento' => null, 'cup_correo' => null,
            ],
            ...$detail,
        ]);
    }

    private function schema(): void
    {
        Schema::create('stj_productos', function (Blueprint $table) {
            $table->unsignedBigInteger('pro_id')->primary();
            $table->unsignedBigInteger('pro_categoria')->nullable();
        });
        Schema::create('stj_cupones_header', function (Blueprint $table) {
            $table->id('che_id');
            $table->string('che_nombre');
            $table->string('che_tipo');
            $table->string('che_aplica');
            $table->string('che_checkout');
            $table->string('che_generico');
            $table->unsignedBigInteger('che_pais');
            $table->dateTime('che_inicio')->nullable();
            $table->dateTime('che_final')->nullable();
            $table->decimal('che_monto')->nullable();
            $table->decimal('che_descuento')->nullable();
            $table->string('che_aplica_monto_minimo')->nullable();
            $table->decimal('che_monto_minimo')->nullable();
            $table->string('che_descuento_extra')->nullable();
            $table->string('che_multiple')->nullable();
            $table->string('che_aplica_promo')->nullable();
            $table->string('che_solo_primera_compra')->nullable();
            $table->string('che_estado');
            $table->string('che_tipo_productos')->nullable();
        });
        Schema::create('stj_cupones', function (Blueprint $table) {
            $table->id('cup_id');
            $table->unsignedBigInteger('cup_header');
            $table->string('cup_codigo');
            $table->string('cup_estado');
            $table->decimal('cup_monto')->nullable();
            $table->decimal('cup_descuento')->nullable();
            $table->string('cup_correo')->nullable();
        });
        Schema::create('stj_cupones_producto', function (Blueprint $table) {
            $table->id('cpr_id');
            $table->unsignedBigInteger('cpr_cupon');
            $table->unsignedBigInteger('cpr_producto');
            $table->decimal('cpr_descuento')->nullable();
            $table->decimal('cpr_precio')->nullable();
        });
    }
}
