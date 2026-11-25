<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail;

use Capell\Core\Support\Migration\MigrationRootRegistry;
use Illuminate\Support\ServiceProvider;
use Override;

final class ShopRoyalMailMigrationMetadataServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->callAfterResolving(MigrationRootRegistry::class, static function (MigrationRootRegistry $registry): void {
            $registry->register('capell-app/shop-royal-mail', __DIR__ . '/../database/migrations', [
                '2026_11_24_000001_create_shop_royal_mail_consignments' => 'shop_royal_mail_consignments',
            ]);
        });
    }
}
