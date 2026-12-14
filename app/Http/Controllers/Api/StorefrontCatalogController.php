<?php

namespace App\Http\Controllers\Api;

use App\Services\StorefrontCatalogService;
use Illuminate\Http\Request;

class StorefrontCatalogController extends BaseController
{
    public function __construct(
        private readonly StorefrontCatalogService $storefrontCatalogService,
    ) {}

    public function index(Request $request, string $country)
    {
        $facets = $request->validate([
            'sizes' => ['sometimes', 'array', 'list', 'max:30'],
            'sizes.*' => ['string', 'max:100'],
            'characters' => ['sometimes', 'array', 'list', 'max:30'],
            'characters.*' => ['string', 'max:100'],
        ]);

        return $this->success(
            $this->storefrontCatalogService->forCountry($country, $request->string('q')->toString(), [
                'group' => $request->string('group')->toString(),
                'category' => $request->string('category')->toString(),
                'subcategory' => $request->integer('subcategory'),
                'subcategories' => $request->string('subcategories')->toString(),
                'fit' => $request->string('fit')->toString(),
                'sort' => $request->string('sort')->toString(),
                'promo' => $request->boolean('promo'),
                'store' => $request->string('store')->toString(),
                'checkoutType' => $request->string('checkoutType')->toString(),
                'withFacets' => $request->boolean('facets'),
                'sizes' => $facets['sizes'] ?? [],
                'characters' => $facets['characters'] ?? [],
                'page' => max(1, $request->integer('page', 1)),
            ]),
            'Catalogo del storefront obtenido'
        );
    }
}
