# Extension and action examples

<!-- Maintained by scripts/generate-package-readmes.php -->

Use the action functions with records and Data objects supplied by your application.
They pass each argument to the package operation and return its result.

These adapters show container registration. Use the owning package registry when
a contract requires contributor discovery.

Contract adapters wrap an existing implementation. Call their registration function
from your service provider with that implementation; tagged contracts keep their declared tag.
Resolve the backend by its concrete class before registration so the replacement contract
does not resolve itself. Static contract metadata uses one backend class per adapter.

## Action `createConsignment`

<!-- example: action createConsignment -->

```php
<?php
declare(strict_types=1);

namespace App\CapellExamples\ShopRoyalMail;

function runCreateConsignment(string $storeId, string $orderId): \Capell\ShopRoyalMail\Models\ShopRoyalMailConsignment
{
    return \Capell\ShopRoyalMail\Actions\CreateShopRoyalMailConsignmentAction::run($storeId, $orderId);
}
```

## Action `syncDispatch`

<!-- example: action syncDispatch -->

```php
<?php
declare(strict_types=1);

namespace App\CapellExamples\ShopRoyalMail;

function runSyncDispatch(string $storeId, string $orderId): ?\Capell\Shop\Models\ShopOrderShipment
{
    return \Capell\ShopRoyalMail\Actions\SyncShopRoyalMailDispatchAction::run($storeId, $orderId);
}
```
