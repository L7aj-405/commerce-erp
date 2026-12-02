<?php

namespace App\Services\Sales;

use App\Models\Invoice;
use App\Models\SalesOrder;

/**
 * An invoice of an anonymous order must not name a customer that exists only as free text: the
 * customer has to be identified (which links the order, the invoice and the customer record).
 *
 * Applies only where identification is the available path: a Production invoice without a customer,
 * of an order without a customer, with no official invoice yet. Corrections of already issued
 * documents and Test invoices are left as they are.
 */
class AnonymousInvoiceIdentityRule
{
    public const MESSAGE = 'La commande est en « Client comptoir » : saisir une identité sur la facture ne l’associe à aucun client. '
        .'Utilisez « Identifier le client », ou laissez ces champs vides pour une facture au comptoir.';

    /** Invoice field => order snapshot field it may repeat (null: the order holds no such value). */
    private const FIELDS = [
        'customer_name' => 'customer_name',
        'customer_company' => 'customer_company',
        'customer_email' => 'customer_email',
        'customer_phone' => 'customer_phone',
        'customer_tax_identifier' => null,
        'billing_address' => null,
    ];

    public function __construct(private readonly CustomerAssignmentEligibility $eligibility) {}

    public function applies(Invoice $invoice, SalesOrder $order): bool
    {
        return $invoice->sandbox_id === null
            && $invoice->customer_id === null
            && $invoice->corrected_invoice_id === null
            && $order->customer_id === null
            && ! $this->eligibility->hasOfficialInvoice($order);
    }

    /**
     * The identity fields among `$values` that say something the order does not.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function offendingFields(array $values, SalesOrder $order): array
    {
        $offending = [];
        foreach (self::FIELDS as $field => $source) {
            $value = trim((string) ($values[$field] ?? ''));
            if ($value !== '' && $value !== trim((string) ($source ? $order->{$source} : ''))) {
                $offending[] = $field;
            }
        }

        return $offending;
    }
}
