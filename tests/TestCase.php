<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Tests;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Providers\CapellServiceProvider;
use Capell\Shop\Providers\ShopServiceProvider;
use Capell\ShopRoyalMail\ShopRoyalMailServiceProvider;
use Capell\Tests\Support\Concerns\IsolatesTestbenchPaths;
use Capell\Tests\Support\OwnedTestbenchSkeleton;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use Override;

abstract class TestCase extends Orchestra
{
    use IsolatesTestbenchPaths;

    private ?string $databasePath = null;

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->databasePath !== null) {
                (new Filesystem)->deleteDirectory($this->databasePath);
                $this->databasePath = null;
            }
        }
    }

    /** @return list<class-string> */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [CapellServiceProvider::class, ShopServiceProvider::class, ShopRoyalMailServiceProvider::class];
    }

    /** @param Application $app */
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        $this->databasePath = sys_get_temp_dir() . '/shop-royal-mail-fixture-' . bin2hex(random_bytes(8));
        mkdir($this->databasePath . '/migrations', 0700, true);
        $app->useDatabasePath($this->databasePath);
        $app->make(Repository::class)->set([
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'queue.default' => 'sync',
        ]);
        OwnedTestbenchSkeleton::recordComposerPackages([
            'capell-app/shop' => dirname(__DIR__, 2) . '/shop',
            'capell-app/shop-royal-mail' => dirname(__DIR__),
        ]);
        OwnedTestbenchSkeleton::verifyExtensionsAgainstOwnedVendor($app);

        $migrator = $app->make('migrator');
        $repository = $migrator->getRepository();
        if (! $repository->repositoryExists()) {
            $repository->createRepository();
        }

        $core = dirname(__DIR__, 3) . '/vendor/capell-app/core/database/migrations/';
        $migrator->run(array_map(
            static fn (string $file): string => $core . $file,
            [
                '2026_05_10_190832_24_create_capell_extensions_table.php',
                '2026_08_05_000001_add_auto_update_policy_to_capell_extensions.php',
                '2026_08_14_000001_add_provider_recovery_to_capell_extensions.php',
                '2026_11_12_000001_create_capell_inbound_webhook_events_table.php',
                '2026_11_15_000010_create_capell_idempotency_keys_table.php',
                '2026_11_15_000020_add_claim_tokens_to_capell_idempotency_keys_table.php',
            ],
        ));
        CapellCore::forcePackageInstalled(ShopServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(ShopRoyalMailServiceProvider::$packageName);
    }
}
