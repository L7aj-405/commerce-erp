<?php

namespace App\Enums;

/**
 * CP-02: the delivery an order must have reached before its invoice may be drafted or issued. Independent from the
 * payment requirement (CustomerInvoicingPolicy). Default = the historical behaviour: a confirmed order can be invoiced.
 */
enum InvoiceTiming: string
{
    case OnConfirmation = 'on_confirmation';
    case AfterDelivery = 'after_delivery';
    case AfterCompleteDelivery = 'after_complete_delivery';

    public static function default(): self
    {
        return self::OnConfirmation;
    }

    public function label(): string
    {
        return match ($this) {
            self::OnConfirmation => 'Dès confirmation de la commande',
            self::AfterDelivery => 'Après une livraison effective',
            self::AfterCompleteDelivery => 'Après livraison complète',
        };
    }
}
