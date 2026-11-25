<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Actions;

use Capell\Shop\Actions\DispatchShopOrderAction;
use Capell\Shop\Data\DispatchShopOrderData;
use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ShopOrderShipment;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use Capell\ShopRoyalMail\Models\ShopRoyalMailConsignment;
use Capell\ShopRoyalMail\Support\RoyalMailTransport;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Record the Shop dispatch once Royal Mail reports the parcel as shipped. Creating a Click & Drop order only prepares
 * the label, so the buyer is never shown "dispatched" before the parcel has left. Safe to run repeatedly.
 */
final class SyncShopRoyalMailDispatchAction
{
    use AsFake;
    use AsObject;

    public const string CARRIER = 'royal-mail';

    public function __construct(private readonly RoyalMailTransport $transport) {}

    /** @return ShopOrderShipment|null the shipment, or null while Royal Mail has not shipped the parcel */
    public function handle(string $storeId, string $orderId): ?ShopOrderShipment
    {
        $config = RoyalMailConfiguration::forStore($storeId);
        $consignment = ShopRoyalMailConsignment::query()->where(['store_id' => $storeId, 'order_id' => $orderId])->first();
        if (! $consignment instanceof ShopRoyalMailConsignment || $consignment->order_identifier === null) {
            throw new ShopDomainException('No Royal Mail order was created for this order.');
        }

        $remote = $this->transport->find($config, $consignment->order_identifier);
        if ($remote === null || ($remote['orderIdentifier'] ?? null) !== $consignment->order_identifier) {
            throw new ShopDomainException('Royal Mail has no matching order for this consignment.');
        }

        $shipped = $remote['shippedOn'] ?? null;
        $tracking = $remote['trackingNumber'] ?? $consignment->tracking_number;
        if (! is_string($shipped) || $shipped === '') {
            return null;
        }

        if (! is_string($tracking) || $tracking === '') {
            throw new ShopDomainException('Royal Mail shipped this parcel without a tracking number, so Shop cannot record the dispatch. Record it by hand.');
        }

        try {
            $data = new DispatchShopOrderData($storeId, $orderId, self::CARRIER, $tracking, 'royal-mail:' . $consignment->id);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new ShopDomainException('Royal Mail returned a tracking number Shop cannot record.', $invalidArgumentException->getCode(), previous: $invalidArgumentException);
        }

        $shipment = DispatchShopOrderAction::run($data);
        DB::transaction(static function () use ($consignment, $tracking): void {
            $locked = ShopRoyalMailConsignment::query()->lockForUpdate()->findOrFail($consignment->id);
            if ($locked->state !== ShopRoyalMailConsignment::DISPATCHED) {
                $locked->update(['tracking_number' => $tracking, 'state' => ShopRoyalMailConsignment::DISPATCHED]);
            }
        }, attempts: 5);

        return $shipment;
    }
}
