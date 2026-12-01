<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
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
use Capell\Shop\Actions\DispatchShopOrderAction;
use Capell\Shop\Actions\IssueShopOrderReferenceAction;
use Capell\Shop\Actions\LinkChannelMarketAction;
use Capell\Shop\Actions\LinkStoreSiteAction;
use Capell\Shop\Actions\ListShopOrderActionsAction;
use Capell\Shop\Actions\ListShopOrderAttachmentsAction;
use Capell\Shop\Actions\PerformShopOrderActionAction;
use Capell\Shop\Actions\PlaceShopOrderAction;
use Capell\Shop\Actions\RecordStockMovementAction;
use Capell\Shop\Actions\SetProductAvailabilityAction;
use Capell\Shop\Actions\SetShopCartLineAction;
use Capell\Shop\Contracts\ShopOrderReferenceGenerator;
use Capell\Shop\Data\BeginShopCheckoutData;
use Capell\Shop\Data\ChannelMarketData;
use Capell\Shop\Data\ConfirmShopOrderPaymentData;
use Capell\Shop\Data\CreateStockLocationData;
use Capell\Shop\Data\DispatchShopOrderData;
use Capell\Shop\Data\MarketCurrencyData;
use Capell\Shop\Data\PerformShopOrderActionData;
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
use Capell\Shop\Data\ShopOrderActionResultData;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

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

function royalMailOrder(bool $paid = true, string $shipping = 'fixed-shipment', int $taxBasisPoints = 0, bool $shippingTaxable = false, int $promotionMinor = 0, ?int $variantWeight = null, int $quantity = 1, bool $pricesIncludeTax = false): ShopOrder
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
            ? ['shipping' => 'fixed-shipment', 'shipping_minor' => 499, 'allowed_countries' => ['GB'], 'tax_basis_points' => $taxBasisPoints, 'shipping_taxable' => $shippingTaxable, 'prices_include_tax' => $pricesIncludeTax]
            : ['shipping' => 'pickup', 'tax_basis_points' => 0, 'shipping_taxable' => false],
    ]]]]]);
    if ($promotionMinor > 0) {
        config(['shop.automatic_promotions' => [$store => ['web' => [(string) $market->id => [
            'GBP' => ['rule' => 'fixture-promotion', 'kind' => 'fixed-minor', 'value' => $promotionMinor],
        ]]]]]);
    }

    $list = CreatePriceListAction::run(new PriceListData($store, 'retail', 'Retail'));
    $product = CreateProductAction::run(new ProductData($store, 'fixture', 'Fixture product', ProductStatus::Active));
    $variant = CreateProductVariantAction::run(new ProductVariantData($store, $product->id, 'one', 'Variant', shippingWeightGrams: $variantWeight));
    SetProductAvailabilityAction::run(new ProductAvailabilityData($store, $product->id, 'web', $market->id));
    CreatePriceAction::run(new PriceData($store, $list->id, new ShopMoneyData(1250, 'GBP'), 'web', $market->id, variantId: $variant->id));
    $location = CreateStockLocationAction::run(new CreateStockLocationData($store, 'stock', 'Stock'));
    RecordStockMovementAction::run(new StockMovementData($store, $location->id, $variant->id, 100000, 'purchase'));
    $guest = CreateShopCartAction::run(new ShopContextData($store, 'web', $market->id, 'GBP', 'site', stockLocationId: $location->id), $list->id);
    $cart = SetShopCartLineAction::run(new SetShopCartLineData($store, $guest->token, $guest->cart->version, $variant->id, $quantity));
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
    $placedAt = Date::instance($placed)->utc()->format('Y-m-d\TH:i:s\Z');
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
            && ($item['orderTax'] ?? null) === 0.0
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

it('qualifies the Royal Mail reference when another Store already sent the same order reference', function (): void {
    // Bug caught: order references are unique only within a Store, so with a shared Click and Drop account a lost answer
    // for one Store's ORDER-1 was looked up by reference and adopted another Store's parcel, label and address.
    app()->instance(ShopOrderReferenceGenerator::class, new readonly class implements ShopOrderReferenceGenerator
    {
        #[Override]
        public function generate(ShopOrder $order, int $attempt): string
        {
            return 'ORDER-1';
        }
    });
    $order = royalMailOrder();
    Schema::withoutForeignKeyConstraints(static fn (): bool => DB::table(TableName::resolve('shop_royal_mail_consignments'))->insert([
        'id' => 'other-store-consignment', 'store_id' => 'other-store', 'order_id' => 'other-order',
        'order_reference' => 'ORDER-1', 'state' => ShopRoyalMailConsignment::CLAIMED, 'created_at' => now(), 'updated_at' => now(),
    ]));
    royalMailCreates();

    $consignment = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect($consignment->order_reference)->toMatch('/\AORDER-1-[a-f0-9]{7}\z/');
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->data()['items'][0]['orderReference'] === $consignment->order_reference);
});

