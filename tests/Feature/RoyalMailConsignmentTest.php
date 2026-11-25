<?php

declare(strict_types=1);

use Capell\Shop\Actions\AllowMarketCurrencyAction;
use Capell\Shop\Actions\BeginShopCheckoutAction;
use Capell\Shop\Actions\ConfirmShopOrderPaymentAction;
use Capell\Shop\Actions\CreateChannelAction;
use Capell\Shop\Actions\CreateMarketAction;
use Capell\Shop\Actions\CreatePriceAction;
use Capell\Shop\Actions\CreatePriceListAction;
use Capell\Shop\Actions\CreateProductAction;
use Capell\Shop\Actions\CreateProductVariantAction;
use Capell\Shop\Actions\CreateShopCartAction;
use Capell\Shop\Actions\CreateStockLocationAction;
use Capell\Shop\Actions\CreateStoreAction;
use Capell\Shop\Actions\IssueShopOrderReferenceAction;
use Capell\Shop\Actions\LinkChannelMarketAction;
use Capell\Shop\Actions\LinkStoreSiteAction;
use Capell\Shop\Actions\PlaceShopOrderAction;
use Capell\Shop\Actions\RecordStockMovementAction;
use Capell\Shop\Actions\SetProductAvailabilityAction;
use Capell\Shop\Actions\SetShopCartLineAction;
use Capell\Shop\Data\BeginShopCheckoutData;
use Capell\Shop\Data\ChannelMarketData;
use Capell\Shop\Data\ConfirmShopOrderPaymentData;
use Capell\Shop\Data\CreateStockLocationData;
use Capell\Shop\Data\MarketCurrencyData;
use Capell\Shop\Data\PlaceShopOrderData;
use Capell\Shop\Data\PriceData;
use Capell\Shop\Data\PriceListData;
use Capell\Shop\Data\ProductAvailabilityData;
use Capell\Shop\Data\ProductData;
use Capell\Shop\Data\ProductVariantData;
use Capell\Shop\Data\SetShopCartLineData;
use Capell\Shop\Data\ShopChannelData;
use Capell\Shop\Data\ShopCheckoutAddressData;
use Capell\Shop\Data\ShopContextData;
use Capell\Shop\Data\ShopMarketData;
use Capell\Shop\Data\ShopMoneyData;
use Capell\Shop\Data\ShopStoreData;
use Capell\Shop\Data\StockMovementData;
use Capell\Shop\Data\StoreSiteData;
use Capell\Shop\Enums\ProductStatus;
use Capell\Shop\Exceptions\ShopDomainException;
use Capell\Shop\Models\ShopOrder;
use Capell\Shop\Models\ShopOrderReference;
use Capell\Shop\Models\ShopOrderShipment;
use Capell\ShopRoyalMail\Actions\CreateShopRoyalMailConsignmentAction;
use Capell\ShopRoyalMail\Actions\SyncShopRoyalMailDispatchAction;
use Capell\ShopRoyalMail\Data\RoyalMailConfiguration;
use Capell\ShopRoyalMail\Models\ShopRoyalMailConsignment;
use Capell\Tests\Support\PackageMigrationPaths;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const ROYAL_MAIL_TOKEN = 'fixture-royal-mail-token';
const ROYAL_MAIL_ROOT = 'https://api.parcel.royalmail.com/api/v1';

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
    Date::setTestNow(CarbonImmutable::now());
    Http::preventStrayRequests();
    config(['capell-shop-royal-mail' => [
        'enabled' => true, 'api_token' => ROYAL_MAIL_TOKEN, 'stores' => ['royal-store' => true],
        'service_code' => 'TPN24', 'package' => ['weight_grams' => 750, 'format' => 'smallParcel'],
    ]]);
    $migrator = resolve('migrator');
    $migrator->run(PackageMigrationPaths::all(dirname(__DIR__, 3), 'shop'));
    $migrator->run(PackageMigrationPaths::all(dirname(__DIR__, 3), 'shop-royal-mail'));
});

afterEach(function (): void {
    Date::setTestNow();
    CarbonImmutable::setTestNow();
});

