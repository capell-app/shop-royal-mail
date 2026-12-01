<?php

declare(strict_types=1);

return [
    'enabled' => false,
    // The Click & Drop API token for your Royal Mail account. Supply it from the host secret store.
    'api_token' => null,
    // Store IDs allowed to create Royal Mail orders. Map a Store to true to use the settings in this file, or to an array
    // holding any of api_token, service_code and package to give that Store its own values. Unknown keys are refused.
    'stores' => [],
    // Optional default postage service code, as shown in your Click & Drop account. Leave null to let the account's rules choose.
    'service_code' => null,
    // How long a second run waits for a run that is already creating the same order, in seconds.
    'lock_wait_seconds' => 45,
    // The parcel sent to Royal Mail. Its weight is the sum of the order's variant shipping weights; a variant with no
    // weight counts as weight_grams, and an order with no weighed variant is one parcel of weight_grams. An order
    // heavier than max_weight_grams is split into several parcels (Royal Mail allows at most 30000 grams each).
    'package' => [
        'weight_grams' => 1000,
        'format' => 'parcel',
        'max_weight_grams' => 30000,
    ],
];
