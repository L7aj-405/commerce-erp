<?php

namespace App\Services\Finance\Export;

use App\Services\Finance\UnbilledOrderFilters;

/** The words that describe a selection of unbilled sales in the header of an exported file. */
final class UnbilledOrderReportScope
{
    private const DATE_LABELS = ['sale' => 'Date de vente', 'delivery' => 'Date de livraison complète', 'settlement' => 'Date de règlement intégral'];

    private const AGE_LABELS = ['0_7' => '0 à 7 jours', '8_15' => '8 à 15 jours', '16_30' => '16 à 30 jours', '31_plus' => 'Plus de 30 jours'];

    public static function period(UnbilledOrderFilters $filters): string
    {
        return $filters->period?->label() ?? 'Toutes les périodes';
    }

    /** @return list<array{string, string}> label => value, only for what is actually applied */
    public static function lines(UnbilledOrderFilters $filters): array
    {
        $lines = [
            ['Période de vente', self::period($filters)],
            ['Magasin', $filters->store?->name ?? 'Tous les magasins'],
            ['Catégorie', UnbilledOrderColumns::CATEGORY_LABELS[$filters->category]],
        ];
        if ($filters->search !== null) {
            $lines[] = ['Recherche', $filters->search];
        }
        if ($filters->payment !== null) {
            $lines[] = ['Statut de règlement', UnbilledOrderColumns::PAYMENT_LABELS[$filters->payment]];
        }
        if ($filters->delivery !== null) {
            $lines[] = ['Statut de livraison', UnbilledOrderColumns::DELIVERY_LABELS[$filters->delivery]];
        }
        if ($filters->hasDateRange()) {
            $from = InvoiceRegisterReportScope::date($filters->dateFrom);
            $to = InvoiceRegisterReportScope::date($filters->dateTo);
            $lines[] = [self::DATE_LABELS[$filters->dateType], match (true) {
                $filters->dateFrom === null => 'jusqu’au '.$to,
                $filters->dateTo === null => 'à partir du '.$from,
                default => $from.' — '.$to,
            }];
        }
        if ($filters->age !== null) {
            $lines[] = ['Ancienneté depuis finalisation', self::AGE_LABELS[$filters->age]];
        }

        return $lines;
    }

    public static function filename(UnbilledOrderFilters $filters, string $extension): string
    {
        return 'Commandes_non_facturees_'.($filters->period?->month ?? 'toutes_periodes').'.'.$extension;
    }
}
