<?php

return [
    'financials_need_reception' => 'Le retour doit être réceptionné avant son traitement financier.',
    'refund_awaits_credit' => 'L’avoir de ce retour doit être émis avant le remboursement (traitement financier en attente).',
    'refund_exceeds_owed' => 'Le remboursement dépasse le montant réellement dû au client sur cette commande.',
    'refund_precision' => 'Le montant remboursé doit être exprimé dans la plus petite unité de la devise (:decimals décimales au plus).',
    'destination_required' => 'Choisissez l’entrepôt de réception pour :product.',
    'destination_not_allowed' => 'L’entrepôt choisi pour :product n’est pas autorisé (inactif, d’une autre organisation ou d’un autre magasin).',
    'destination_inactive' => 'L’entrepôt de réception de :product n’est plus actif. Annulez ce retour et recréez-le avec un autre entrepôt.',
    'select_lines' => 'Sélectionnez au moins un article à retourner, avec une quantité supérieure à zéro.',
    'line_fully_claimed' => 'L’article :product a déjà été entièrement retourné (ou figure sur un retour en cours). Aucun nouveau retour n’est possible.',
    'bonus_must_follow' => 'Retourner :product en conservant l’article offert :bonus n’est pas possible : l’offre ne s’applique plus. Retournez aussi :quantity unité(s) de :bonus.',
    'nothing_returnable_for_exchange' => 'Toutes les unités livrées ont déjà été retournées ou attendent leur réception.',
    'exchange_amounts_changed' => 'Les montants ont changé depuis la simulation. Vérifiez les chiffres mis à jour puis confirmez à nouveau.',
];
