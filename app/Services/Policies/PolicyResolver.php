<?php

namespace App\Services\Policies;

use App\Enums\CreditLimitEnforcementPolicy;
use App\Enums\InvoiceIssuancePolicy;
use App\Models\Organization;
use App\Support\Decimal;
use App\Support\InventoryQuantity;

/**
 * Single read point of the typed organization policies (Phase 1 Step 11, design D-F2: typed columns + resolver).
 *
 * Pure with respect to its input row: no query, no side effect. Resolution = the organization value when it is valid,
 * otherwise the platform default. An unknown / out-of-range stored value never leaks: it resolves to the default.
 *
 * The two payment-term day values fall back to the historical environment values (config) when the organization has
 * no override, which keeps every existing organization's due dates identical. This class is the ONLY place allowed
 * to read those two config keys (enforced by PolicyConfigArchitectureTest).
 *
 * invoice_issuance and credit_limit_enforcement are exposed for the future gates but are NOT consulted by any
 * business Action yet: they cannot change an outcome.
 */
final class PolicyResolver
{
    public const MIN_PAYMENT_TERM_DAYS = 0;

    public const MAX_PAYMENT_TERM_DAYS = 365;

    /** PUR-02 (P-14/P-32): default low-stock threshold, the value InventoryStockQuery used to hard-code. */
    public const DEFAULT_LOW_STOCK_THRESHOLD = '5.0000';

    public const MAX_LOW_STOCK_THRESHOLD = '999999999.9999';

    public const MAX_PURCHASE_APPROVAL_THRESHOLD = '999999999999999.9999';

    public function invoiceIssuance(Organization $organization): InvoiceIssuancePolicy
    {
        return InvoiceIssuancePolicy::tryFrom((string) $organization->getAttribute('invoice_issuance')) ?? InvoiceIssuancePolicy::default();
    }

    public function creditLimitEnforcement(Organization $organization): CreditLimitEnforcementPolicy
    {
        return CreditLimitEnforcementPolicy::tryFrom((string) $organization->getAttribute('credit_limit_enforcement')) ?? CreditLimitEnforcementPolicy::default();
    }

    /** Days between the sale date and a sales order's due date (stamped once at confirmation). */
    public function salesOrderPaymentTermDays(Organization $organization): int
    {
        return $this->days($organization->getAttribute('sales_order_payment_term_days'))
            ?? max(0, (int) config('payments.sales_order_payment_term_days', 7));
    }

    /** Days between the invoice date and an invoice's due date (stamped once at issuance). */
    public function invoicePaymentTermDays(Organization $organization): int
    {
        return $this->days($organization->getAttribute('invoice_payment_term_days'))
            ?? max(0, (int) config('documents.invoice.payment_term_days', 30));
    }

    /**
     * Available quantity (on hand - reserved, summed per variant) at or below which a product is "low stock".
     * NULL or an invalid stored value inherits the platform default; the result is a 4-decimal string.
     */
    /**
     * PUR-03 (D-A4, Q-03-1): purchase orders whose total TTC exceeds this amount need another user's approval. NULL (the
     * default for every organisation) means no approval step; an invalid stored value is treated as NULL. 4-decimal string.
     */
    public function purchaseApprovalThreshold(Organization $organization): ?string
    {
        $stored = $organization->getAttribute('purchase_approval_threshold');
        if ($stored === null || $stored === '' || ! is_numeric($stored)) {
            return null;
        }
        $value = Decimal::normalize((string) $stored);

        return Decimal::compare($value, '0') >= 0 ? $value : null;
    }

    /**
     * INV-01 D-C7c: a count variance whose absolute quantity reaches this threshold needs a second approval. NULL (default)
     * or an invalid / negative stored value means the rule is off. 4-decimal string.
     */
    public function inventoryCountQuantityThreshold(Organization $organization): ?string
    {
        return $this->nonNegativeOrNull($organization->getAttribute('inventory_count_quantity_threshold'));
    }

    /**
     * INV-01 D-C7c/d: a count variance whose absolute value reaches this amount — or whose value is unknown — needs a second
     * approval. NULL (default) means the rule is off. 4-decimal string in the base currency.
     */
    public function inventoryCountValueThreshold(Organization $organization): ?string
    {
        return $this->nonNegativeOrNull($organization->getAttribute('inventory_count_value_threshold'));
    }

    private function nonNegativeOrNull(mixed $stored): ?string
    {
        if ($stored === null || $stored === '' || ! is_numeric($stored)) {
            return null;
        }
        $value = Decimal::normalize((string) $stored);

        return Decimal::compare($value, '0') >= 0 ? $value : null;
    }

    /** PUR-03 (D-A7): organisation-level supplier-invoice activation; NULL follows the SUPPLIER_INVOICES_ENABLED env flag. */
    public function supplierInvoicesEnabled(Organization $organization): bool
    {
        $stored = $organization->getAttribute('supplier_invoices_enabled');

        return $stored === null ? (bool) config('supplier_invoices.enabled') : (bool) $stored;
    }

    public function inventoryLowStockThreshold(Organization $organization): string
    {
        $stored = $organization->getAttribute('inventory_low_stock_threshold');
        if ($stored === null || $stored === '' || ! is_numeric($stored)) {
            return self::DEFAULT_LOW_STOCK_THRESHOLD;
        }
        $value = InventoryQuantity::normalize((string) $stored);

        return InventoryQuantity::compare($value, '0') >= 0 && InventoryQuantity::compare($value, self::MAX_LOW_STOCK_THRESHOLD) <= 0
            ? $value
            : self::DEFAULT_LOW_STOCK_THRESHOLD;
    }

    /** A stored override is honored only when it is an integer inside the bounds; otherwise null (= inherit). */
    private function days(mixed $stored): ?int
    {
        if ($stored === null || $stored === '' || ! is_numeric($stored) || (string) (int) $stored !== (string) $stored) {
            return null;
        }
        $days = (int) $stored;

        return $days >= self::MIN_PAYMENT_TERM_DAYS && $days <= self::MAX_PAYMENT_TERM_DAYS ? $days : null;
    }
}