function royalMailOrder(bool $paid = true, string $shipping = 'fixed-shipment'): ShopOrder
{
    $store = 'royal-store';
    CreateStoreAction::run(new ShopStoreData($store, 'Royal Mail fixture store', 'GBP'));
    LinkStoreSiteAction::run(new StoreSiteData($store, 'site'));
    $channel = CreateChannelAction::run(new ShopChannelData($store, 'web', 'Web'));
    $market = CreateMarketAction::run(new ShopMarketData($store, 'uk', 'UK'));
    LinkChannelMarketAction::run(new ChannelMarketData($store, $channel->id, $market->id));
    AllowMarketCurrencyAction::run(new MarketCurrencyData($store, $market->id, 'GBP'));
    config(['shop.checkout_terms' => [$store => ['web' => [$market->id => [
        'GBP' => $shipping === 'fixed-shipment'
            ? ['shipping' => 'fixed-shipment', 'shipping_minor' => 499, 'allowed_countries' => ['GB'], 'tax_basis_points' => 0, 'shipping_taxable' => false]
            : ['shipping' => 'pickup', 'tax_basis_points' => 0, 'shipping_taxable' => false],
    ]]]]]);
    $list = CreatePriceListAction::run(new PriceListData($store, 'retail', 'Retail'));
    $product = CreateProductAction::run(new ProductData($store, 'fixture', 'Fixture product', ProductStatus::Active));
    $variant = CreateProductVariantAction::run(new ProductVariantData($store, $product->id, 'one', 'Variant'));
    SetProductAvailabilityAction::run(new ProductAvailabilityData($store, $product->id, 'web', $market->id));
    CreatePriceAction::run(new PriceData($store, $list->id, new ShopMoneyData(1250, 'GBP'), 'web', $market->id, variantId: $variant->id));
    $location = CreateStockLocationAction::run(new CreateStockLocationData($store, 'stock', 'Stock'));
    RecordStockMovementAction::run(new StockMovementData($store, $location->id, $variant->id, 1000, 'purchase'));
    $guest = CreateShopCartAction::run(new ShopContextData($store, 'web', $market->id, 'GBP', 'site', stockLocationId: $location->id), $list->id);
    $cart = SetShopCartLineAction::run(new SetShopCartLineData($store, $guest->token, $guest->cart->version, $variant->id, 1));
    $address = $shipping === 'fixed-shipment' ? new ShopCheckoutAddressData('Synthetic Royal Buyer', '1 Fixture Lane', 'York', 'YO1 1AA', 'GB', 'Flat 2') : null;
    $checkout = BeginShopCheckoutAction::run(new BeginShopCheckoutData($store, $guest->token, $cart->version, $address));
    $order = PlaceShopOrderAction::run(new PlaceShopOrderData($store, $guest->token, $checkout->id, 'place-royal-order'));
    if ($paid) {
        ConfirmShopOrderPaymentAction::run(new ConfirmShopOrderPaymentData(
            $store,
            $order->id,
            new ShopMoneyData($order->total_minor, 'GBP'),
            'royal-payment',
            'royal-payment-key',
        ));
    }

    return $order->refresh();
}

/** @return array<string, mixed> */
function royalMailCreated(int $identifier = 9001, ?string $tracking = 'TT123456789GB', ?string $reference = null): array
{
    return array_filter([
        'orderIdentifier' => $identifier,
        'orderReference' => $reference ?? 'fixture-reference',
        'createdOn' => '2026-11-24T10:00:01Z',
        'trackingNumber' => $tracking,
    ], static fn (mixed $value): bool => $value !== null);
}

function royalMailCreates(int $identifier = 9001): void
{
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders' => Http::response(['successCount' => 1, 'errorsCount' => 0, 'createdOrders' => [royalMailCreated($identifier)], 'failedOrders' => []]),
    ]);
}

it('creates one Click & Drop order from a paid shipped order and never a second, however often it is run', function (): void {
    $order = royalMailOrder();
    royalMailCreates();

    $first = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    $again = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    $reference = ShopOrderReference::query()->sole()->reference;
    expect($first->order_identifier)->toBe(9001)
        ->and($again->id)->toBe($first->id)
        ->and($first->tracking_number)->toBe('TT123456789GB')
        ->and($first->state)->toBe(ShopRoyalMailConsignment::CREATED)
        ->and(ShopRoyalMailConsignment::query()->count())->toBe(1);
    Http::assertSentCount(1);
    $placed = $order->getAttribute('created_at');
    assert($placed instanceof DateTimeInterface);
    $placedAt = Carbon::instance($placed)->utc()->format('Y-m-d\TH:i:s\Z');
    Http::assertSent(static function (Request $request) use ($reference, $placedAt): bool {
        /** @var list<array<string, mixed>> $items */
        $items = $request['items'] ?? [];
        $item = $items[0] ?? [];
        /** @var array<string, mixed> $recipient */
        $recipient = $item['recipient'] ?? [];

        return $request->url() === ROYAL_MAIL_ROOT . '/orders'
            && $request->hasHeader('Authorization', 'Bearer ' . ROYAL_MAIL_TOKEN)
            && ($item['orderReference'] ?? null) === $reference
            && ($recipient['address'] ?? null) === [
                'fullName' => 'Synthetic Royal Buyer', 'addressLine1' => '1 Fixture Lane', 'addressLine2' => 'Flat 2',
                'city' => 'York', 'postcode' => 'YO1 1AA', 'countryCode' => 'GB',
            ]
            && ! array_key_exists('emailAddress', $recipient)
            && ! array_key_exists('phoneNumber', $recipient)
            && ($item['subtotal'] ?? null) === 12.5
            && ($item['shippingCostCharged'] ?? null) === 4.99
            && ($item['total'] ?? null) === 17.49
            && ($item['currencyCode'] ?? null) === 'GBP'
            && ($item['packages'] ?? null) === [['weightInGrams' => 750, 'packageFormatIdentifier' => 'smallParcel']]
            && ($item['postageDetails'] ?? null) === ['serviceCode' => 'TPN24']
            && ($item['orderDate'] ?? null) === $placedAt;
    });
});

