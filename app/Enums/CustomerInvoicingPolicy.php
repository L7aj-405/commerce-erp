<?php

namespace App\Enums;

/**
 * OPT-FC-004 / CP-02: the payment an order must have received before its invoice is issued. Effective value:
 * CommercialPolicyResolver (customer override > organization default for the customer category > defaultFor()).
 */
enum CustomerInvoicingPolicy: string
{
    case AfterFullPayment = 'after_full_payment';
    case BeforePaymentAllowed = 'before_payment_allowed';
    /** CP-02: a minimum deposit (percentage of the order value) must have been received. */
    case AfterDeposit = 'after_deposit';

    public function label(): string
    {
        return match ($this) {
            self::AfterFullPayment => 'Facturation après paiement intégral',
            self::BeforePaymentAllowed => 'Facturation autorisée avant paiement',
            self::AfterDeposit => 'Facturation après encaissement d’un acompte minimum',
        };
    }

    /** Approved defaults: B2C / Particulier = after payment; B2B / Entreprise = before payment allowed. */
    public static function defaultFor(?CustomerType $type): self
    {
        return $type === CustomerType::Company ? self::BeforePaymentAllowed : self::AfterFullPayment;
    }
}
