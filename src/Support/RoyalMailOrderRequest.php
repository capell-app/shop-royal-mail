<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Support;

use Capell\Shop\Data\ShopCheckoutAddressData;
use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ShopOrder;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Builds the Click & Drop `CreateOrderRequest` for one paid Shop order. It sends the delivery address and the order
 * totals Royal Mail requires, including the order tax so subtotal, shipping and tax add up to the total, and nothing
 * else about the buyer: no email address or phone number.
 */
final class RoyalMailOrderRequest
{
    private const array CURRENCIES = ['GBP', 'EUR', 'USD'];

    /** @return array<string, mixed> */
    public static function for(ShopOrder $order, ShopCheckoutAddressData $address, string $reference, RoyalMailConfiguration $config): array
    {
        if (! in_array($order->currency, self::CURRENCIES, true)) {
            throw new ShopDomainException('Royal Mail orders support GBP, EUR and USD.');
        }

        $recipient = array_filter([
            'fullName' => $address->name,
            'addressLine1' => $address->line1,
            'addressLine2' => $address->line2,
            'city' => $address->city,
            'postcode' => $address->postalCode,
            'countryCode' => $address->country,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        // Royal Mail wants ex-tax subtotal and shipping that add up with the tax to the total. Tax-inclusive orders
        // carry the tax inside both, so the recorded shipping tax is taken out of the shipping and the rest out of the goods.
        $shippingCharged = $order->shipping_minor;
        $subtotal = $order->subtotal_minor - ($order->discount_minor ?? 0);
        if ($order->prices_include_tax) {
            $shippingCharged -= $order->shipping_tax_minor ?? 0;
            $subtotal = $order->total_minor - $shippingCharged - $order->tax_minor;
        }

        $request = [
            'orderReference' => $reference,
            'recipient' => ['address' => $recipient],
            'orderDate' => self::placedAt($order)->utc()->format('Y-m-d\TH:i:s\Z'),
            'subtotal' => self::decimal($subtotal),
            'shippingCostCharged' => self::decimal($shippingCharged),
            'orderTax' => self::decimal($order->tax_minor),
            'total' => self::decimal($order->total_minor),
            'currencyCode' => $order->currency,
            'packages' => array_map(
                static fn (int $grams): array => ['weightInGrams' => $grams, 'packageFormatIdentifier' => $config->packageFormat],
                RoyalMailParcels::for($order, $config),
            ),
        ];
        if ($config->serviceCode !== null) {
            $request['postageDetails'] = ['serviceCode' => $config->serviceCode];
        }

        return $request;
    }

    private static function decimal(int $minor): float
    {
        if ($minor < 0) {
            throw new ShopDomainException('Royal Mail cannot take a negative amount.');
        }

        return round($minor / 100, 2);
    }

    private static function placedAt(ShopOrder $order): Carbon
    {
        $placed = $order->getAttribute('created_at');
        if (! $placed instanceof DateTimeInterface) {
            throw new ShopDomainException('The order has no placed date.');
        }

        return Carbon::instance($placed);
    }
}