it('reserves a Royal Mail reference no other consignment uses, even one that looks like a qualified reference', function (): void {
    // Bug caught: the qualified reference was derived but never checked, so when a third Store's host had already sent
    // exactly that value, a lost answer was found by reference and this order adopted the third Store's parcel.
    app()->instance(ShopOrderReferenceGenerator::class, new readonly class implements ShopOrderReferenceGenerator
    {
        #[Override]
        public function generate(ShopOrder $order, int $attempt): string
        {
            return 'ORDER-1';
        }
    });
    $order = royalMailOrder();
    $firstQualified = 'ORDER-1-' . substr(hash('sha256', 'royal-store|' . $order->id . '|1'), 0, 7);
    foreach (['other-store' => 'ORDER-1', 'third-store' => $firstQualified] as $store => $reference) {
        Schema::withoutForeignKeyConstraints(static fn (): bool => DB::table(TableName::resolve('shop_royal_mail_consignments'))->insert([
            'id' => $store . '-consignment', 'store_id' => $store, 'order_id' => $store . '-order',
            'order_reference' => $reference, 'state' => ShopRoyalMailConsignment::CLAIMED, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    royalMailCreates();

    $consignment = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect($consignment->order_reference)->toMatch('/\AORDER-1-[a-f0-9]{7}\z/')->not->toBe($firstQualified);
});

it('tries the next Royal Mail reference when another Store reserves the chosen one mid-insert', function (): void {
    // Bug caught: two Stores checked the same free reference at once and both sent it, so either could later adopt the
    // other's Click and Drop order. The unique index refuses the second, which moves on to a qualified reference.
    $order = royalMailOrder();
    $raced = false;
    ShopRoyalMailConsignment::creating(static function (ShopRoyalMailConsignment $consignment) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            Schema::withoutForeignKeyConstraints(static fn (): bool => DB::table(TableName::resolve('shop_royal_mail_consignments'))->insert([
                'id' => 'raced-consignment', 'store_id' => 'other-store', 'order_id' => 'other-order',
                'order_reference' => $consignment->order_reference, 'state' => ShopRoyalMailConsignment::CLAIMED, 'created_at' => now(), 'updated_at' => now(),
            ]));
        }
    });
    royalMailCreates();

    $consignment = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect($raced)->toBeTrue()
        ->and($consignment->order_reference)->toBe(ShopOrderReference::query()->where('order_id', $order->id)->sole()->reference . '-' . substr(hash('sha256', 'royal-store|' . $order->id . '|1'), 0, 7));
});

it('refuses to add the reference index while consignments share a reference, and keeps both rows', function (): void {
    // Bug caught: the index migration failed with a bare database error on an install whose consignments already
    // shared a reference, leaving the operator no way to tell which rows needed reconciling.
    $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_11_30_000003_unique_shop_royal_mail_order_reference.php';
    $migration->down();

    $table = TableName::resolve('shop_royal_mail_consignments');
    Schema::withoutForeignKeyConstraints(static function () use ($table): void {
        foreach (['a', 'b'] as $store) {
            DB::table($table)->insert([
                'id' => 'shared-' . $store, 'store_id' => $store . '-store', 'order_id' => $store . '-order',
                'order_reference' => 'ORDER-1', 'state' => ShopRoyalMailConsignment::CLAIMED, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'share an order reference (ORDER-1)')
        ->and(DB::table($table)->where('order_reference', 'ORDER-1')->count())->toBe(2);

    DB::table($table)->where('id', 'shared-b')->delete();
    $migration->up();
    expect(Schema::hasIndex($table, TableName::namedIndex('shop_royal_mail_consignments', 'shop_royal_mail_consignments_reference_unique')))->toBeTrue();
});

it('refuses an adopted Royal Mail order that carries a different reference', function (): void {
    // Bug caught: a loose lookup match was adopted, so this order was dispatched with another parcel's tracking number.
    $order = royalMailOrder();
    ShopRoyalMailConsignment::query()->create([
        'id' => 'claimed-before', 'store_id' => 'royal-store', 'order_id' => $order->id,
        'order_reference' => IssueShopOrderReferenceAction::run('royal-store', $order->id), 'state' => ShopRoyalMailConsignment::CLAIMED,
    ]);
    Http::fake([ROYAL_MAIL_ROOT . '/orders/*' => Http::response([royalMailCreated(9002, reference: 'SOMEONE-ELSES')])]);

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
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

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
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

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'The postcode is not valid.');
    $claim = ShopRoyalMailConsignment::query()->sole();
    expect($claim->order_identifier)->toBeNull()->and($claim->state)->toBe(ShopRoyalMailConsignment::CLAIMED);
});

it('refuses an unpaid, collected or other-store order, or a disabled adapter, before Royal Mail is called', function (): void {
    Http::fake();
    $unpaid = royalMailOrder(paid: false);
    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $unpaid->id))
        ->toThrow(ShopDomainException::class, 'not eligible');
    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('another-store', $unpaid->id))
        ->toThrow(ShopDomainException::class, 'not enabled');
    config(['capell-shop-royal-mail.enabled' => false]);
    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $unpaid->id))
        ->toThrow(ShopDomainException::class, 'disabled');
    Http::assertNothingSent();
    expect(ShopRoyalMailConsignment::query()->count())->toBe(0);
});

