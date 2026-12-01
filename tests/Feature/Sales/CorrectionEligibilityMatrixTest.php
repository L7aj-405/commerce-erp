<?php

namespace Tests\Feature\Sales;

use App\Actions\Finance\Customers\ManageCustomerInstrumentAction;
use App\Actions\Finance\ManageFinanceExpectedCollectionAction;
use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Actions\Sales\StartSalesOrderCorrectionAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Payments\PaymentCorrectionEligibility;
use App\Services\Sales\CustomerAssignmentEligibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DocumentTestCase;

/**
 * The published eligibility matrix of the hotfix, evaluated against the real domain services.
 *
 * For each order state: what blocks customer identification, what blocks a payment (method, account
 * or reference) correction, and whether a commercial correction (the only route to a new official
 * invoice version) can be opened. Invoice-only correction is refused in every state by policy.
 */
class CorrectionEligibilityMatrixTest extends DocumentTestCase
{
    /** @return array<string, array{0: string, 1: list<string>, 2: list<string>, 3: bool}> */
    public static function states(): array
    {
        return [
            // state => identification blockers, payment correction blockers, commercial correction possible
            'undelivered, no invoice' => ['undelivered', [], [], true],
            'delivered, no invoice' => ['delivered', [], [], false],
            'undelivered, draft invoice' => ['undelivered_draft', [], [], false],
            'delivered, draft invoice' => ['delivered_draft', [], [], false],
            'undelivered, issued invoice' => ['undelivered_issued', ['official_invoice'], [], true],
            'delivered, issued invoice' => ['delivered_issued', ['official_invoice'], [], false],
            'closed financial period' => ['closed', ['closed_period'], ['closed_period'], true],
            'refunded payment' => ['refunded', [], ['refunded'], true],
            'received return' => ['returned', [], [], false],
            'customer-account record on the order' => ['account_record', ['customer_records'], [], true],
            'customer-account payment' => ['account_payment', ['customer_records'], ['customer_account'], true],
            'reconciled payment' => ['reconciled', [], ['reconciled'], true],
            'cleared cheque instrument' => ['instrument', ['already_identified', 'customer_records'], ['customer_account', 'instrument'], true],
        ];
    }

    /**
     * @param  list<string>  $identification
     * @param  list<string>  $payment
     */
    #[DataProvider('states')]
    public function test_the_matrix_matches_the_domain(string $state, array $identification, array $payment, bool $commercial): void
    {
        [$owner, $order, $collection] = $this->build($state);
        $order = $order->fresh();

        $blockers = array_keys(app(CustomerAssignmentEligibility::class)->blockers($order));
        // An already identified order is refused before any other rule is evaluated.
        $this->assertSame(array_slice($identification, 0, in_array('already_identified', $identification, true) ? 1 : null), $blockers);
        $this->assertEqualsCanonicalizing($payment, array_keys(app(PaymentCorrectionEligibility::class)->blockers($collection->fresh())));
        foreach (Invoice::query()->where('sales_order_id', $order->id)->get() as $invoice) {
            $this->assertFalse($owner->can('correct', $invoice));
        }
        $this->assertSame($commercial, $this->commercialCorrectionOpens($owner, $order));
    }

    private function commercialCorrectionOpens(User $owner, SalesOrder $order): bool
    {
        DB::beginTransaction();
        try {
            app(StartSalesOrderCorrectionAction::class)->execute($owner, $order->fresh(), 'Matrice');

            return true;
        } catch (ValidationException) {
            return false;
        } finally {
            DB::rollBack();
        }
    }

