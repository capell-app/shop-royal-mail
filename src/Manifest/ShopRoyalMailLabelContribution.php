<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Manifest;

use Capell\Core\Support\Extensions\ExtensionPosition;
use Capell\Shop\Contracts\ShopCapabilityManifestContribution;
use Capell\Shop\Contracts\ShopCapabilityProvider;
use Capell\Shop\Data\ShopCapabilityRegistrationData;
use Capell\Shop\Data\ShopCapabilityScopeData;
use Capell\Shop\Enums\ShopCapabilityType;
use Capell\Shop\Enums\ShopOperation;
use Capell\Shop\Support\ShopCapabilityRegistry;
use Capell\ShopRoyalMail\Capabilities\RoyalMailOrderActions;
use Capell\ShopRoyalMail\ShopRoyalMailServiceProvider;
use Override;

final class ShopRoyalMailLabelContribution implements ShopCapabilityManifestContribution, ShopCapabilityProvider
{
    #[Override]
    public static function capabilityKey(): string
    {
        return 'capell-app.shop-royal-mail.label';
    }

    #[Override]
    public static function capabilityType(): ShopCapabilityType
    {
        return ShopCapabilityType::OrderAction;
    }

    #[Override]
    public static function capabilityContractVersion(): string
    {
        return '^1.0';
    }

    #[Override]
    public static function capabilityImplementation(): string
    {
        return RoyalMailOrderActions::class;
    }

    #[Override]
    public static function capabilityScope(): ShopCapabilityScopeData
    {
        return new ShopCapabilityScopeData(operations: [ShopOperation::Ordering]);
    }

    #[Override]
    public static function capabilityPosition(): ExtensionPosition
    {
        return ExtensionPosition::priority(0);
    }

    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    #[Override]
    public function registerCapabilities(ShopCapabilityRegistry $registry): void
    {
        $registry->register(new ShopCapabilityRegistrationData(
            key: self::capabilityKey(),
            package: ShopRoyalMailServiceProvider::$packageName,
            type: self::capabilityType(),
            contractVersion: self::capabilityContractVersion(),
            implementation: self::capabilityImplementation(),
            scope: self::capabilityScope(),
            position: self::capabilityPosition(),
            sourceClass: self::class,
        ));
    }
}