it('adopts the Royal Mail order when an earlier answer was lost, instead of creating a duplicate', function (): void {
    $order = royalMailOrder();
    $reference = IssueShopOrderReferenceAction::run('royal-store', $order->id);
    ShopRoyalMailConsignment::query()->create([
        'id' => 'claimed-before', 'store_id' => 'royal-store', 'order_id' => $order->id,
        'order_reference' => $reference, 'state' => ShopRoyalMailConsignment::CLAIMED,
    ]);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/*' => Http::response([royalMailCreated(9002, reference: $reference)]),
    ]);

    $consignment = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect($consignment->id)->toBe('claimed-before')->and($consignment->order_identifier)->toBe(9002);
    Http::assertSentCount(1);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST');
});

it('refuses an adopted Royal Mail order that carries a different reference', function (): void {
    // Bug caught: a loose lookup match was adopted, so this order was dispatched with another parcel's tracking number.
    $order = royalMailOrder();
    ShopRoyalMailConsignment::query()->create([
        'id' => 'claimed-before', 'store_id' => 'royal-store', 'order_id' => $order->id,
        'order_reference' => IssueShopOrderReferenceAction::run('royal-store', $order->id), 'state' => ShopRoyalMailConsignment::CLAIMED,
    ]);
    Http::fake([ROYAL_MAIL_ROOT . '/orders/*' => Http::response([royalMailCreated(9002, reference: 'SOMEONE-ELSES')])]);

    expect(fn () => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'does not carry this order')
        ->and(ShopRoyalMailConsignment::query()->sole()->order_identifier)->toBeNull();
});

it('does not post a second order while another run is still creating this one', function (): void {
    // Bug caught: a retry fired during a slow request looked the reference up, found nothing yet and posted a duplicate.
    $order = royalMailOrder();
    config()->set('capell-shop-royal-mail.lock_wait_seconds', 0);
    ShopRoyalMailConsignment::query()->create([
        'id' => 'in-flight', 'store_id' => 'royal-store', 'order_id' => $order->id,
        'order_reference' => IssueShopOrderReferenceAction::run('royal-store', $order->id), 'state' => ShopRoyalMailConsignment::CLAIMED,
    ]);
    $running = Cache::lock('shop-royal-mail-consignment:in-flight', 60);
    expect($running->get())->toBeTrue();
    Http::fake();

    expect(fn () => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'already creating');
    Http::assertNothingSent();
    $running->release();
});

it('creates the order on a retry once Royal Mail says it has none for the reference', function (): void {
    $order = royalMailOrder();
    $reference = IssueShopOrderReferenceAction::run('royal-store', $order->id);
    ShopRoyalMailConsignment::query()->create([
        'id' => 'claimed-before', 'store_id' => 'royal-store', 'order_id' => $order->id,
        'order_reference' => $reference, 'state' => ShopRoyalMailConsignment::CLAIMED,
    ]);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/*' => Http::response([], 404),
        ROYAL_MAIL_ROOT . '/orders' => Http::response(['successCount' => 1, 'errorsCount' => 0, 'createdOrders' => [royalMailCreated(9003)], 'failedOrders' => []]),
    ]);

    expect(CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id)->order_identifier)->toBe(9003);
    Http::assertSentCount(2);
});

it('reports why Royal Mail refused an order and keeps the claim so a retry can try again', function (): void {
    $order = royalMailOrder();
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders' => Http::response([
            'successCount' => 0, 'errorsCount' => 1, 'createdOrders' => [],
            'failedOrders' => [['order' => ['orderReference' => 'x'], 'errors' => [['errorCode' => 1, 'errorMessage' => 'The postcode is not valid.']]]],
        ], 200),
    ]);

    expect(fn () => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'The postcode is not valid.');
    $claim = ShopRoyalMailConsignment::query()->sole();
    expect($claim->order_identifier)->toBeNull()->and($claim->state)->toBe(ShopRoyalMailConsignment::CLAIMED);
});

it('refuses an unpaid, collected or other-store order, or a disabled adapter, before Royal Mail is called', function (): void {
    Http::fake();
    $unpaid = royalMailOrder(paid: false);
    expect(fn () => CreateShopRoyalMailConsignmentAction::run('royal-store', $unpaid->id))
        ->toThrow(ShopDomainException::class, 'not eligible');
    expect(fn () => CreateShopRoyalMailConsignmentAction::run('another-store', $unpaid->id))
        ->toThrow(ShopDomainException::class, 'not enabled');
    config(['capell-shop-royal-mail.enabled' => false]);
    expect(fn () => CreateShopRoyalMailConsignmentAction::run('royal-store', $unpaid->id))
        ->toThrow(ShopDomainException::class, 'disabled');
    Http::assertNothingSent();
    expect(ShopRoyalMailConsignment::query()->count())->toBe(0);
});

it('refuses a collected order and keeps the token out of every printed or serialised form', function (): void {
    Http::fake();
    $collected = royalMailOrder(shipping: 'pickup');
    expect(fn () => CreateShopRoyalMailConsignmentAction::run('royal-store', $collected->id))
        ->toThrow(ShopDomainException::class, 'not eligible');

    $configuration = RoyalMailConfiguration::forStore('royal-store');
    expect(print_r($configuration, true))->not->toContain(ROYAL_MAIL_TOKEN)
        ->and(fn () => serialize($configuration))->toThrow(ShopDomainException::class);
    Http::assertNothingSent();
});

it('records the Shop dispatch only after Royal Mail reports the parcel shipped, once', function (): void {
    $order = royalMailOrder();
    royalMailCreates();
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    $royalMail = new ArrayObject(['shipped' => false]);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001' => static fn (): mixed => Http::response([royalMailCreated() + ($royalMail['shipped'] ? ['shippedOn' => '2026-11-25T09:00:00Z'] : [])]),
    ]);

    expect(SyncShopRoyalMailDispatchAction::run('royal-store', $order->id))->toBeNull()
        ->and(ShopOrderShipment::query()->count())->toBe(0);

    $royalMail['shipped'] = true;
    $shipment = SyncShopRoyalMailDispatchAction::run('royal-store', $order->id);
    $replayed = SyncShopRoyalMailDispatchAction::run('royal-store', $order->id);

    expect($shipment)->toBeInstanceOf(ShopOrderShipment::class);
    assert($shipment instanceof ShopOrderShipment);
    expect($shipment->carrier)->toBe('royal-mail')
        ->and($shipment->tracking_reference)->toBe('TT123456789GB')
        ->and($replayed?->id)->toBe($shipment->id)
        ->and(ShopOrderShipment::query()->count())->toBe(1)
        ->and(ShopRoyalMailConsignment::query()->sole()->state)->toBe(ShopRoyalMailConsignment::DISPATCHED);
});

it('waits for a tracking number and refuses a Royal Mail answer for a different order', function (): void {
    $order = royalMailOrder();
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders' => Http::response(['successCount' => 1, 'errorsCount' => 0, 'createdOrders' => [royalMailCreated(9001, null)], 'failedOrders' => []]),
    ]);
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001' => Http::sequence()
            ->push([royalMailCreated(9001, null) + ['shippedOn' => '2026-11-25T09:00:00Z']])
            ->push([royalMailCreated(7777, 'TT1') + ['shippedOn' => '2026-11-25T09:00:00Z']]),
    ]);

    // A parcel marked shipped without a tracking number is reported, not silently left undispatched.
    expect(fn () => SyncShopRoyalMailDispatchAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'without a tracking number')
        ->and(fn () => SyncShopRoyalMailDispatchAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'no matching order');
    expect(ShopOrderShipment::query()->count())->toBe(0);
});

it('has applied every Shop and package migration, so a new migration needs no test edit', function (): void {
    $expected = array_map(
        static fn (string $file): string => basename($file, '.php'),
        [...PackageMigrationPaths::all(dirname(__DIR__, 3), 'shop'), ...PackageMigrationPaths::all(dirname(__DIR__, 3), 'shop-royal-mail')],
    );

    expect(DB::table('migrations')->pluck('migration')->all())->toContain(...$expected);
});
