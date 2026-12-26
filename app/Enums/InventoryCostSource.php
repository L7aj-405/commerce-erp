<?php

namespace App\Enums;

/** PUR-06: where the cost of a valuation entry comes from. `Unvalued` is unknown cost, never zero (D-C4). */
enum InventoryCostSource: string
{
    case PoPrice = 'po_price';
    case InvoicePrice = 'invoice_price';
    case DeclaredOpening = 'declared_opening';
    case ZeroDeclared = 'zero_declared';
    case Average = 'average';
    case Transfer = 'transfer';
    case Unvalued = 'unvalued';

    public function label(): string
    {
        return match ($this) {
            self::PoPrice => 'Prix de la commande fournisseur',
            self::InvoicePrice => 'Prix de la facture fournisseur',
            self::DeclaredOpening => 'Valorisation d’ouverture déclarée',
            self::ZeroDeclared => 'Coût nul déclaré',
            self::Average => 'Coût moyen pondéré',
            self::Transfer => 'Transfert (coût conservé)',
            self::Unvalued => 'Non valorisé',
        };
    }
}
