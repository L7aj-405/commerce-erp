<?php

namespace App\Enums;

enum FinancePaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
    case Traite = 'traite';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Espèces', self::Card => 'TPE', self::BankTransfer => 'Virement',
            self::Cheque => 'Chèque', self::Traite => 'Traite',
        };
    }

    /**
     * PUR-02 P-24: the account-level method this payment uses (accounts list accepted PaymentMethod values). A traite /
     * LCN settles by bank transfer, as on the customer side (ManageCustomerInstrumentAction::settlementMethod()).
     */
    public function accountMethod(): PaymentMethod
    {
        return match ($this) {
            self::Cash => PaymentMethod::Cash, self::Card => PaymentMethod::Card,
            self::BankTransfer, self::Traite => PaymentMethod::BankTransfer, self::Cheque => PaymentMethod::Cheque,
        };
    }

    /** D-B4: cheques and traites are paid only through the instrument lifecycle (issue → present → clear). */
    public function requiresInstrument(): bool
    {
        return $this === self::Cheque || $this === self::Traite;
    }

    /** @return list<string> the methods a direct outgoing payment may use */
    public static function directValues(): array
    {
        return array_values(array_map(fn (self $m) => $m->value, array_filter(self::cases(), fn (self $m) => ! $m->requiresInstrument())));
    }
}
