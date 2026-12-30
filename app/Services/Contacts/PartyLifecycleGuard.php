<?php

namespace App\Services\Contacts;

use App\Actions\Finance\Customers\ManageCustomerAdvanceAction;
use App\Enums\SupplierCreditNoteStatus;
use App\Models\Customer;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Supplier;
use App\Services\Finance\FinanceObligationCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Protected lifecycle rules. Archiving a party or deactivating a commercial role is a SOFT status change: profiles,
 * documents and financial rows are never deleted or edited. It is refused while money is still open:
 *
 *  customer: confirmed orders not fully paid, a non-zero posted opening balance, or an unreleased customer advance;
 *  supplier: a non-cancelled payment obligation not fully settled by posted payments and active supplier credit, or an
 *  approved supplier credit note with an amount still to allocate (PUR-07).
 *
 * Reads are organization-wide (a lifecycle decision must not depend on the actor's store visibility).
 */
class PartyLifecycleGuard
{
    /** @return list<string> stable blocker codes; empty = the party may be archived / its commercial role deactivated */
    public function blockers(Party $party, ?string $only = null): array
    {
        $blockers = [];
        $customer = Customer::query()->where('organization_id', $party->organization_id)->where('party_id', $party->getKey())->first();
        if ($customer && ($only === null || $only === 'client')) {
            $blockers = [...$blockers, ...$this->customerBlockers($customer)];
        }
        $supplier = Supplier::query()->where('organization_id', $party->organization_id)->where('party_id', $party->getKey())->first();
        if ($supplier && ($only === null || $only === 'supplier')) {
            $blockers = [...$blockers, ...$this->supplierBlockers($supplier)];
        }

        return $blockers;
    }

    /** @return list<string> */
    private function customerBlockers(Customer $customer): array
    {
        $org = $customer->organization_id;
        $out = [];
        if (DB::table('sales_orders')->where('organization_id', $org)->where('customer_id', $customer->getKey())->whereNull('sandbox_id')
            ->where('status', 'confirmed')->where('payment_status', '!=', 'paid')->exists()) {
            $out[] = 'customer_unpaid_orders';
        }
        $opening = (string) DB::table('customer_opening_balances')->where('organization_id', $org)->where('customer_id', $customer->getKey())->where('status', 'posted')->sum('amount');
        if (bccomp($opening, '0', 4) !== 0) {
            $out[] = 'customer_opening_balance';
        }
        $advances = Payment::query()->where('organization_id', $org)->where('customer_id', $customer->getKey())->where('status', 'posted')->get();
        foreach ($advances as $payment) {
            if (bccomp(app(ManageCustomerAdvanceAction::class)->available($payment), '0', 4) > 0) {
                $out[] = 'customer_open_advance';
                break;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function supplierBlockers(Supplier $supplier): array
    {
        $open = DB::table('finance_obligations as o')
            ->where('o.organization_id', $supplier->organization_id)->where('o.supplier_id', $supplier->getKey())->whereNull('o.cancelled_at')
            ->whereRaw("o.planned_amount > COALESCE((SELECT SUM(a.amount) FROM finance_outgoing_payment_allocations a INNER JOIN finance_outgoing_payments p ON p.id = a.outgoing_payment_id AND p.organization_id = a.organization_id WHERE a.organization_id = o.organization_id AND a.obligation_id = o.id AND p.status = 'posted'), 0) + ".FinanceObligationCalculator::creditedSql('o'))
            ->exists();
        $blockers = $open ? ['supplier_open_obligations'] : [];

        // PUR-07: an approved supplier credit not fully applied is money the supplier still owes.
        $openCredit = DB::table('supplier_credit_notes as n')
            ->where('n.organization_id', $supplier->organization_id)->where('n.supplier_id', $supplier->getKey())->where('n.status', SupplierCreditNoteStatus::Approved->value)
            ->whereRaw('n.total_ttc > COALESCE((SELECT SUM(a.amount) FROM supplier_credit_allocations a WHERE a.organization_id = n.organization_id AND a.supplier_credit_note_id = n.id AND a.reversed_at IS NULL), 0)')
            ->exists();
        if ($openCredit) {
            $blockers[] = 'supplier_open_credit';
        }

        return $blockers;
    }
}
