<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Support;

use Capell\Shop\Exceptions\ShopDomainException;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** The only code that talks to Royal Mail Click & Drop. Every call carries the account token as a bearer header. */
final class RoyalMailTransport
{
    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed> Royal Mail's create response
     */
    public function createOrder(RoyalMailConfiguration $config, array $order): array
    {
        try {
            $response = $this->request($config)->asJson()->post(RoyalMailConfiguration::API_BASE . '/orders', ['items' => [$order]]);
        } catch (ConnectionException) {
            throw new ShopDomainException('Royal Mail could not be reached.');
        }

        $payload = $response->json();
        if (! $response->successful() && ! (is_array($payload) && array_key_exists('failedOrders', $payload))) {
            throw new ShopDomainException('Royal Mail rejected the request.');
        }

        if (! is_array($payload) || array_is_list($payload)) {
            throw new ShopDomainException('Royal Mail returned invalid data.');
        }

        return self::keyed($payload);
    }

    /**
     * Find an order by the reference it was created with. Null means Royal Mail has no such order.
     *
     * @return array<string, mixed>|null
     */
    public function findByReference(RoyalMailConfiguration $config, string $reference): ?array
    {
        return $this->orderAt($config, '"' . rawurlencode($reference) . '"');
    }

    /** @return array<string, mixed>|null */
    public function find(RoyalMailConfiguration $config, int $identifier): ?array
    {
        return $this->orderAt($config, (string) $identifier);
    }

    /**
     * Fetch the postage label PDF for one Click & Drop order. Royal Mail offers labels to OBA accounts only, and any
     * answer that is not a PDF is refused rather than stored.
     */
    public function label(RoyalMailConfiguration $config, int $identifier): string
    {
        try {
            $response = $this->request($config)->accept('application/pdf')->get(
                RoyalMailConfiguration::API_BASE . '/orders/' . $identifier . '/label',
                ['documentType' => 'postageLabel', 'includeReturnsLabel' => 'false'],
            );
        } catch (ConnectionException) {
            throw new ShopDomainException('Royal Mail could not be reached.');
        }

        $body = $response->body();
        if (! $response->successful() || ! str_starts_with($body, '%PDF-')) {
            throw new ShopDomainException('Royal Mail did not return a label for this order. Labels need a Royal Mail OBA account.');
        }

        return $body;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    private static function keyed(array $payload): array
    {
        return array_filter($payload, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, mixed>|null */
    private function orderAt(RoyalMailConfiguration $config, string $identifier): ?array
    {
        try {
            $response = $this->request($config)->get(RoyalMailConfiguration::API_BASE . '/orders/' . $identifier);
        } catch (ConnectionException) {
            throw new ShopDomainException('Royal Mail could not be reached.');
        }

        if ($response->status() === 404) {
            return null;
        }

        $payload = $response->json();
        if (! $response->successful() || ! is_array($payload) || ! array_is_list($payload)) {
            throw new ShopDomainException('Royal Mail rejected the request or returned invalid data.');
        }

        $order = $payload[0] ?? null;

        return is_array($order) && ! array_is_list($order) ? self::keyed($order) : null;
    }

    private function request(RoyalMailConfiguration $config): PendingRequest
    {
        return Http::acceptJson()->withToken($config->token)->timeout(20)->connectTimeout(5)->withoutRedirecting();
    }
}
