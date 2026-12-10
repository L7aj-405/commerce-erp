<?php

namespace Tests\Feature\Sales\Remediation;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\CustomerFinancialSummary;
use App\Services\Finance\CustomerCreditGuard;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceReceivablesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-R / O3: money to give back after a return is visible before any invoice exists, and counted once. */
class RefundObligationTest extends SalesLifecycleUatTestCase
{
    private ProductVariant $plain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plain = $this->createProduct($this->org, 'Article sans taxe', 'QA-PLAIN', ['default_sale_price' => '1000.0000'])->variants->first();
        $this->activate($this->owner, $this->org, $this->store);
        $this->openStock($this->owner, $this->org, $this->warehouse, $this->plain, '60.0000');
    }

    /** A delivered ordinary order of 10 000 MAD (10 x 1 000). */
    private function order(string $paid = '0', ?Customer $customer = null): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer ?? $this->company, ['sale_date' => '2026-11-30']);
        $this->addCatalogLine($this->owner, $order, $this->plain, $this->warehouse, ['quantity' => '10']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        if ($paid !== '0') {
            $this->pay($order, $paid);
        }
        $this->fulfillAll($order);

        return $order->fresh();
    }

    private function createReturn(SalesOrder $order, string $quantity): CustomerReturn
    {
        $this->web()->post(route('sales.orders.returns.store', $order), ['client_operation_id' => (string) Str::uuid(), 'reason' => 'Retour QA',
            'disposition' => 'restock', 'lines' => [['sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity]]])->assertSessionHasNoErrors();

        return CustomerReturn::query()->latest('id')->firstOrFail();
    }

    private function receive(CustomerReturn $return): CustomerReturn
    {
        $this->web()->post(route('sales.returns.receive', $return))->assertSessionHasNoErrors();

        return $return->fresh();
    }

    private function refundHttp(CustomerReturn $return, string $amount, ?string $operation = null): TestResponse
    {
        $payment = Payment::query()->whereHas('allocations', fn ($q) => $q->where('sales_order_id', $return->sales_order_id))->firstOrFail();

        return $this->web()->post(route('sales.returns.refunds.store', $return), ['payment_id' => $payment->id, 'amount' => $amount, 'reason' => 'Remboursement QA',
            'client_operation_id' => $operation ?? (string) Str::uuid()]);
    }

    /** Amount to collect and amount owed back, identical on every read model. */
    private function assertPosition(string $collect, string $owed, ?Customer $customer = null): void
    {
        $customer ??= $this->company;
        [$collect, $owed] = [$this->money($collect), $this->money($owed)];
        $organization = $this->org->fresh();
        $summary = app(CustomerFinancialSummary::class)->forCustomer($customer->fresh(), $this->owner);
        $this->assertSame([$collect, $owed], [bcadd($summary['outstanding'], $summary['unbilled_outstanding'], 4), $summary['refund_obligation']]);
        $this->assertSame($collect, app(CustomerCreditGuard::class)->exposureExcluding($organization, $customer->id));
    }

    private function assertOrganizationOwes(string $owed): void
    {
        $organization = $this->org->fresh();
        $receivables = app(FinanceReceivablesService::class);
        $owed = $this->money($owed);
        $this->assertSame($owed, $receivables->refundObligationAsOf($organization, Carbon::today(), null));
        $rows = $receivables->refundObligationsBreakdownAsOf($organization, Carbon::today(), null);
        $this->assertSame($owed, collect($rows->items())->reduce(fn (string $sum, array $row) => bcadd($sum, $row['amount'], 4), '0.0000'));
        // UX-R05: the per-currency split is the same rows grouped by currency: it sums to the scalar (these fixtures are all MAD).
        $byCurrency = $receivables->refundObligationByCurrencyAsOf($organization, Carbon::today(), null);
        $this->assertSame($owed, collect($byCurrency)->reduce(fn (string $sum, string $amount) => bcadd($sum, $amount, 4), '0.0000'));
        $this->assertSame(bccomp($owed, '0', 4) > 0 ? ['MAD'] : [], array_keys($byCurrency));
        $situation = app(FinanceMonthlyReportService::class)->situation($organization, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame($owed, $situation['obligations_remboursement']);
    }

    /** @return array<string, array{string, string, string, string, string}> paid, returned units, refunded, collect, owed */
    public static function table(): array
    {
        return [
            'paid, returned, nothing refunded' => ['10000', '3', '0', '0', '3000'],
            'partly refunded' => ['10000', '3', '1000', '0', '2000'],
            'fully refunded' => ['10000', '3', '3000', '0', '0'],
            'paid half' => ['5000', '3', '0', '2000', '0'],
            'paid exactly the net' => ['7000', '3', '0', '0', '0'],
            'unpaid' => ['0', '3', '0', '7000', '0'],
            'full return' => ['10000', '10', '0', '0', '10000'],
            'full return refunded' => ['10000', '10', '10000', '0', '0'],
        ];
    }

    #[DataProvider('table')]
    public function test_position_after_an_accepted_return(string $paid, string $units, string $refunded, string $collect, string $owed): void
    {
        $return = $this->receive($this->createReturn($this->order($paid), $units));
        if ($refunded !== '0') {
            $this->refundHttp($return, $refunded)->assertSessionHasNoErrors();
        }

        $this->assertPosition($collect, $owed);
        $this->assertOrganizationOwes($owed);
    }

    public function test_the_refunds_workspace_names_the_return_recorded_on_the_order_and_totals_per_currency(): void
    {
        $return = $this->receive($this->createReturn($this->order('10000'), '3'));

        $props = $this->get('/finance/encaissements?section=refunds&view=obligations')->assertOk()->viewData('page')['props'];
        $row = $props['obligations']['data'][0];

        $this->assertSame($return->sales_order_id, $row['sales_order_id']);
        $this->assertSame($return->return_number, collect($row['origins'])->firstWhere('type', 'return')['number']);
        $this->assertSame([$row['currency_code'] => $row['amount']], $props['obligationsByCurrency']);
    }

    public function test_a_payment_without_a_return_and_a_draft_return_create_no_obligation(): void
    {
        $order = $this->order('10000');
        $this->assertPosition('0', '0');

        $this->createReturn($order, '3');

        $this->assertPosition('0', '0');
        $this->assertOrganizationOwes('0');
    }

    public function test_an_unallocated_advance_is_not_a_refund_obligation(): void
    {
        $this->web()->post(route('finance.clients.accounts.settlement.store', $this->company), ['client_operation_id' => (string) Str::uuid(),
            'financial_account_id' => $this->cash->id, 'method' => 'cash', 'amount' => '500', 'payment_date' => '2026-11-30', 'allocations' => []])
            ->assertSessionHasNoErrors();
        $this->order();

        $this->assertPosition('10000', '0');
    }

    public function test_the_later_net_invoice_counts_the_obligation_once(): void
    {
        $order = $this->order('10000');
        $this->receive($this->createReturn($order, '3'));

        $this->assertSame('7000.0000', $this->issue($this->draft($order))->total_incl_tax);

        $this->assertPosition('0', '3000');
        $this->assertOrganizationOwes('3000');
    }

    public function test_an_invoiced_return_states_the_obligation_once_through_its_credit_note(): void
    {
        $order = $this->order('10000');
        $this->issue($this->draft($order));
        $return = $this->receive($this->createReturn($order->fresh(), '3'));

        $this->assertPosition('0', '3000');
        $this->assertOrganizationOwes('3000');
        $this->refundHttp($return, '3000')->assertSessionHasNoErrors();
        $this->assertPosition('0', '0');
    }

    public function test_the_credit_note_register_separates_the_document_from_the_money_owed_back(): void
    {
        $order = $this->order('10000');
        $this->issue($this->draft($order));
        $return = $this->receive($this->createReturn($order->fresh(), '3'));

        $props = $this->get('/finance/facturation?section=credit_notes&month='.now()->format('Y-m'))->assertOk()->viewData('page')['props'];
        $issued = $props['creditNotes']['data'];

        $this->assertCount(1, $issued, 'receiving a return of an invoiced order issues its credit note');
        $this->assertSame($return->return_number, $issued[0]['return_number']);
        $this->assertSame('3000.0000', $issued[0]['refund_due']);
        $this->assertSame('0.0000', $issued[0]['refunded']);

        $this->refundHttp($return, '3000')->assertSessionHasNoErrors();
        $after = $this->get('/finance/facturation?section=credit_notes&month='.now()->format('Y-m'))->viewData('page')['props']['creditNotes']['data'][0];
        $this->assertSame('0.0000', $after['refund_due']);
        $this->assertSame('3000.0000', $after['refunded']);
    }

    public function test_a_refund_can_never_exceed_what_is_owed_back(): void
    {
        $return = $this->receive($this->createReturn($this->order('5000'), '3'));
        $this->refundHttp($return, '0.01')->assertSessionHasErrors('amount');

        $other = $this->receive($this->createReturn($this->order('8000'), '3'));
        $writes = $this->writeFootprint();
        $this->refundHttp($other, '1000.01')->assertSessionHasErrors('amount');
        $this->assertSame($writes, $this->writeFootprint());

        $operation = (string) Str::uuid();
        $this->refundHttp($other, '1000', $operation)->assertSessionHasNoErrors();
        $this->refundHttp($other, '1000', $operation)->assertSessionHasNoErrors();
        $this->refundHttp($other, '0.01')->assertSessionHasErrors('amount');
        $this->assertSame(1, DB::table('payment_refunds')->count());
    }

    public function test_multiple_returns_refunds_and_orders_never_offset_each_other(): void
    {
        $paid = $this->order('10000');
        $this->order();
        $first = $this->receive($this->createReturn($paid, '1'));
        $this->receive($this->createReturn($paid, '2'));
        $this->assertPosition('10000', '3000');

        $this->refundHttp($first, '400')->assertSessionHasNoErrors();
        $this->refundHttp($first, '600')->assertSessionHasNoErrors();

        $this->assertPosition('10000', '2000');
        $this->assertOrganizationOwes('2000');
    }

    public function test_reversing_the_payment_removes_the_obligation(): void
    {
        $order = $this->order('10000');
        $this->receive($this->createReturn($order, '3'));
        $this->web()->post(route('payments.reverse', Payment::query()->sole()), ['reason' => 'QA'])->assertSessionHasNoErrors();

        $this->assertPosition('7000', '0');
    }

    public function test_the_obligation_is_isolated_by_store_and_organization(): void
    {
        $this->receive($this->createReturn($this->order('10000'), '3'));
        $receivables = app(FinanceReceivablesService::class);

        $this->assertSame('0.0000', $receivables->refundObligationAsOf($this->org->fresh(), Carbon::today(), $this->secondStore));
        $scoped = $receivables->customerPositionAsOf($this->org->fresh(), $this->company->id, [$this->secondStore->id]);
        $this->assertSame('0.0000', $scoped['overcollected']);
        $stranger = $this->createOrganization(User::factory()->create(), 'Autre organisation');
        $this->assertSame('0.0000', $receivables->refundObligationAsOf($stranger, Carbon::today(), null));
    }
}
