<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Actions;

use Capell\Shop\Actions\IssueShopOrderReferenceAction;
use Capell\Shop\Data\ShopCheckoutAddressData;
use Capell\Shop\Enums\ShopOrderStatus;
use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ShopOrder;
use Capell\Shop\Models\ShopOrderShipment;
use Capell\Shop\Support\ShopRecordSupport;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use Capell\ShopRoyalMail\Models\ShopRoyalMailConsignment;
use Capell\ShopRoyalMail\Support\RoyalMailOrderRequest;
use Capell\ShopRoyalMail\Support\RoyalMailTransport;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Create the Click & Drop order for a paid Shop order that ships to a saved address. Call from a trusted host or the
 * console, never from a buyer request. Running it again returns the same consignment and never creates a second order.
 * Royal Mail only prints a label for it. Shop still refuses to record the dispatch of a fully refunded order.
 */
final class CreateShopRoyalMailConsignmentAction
{
    use AsFake;
    use AsObject;

    private const int REFERENCE_ATTEMPTS = 5;

    public function __construct(private readonly RoyalMailTransport $transport) {}

    public function handle(string $storeId, string $orderId): ShopRoyalMailConsignment
    {
        $config = RoyalMailConfiguration::forStore($storeId);
        $order = ShopOrder::query()->where('store_id', $storeId)->find($orderId);
        if (! $order instanceof ShopOrder || $order->status !== ShopOrderStatus::Paid || $order->shipping_treatment !== 'fixed-shipment') {
            throw new ShopDomainException('The order is not eligible for a Royal Mail consignment.');
        }

        // A Royal Mail order that already exists is returned as it is, even once its parcel has been dispatched.
        $confirmed = ShopRoyalMailConsignment::query()->where(['store_id' => $storeId, 'order_id' => $orderId])->whereNotNull('order_identifier')->first();
        if ($confirmed instanceof ShopRoyalMailConsignment) {
            return $confirmed;
        }

        $this->refuseShipped($order);

        try {
            $address = ShopCheckoutAddressData::fromStored($order->address ?? []);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new ShopDomainException('The order has no valid saved shipping address.', $invalidArgumentException->getCode(), previous: $invalidArgumentException);
        }

        $consignment = $this->claim($storeId, $orderId, IssueShopOrderReferenceAction::run($storeId, $orderId));
        if ($consignment->order_identifier !== null) {
            return $consignment;
        }

        // Two runs at once (a retry while a slow request is still open, or the command twice) must not both post an order.
        try {
            /** @var ShopRoyalMailConsignment $sent */
            $sent = Cache::lock('shop-royal-mail-consignment:' . $consignment->id, 60)->block(
                max(0, config()->integer('capell-shop-royal-mail.lock_wait_seconds', 45)),
                fn (): ShopRoyalMailConsignment => $this->send($config, $order, $address, $consignment),
            );

            return $sent;
        } catch (LockTimeoutException) {
            throw new ShopDomainException('Another run is already creating this Royal Mail order. Try again shortly.');
        }
    }

    /**
     * Click & Drop finds an order whose answer was lost by its reference alone, so the reference sent to it must name one
     * order across every Store sharing the account. An order reference is only unique within its Store, so the reference
     * Royal Mail sees is reserved under a unique index across all consignments: when the order's own reference is already
     * taken (by another Store, or by a host reference that looks like a qualified one), a short hash of the Store, order
     * and attempt is added and the next candidate tried.
     */
    private function claim(string $storeId, string $orderId, string $reference): ShopRoyalMailConsignment
    {
        $claimed = ShopRoyalMailConsignment::query()->where(['store_id' => $storeId, 'order_id' => $orderId])->first();
        if ($claimed instanceof ShopRoyalMailConsignment) {
            return $claimed;
        }

        for ($attempt = 0; $attempt < self::REFERENCE_ATTEMPTS; $attempt++) {
            $candidate = $attempt === 0 ? $reference : $reference . '-' . substr(hash('sha256', $storeId . '|' . $orderId . '|' . $attempt), 0, 7);
            if (ShopRoyalMailConsignment::query()->where('order_reference', $candidate)->exists()) {
                continue;
            }

            try {
                return ShopRoyalMailConsignment::query()->createOrFirst(
                    ['store_id' => $storeId, 'order_id' => $orderId],
                    ['id' => ShopRecordSupport::id(), 'order_reference' => $candidate, 'state' => ShopRoyalMailConsignment::CLAIMED],
                );
            } catch (UniqueConstraintViolationException) {
                // Another order reserved this candidate between the check and the insert.
                continue;
            }
        }

        throw new ShopDomainException('No free Royal Mail reference could be reserved for this order. Try again shortly.');
    }

