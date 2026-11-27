<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Support;

use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ProductVariant;
use Capell\Shop\Models\ShopOrder;
use Capell\Shop\Models\ShopOrderLine;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;

/**
 * Works out the parcel weights for one order. Each unit weighs its variant's shipping weight, or the configured
 * default when the variant was never weighed. An order with no weighed variant stays one parcel of the default
 * weight. Units are packed heaviest first into parcels of at most the configured maximum, and an order holding a
 * unit heavier than that is refused rather than sent with a parcel Royal Mail would reject.
 */
final class RoyalMailParcels
{
    /** @return non-empty-list<int> parcel weights in grams */
    public static function for(ShopOrder $order, RoyalMailConfiguration $config): array
    {
        $lines = ShopOrderLine::query()->where('store_id', $order->store_id)->where('order_id', $order->id)->get(['variant_id', 'quantity']);
        $weights = ProductVariant::query()->where('store_id', $order->store_id)
            ->whereIn('id', $lines->pluck('variant_id')->all())
            ->pluck('shipping_weight_grams', 'id')
            ->filter(static fn (mixed $grams): bool => is_int($grams) && $grams > 0)
            ->all();
        if ($weights === []) {
            return [$config->weightGrams];
        }

        $units = [];
        foreach ($lines as $line) {
            $grams = $weights[$line->variant_id] ?? $config->weightGrams;
            if (! is_int($grams) || $grams > $config->maxParcelGrams) {
                throw new ShopDomainException('The order holds an item heavier than one Royal Mail parcel may weigh.');
            }

            array_push($units, ...array_fill(0, max(0, $line->quantity), $grams));
        }

        rsort($units);
        $parcels = [];
        foreach ($units as $grams) {
            $placed = false;
            foreach ($parcels as $index => $load) {
                if ($load + $grams <= $config->maxParcelGrams) {
                    $parcels[$index] = $load + $grams;
                    $placed = true;

                    break;
                }
            }

            if (! $placed) {
                $parcels[] = $grams;
            }
        }

        return $parcels === [] ? [$config->weightGrams] : $parcels;
    }
}
