<?php

return [
    'reason_required' => 'Le motif de la correction est obligatoire.',
    'changed_since_preview' => 'Les quantités ont changé depuis l’aperçu. Relancez l’aperçu avant d’appliquer.',
    'already_resolved' => 'Déjà cohérent : rien n’a été modifié.',
    'not_repairable' => 'Aucune correction automatique sûre n’existe pour cette anomalie.',
    'applied' => 'Correction appliquée.',
    'failed' => 'La correction a échoué et cette ligne n’a pas été modifiée. Consultez le journal de l’application.',
    'sandbox_unavailable' => 'Le diagnostic d’intégrité porte uniquement sur le stock de Production. Quittez le mode test pour l’utiliser.',
    'schedule_saved' => 'Planification du diagnostic enregistrée.',
    'blockers' => [
        'invalid_quantity' => 'Une réservation active a une quantité nulle ou négative.',
        'under_reserved' => 'La quantité réservée est inférieure aux réservations actives : le stock peut être promis deux fois.',
        'exceeds_on_hand' => 'Les réservations actives dépassent le stock physique.',
        'open_orders_without_hold' => 'Des commandes attendent ce produit sans réservation, expédition ni livraison fournisseur qui le couvre : :orders.',
        'release_permission_required' => 'La libération d’une réservation exige aussi la permission inventory.release.',
    ],
    'notification_title' => 'Anomalies de stock détectées',
    'notification_message' => ':total anomalie(s) trouvée(s), dont :repairable corrigeable(s) en sécurité. Rien n’a été modifié.',
];
