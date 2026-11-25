# Set up Shop Royal Mail

Install Capell Shop and apply its migrations before installing the adapter. The adapter defaults to disabled and sends nothing to Royal Mail until you turn it on for a Store.

Configure it in `config/capell-shop-royal-mail.php`. Supply the token from the host secret store.

| Setting                | Value                                                                                                                       |
| ---------------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `enabled`              | Set `true` once the token is in place                                                                                       |
| `api_token`            | The Click & Drop API token for your Royal Mail account                                                                      |
| `stores`               | An array of eligible Store IDs mapped to `true`                                                                             |
| `service_code`         | Optional postage service code from your Click & Drop account. Leave it empty to let your account's rules choose             |
| `lock_wait_seconds`    | How long a second run waits for a run already creating the same order, from 0 upwards. Defaults to 45                       |
| `package.weight_grams` | The weight of every parcel, from 1 to 30,000. Shop does not hold product weights                                            |
| `package.format`       | Royal Mail's package format: `letter`, `largeLetter`, `smallParcel`, `mediumParcel`, `largeParcel`, `parcel` or `documents` |

The token is sent only to Royal Mail's Click & Drop API host, which is fixed in the package. It is never printed, logged or serialised.

## What the two steps do

Run them from the console, or call the Actions from a trusted host.

1. `php artisan shop-royal-mail consign STORE ORDER_ID` creates the Click & Drop order for a paid order whose shipping treatment is a fixed shipment and that has a saved delivery address. The order reference sent to Royal Mail is the order's support reference. Running it again returns the same Click & Drop order. If Royal Mail created the order but the answer was lost, the next run finds it by reference and does not create a second one. Print the label in Click & Drop.
2. `php artisan shop-royal-mail sync STORE ORDER_ID` asks Royal Mail whether the parcel has shipped. Once it has, Shop records the dispatch with carrier `royal-mail` and Royal Mail's tracking number. A parcel Royal Mail marks shipped without a tracking number is reported as an error, so the dispatch can be recorded by hand. Until the parcel ships it changes nothing. Schedule it for orders you have consigned. A fully refunded order cannot be dispatched, as Shop's [shipment guide](../../shop/docs/shipment.md) describes.

## What is sent to Royal Mail

The delivery name and address, the order reference, the order date, the goods subtotal after any discount, the shipping charge, the total, the currency and one parcel. The adapter supports GBP, EUR and USD. It does not send the buyer's email address or phone number, so Royal Mail does not send the buyer notifications. Shop does not hold product weights, so every order uses the one configured parcel. Add per-order weights in your host before relying on postage costs.

## What is not checked yet

Local tests fake Royal Mail's API from its published Swagger document. They do not attest to a real account: the API host, the token, your account's postage services and the handling of an unknown reference have not been run against Royal Mail. Run `consign` and `sync` once against a real test order before relying on them. Label download, cancellation and manifests are not part of this package.
