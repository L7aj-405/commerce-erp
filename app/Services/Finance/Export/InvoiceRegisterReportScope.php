<?php

namespace App\Services\Finance\Export;

use App\Services\Finance\InvoiceRegisterFilters;
use Illuminate\Support\Carbon;

/** The words that describe a register selection in the header of an exported file. */
final class InvoiceRegisterReportScope
{
    /** @return list<array{string, string}> label => value, only for what is actually applied */
    public static function lines(InvoiceRegisterFilters $filters): array
    {
        $lines = [
            ['Mois de facturation', $filters->period->label()],
            ['Boutique', $filters->store?->name ?? 'Toutes les boutiques'],
        ];
        if ($filters->search !== null) {
            $lines[] = ['Recherche', $filters->search];
        }
        if ($filters->hasDateRange()) {
            $lines[] = [$filters->dateType === 'due' ? 'Date d’échéance' : 'Date de facturation', self::range($filters)];
        }
        if ($filters->status !== null) {
            $lines[] = ['Statut de règlement', InvoiceRegisterColumns::STATUS_LABELS[$filters->status]];
        }

        return $lines;
    }

    public static function date(?string $isoDate): string
    {
        return $isoDate === null ? '' : Carbon::parse($isoDate)->format('d/m/Y');
    }

    private static function range(InvoiceRegisterFilters $filters): string
    {
        return match (true) {
            $filters->dateFrom === null => 'jusqu’au '.self::date($filters->dateTo),
            $filters->dateTo === null => 'à partir du '.self::date($filters->dateFrom),
            default => self::date($filters->dateFrom).' — '.self::date($filters->dateTo),
        };
    }
}
