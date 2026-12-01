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

    /** The settings a Store may set for itself in `stores`. */
    private const array STORE_KEYS = ['api_token', 'service_code', 'package'];

    private const array PACKAGE_KEYS = ['weight_grams', 'format', 'max_weight_grams'];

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

    /** True when Royal Mail is switched on and this Store is listed, whether or not its settings are valid. */
    public static function coversStore(string $store): bool
    {
        $config = config('capell-shop-royal-mail');
        $settings = is_array($config) && ($config['enabled'] ?? null) === true && is_array($config['stores'] ?? null)
            ? ($config['stores'][$store] ?? null)
            : null;

        return $settings === true || is_array($settings);
    }

    /**
     * The settings for one Store: the shared settings, with any `api_token`, `service_code` or `package` entries the
     * Store lists in `stores` laid over them. A Store mapped to true uses the shared settings unchanged.
     */
    public static function forStore(string $store): self
    {
        $config = config('capell-shop-royal-mail');
        if (! is_array($config) || ($config['enabled'] ?? null) !== true) {
            throw new ShopDomainException('Shop Royal Mail is disabled.');
        }

        $stores = $config['stores'] ?? null;
        $own = is_array($stores) ? ($stores[$store] ?? null) : null;
        if ($own !== true && ! is_array($own)) {
            throw new ShopDomainException('This Store is not enabled for Royal Mail.');
        }

        $own = $own === true ? [] : $own;
        $ownPackage = $own['package'] ?? [];
        if (array_diff(array_keys($own), self::STORE_KEYS) !== []
            || ! is_array($ownPackage) || array_diff(array_keys($ownPackage), self::PACKAGE_KEYS) !== []) {
            throw new ShopDomainException('The Royal Mail settings for this Store contain an unknown setting. Use only api_token, service_code and package (weight_grams, format, max_weight_grams).');
        }

        $token = array_key_exists('api_token', $own) ? $own['api_token'] : ($config['api_token'] ?? null);
        $service = array_key_exists('service_code', $own) ? $own['service_code'] : ($config['service_code'] ?? null);
        $package = $config['package'] ?? null;
        $package = array_replace(is_array($package) ? $package : [], $ownPackage);

        $weight = $package['weight_grams'] ?? null;
        $format = $package['format'] ?? null;
        $maximum = $package['max_weight_grams'] ?? self::MAX_PARCEL_GRAMS;
        if (! is_string($token) || preg_match('/\A[\x21-\x7e]{8,4096}\z/D', $token) !== 1
            || ($service !== null && (! is_string($service) || preg_match('/\A[A-Za-z0-9_-]{1,40}\z/D', $service) !== 1))) {
            throw new ShopDomainException('Shop Royal Mail requires a trusted API token and a valid service code.');
        }

        if (! is_int($weight) || $weight < 1 || $weight > self::MAX_PARCEL_GRAMS
            || ! is_string($format) || ! array_key_exists($format, self::FORMAT_LIMITS)
            || ! is_int($maximum) || $maximum < 1 || $maximum > self::MAX_PARCEL_GRAMS) {
            throw new ShopDomainException('Shop Royal Mail requires a valid default parcel.');
        }

        // Packing and every weight check use the lower of the configured maximum and the format's own cap, so no
        // parcel is sent heavier than its format allows.
        $maximum = min($maximum, self::FORMAT_LIMITS[$format]);
        if ($weight > $maximum) {
            throw new ShopDomainException('Shop Royal Mail requires a valid default parcel.');
        }

        return new self($token, $service, $weight, $format, $maximum);
    }
}
