<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail;

use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\ShopRoyalMail\Console\ShopRoyalMailCommand;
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
            ->hasMigrations(['2026_11_24_000001_create_shop_royal_mail_consignments'])
            ->hasCommand(ShopRoyalMailCommand::class)
            ->hasTranslations();
    }
}
