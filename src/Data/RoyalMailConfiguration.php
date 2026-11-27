<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Data;

use Capell\Shop\Exceptions\ShopDomainException;
use SensitiveParameter;

/**
 * Trusted Click & Drop settings for one Store. The API host is fixed in code, so a mistaken or hostile setting can never
 * send the account token to another host.
 */
final readonly class RoyalMailConfiguration
{
    public const string API_BASE = 'https://api.parcel.royalmail.com/api/v1';

    /** Click & Drop refuses a package heavier than this. */
    public const int MAX_PARCEL_GRAMS = 30000;

    /**
     * The heaviest item each Royal Mail package format accepts. Formats without a lighter published cap are held
     * to the Click & Drop package maximum.
     */
    private const array FORMAT_LIMITS = [
        'undefined' => self::MAX_PARCEL_GRAMS,
        'letter' => 100,
        'largeLetter' => 750,
        'smallParcel' => 2000,
        'mediumParcel' => 20000,
        'largeParcel' => self::MAX_PARCEL_GRAMS,
        'parcel' => self::MAX_PARCEL_GRAMS,
        'documents' => self::MAX_PARCEL_GRAMS,
    ];

    private function __construct(
        #[SensitiveParameter]
        public string $token,
        public ?string $serviceCode,
        public int $weightGrams,
        public string $packageFormat,
        public int $maxParcelGrams = self::MAX_PARCEL_GRAMS,
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]', 'serviceCode' => $this->serviceCode, 'weightGrams' => $this->weightGrams, 'packageFormat' => $this->packageFormat, 'maxParcelGrams' => $this->maxParcelGrams];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new ShopDomainException('Royal Mail credentials cannot be serialised.');
    }

    public static function forStore(string $store): self
    {
        $config = config('capell-shop-royal-mail');
        if (! is_array($config) || ($config['enabled'] ?? null) !== true) {
            throw new ShopDomainException('Shop Royal Mail is disabled.');
        }

        $stores = $config['stores'] ?? null;
        if (! is_array($stores) || ($stores[$store] ?? null) !== true) {
            throw new ShopDomainException('This Store is not enabled for Royal Mail.');
        }

        $token = $config['api_token'] ?? null;
        $service = $config['service_code'] ?? null;
        $package = $config['package'] ?? null;
        $weight = is_array($package) ? ($package['weight_grams'] ?? null) : null;
        $format = is_array($package) ? ($package['format'] ?? null) : null;
        $maximum = is_array($package) ? ($package['max_weight_grams'] ?? self::MAX_PARCEL_GRAMS) : self::MAX_PARCEL_GRAMS;
        if (! is_string($token) || preg_match('/\A[\x21-\x7e]{8,4096}\z/D', $token) !== 1
            || ($service !== null && (! is_string($service) || preg_match('/\A[A-Za-z0-9_-]{1,40}\z/D', $service) !== 1))
            || ! is_int($weight) || $weight < 1 || $weight > 30000
            || ! is_string($format) || ! array_key_exists($format, self::FORMAT_LIMITS)
            || ! is_int($maximum) || $maximum < 1 || $maximum > self::MAX_PARCEL_GRAMS) {
            throw new ShopDomainException('Shop Royal Mail requires a trusted API token and a valid default parcel.');
        }

        // Packing and every weight check use the lower of the configured maximum and the format's own cap, so no
        // parcel is sent heavier than its format allows.
        $maximum = min($maximum, self::FORMAT_LIMITS[$format]);
        if ($weight > $maximum) {
            throw new ShopDomainException('Shop Royal Mail requires a trusted API token and a valid default parcel.');
        }

        return new self($token, $service, $weight, $format, $maximum);
    }
}
