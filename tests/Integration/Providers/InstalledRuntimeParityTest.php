<?php

declare(strict_types=1);

use Capell\Tests\Support\InstalledRuntimeParity;

it('keeps the Royal Mail consignment command across installed runtime activation', function (): void {
    InstalledRuntimeParity::assertPackage('shop-royal-mail');
});