it('refuses a collected order and keeps the token out of every printed or serialised form', function (): void {
    Http::fake();
    $collected = royalMailOrder(shipping: 'pickup');
    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $collected->id))
        ->toThrow(ShopDomainException::class, 'not eligible');

    $configuration = RoyalMailConfiguration::forStore('royal-store');
    expect(print_r($configuration, true))->not->toContain(ROYAL_MAIL_TOKEN)
        ->and(fn (): string => serialize($configuration))->toThrow(ShopDomainException::class);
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
    expect(fn (): mixed => SyncShopRoyalMailDispatchAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'without a tracking number')
        ->and(fn (): mixed => SyncShopRoyalMailDispatchAction::run('royal-store', $order->id))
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

it('sends Royal Mail amounts that add up: subtotal after discount, tax and shipping make the total', function (bool $shippingTaxable, int $promotionMinor, float $subtotal, float $tax, float $total): void {
    $order = royalMailOrder(taxBasisPoints: 2000, shippingTaxable: $shippingTaxable, promotionMinor: $promotionMinor);
    royalMailCreates();

    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect(round($subtotal + $tax + 4.99, 2))->toBe($total);
    Http::assertSent(static function (Request $request) use ($subtotal, $tax, $total): bool {
        /** @var list<array<string, mixed>> $items */
        $items = $request['items'] ?? [];
        $item = $items[0] ?? [];

        return ($item['subtotal'] ?? null) === $subtotal
            && ($item['orderTax'] ?? null) === $tax
            && ($item['shippingCostCharged'] ?? null) === 4.99
            && ($item['total'] ?? null) === $total;
    });
})->with([
    '20% VAT on goods only' => [false, 0, 12.5, 2.5, 19.99],
    '20% VAT after a £2.50 discount' => [false, 250, 10.0, 2.0, 16.99],
    '20% VAT on goods and taxable shipping' => [true, 0, 12.5, 3.5, 20.99],
]);

it('sends ex-tax amounts for a Store whose prices include tax, still adding up to what the buyer paid', function (bool $shippingTaxable, float $subtotal, float $shipping, float $tax, float $total): void {
    // Bug caught: a tax-inclusive order sends its gross goods as the subtotal, so Royal Mail counts the tax twice.
    $order = royalMailOrder(taxBasisPoints: 2000, shippingTaxable: $shippingTaxable, pricesIncludeTax: true);
    royalMailCreates();

    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect($order->total_minor)->toBe(1749)->and(round($subtotal + $shipping + $tax, 2))->toBe($total);
    Http::assertSent(static function (Request $request) use ($subtotal, $shipping, $tax, $total): bool {
        /** @var list<array<string, mixed>> $items */
        $items = $request['items'] ?? [];
        $item = $items[0] ?? [];

        return ($item['subtotal'] ?? null) === $subtotal
            && ($item['orderTax'] ?? null) === $tax
            && ($item['shippingCostCharged'] ?? null) === $shipping
            && ($item['total'] ?? null) === $total;
    });
})->with([
    // £12.50 goods hold £2.08 VAT; £4.99 taxable shipping holds £0.83.
    'goods only taxed' => [false, 10.42, 4.99, 2.08, 17.49],
    'goods and shipping taxed' => [true, 10.42, 4.16, 2.91, 17.49],
]);

