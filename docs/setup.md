# Set up Shop Royal Mail

Install Capell Shop and apply its migrations before installing the adapter. The adapter defaults to disabled and sends nothing to Royal Mail until you turn it on for a Store.

Configure it in `config/capell-shop-royal-mail.php`. Supply the token from the host secret store.

| Setting                    | Value                                                                                                                                      |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| `enabled`                  | Set `true` once the token is in place                                                                                                      |
| `api_token`                | The Click & Drop API token for your Royal Mail account                                                                                     |
| `stores`                   | Each eligible Store ID mapped to `true`, or to that Store's own settings (see below)                                                       |
| `service_code`             | Optional postage service code from your Click & Drop account. Leave it empty to let your account's rules choose                            |
| `lock_wait_seconds`        | How long a second run waits for a run already creating the same order, from 0 upwards. Defaults to 45                                      |
| `package.weight_grams`     | The weight of a unit whose variant has no shipping weight, from 1 to 30,000. An order with no weighed variant is one parcel of this weight |
| `package.max_weight_grams` | The most one parcel may weigh, from 1 to 30,000 (Royal Mail's limit). Heavier orders are split into several parcels. Defaults to 30,000    |
| `package.format`           | Royal Mail's package format: `letter`, `largeLetter`, `smallParcel`, `mediumParcel`, `largeParcel`, `parcel` or `documents`                |

## Different settings per Store

A Store mapped to `true` uses the settings above. To give a Store its own Royal Mail account, postage service or parcel, map it to an array instead. Any of `api_token`, `service_code` and `package` (with `weight_grams`, `format` and `max_weight_grams`) replaces the shared value for that Store only; anything it leaves out falls back to the shared value. Set `service_code` to `null` to let that Store's Click & Drop rules choose even when a shared service code is set.

```php
'stores' => [
    'main-store' => true,
    'trade-store' => [
        'api_token' => env('TRADE_STORE_ROYAL_MAIL_TOKEN'),
        'service_code' => 'CRL48',
        'package' => ['format' => 'largeLetter', 'weight_grams' => 200],
    ],
],
```

A misspelt key, such as `service_cod`, stops the order before anything is sent rather than being ignored, so an order never goes out on the wrong account or service.

The token is sent only to Royal Mail's Click & Drop API host, which is fixed in the package. It is never printed, logged or serialised.

## What the two steps do

Run them from the order screen, from the console, or call the Actions from a trusted host. On the order screen, an operator who may run order actions sees **Send to Royal Mail** on a paid, shipped order in a Store that has Royal Mail set up, then **Check Royal Mail dispatch** until the parcel has shipped. Each does the same as the console step below.

1. `php artisan shop-royal-mail consign STORE ORDER_ID` creates the Click & Drop order for a paid order whose shipping treatment is a fixed shipment and that has a saved delivery address. The order reference sent to Royal Mail is the order's support reference. Running it again returns the same Click & Drop order. If Royal Mail created the order but the answer was lost, the next run finds it by reference and does not create a second one.
2. `php artisan shop-royal-mail sync STORE ORDER_ID` asks Royal Mail whether the parcel has shipped. Once it has, Shop records the dispatch with carrier `royal-mail` and Royal Mail's tracking number. A parcel Royal Mail marks shipped without a tracking number is reported as an error, so the dispatch can be recorded by hand. Until the parcel ships it changes nothing. Schedule it for orders you have consigned. A fully refunded order cannot be dispatched, as Shop's [shipment guide](../../shop/docs/shipment.md) describes.

## Print the label

Once Royal Mail holds the order, the order screen offers a **Royal Mail label** action. It fetches the postage label PDF from Click & Drop and saves it as a private attachment on the order, where you download it. Running it again with the same request keeps the one saved file. Royal Mail offers labels through the API to OBA accounts only; on any other account the action reports that no label came back and saves nothing, so print the label in Click & Drop instead.

## What is sent to Royal Mail

The delivery name and address, the order reference, the order date, the goods subtotal after any discount, the shipping charge, the order tax, the total, the currency and the parcels. The adapter supports GBP, EUR and USD. It does not send the buyer's email address or phone number, so Royal Mail does not send the buyer notifications.

Each unit weighs its variant's shipping weight, set in Shop, or `package.weight_grams` when the variant has none. Units are packed heaviest first into parcels of at most `package.max_weight_grams`, or the format's own limit when that is lower: 100 g for `letter`, 750 g for `largeLetter`, 2,000 g for `smallParcel` and 20,000 g for `mediumParcel`. An order holding a unit heavier than that is refused before anything is sent. Every parcel uses `package.format`.

## What is not checked yet

Local tests fake Royal Mail's API from its published Swagger document. They do not attest to a real account: the API host, the token, your account's postage services and the handling of an unknown reference have not been run against Royal Mail. Run `consign` and `sync` once against a real test order before relying on them. Label download has not been run against an OBA account. Cancellation and manifests are not part of this package.
