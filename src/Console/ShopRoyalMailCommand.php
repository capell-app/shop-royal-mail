<?php

declare(strict_types=1);

namespace Capell\ShopRoyalMail\Console;

use Capell\Shop\Exceptions\ShopDomainException;
use Capell\ShopRoyalMail\Actions\CreateShopRoyalMailConsignmentAction;
use Capell\ShopRoyalMail\Actions\SyncShopRoyalMailDispatchAction;
use Illuminate\Console\Command;

final class ShopRoyalMailCommand extends Command
{
    protected $signature = 'shop-royal-mail {step : consign or sync} {store : Store ID} {order : Shop order ID}';

    protected $description = 'Create a Royal Mail Click & Drop order for a paid Shop order, or record its dispatch once Royal Mail has shipped it';

    public function handle(): int
    {
        $store = $this->argument('store');
        $order = $this->argument('order');
        if (! is_string($store) || ! is_string($order)) {
            return self::FAILURE;
        }

        try {
            match ($this->argument('step')) {
                'consign' => CreateShopRoyalMailConsignmentAction::run($store, $order),
                'sync' => SyncShopRoyalMailDispatchAction::run($store, $order),
                default => throw new ShopDomainException('Unknown step.'),
            };
        } catch (ShopDomainException $shopDomainException) {
            $this->error(__('shop-royal-mail::package.command_error', ['reason' => $shopDomainException->getMessage()]));

            return self::FAILURE;
        }

        $this->line(__('shop-royal-mail::package.command_done'));

        return self::SUCCESS;
    }
}