it('sizes the Royal Mail parcel from the variant weights and splits an order at the parcel weight limit', function (string $format, ?int $limit, array $parcels): void {
    config(['capell-shop-royal-mail.package.format' => $format]);
    if ($limit !== null) {
        config(['capell-shop-royal-mail.package.max_weight_grams' => $limit]);
    }

    $order = royalMailOrder(variantWeight: 600, quantity: 5);
    royalMailCreates();

    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    Http::assertSent(static function (Request $request) use ($format, $parcels): bool {
        /** @var list<array<string, mixed>> $items */
        $items = $request['items'] ?? [];

        return ($items[0]['packages'] ?? null) === array_map(
            static fn (int $grams): array => ['weightInGrams' => $grams, 'packageFormatIdentifier' => $format],
            $parcels,
        );
    });
})->with([
    'one medium parcel under its 20 kg limit' => ['mediumParcel', null, [3000]],
    'split at the 2 kg small parcel limit' => ['smallParcel', null, [1800, 1200]],
    'split at a 2 kg store limit on a medium parcel' => ['mediumParcel', 2000, [1800, 1200]],
]);

it('refuses an item heavier than its package format allows even under the configured maximum', function (): void {
    config(['capell-shop-royal-mail.package.format' => 'smallParcel', 'capell-shop-royal-mail.package.max_weight_grams' => 30000]);
    $order = royalMailOrder(variantWeight: 2500);
    Http::fake();

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'heavier than one Royal Mail parcel');
    Http::assertNothingSent();
});

it('refuses to send an order holding an item heavier than one parcel may weigh', function (): void {
    config(['capell-shop-royal-mail.package.max_weight_grams' => 500, 'capell-shop-royal-mail.package.weight_grams' => 400]);
    $order = royalMailOrder(variantWeight: 600);
    Http::fake();

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'heavier than one Royal Mail parcel');
    Http::assertNothingSent();
});

it('offers a Royal Mail label only once the order is in Click and Drop, and stores the label PDF on the order', function (): void {
    $order = royalMailOrder();
    $offered = static fn (): array => array_map(
        static fn ($offer): string => $offer->action->key,
        ListShopOrderActionsAction::run('royal-store', $order->id, 'operator-1', ['shop.orders.actions']),
    );
    expect($offered())->not->toContain('royal-mail-label');

    royalMailCreates();
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    expect($offered())->toContain('royal-mail-label');

    $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001/label*' => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
    ]);
    $run = static fn (): mixed => PerformShopOrderActionAction::run(new PerformShopOrderActionData(
        'royal-store',
        $order->id,
        'capell-app.shop-royal-mail.label',
        'royal-mail-label',
        [],
        'label-key-1',
        'operator-1',
        ['shop.orders.actions'],
    ));

    $first = $run();
    $again = $run();

    expect($first->succeeded)->toBeTrue()->and($again->succeeded)->toBeTrue();
    $attachments = ListShopOrderAttachmentsAction::run('royal-store', $order->id);
    expect($attachments)->toHaveCount(1)
        ->and($attachments[0]->mimeType)->toBe('application/pdf')
        ->and($attachments[0]->fileName)->toBe('royal-mail-label-' . $order->id . '.pdf');
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === ROYAL_MAIL_ROOT . '/orders/9001/label?documentType=postageLabel&includeReturnsLabel=false'
        && $request->hasHeader('Authorization', 'Bearer ' . ROYAL_MAIL_TOKEN));
    Http::assertSentCount(1);
});

it('withdraws the Royal Mail label action when an order address is erased', function (): void {
    $order = royalMailOrder();
    royalMailCreates();
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    $offered = static fn (): array => array_map(
        static fn ($offer): string => $offer->action->key,
        ListShopOrderActionsAction::run('royal-store', $order->id, 'operator-1', ['shop.orders.actions']),
    );
    expect($offered())->toContain('royal-mail-label');

    ShopOrder::query()->whereKey($order->id)->update(['address' => null]);

    expect($offered())->not->toContain('royal-mail-label');
});

