<?php

declare(strict_types=1);

return [
    'command_done' => 'Erledigt. Führen Sie den Schritt "sync" später aus, um den Versand zu erfassen, sobald Royal Mail das Paket versendet hat.',
    'command_error' => 'Es wurde nichts geändert. :reason',
    'label_action' => 'Royal-Mail-Etikett',
    'label_action_description' => 'Ruft das Versandetikett bei Royal Mail Click & Drop ab und speichert es als PDF an dieser Bestellung. Etiketten erfordern ein Royal-Mail-OBA-Konto.',
    'label_in_progress' => 'Royal Mail ruft dieses Etikett bereits ab. Warten Sie einen Moment und öffnen Sie dann die Anhänge der Bestellung.',
    'send_action' => 'An Royal Mail senden',
    'send_action_description' => 'Legt die Bestellung bei Royal Mail Click & Drop an, damit ihr Etikett gedruckt werden kann. Ein erneuter Aufruf legt nie eine zweite Bestellung an.',
    'send_done' => 'Die Bestellung liegt bei Royal Mail Click & Drop. Drucken Sie das Etikett dort oder speichern Sie es hier mit "Royal-Mail-Etikett".',
    'sync_action' => 'Royal-Mail-Versand prüfen',
    'sync_action_description' => 'Fragt bei Royal Mail nach, ob das Paket versendet wurde. Sobald es versendet ist, wird die Bestellung mit ihrer Sendungsnummer als versendet erfasst.',
    'sync_dispatched' => 'Royal Mail hat das Paket versendet. Die Bestellung ist mit ihrer Sendungsnummer als versendet erfasst.',
    'sync_waiting' => 'Royal Mail hat dieses Paket noch nicht versendet, daher wurde nichts erfasst. Prüfen Sie erneut, sobald es unterwegs ist.',
    'label_stored' => 'Das Royal-Mail-Etikett ist an dieser Bestellung gespeichert. Laden Sie es bei den Anhängen der Bestellung herunter.',
];