    /** An order already dispatched another way must not get a second, Royal Mail parcel. */
    private function refuseShipped(ShopOrder $order): void
    {
        if (ShopOrderShipment::query()->where(['store_id' => $order->store_id, 'order_id' => $order->id])->exists()) {
            throw new ShopDomainException('This order is already recorded as dispatched, so it was not sent to Royal Mail.');
        }
    }

    private function send(RoyalMailConfiguration $config, ShopOrder $order, ShopCheckoutAddressData $address, ShopRoyalMailConsignment $consignment): ShopRoyalMailConsignment
    {
        $wasClaimedHere = $consignment->wasRecentlyCreated;
        $consignment->refresh();
        if ($consignment->order_identifier !== null) {
            return $consignment;
        }

        // An earlier attempt may have reached Royal Mail before its answer was lost. Adopt that order rather than create another.
        $existing = $wasClaimedHere ? null : $this->transport->findByReference($config, $consignment->order_reference);
        if ($existing !== null && ($existing['orderReference'] ?? null) !== $consignment->order_reference) {
            throw new ShopDomainException("Royal Mail returned an order that does not carry this order's reference.");
        }

        if ($existing === null) {
            // Checked again under the lock: someone may have recorded a manual dispatch while this run waited.
            $this->refuseShipped($order);
            $existing = $this->create($config, $order, $address, $consignment);
        }

        return $this->record($consignment, $existing);
    }

    /**
     * @return array<string, mixed>
     */
    private function create(RoyalMailConfiguration $config, ShopOrder $order, ShopCheckoutAddressData $address, ShopRoyalMailConsignment $consignment): array
    {
        $response = $this->transport->createOrder($config, RoyalMailOrderRequest::for($order, $address, $consignment->order_reference, $config));
        $createdOrders = $response['createdOrders'] ?? null;
        $created = is_array($createdOrders) ? ($createdOrders[0] ?? null) : null;
        if (! is_array($created) || ! is_int($created['orderIdentifier'] ?? null)) {
            throw new ShopDomainException('Royal Mail did not create the order: ' . $this->failure($response));
        }

        return $created;
    }

    /** @param array<string, mixed> $response */
    private function failure(array $response): string
    {
        $messages = [];
        $failed = $response['failedOrders'] ?? [];
        foreach (is_array($failed) ? $failed : [] as $entry) {
            foreach (is_array($entry) && is_array($entry['errors'] ?? null) ? $entry['errors'] : [] as $error) {
                $message = is_array($error) ? ($error['errorMessage'] ?? null) : null;
                if (is_string($message)) {
                    $messages[] = mb_substr($message, 0, 200);
                }
            }
        }

        return $messages === [] ? 'no reason was given.' : implode('; ', array_slice($messages, 0, 5));
    }

    /** @param array<string, mixed> $order */
    private function record(ShopRoyalMailConsignment $consignment, array $order): ShopRoyalMailConsignment
    {
        $identifier = $order['orderIdentifier'] ?? null;
        if (! is_int($identifier)) {
            throw new ShopDomainException('Royal Mail returned an order without an identifier.');
        }

        $tracking = $order['trackingNumber'] ?? null;

        return DB::transaction(static function () use ($consignment, $identifier, $tracking): ShopRoyalMailConsignment {
            $locked = ShopRoyalMailConsignment::query()->lockForUpdate()->findOrFail($consignment->id);
            if ($locked->order_identifier !== null) {
                return $locked;
            }

            $locked->update([
                'order_identifier' => $identifier,
                'tracking_number' => is_string($tracking) && $tracking !== '' ? $tracking : null,
                'state' => ShopRoyalMailConsignment::CREATED,
            ]);

            return $locked;
        }, attempts: 5);
    }
}