function royalMailLabelRun(string $orderId, string $key): ShopOrderActionResultData
{
    return PerformShopOrderActionAction::run(new PerformShopOrderActionData(
        'royal-store',
        $orderId,
        'capell-app.shop-royal-mail.label',
        'royal-mail-label',
        [],
        $key,
        'operator-1',
        ['shop.orders.actions'],
    ));
}

it('refuses a label fetch while another worker holds the database claim on the order, then stores the label once', function (): void {
    $order = royalMailOrder();
    royalMailCreates();
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001/label*' => Http::response("%PDF-1.4\n%%EOF\n", 200, ['Content-Type' => 'application/pdf']),
    ]);
    // Another worker's claim lives in the database, so it holds whatever cache driver this process uses.
    $consignments = static fn () => DB::table('shop_royal_mail_consignments')->where(['store_id' => 'royal-store', 'order_id' => $order->id]);
    $consignments()->update(['label_claimed_until' => now()->addMinute()]);

    $overlapping = royalMailLabelRun($order->id, 'label-key-3');

    expect($overlapping->succeeded)->toBeFalse()
        ->and(ListShopOrderAttachmentsAction::run('royal-store', $order->id))->toBeEmpty();
    Http::assertNothingSent();

    // A claim left by a worker that died expires, and the finished fetch releases its own claim.
    $consignments()->update(['label_claimed_until' => now()->subSecond()]);
    expect(royalMailLabelRun($order->id, 'label-key-3')->succeeded)->toBeTrue()
        ->and(ListShopOrderAttachmentsAction::run('royal-store', $order->id))->toHaveCount(1)
        ->and($consignments()->value('label_claimed_until'))->toBeNull();
    Http::assertSentCount(1);
});

it('stores the label for the longest request key Shop accepts', function (): void {
    $order = royalMailOrder();
    royalMailCreates();
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001/label*' => Http::response("%PDF-1.4\n%%EOF\n", 200, ['Content-Type' => 'application/pdf']),
    ]);
    $key = str_repeat('k', 160);

    expect(royalMailLabelRun($order->id, $key)->succeeded)->toBeTrue()
        ->and(royalMailLabelRun($order->id, $key)->succeeded)->toBeTrue()
        ->and(ListShopOrderAttachmentsAction::run('royal-store', $order->id))->toHaveCount(1);
    Http::assertSentCount(1);
});

it('refuses a Royal Mail label answer that is not a PDF and attaches nothing', function (): void {
    $order = royalMailOrder();
    royalMailCreates();
    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001/label*' => Http::response(['message' => 'Feature available for OBA accounts only'], 403),
    ]);

    $result = PerformShopOrderActionAction::run(new PerformShopOrderActionData(
        'royal-store',
        $order->id,
        'capell-app.shop-royal-mail.label',
        'royal-mail-label',
        [],
        'label-key-2',
        'operator-1',
        ['shop.orders.actions'],
    ));

    expect($result->succeeded)->toBeFalse()
        ->and($result->message)->toContain('Royal Mail did not return a label')
        ->and($result->message)->not->toContain(ROYAL_MAIL_TOKEN);
    expect(ListShopOrderAttachmentsAction::run('royal-store', $order->id))->toBe([]);
});

it('refuses a default parcel heavier than the parcel weight limit before anything is sent', function (): void {
    config(['capell-shop-royal-mail.package.max_weight_grams' => 500]);
    $order = royalMailOrder();
    Http::fake();

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'valid default parcel');
    Http::assertNothingSent();
});

/** @return list<string> */
function royalMailOfferedSteps(string $orderId, string $store = 'royal-store'): array
{
    $keys = array_map(
        static fn ($offer): string => $offer->action->key,
        array_values(array_filter(
            ListShopOrderActionsAction::run($store, $orderId, 'operator-1', ['shop.orders.actions']),
            static fn ($offer): bool => $offer->capabilityKey === 'capell-app.shop-royal-mail.label',
        )),
    );
    sort($keys);

    return $keys;
}

function royalMailStep(string $orderId, string $action, string $key): ShopOrderActionResultData
{
    return PerformShopOrderActionAction::run(new PerformShopOrderActionData(
        'royal-store',
        $orderId,
        'capell-app.shop-royal-mail.label',
        $action,
        [],
        $key,
        'operator-1',
        ['shop.orders.actions'],
    ));
}

