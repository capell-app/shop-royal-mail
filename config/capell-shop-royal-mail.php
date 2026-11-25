<?php

declare(strict_types=1);

return [
    'enabled' => false,
    // The Click & Drop API token for your Royal Mail account. Supply it from the host secret store.
    'api_token' => null,
    // Store IDs allowed to create Royal Mail orders, each mapped to true.
    'stores' => [],
    // Optional default postage service code, as shown in your Click & Drop account. Leave null to let the account's rules choose.
    'service_code' => null,
    // How long a second run waits for a run that is already creating the same order, in seconds.
    'lock_wait_seconds' => 45,
    // Shop does not hold parcel weights. Every order is sent as one parcel with these figures.
    'package' => [
        'weight_grams' => 1000,
        'format' => 'parcel',
    ],
];
