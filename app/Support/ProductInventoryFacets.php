<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ProductInventoryFacets
{
    public static function selection(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(self::facetKey(...), $values), 'strlen')));
    }

    public static function filter(Collection $products, array $availability, array $sizes, array $characters): array
    {
        $sizes = self::selection($sizes);
        $characters = self::selection($characters);
        $sizeOptions = [];
        $characterOptions = [];
        $matches = $products->filter(function ($product) use ($availability, $sizes, $characters, &$sizeOptions, &$characterOptions) {
            $sku = trim((string) $product->pro_codigo);
            $productSizes = $availability[$sku]['availableSizes'] ?? [];
            $character = Str::squish((string) $product->pro_personaje);
            $characterKey = self::facetKey($character);
            $matchesSize = $sizes === [] || array_intersect($sizes, array_map(self::facetKey(...), $productSizes)) !== [];
            $matchesCharacter = $characters === [] || in_array($characterKey, $characters, true);

            // Keep alternatives within each facet available when selecting several values.
            if ($matchesCharacter) {
                foreach ($productSizes as $size) {
                    $sizeOptions[self::facetKey($size)] ??= $size;
                }
            }

            if ($matchesSize && $characterKey !== '') {
                $characterOptions[$characterKey] ??= $character;
            }

            return $matchesSize && $matchesCharacter;
        });

        return [[
            'sizes' => self::facetOptions($sizeOptions, $sizes),
            'characters' => self::facetOptions($characterOptions, $characters),
        ], $matches];
    }

    private static function facetOptions(array $options, array $selected): array
    {
        $options += array_combine($selected, $selected);
        uasort($options, 'strnatcasecmp');

        return collect($options)->map(fn ($label, $value) => [
            'value' => (string) $value,
            'label' => $label,
        ])->values()->all();
    }

    private static function facetKey(string $value): string
    {
        return Str::lower(Str::squish($value));
    }
}
