<?php

declare(strict_types=1);

return [
    'command_done' => 'Done. Run the sync step later to record the dispatch once Royal Mail has shipped the parcel.',
    'command_error' => 'Nothing was changed. :reason',
    'label_action' => 'Royal Mail label',
    'label_action_description' => 'Fetches the postage label from Royal Mail Click & Drop and keeps it as a PDF on this order. Labels need a Royal Mail OBA account.',
    'label_in_progress' => 'Royal Mail is already fetching this label. Wait a moment, then open the order attachments.',
    'label_stored' => 'The Royal Mail label is saved on this order. Download it from the order attachments.',
];
