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
use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ShopOrderAttachment;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use Capell\ShopRoyalMail\Models\ShopRoyalMailConsignment;
use Capell\ShopRoyalMail\Support\RoyalMailTransport;
use Override;

/**
 * Offers a "Royal Mail label" action on an order Royal Mail already holds. Running it fetches the postage label PDF
 * from Click & Drop and keeps it as a private order attachment, which operators download from the order screen.
 */
final readonly class RoyalMailLabelActions implements ShopOrderActionCapability
{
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
        if (! self::consignment($order) instanceof ShopRoyalMailConsignment) {
            return [];
        }

        return [new ShopOrderActionData(
            self::ACTION,
            (string) __('capell-shop-royal-mail::package.label_action'),
            (string) __('capell-shop-royal-mail::package.label_action_description'),
        )];
    }

    #[Override]
    public function perform(ShopOrderActionSubjectData $order, ShopOrderActionRequestData $request): ShopOrderActionResultData
    {
        $store = (string) $order->context->storeId;
        // Hashed so the longest request key Shop accepts still fits the attachment's key once prefixed.
        $key = 'royal-mail-label:' . hash('sha256', $request->idempotencyKey);
        $consignment = self::consignment($order);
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
            throw new ShopDomainException((string) __('capell-shop-royal-mail::package.label_in_progress'));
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

        return new ShopOrderActionResultData(true, (string) __('capell-shop-royal-mail::package.label_stored'));
    }

    private static function consignment(ShopOrderActionSubjectData $order): ?ShopRoyalMailConsignment
    {
        $consignment = ShopRoyalMailConsignment::query()
            ->where('store_id', (string) $order->context->storeId)
            ->where('order_id', $order->orderId)
            ->whereIn('state', [ShopRoyalMailConsignment::CREATED, ShopRoyalMailConsignment::DISPATCHED])
            ->first();

        return $consignment instanceof ShopRoyalMailConsignment && $consignment->order_identifier !== null ? $consignment : null;
    }
}
