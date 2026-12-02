<?php

namespace Tests\Feature\Sales\Remediation;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Models\AttentionItem;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderAddendum;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Attention\AttentionScanner;
use App\Services\Finance\CustomerAgingReport;
use App\Services\Finance\CustomerCollectionForecast;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\Export\FinanceUnbilledOrderExcelExport;
use App\Services\Finance\Export\FinanceUnbilledOrderPdfExport;
use App\Services\Finance\Export\UnbilledOrderColumns;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\ObligationDueDates;
use App\Services\Finance\UnbilledOrderFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PosTestCase;

/** FC-03.3-R2 / R05 + R06: the complement of an invoiced sale in the register, with its own due date. */
class ComplementRegisterAndDueDateTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private ProductVariant $main;

    private ProductVariant $extra;

    private Customer $customer;

    private SalesOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-01 12:00:00');
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $this->activate($this->owner, $this->org, $this->store);
        $this->main = $this->product('Principal', 'D-MAIN', '5000.0000');
        $this->extra = $this->product('Complément', 'D-EXTRA', '1000.0000');
        $this->customer = $this->createCustomer($this->org, 'Client QA', ['type' => 'company', 'company_name' => 'QA SARL']);
        DB::table('customer_financial_terms')->insert(['organization_id' => $this->org->id, 'customer_id' => $this->customer->id, 'payment_term_days' => 30,
            'financial_status' => 'normal', 'policy' => 'warn', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->owner)->post(route('pos.sales.store'), $this->posPayload($this->warehouse, [$this->posCatalogLine($this->main)], ['customer_id' => $this->customer->id]))
            ->assertSessionHasNoErrors();
        $this->order = SalesOrder::query()->where('customer_id', $this->customer->id)->sole();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(string $name, string $sku, string $price): ProductVariant
    {
        $variant = $this->createProduct($this->org, $name, $sku, ['default_sale_price' => $price])->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, '20.0000');

        return $variant;
    }

    private function invoice(): Invoice
    {
        return app(IssueInvoiceAction::class)->execute($this->owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $this->order->fresh()));
    }

    private function complement(): SalesOrderAddendum
    {
        return app(AddItemsToCompletedPosOrderAction::class)->execute($this->owner, $this->order->fresh(), (string) Str::uuid(),
            [['product_variant_id' => $this->extra->id, 'quantity' => '1']]);
    }

    private function reverseOriginalPayment(): void
    {
        $this->app['session']->flush();
        $this->actingAs($this->owner)->post(route('payments.reverse', Payment::query()->oldest('id')->firstOrFail()), ['reason' => 'QA'])->assertSessionHasNoErrors();
    }

    private function pay(string $amount): void
    {
        $account = FinancialAccount::query()->where('organization_id', $this->org->id)->firstOrFail();
        $this->app['session']->flush();
        $this->actingAs($this->owner)->post(route('sales.orders.payments.store', $this->order), ['client_operation_id' => (string) Str::uuid(),
            'payments' => [['method' => 'cash', 'financial_account_id' => $account->id, 'amount' => $amount, 'payment_date' => now()->toDateString()]]])
            ->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function register(array $input = []): array
    {
        [$filters, $errors] = UnbilledOrderFilters::fromInput(FinancePeriod::fromMonth(now()->format('Y-m')), null, $input + ['u_category' => 'all', 'u_period' => 'all']);
        $this->assertSame([], $errors);

        return app(FinanceUnbilledOrderRegister::class)->selection($this->org->fresh(), $filters);
    }

    /** @return array<string, string> */
    private function bands(string $today): array
    {
        $aging = app(CustomerAgingReport::class)->build($this->org->fresh(), $this->store, Carbon::parse($today));

        return $aging['totals']['MAD'];
    }

    private function overdue(): string
    {
        return app(CustomerFinancialPositionService::class)->forCustomers($this->org->fresh(), [$this->customer->id], $this->owner)[$this->customer->id]['overdue'];
    }

    public function test_the_register_states_only_the_uncovered_complement(): void
    {
        $this->invoice();
        $this->assertCount(0, $this->register()['rows']);
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->complement();
        $this->pay('400');

        $selection = $this->register();
        $row = $selection['rows']->sole();

        $this->assertSame(['complement', '1000.0000', '400.0000', '600.0000', 'partial', 'to_collect', '2026-11-30', '1000.0000'],
            [$row['invoice_status'], $row['net'], $row['collected'], $row['outstanding'], $row['payment_status'], $row['category'], $row['sale_date'], $row['total_incl_tax']]);
        $this->assertSame(['1000.0000', '600.0000'], [$selection['indicators'][0]['net'], $selection['indicators'][0]['outstanding']]);
        $this->assertSame(1, $selection['counts']['to_collect']);
        $this->assertCount(0, $this->register(['u_date_type' => 'sale', 'u_date_to' => '2026-09-30'])['rows'], 'dated by the complement');
        $this->assertCount(1, $this->register(['u_q' => $this->order->order_number])['rows']);
        $this->assertCount(0, $this->register(['u_payment' => 'unpaid'])['rows']);

        [$filters] = UnbilledOrderFilters::fromInput(FinancePeriod::fromMonth('2026-11'), null, ['u_category' => 'all', 'u_period' => 'all']);
        foreach ([app(FinanceUnbilledOrderExcelExport::class)->build($this->org->fresh(), $filters),
            app(FinanceUnbilledOrderPdfExport::class)->build($this->org->fresh(), $filters, UnbilledOrderColumns::defaults(), 'landscape', true)] as $export) {
            $this->assertSame(1, is_array($export['rows']) || $export['rows'] instanceof \Countable ? count($export['rows']) : $export['rows']);
        }

        $this->pay('600');
        $this->assertSame(['paid', '0.0000'], [$this->register()['rows']->sole()['payment_status'], $this->register()['rows']->sole()['outstanding']]);
        $this->invoice();
        $this->assertCount(0, $this->register()['rows'], 'covered by the replacement invoice');

    }

    public function test_a_complement_has_its_own_due_date_and_does_not_inherit_an_old_overdue_one(): void
    {
        $this->invoice();
        $this->reverseOriginalPayment();
        $invoiceDue = Invoice::query()->sole()->due_date->toDateString();
        Carbon::setTestNow('2026-11-30 12:00:00');

        $addendum = $this->complement();

        $this->assertSame('2026-12-30', $addendum->due_date->toDateString());
        $this->assertSame($invoiceDue, Invoice::query()->sole()->due_date->toDateString());
        $this->assertSame('5000.0000', $this->overdue(), 'the old balance stays overdue, the complement is not');
        $bands = $this->bands('2026-11-30');
        $this->assertSame(['6000.0000', '5000.0000', '1000.0000'], [$bands['total'], $bands['overdue'], $bands['not_due']]);
        $forecast = app(CustomerCollectionForecast::class)->build($this->org->fresh(), $this->store, Carbon::parse('2026-11-30'))['by_currency']['MAD'];
        $this->assertSame('1000.0000', bcsub(array_reduce($forecast, fn ($sum, $value) => bcadd($sum, $value, 4), '0'), $forecast['overdue'], 4));
        $this->assertSame($addendum->due_date->toDateString(), $this->register()['rows']->sole()['due_date']);
        $this->assertFalse($this->register()['rows']->sole()['is_overdue']);

        $this->assertSame('6000.0000', bcadd($this->bandsAfterReissue(), '0', 4));
        Carbon::setTestNow('2027-01-15 12:00:00');
        $this->assertSame('6000.0000', $this->overdue(), 'the complement becomes overdue after its own date');
    }

    public function test_an_alert_about_a_complement_uses_the_complement_due_date_not_the_old_invoice_date(): void
    {
        $this->invoice();
        $this->reverseOriginalPayment();
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->complement();
        DB::table('customer_financial_terms')->where('customer_id', $this->customer->id)->update(['invoicing_policy' => 'before_payment_allowed']);
        $second = $this->invoice();
        $this->assertSame('2026-10-01', $second->due_date->toDateString(), 'the invoice keeps its original due date');
        $this->pay('5000');
        $scan = fn () => app(AttentionScanner::class)->scanOrganization($this->org->fresh(), CarbonImmutable::now('UTC'));
        $active = fn () => AttentionItem::query()->where('invoice_id', $second->id)->whereNotNull('active_key')->pluck('type')->map(fn ($type) => $type->value)->all();

        // 1 000 remain open and belong to the complement, due on 2026-12-30: nothing is overdue on 2026-11-30.
        $scan();
        $this->assertSame([], $active());
        $this->assertSame('2026-12-30', app(ObligationDueDates::class)->alertDueDate($this->org->id, $this->order->id, '2026-10-01', '1000.0000', true));

        Carbon::setTestNow('2027-01-15 12:00:00');
        $scan();
        $this->assertSame(['invoice_overdue_partial'], $active());
        $this->assertSame('2026-12-30', AttentionItem::query()->where('invoice_id', $second->id)->sole()->metadata['facts']['date']);
        $this->assertSame('2026-10-01', $second->fresh()->due_date->toDateString(), 'the invoice due date is never rewritten');
        $this->assertSame('2026-10-01', $this->order->fresh()->due_date->toDateString(), 'neither is the order due date');
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function agingBoundaries(): array
    {
        return ['30' => [30, '1_30'], '31' => [31, '31_60'], '60' => [60, '31_60'], '61' => [61, '61_90'], '90' => [90, '61_90'], '91' => [91, '90_plus'], '120' => [120, '90_plus']];
    }

    #[DataProvider('agingBoundaries')]
    public function test_every_overdue_day_belongs_to_exactly_one_aging_band(int $daysOverdue, string $band): void
    {
        $this->invoice();
        $this->reverseOriginalPayment();
        $due = Invoice::query()->sole()->due_date->copy();
        $today = $due->copy()->addDays($daysOverdue);
        Carbon::setTestNow($today->copy()->setTime(12, 0));

        $bands = $this->bands($today->toDateString());
        $other = array_diff(['1_30', '31_60', '61_90', '90_plus'], [$band]);

        $this->assertSame('5000.0000', $bands[$band], "day {$daysOverdue} is in band {$band}");
        foreach ($other as $key) {
            $this->assertSame('0.0000', $bands[$key], "day {$daysOverdue} is not in band {$key}");
        }
        $this->assertSame($this->overdue(), $bands['overdue'], 'bands add up to the overdue total of the customer position');
        $this->assertSame('5000.0000', $this->overdue());
    }

    /** The replacement invoice keeps the old due date; the complement it now carries keeps its own. */
    private function bandsAfterReissue(): string
    {
        $this->pay('6000');
        Payment::query()->latest('id')->firstOrFail();
        $this->app['session']->flush();
        $this->actingAs($this->owner)->post(route('payments.reverse', Payment::query()->latest('id')->firstOrFail()), ['reason' => 'QA'])->assertSessionHasNoErrors();
        $this->org->settings = $this->org->settings ?? [];
        DB::table('customer_financial_terms')->where('customer_id', $this->customer->id)->update(['invoicing_policy' => 'before_payment_allowed']);
        $second = $this->invoice();
        $this->assertSame(Invoice::query()->oldest('id')->firstOrFail()->due_date->toDateString(), $second->due_date->toDateString());
        $this->assertSame('5000.0000', $this->overdue());
        $bands = $this->bands('2026-11-30');
        $this->assertSame(['5000.0000', '1000.0000'], [$bands['overdue'], $bands['not_due']]);

        return $bands['total'];
    }

    public function test_a_payment_settles_the_oldest_obligation_first(): void
    {
        $this->invoice();
        $this->reverseOriginalPayment();
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->complement();

        $this->pay('5500');

        $bands = $this->bands('2026-11-30');
        $this->assertSame(['500.0000', '0.0000', '500.0000'], [$bands['total'], $bands['overdue'], $bands['not_due']]);
    }

    public function test_historical_complements_without_a_due_date_keep_their_previous_treatment(): void
    {
        $this->invoice();
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->complement();
        DB::table('sales_order_addenda')->update(['due_date' => null]);

        $this->assertSame('1000.0000', $this->overdue(), 'no date is fabricated or reset for existing rows');
    }
}
