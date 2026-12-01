<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail;

use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Shop\Contracts\ShopCapabilityProvider;
use Capell\ShopRoyalMail\Console\ShopRoyalMailCommand;
use Capell\ShopRoyalMail\Manifest\ShopRoyalMailLabelContribution;
use Override;
use Spatie\LaravelPackageTools\Package;

final class ShopRoyalMailServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'shop-royal-mail';

    public static string $packageName = 'capell-app/shop-royal-mail';

    public static PackageTypeEnum $type = PackageTypeEnum::Plugin;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('capell-shop-royal-mail')
            ->hasMigrations(['2026_11_24_000001_create_shop_royal_mail_consignments', '2026_11_27_000002_add_shop_royal_mail_label_claim', '2026_11_30_000003_unique_shop_royal_mail_order_reference'])
            ->hasCommand(ShopRoyalMailCommand::class)
            ->hasTranslations();
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->app->tag([ShopRoyalMailLabelContribution::class], ShopCapabilityProvider::CAPABILITY_TAG);
    }
}