it('runs the whole Royal Mail flow from the order actions: send, check dispatch, then label', function (): void {
    // Bug caught: operators could only send an order to Royal Mail or record its dispatch from the console.
    $order = royalMailOrder();
    expect(royalMailOfferedSteps($order->id))->toBe(['royal-mail-send']);

    royalMailCreates();
    $sent = royalMailStep($order->id, 'royal-mail-send', 'send-key-1');
    expect($sent->succeeded)->toBeTrue()
        ->and($sent->message)->toBe('The order is in Royal Mail Click & Drop. Print the label there, or save it here with Royal Mail label.')
        ->and(ShopRoyalMailConsignment::query()->sole()->order_identifier)->toBe(9001)
        ->and(royalMailOfferedSteps($order->id))->toBe(['royal-mail-label', 'royal-mail-sync']);

    $royalMail = new ArrayObject(['shipped' => false]);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001' => static fn (): mixed => Http::response([royalMailCreated() + ($royalMail['shipped'] ? ['shippedOn' => '2026-11-25T09:00:00Z'] : [])]),
    ]);
    $waiting = royalMailStep($order->id, 'royal-mail-sync', 'sync-key-1');
    expect($waiting->succeeded)->toBeTrue()
        ->and($waiting->message)->toBe('Royal Mail has not shipped this parcel yet, so nothing was recorded. Check again once it has left.')
        ->and(ShopOrderShipment::query()->count())->toBe(0);

    $royalMail['shipped'] = true;
    $dispatched = royalMailStep($order->id, 'royal-mail-sync', 'sync-key-2');
    expect($dispatched->succeeded)->toBeTrue()
        ->and($dispatched->message)->toBe('Royal Mail has shipped the parcel. The order is recorded as dispatched with its tracking number.')
        ->and(ShopOrderShipment::query()->sole()->tracking_reference)->toBe('TT123456789GB')
        ->and(royalMailOfferedSteps($order->id))->toBe(['royal-mail-label']);
    Http::assertSentCount(2);
});

it('labels every Royal Mail order step in the operator language, not as a translation key', function (): void {
    // Bug caught: the label button read capell-shop-royal-mail::package.label_action because it named a namespace the package never registers.
    $order = royalMailOrder();
    royalMailCreates();
    $labels = static fn (): array => array_map(
        static fn ($offer): string => $offer->action->label . ' | ' . $offer->action->description,
        ListShopOrderActionsAction::run('royal-store', $order->id, 'operator-1', ['shop.orders.actions']),
    );

    expect($labels())->toBe(['Send to Royal Mail | Creates the order in Royal Mail Click & Drop so its label can be printed. Running it again never creates a second order.']);

    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    expect(implode("\n", $labels()))->toContain('Royal Mail label | Fetches the postage label')
        ->toContain('Check Royal Mail dispatch | ')
        ->not->toContain('::');
});

it('offers no Royal Mail step for an order Royal Mail would refuse', function (bool $paid, string $shipping): void {
    // Bug caught: the send button appeared on orders Royal Mail would refuse.
    Http::fake();
    $order = royalMailOrder(paid: $paid, shipping: $shipping);

    expect(royalMailOfferedSteps($order->id))->toBe([]);
    Http::assertNothingSent();
})->with([
    'unpaid' => [false, 'fixed-shipment'],
    'collected' => [true, 'pickup'],
]);

it('offers no Royal Mail step in a Store that has not set Royal Mail up', function (): void {
    // Bug caught: the send button appeared in Stores that never set Royal Mail up, or after it was switched off.
    Http::fake();
    $order = royalMailOrder();

    config(['capell-shop-royal-mail.stores' => ['another-store' => true]]);
    expect(royalMailOfferedSteps($order->id))->toBe([]);
    config(['capell-shop-royal-mail.stores' => ['royal-store' => false]]);
    expect(royalMailOfferedSteps($order->id))->toBe([]);
    config(['capell-shop-royal-mail.stores' => ['royal-store' => true], 'capell-shop-royal-mail.enabled' => false]);
    expect(royalMailOfferedSteps($order->id))->toBe([]);
    Http::assertNothingSent();
});

