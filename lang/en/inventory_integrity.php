<?php

return [
    'reason_required' => 'A correction reason is required.',
    'changed_since_preview' => 'The stock figures changed since the preview. Preview again before applying.',
    'already_resolved' => 'Already consistent: nothing was changed.',
    'not_repairable' => 'No safe automatic correction exists for this anomaly.',
    'applied' => 'Correction applied.',
    'failed' => 'The correction failed and this record was not changed. See the application log.',
    'sandbox_unavailable' => 'Inventory integrity diagnostics cover Production stock only. Leave Test Mode to use them.',
    'schedule_saved' => 'Diagnostic schedule saved.',
    'blockers' => [
        'invalid_quantity' => 'An active reservation has a zero or negative quantity.',
        'under_reserved' => 'Reserved is lower than the active reservations: stock may be promised twice.',
        'exceeds_on_hand' => 'The active reservations exceed the stock on hand.',
        'open_orders_without_hold' => 'Order(s) expect this product without a reservation, shipment or pending supplier delivery covering it: :orders.',
        'release_permission_required' => 'Releasing a reservation also requires the inventory.release permission.',
    ],
    'notification_title' => 'Inventory anomalies detected',
    'notification_message' => ':total anomaly(ies) found, :repairable with a safe correction. Nothing was changed.',
];