    /** @return array{User, SalesOrder, Payment} */
    private function build(string $state): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $this->activate($owner, $organization, $store);
        $organization->settings = array_replace($organization->settings ?? [], ['return_policy' => ['enabled' => true, 'window_minutes' => 10080,
            'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock']]);
        $organization->save();
        $customer = $state === 'instrument' ? $this->createCustomer($organization, 'Cheque drawer') : null;

        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Matrix', 'MTX-1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($owner, $organization, $warehouse, $variant);
        $order = $this->createDraftOrder($owner, $organization, $store, $customer);
        $this->addCatalogLine($owner, $order, $variant, $warehouse, ['quantity' => '1.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();
        $total = (string) $order->total_incl_tax;
        if (str_starts_with($state, 'delivered') || $state === 'returned') {
            $order = app(FulfillSalesOrderAction::class)->execute($owner, $order)->fresh();
        }
        if ($state === 'returned') {
            // Returns need the counter-sale location: mark the order as sold from this warehouse.
            DB::table('sales_orders')->where('id', $order->id)->update(['pos_warehouse_id' => $warehouse->id]);
        }

        if ($state === 'instrument') {
            return [$owner, $order, $this->clearedCheque($owner, $organization, $customer->id, $order, $total)];
        }
        $cash = $this->createFinancialAccount($organization, ['code' => 'CASH', 'type' => 'cash']);
        $expected = $state === 'reconciled' ? app(ManageFinanceExpectedCollectionAction::class)->create($owner, $organization, [
            'sales_order_id' => $order->id, 'expected_date' => now()->toDateString(), 'expected_amount' => $total,
        ]) : null;
        $payment = $this->recordPayment($owner, $order, $cash, $total);

        match (true) {
            str_ends_with($state, '_draft') => $this->createInvoice($owner, $order->fresh()),
            str_ends_with($state, '_issued') => $this->issueInvoice($owner, $this->createInvoice($owner, $order->fresh())),
            $state === 'closed' => DB::table('finance_month_reviews')->insert([
                'organization_id' => $organization->id, 'period' => now()->format('Y-m').'-01', 'status' => 'closed', 'created_at' => now(), 'updated_at' => now(),
            ]),
            $state === 'refunded' => app(RefundPaymentAction::class)->execute($owner, $payment, $order->fresh(), 'Remboursé'),
            $state === 'returned' => $this->receivedReturn($owner, $order),
            $state === 'account_record' => DB::table('customer_credit_exceptions')->insert([
                'organization_id' => $organization->id, 'customer_id' => $this->createCustomer($organization, 'Exception')->id, 'sales_order_id' => $order->id,
                'authorized_amount' => '1', 'reason' => 'Existing', 'created_at' => now(), 'updated_at' => now(),
            ]),
            $state === 'account_payment' => DB::table('payments')->where('id', $payment->id)
                ->update(['customer_id' => $this->createCustomer($organization, 'Account holder')->id]),
            $state === 'reconciled' => app(ManageFinanceExpectedCollectionAction::class)->match(
                $owner, $expected, (int) $payment->allocations()->sole()->id, $total,
            ),
            default => null,
        };

        return [$owner, $order, $payment];
    }

    private function receivedReturn(User $owner, SalesOrder $order): void
    {
        $return = app(CreateCustomerReturnAction::class)->execute($owner, $order->fresh(), [
            ['sales_order_line_id' => $order->lines()->sole()->id, 'quantity' => '1.0000'],
        ], 'Retour client', 'restock', (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($owner, $return);
    }

    private function clearedCheque(User $owner, Organization $organization, int $customerId, SalesOrder $order, string $amount): Payment
    {
        /** @var FinancialAccount $account */
        $account = $this->createFinancialAccount($organization, ['code' => 'CHQ', 'type' => 'cheque_clearing', 'name' => 'Cheques']);
        $instruments = app(ManageCustomerInstrumentAction::class);
        $id = $instruments->receive($owner, Customer::query()->findOrFail($customerId), [
            'type' => 'cheque', 'amount' => $amount, 'instrument_number' => 'CHQ-1', 'issuing_bank' => 'Banque', 'received_date' => now()->toDateString(),
            'financial_account_id' => $account->id, 'sales_order_id' => $order->id,
        ], (string) Str::uuid());
        $instruments->transition($owner, $id, 'submitted', now()->toDateString(), null);
        $instruments->transition($owner, $id, 'cleared', now()->toDateString(), null);

        return Payment::query()->where('organization_id', $organization->id)->sole();
    }
}