it("uses a Store's own Click and Drop token, service and parcel over the shared settings", function (): void {
    // Bug caught: every Store had to share one Royal Mail account, one postage service and one parcel size.
    config(['capell-shop-royal-mail.stores' => ['royal-store' => [
        'api_token' => 'store-own-royal-mail-token',
        'service_code' => 'CRL48',
        'package' => ['format' => 'largeLetter', 'weight_grams' => 200],
    ]]]);
    $order = royalMailOrder();
    royalMailCreates();

    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    Http::assertSent(static function (Request $request): bool {
        /** @var list<array<string, mixed>> $items */
        $items = $request['items'] ?? [];
        $item = $items[0] ?? [];

        return $request->hasHeader('Authorization', 'Bearer store-own-royal-mail-token')
            && ($item['postageDetails'] ?? null) === ['serviceCode' => 'CRL48']
            && ($item['packages'] ?? null) === [['weightInGrams' => 200, 'packageFormatIdentifier' => 'largeLetter']];
    });
    expect(print_r(RoyalMailConfiguration::forStore('royal-store'), true))->not->toContain('store-own-royal-mail-token');
});

it('lets a Store leave the postage service to Click and Drop even when a shared service is set', function (): void {
    // Bug caught: a Store could not opt out of the shared service code, so its own Click and Drop rules never applied.
    config(['capell-shop-royal-mail.stores' => ['royal-store' => ['service_code' => null]]]);
    $order = royalMailOrder();
    royalMailCreates();

    CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    Http::assertSent(static function (Request $request): bool {
        /** @var list<array<string, mixed>> $items */
        $items = $request['items'] ?? [];

        return $request->hasHeader('Authorization', 'Bearer ' . ROYAL_MAIL_TOKEN)
            && ! array_key_exists('postageDetails', $items[0] ?? []);
    });
});

it('refuses a mistyped or invalid Store setting before Royal Mail is called', function (mixed $settings, string $reason): void {
    // Bug caught: a misspelt Store key was ignored, so the order went out on the shared account or service without warning.
    config(['capell-shop-royal-mail.stores' => ['royal-store' => $settings]]);
    $order = royalMailOrder();
    Http::fake();

    expect(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, $reason);
    Http::assertNothingSent();
    expect(ShopRoyalMailConsignment::query()->count())->toBe(0);
})->with([
    'misspelt key' => [['service_cod' => 'CRL48'], 'unknown setting'],
    'misspelt parcel key' => [['package' => ['weight' => 200]], 'unknown setting'],
    'bad token' => [['api_token' => 'short'], 'trusted API token'],
    'bad format' => [['package' => ['format' => 'crate']], 'valid default parcel'],
    'switched off' => [false, 'not enabled'],
]);

it('neither offers nor sends Royal Mail an order already dispatched another way', function (): void {
    // Bug caught: an order dispatched by hand still offered Send to Royal Mail, which booked a second, Royal Mail parcel.
    $order = royalMailOrder();
    DispatchShopOrderAction::run(new DispatchShopOrderData('royal-store', $order->id, 'courier', 'MANUAL-1', 'manual-dispatch'));
    Http::fake();

    expect(royalMailOfferedSteps($order->id))->toBe([])
        ->and(fn (): mixed => royalMailStep($order->id, 'royal-mail-send', 'send-after-manual'))
        ->toThrow(ShopDomainException::class, 'not available')
        ->and(fn (): mixed => CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id))
        ->toThrow(ShopDomainException::class, 'already recorded as dispatched');
    Http::assertNothingSent();
    expect(ShopRoyalMailConsignment::query()->count())->toBe(0);
});

it('returns the same Royal Mail order when send runs again after the parcel was dispatched', function (): void {
    // Bug caught: once Royal Mail's dispatch was recorded, repeating consign threw instead of returning the order Royal Mail already holds.
    $order = royalMailOrder();
    royalMailCreates();
    $first = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);
    Http::fake([
        ROYAL_MAIL_ROOT . '/orders/9001' => Http::response([royalMailCreated() + ['shippedOn' => '2026-11-25T09:00:00Z']]),
    ]);
    SyncShopRoyalMailDispatchAction::run('royal-store', $order->id);

    $again = CreateShopRoyalMailConsignmentAction::run('royal-store', $order->id);

    expect($again->id)->toBe($first->id)
        ->and($again->state)->toBe(ShopRoyalMailConsignment::DISPATCHED)
        ->and(ShopRoyalMailConsignment::query()->count())->toBe(1);
    Http::assertSentCount(1);
});
