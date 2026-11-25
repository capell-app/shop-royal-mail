<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Support\TableName;
use Capell\Shop\Actions\CheckShopAdapterHealthAction;
use Capell\Shop\Data\ShopAdapterHealthRequirementsData;
use Illuminate\Support\Collection;
use Override;

final class ShopRoyalMailHealthCheck implements ChecksExtensionHealth
{
    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /** @return Collection<int, DoctorCheckResultData> */
    public static function runDiagnostics(): Collection
    {
        return collect([CheckShopAdapterHealthAction::run(new ShopAdapterHealthRequirementsData(
            checkId: 'shop-royal-mail.package-health',
            adapterName: 'Shop Royal Mail',
            routeNames: [],
            tables: [TableName::resolve('shop_royal_mail_consignments')],
            capabilityKeys: [],
        ))]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }
}
