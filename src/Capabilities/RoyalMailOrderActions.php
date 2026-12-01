<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Capabilities;

use Capell\Shop\Actions\AttachShopOrderFileAction;
use Capell\Shop\Contracts\ShopOrderActionCapability;
use Capell\Shop\Data\AttachShopOrderFileData;
use Capell\Shop\Data\ShopOrderActionData;
use Capell\Shop\Data\ShopOrderActionRequestData;
use Capell\Shop\Data\ShopOrderActionResultData;
use Capell\Shop\Data\ShopOrderActionSubjectData;
use Capell\Shop\Enums\ShopOrderStatus;
use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ShopOrder;
use Capell\Shop\Models\ShopOrderAttachment;
use Capell\Shop\Models\ShopOrderShipment;
use Capell\ShopRoyalMail\Actions\CreateShopRoyalMailConsignmentAction;
use Capell\ShopRoyalMail\Actions\SyncShopRoyalMailDispatchAction;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use Capell\ShopRoyalMail\Models\ShopRoyalMailConsignment;
use Capell\ShopRoyalMail\Support\RoyalMailTransport;
use Override;

/**
 * The Royal Mail steps an operator runs from the order screen, offered only when the order is ready for them: send a
 * paid, shipped order to Click & Drop, check whether Royal Mail has shipped it and record the dispatch, and save the
 * postage label PDF as a private order attachment. Each step is safe to repeat.
 */
final readonly class RoyalMailOrderActions implements ShopOrderActionCapability
{
    public const string SEND = 'royal-mail-send';

    public const string SYNC = 'royal-mail-sync';

    public const string ACTION = 'royal-mail-label';

    /** Longer than the transport's connect and request timeouts together, so a live fetch never loses its claim. */
    private const int CLAIM_SECONDS = 120;

    public function __construct(private RoyalMailTransport $transport) {}

    #[Override]
    public static function contractVersion(): string
    {
        return '^1.0';
    }

    #[Override]
    public function actionsFor(ShopOrderActionSubjectData $order): array
    {
        // An order whose delivery address was erased has nothing Royal Mail may still be sent or asked about.
        if (! RoyalMailConfiguration::coversStore((string) $order->context->storeId)
            || ! ShopOrder::query()->where('store_id', (string) $order->context->storeId)
                ->whereKey($order->orderId)->whereNotNull('address')->exists()) {
            return [];
        }

        $consignment = $this->consignment($order);
        if (! $consignment instanceof ShopRoyalMailConsignment) {
            $shipped = ShopOrderShipment::query()->where(['store_id' => (string) $order->context->storeId, 'order_id' => $order->orderId])->exists();

            return $order->status === ShopOrderStatus::Paid && $order->shippingTreatment === 'fixed-shipment' && ! $shipped
                ? [new ShopOrderActionData(self::SEND, (string) __('shop-royal-mail::package.send_action'), (string) __('shop-royal-mail::package.send_action_description'))]
                : [];
        }

        $label = new ShopOrderActionData(self::ACTION, (string) __('shop-royal-mail::package.label_action'), (string) __('shop-royal-mail::package.label_action_description'));

        return $consignment->state === ShopRoyalMailConsignment::DISPATCHED
            ? [$label]
            : [new ShopOrderActionData(self::SYNC, (string) __('shop-royal-mail::package.sync_action'), (string) __('shop-royal-mail::package.sync_action_description')), $label];
    }

    #[Override]
    public function perform(ShopOrderActionSubjectData $order, ShopOrderActionRequestData $request): ShopOrderActionResultData
    {
        $store = (string) $order->context->storeId;

        return match ($request->actionKey) {
            // The consignment action re-checks that the order is still paid and shipped, under its own lock.
            self::SEND => $this->sent(CreateShopRoyalMailConsignmentAction::run($store, $order->orderId)),
            self::SYNC => SyncShopRoyalMailDispatchAction::run($store, $order->orderId) instanceof ShopOrderShipment
                ? new ShopOrderActionResultData(true, (string) __('shop-royal-mail::package.sync_dispatched'))
                : new ShopOrderActionResultData(true, (string) __('shop-royal-mail::package.sync_waiting')),
            self::ACTION => $this->label($order, $request),
            default => throw new ShopDomainException('That Royal Mail action does not exist.'),
        };
    }

    private function sent(ShopRoyalMailConsignment $consignment): ShopOrderActionResultData
    {
        if ($consignment->order_identifier === null) {
            throw new ShopDomainException('Royal Mail did not confirm the order. Try again shortly.');
        }

        return new ShopOrderActionResultData(true, (string) __('shop-royal-mail::package.send_done'));
    }

    private function consignment(ShopOrderActionSubjectData $order): ?ShopRoyalMailConsignment
    {
        $consignment = ShopRoyalMailConsignment::query()
            ->where('store_id', (string) $order->context->storeId)
            ->where('order_id', $order->orderId)
            ->whereIn('state', [ShopRoyalMailConsignment::CREATED, ShopRoyalMailConsignment::DISPATCHED])
            ->first();

        return $consignment instanceof ShopRoyalMailConsignment && $consignment->order_identifier !== null ? $consignment : null;
    }

    private function label(ShopOrderActionSubjectData $order, ShopOrderActionRequestData $request): ShopOrderActionResultData
    {
        $store = (string) $order->context->storeId;
        // Hashed so the longest request key Shop accepts still fits the attachment's key once prefixed.
        $key = 'royal-mail-label:' . hash('sha256', $request->idempotencyKey);
        $consignment = $this->consignment($order);
        if (! $consignment instanceof ShopRoyalMailConsignment || $consignment->order_identifier === null) {
            throw new ShopDomainException('Royal Mail does not hold this order yet.');
        }

        // One worker fetches an order's label at a time. The claim is a conditional update on the consignment row,
        // so it holds across workers whatever cache driver runs, and a claim left by a worker that died expires.
        $claimed = ShopRoyalMailConsignment::query()
            ->whereKey($consignment->getKey())
            ->where(static fn ($query) => $query->whereNull('label_claimed_until')->orWhere('label_claimed_until', '<', now()))
            ->update(['label_claimed_until' => now()->addSeconds(self::CLAIM_SECONDS)]);
        if ($claimed !== 1) {
            throw new ShopDomainException((string) __('shop-royal-mail::package.label_in_progress'));
        }

        try {
            // Royal Mail may render the same label with different bytes, so a repeat returns the stored file
            // instead of fetching again and colliding with it.
            $stored = ShopOrderAttachment::query()
                ->where(['store_id' => $store, 'order_id' => $order->orderId, 'request_digest' => hash('sha256', $key)])
                ->exists();
            if (! $stored) {
                AttachShopOrderFileAction::run(new AttachShopOrderFileData(
                    $store,
                    $order->orderId,
                    'royal-mail-label-' . $order->orderId . '.pdf',
                    $this->transport->label(RoyalMailConfiguration::forStore($store), $consignment->order_identifier),
                    $key,
                    'shop-royal-mail',
                ));
            }
        } finally {
            ShopRoyalMailConsignment::query()->whereKey($consignment->getKey())->update(['label_claimed_until' => null]);
        }

        return new ShopOrderActionResultData(true, (string) __('shop-royal-mail::package.label_stored'));
    }
}
