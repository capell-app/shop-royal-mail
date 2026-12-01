<?php

declare(strict_types=1);

return [
    'command_done' => 'Done. Run the sync step later to record the dispatch once Royal Mail has shipped the parcel.',
    'command_error' => 'Nothing was changed. :reason',
    'label_action' => 'Royal Mail label',
    'label_action_description' => 'Fetches the postage label from Royal Mail Click & Drop and keeps it as a PDF on this order. Labels need a Royal Mail OBA account.',
    'label_in_progress' => 'Royal Mail is already fetching this label. Wait a moment, then open the order attachments.',
    'send_action' => 'Send to Royal Mail',
    'send_action_description' => 'Creates the order in Royal Mail Click & Drop so its label can be printed. Running it again never creates a second order.',
    'send_done' => 'The order is in Royal Mail Click & Drop. Print the label there, or save it here with Royal Mail label.',
    'sync_action' => 'Check Royal Mail dispatch',
    'sync_action_description' => 'Asks Royal Mail whether the parcel has shipped. Once it has, the order is recorded as dispatched with its tracking number.',
    'sync_dispatched' => 'Royal Mail has shipped the parcel. The order is recorded as dispatched with its tracking number.',
    'sync_waiting' => 'Royal Mail has not shipped this parcel yet, so nothing was recorded. Check again once it has left.',
    'label_stored' => 'The Royal Mail label is saved on this order. Download it from the order attachments.',
];
