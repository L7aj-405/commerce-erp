<?php

namespace App\Services\Finance;

use App\Enums\CustomerInvoicingPolicy;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\Decimal;

/**
 * OPT-FC-004 compatibility facade. Since CP-01 the effective payment requirement (customer override > organization
 * default for the customer category > type default) comes from CommercialPolicyResolver; this class only delegates.
 */
class CustomerInvoicingPolicyResolver
{
    public function __construct(private readonly CommercialPolicyResolver $policies) {}

    public function forCustomer(?Customer $customer, ?Organization $organization = null): CustomerInvoicingPolicy
    {
        $organization ??= $customer?->organization;
        if ($organization === null) {
            return CustomerInvoicingPolicy::defaultFor(null);
        }

        return $this->policies->invoicing($organization, $customer)['requirement'];
    }

    public function forOrder(SalesOrder $order): CustomerInvoicingPolicy
    {
        return $this->policies->invoicingForOrder($order)['requirement'];
    }

    /** True when an invoice may be issued although $remaining is still due on the order (full-payment rule only). */
    public function allowsIssuance(SalesOrder $order, string $remaining): bool
    {
        if (Decimal::compare($remaining, '0.0000') <= 0) {
            return true;
        }

        return $this->forOrder($order) === CustomerInvoicingPolicy::BeforePaymentAllowed;
    }
}
