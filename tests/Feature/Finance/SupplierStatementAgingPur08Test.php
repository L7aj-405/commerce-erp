<?php

namespace Tests\Feature\Finance;

use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\SupplierInvoices\VoidSupplierInvoiceAction;
use App\Models\FinanceObligation;
use App\Models\User;
use App\Services\Finance\SupplierAgingReport;
use App\Services\Finance\SupplierStatementService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\Pur07TestCase;

/** PUR-08 T06: supplier statement (P8-5, F-2) and supplier aging (P8-6, F-3). */
class SupplierStatementAgingPur08Test extends Pur07TestCase
{
    use SupplierMoneyFixturesPur08;

    /* ---------------------------------------------------------------- statement */

    public function test_the_statement_gives_opening_rows_and_closing_for_a_period(): void
    {
        $this->scenarioOverTwoMonths();

        $statement = $this->statement('2026-11-01', '2026-11-30');

        $this->assertSame('600.0000', $statement['opening']);
        $this->assertSame(['obligation', 'advance'], array_column($statement['rows'], 'kind'));
        $this->assertSame(['1100.0000', '900.0000'], array_column($statement['rows'], 'balance'));
        $this->assertSame(['500.0000', '200.0000', '900.0000'], [$statement['debit'], $statement['credit'], $statement['closing']]);
        $this->assertSame('Avance (Virement)', $statement['rows'][1]['label']);
    }

    public function test_the_closing_of_a_period_is_the_opening_of_the_next(): void
    {
        $this->scenarioOverTwoMonths();

        foreach ([['2026-10-05', '2026-10-06'], ['2026-10-20', '2026-10-21'], ['2026-10-31', '2026-11-01'], ['2026-11-14', '2026-11-15']] as [$end, $next]) {
            $this->assertSame($this->statement('2026-10-01', $end)['closing'], $this->statement($next, '2026-11-30')['opening'], "Cut after {$end}");
        }
        $this->assertSame('900.0000', $this->statement('2026-10-01', '2026-11-30')['closing']);
    }

    public function test_a_void_and_a_reversal_are_movements_of_their_own_date(): void
    {
        // Manual payable first: this test does not depend on the duplicate warning.
        $manual = $this->manual('300');
        $invoice = $this->approvedInvoice($this->received('10'), '10');
        $payment = $this->payment('300', [[$manual, '300']]);
        $before = $this->statement('2026-12-01', self::TODAY);

        $this->on('2027-01-05');
        app(VoidSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), ['reason_code' => 'wrong_data_entry', 'reason' => 'Erreur']);
        $this->reversePayment($payment);

        $this->assertSame($before, $this->statement('2026-12-01', self::TODAY), 'The past period is never rewritten.');
        $this->assertSame('1200.0000', $before['closing']);
        $january = $this->statement('2027-01-01', '2027-01-31');
        $this->assertSame('1200.0000', $january['opening']);
        $this->assertSame(['invoice_void', 'payment_reversal'], array_column($january['rows'], 'kind'));
        $this->assertSame(['2027-01-05', '2027-01-05'], array_column($january['rows'], 'date'));
        $this->assertSame(['1200.0000', '300.0000'], [$january['credit'], $january['debit']]);
        $this->assertSame('300.0000', $january['closing']);
    }

    public function test_a_credit_note_and_its_void_are_two_movements(): void
    {
        $note = $this->approvedCredit('240');
        $this->on('2027-01-05');
        $this->voidNote($note);

        $statement = $this->statement('2026-12-01', '2027-01-31');

        $this->assertSame(['credit_note', 'credit_note_void'], array_column($statement['rows'], 'kind'));
        $this->assertSame([self::TODAY, '2027-01-05'], array_column($statement['rows'], 'date'));
        $this->assertSame(['-240.0000', '0.0000'], array_column($statement['rows'], 'balance'));
    }

    public function test_allocations_are_not_statement_movements(): void
    {
        $obligation = $this->manual('1000');
        $advance = $this->advance('300');
        $note = $this->approvedCredit('200');
        $before = $this->statement('2026-12-01', self::TODAY);

        $this->allocateAdvance($advance, [[$obligation, '300']]);
        $this->allocateCredit($note, $obligation, '200');

        $this->assertSame($before, $this->statement('2026-12-01', self::TODAY));
        $this->assertSame('500.0000', $before['closing']);
    }

    public function test_currencies_are_never_mixed(): void
    {
        $this->manual('1000');
        $this->manual('100', ['currency_code' => 'EUR']);
        $this->advance('40', [], ['currency_code' => 'EUR']);

        $this->assertSame('1000.0000', $this->statement('2026-12-01', self::TODAY)['closing']);
        $this->assertSame('60.0000', $this->statement('2026-12-01', self::TODAY, 'EUR')['closing']);
        $report = $this->aging(self::TODAY);
        $this->assertSame(['EUR', 'MAD'], array_column($report['rows'], 'currency_code'));
        $this->assertSame(['100.0000', '40.0000'], [$report['totals']['EUR']['open'], $report['totals']['EUR']['advances']]);
        $this->assertSame(['1000.0000', '0.0000'], [$report['totals']['MAD']['open'], $report['totals']['MAD']['advances']]);
    }

    public function test_the_store_filter_excludes_the_other_store(): void
    {
        $rabat = $this->createStore($this->organization, $this->owner, 'Rabat');
        $this->manual('1000', ['store_id' => $this->store->id]);
        $this->manual('700', ['store_id' => $rabat->id]);
        $this->advance('50', [], ['store_id' => $rabat->id]);
        $this->advance('20', [], ['store_id' => $this->store->id]);

        $this->assertSame('980.0000', $this->statement('2026-12-01', self::TODAY, 'MAD', [$this->store->id])['closing']);
        $this->assertSame('1630.0000', $this->statement('2026-12-01', self::TODAY)['closing']);
        $this->assertSame([], $this->statement('2026-12-01', self::TODAY, 'MAD', [])['rows']);
        $totals = $this->aging(self::TODAY, [$this->store->id])['totals']['MAD'];
        $this->assertSame(['1000.0000', '20.0000'], [$totals['open'], $totals['advances']]);
        $this->assertSame([], $this->aging(self::TODAY, [])['rows']);
    }

    public function test_another_organizations_data_never_appears(): void
    {
        $this->manual('1000');
        $me = [$this->owner, $this->organization, $this->store, $this->supplier];

        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner, 'Autre');
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = $this->supplier('MAD');
        $this->manual('7777');
        $this->advance('333');
        $foreignSupplier = $this->supplier;
        [$this->owner, $this->organization, $this->store, $this->supplier] = $me;

        $this->assertSame('1000.0000', $this->statement('2026-12-01', self::TODAY)['closing']);
        $crossed = app(SupplierStatementService::class)->build($this->organization, $foreignSupplier, 'MAD', '2026-12-01', self::TODAY);
        $this->assertSame([], $crossed['rows']);
        $report = $this->aging(self::TODAY);
        $this->assertSame([$this->supplier->id], array_column($report['rows'], 'supplier_id'));
        $this->assertSame(['1000.0000', '0.0000'], [$report['totals']['MAD']['open'], $report['totals']['MAD']['advances']]);
        $this->assertSame([], app(SupplierAgingReport::class)->build($this->organization, self::TODAY, $foreignSupplier->id)['rows']);
    }

    /* ---------------------------------------------------------------- aging */

    public function test_open_amounts_fall_in_the_bucket_of_their_days_past_due(): void
    {
        // Days past due at 2026-12-27: -19, 0, 1, 30, 31, 60, 61, 90, 91.
        foreach (['2027-01-15' => '1', self::TODAY => '2', '2026-12-26' => '4', '2026-11-27' => '8', '2026-11-26' => '16',
            '2026-10-28' => '32', '2026-10-27' => '64', '2026-09-28' => '128', '2026-09-27' => '256'] as $due => $amount) {
            $this->manual($amount, ['due_date' => $due]);
        }

        $report = $this->aging(self::TODAY);

        $row = $report['rows'][0];
        $this->assertSame(['current' => '3.0000', 'd1_30' => '12.0000', 'd31_60' => '48.0000', 'd61_90' => '192.0000', 'd90_plus' => '256.0000'], $row['buckets']);
        $this->assertSame(['511.0000', 9], [$row['open'], $row['obligations']]);
        $this->assertSame('511.0000', $report['totals']['MAD']['open']);
    }

    public function test_a_document_does_not_exist_before_its_date(): void
    {
        $this->on('2026-12-10');
        $this->manual('100');
        $this->on(self::TODAY);
        $this->approvedInvoice($this->received('10'), '10');

        $this->assertSame([], $this->aging('2026-12-09')['rows']);
        $this->assertSame('100.0000', $this->open('2026-12-10'));
        $this->assertSame('100.0000', $this->open('2026-12-26'));
        $this->assertSame('1300.0000', $this->open(self::TODAY));
    }

    public function test_a_payment_dated_after_the_as_of_date_is_not_counted(): void
    {
        $this->on('2026-12-01');
        $obligation = $this->manual('1000');
        $this->on('2026-12-20');
        $this->payment('400', [[$obligation, '400']]);
        $this->on(self::TODAY);

        $this->assertSame('1000.0000', $this->open('2026-12-19'));
        $this->assertSame('600.0000', $this->open('2026-12-20'));
        $this->assertSame('600.0000', $this->open(self::TODAY));
    }

    public function test_a_reversal_counts_from_the_day_it_happened(): void
    {
        $this->on('2026-12-01');
        $obligation = $this->manual('1000');
        $this->on('2026-12-05');
        $payment = $this->payment('400', [[$obligation, '400']]);
        $this->on('2026-12-20');
        $this->reversePayment($payment);
        $this->on(self::TODAY);

        $this->assertSame('600.0000', $this->open('2026-12-10'), 'Reversed after D: still paid at D.');
        $this->assertSame('600.0000', $this->open('2026-12-19'));
        $this->assertSame('1000.0000', $this->open('2026-12-20'), 'Reversed during D: no longer paid at the end of D.');
        $this->assertSame('1000.0000', $this->open(self::TODAY));
    }

    public function test_later_advance_and_credit_allocations_are_not_counted_before_their_date(): void
    {
        $this->on('2026-12-01');
        $obligation = $this->manual('1000');
        $advance = $this->advance('300');
        $note = $this->approveNote($this->draftNote([$this->otherLine('240')], ['credit_note_date' => '2026-12-01']));
        $this->on('2026-12-20');
        $this->allocateAdvance($advance, [[$obligation, '300']]);
        $this->allocateCredit($note, $obligation, '240');
        $this->on(self::TODAY);

        $before = $this->aging('2026-12-19')['totals']['MAD'];
        $this->assertSame(['1000.0000', '300.0000', '240.0000', '460.0000'], [$before['open'], $before['advances'], $before['credits'], $before['net']]);
        $after = $this->aging('2026-12-20')['totals']['MAD'];
        $this->assertSame(['460.0000', '0.0000', '0.0000', '460.0000'], [$after['open'], $after['advances'], $after['credits'], $after['net']]);
    }

    public function test_unallocated_advances_and_credits_are_listed_apart(): void
    {
        $this->manual('1000');
        $this->advance('300');
        $this->approvedCredit('200');

        $row = $this->aging(self::TODAY)['rows'][0];

        $this->assertSame(['1000.0000', '300.0000', '200.0000', '500.0000'], [$row['open'], $row['advances'], $row['credits'], $row['net']]);
        $this->assertSame('1000.0000', $row['buckets']['current'], 'Nothing is netted into the buckets.');
        $this->assertSame('500.0000', $this->statement('2026-12-01', self::TODAY)['closing']);
    }

    public function test_todays_open_amount_equals_the_calculator(): void
    {
        // Manual payables first: this test does not depend on the duplicate warning.
        $first = $this->manual('500', ['due_date' => '2026-11-01']);
        $second = $this->manual('300');
        $invoiced = $this->obligationOf($this->approvedInvoice($this->received('10'), '10'));
        $this->pay($invoiced, '200');
        $this->reversePayment($this->payment('100', [[$first, '100']]));
        $advance = $this->advance('400', [[$first, '50']]);
        $this->allocateAdvance($advance, [[$second, '300']]);
        $this->allocateCredit($this->approvedCredit('240'), $invoiced, '240');

        $remaining = FinanceObligation::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)
            ->where('supplier_id', $this->supplier->id)->get()->map(fn (FinanceObligation $obligation) => $this->values($obligation)['remaining']);

        $totals = $this->aging(self::TODAY)['totals']['MAD'];
        $this->assertSame('1210.0000', $this->sum($remaining));
        $this->assertSame('1210.0000', $totals['open']);
        $this->assertSame(['450.0000', '760.0000'], [$totals['d31_60'], $totals['current']]);
        $this->assertSame('50.0000', $totals['advances']);
    }

    public function test_four_decimals_are_kept_exactly(): void
    {
        $obligation = $this->manual('100.0003');
        $this->payment('100.0002', [[$obligation, '100.0002']]);

        $statement = $this->statement('2026-12-01', self::TODAY);

        $this->assertSame(['100.0003', '100.0002', '0.0001'], [$statement['debit'], $statement['credit'], $statement['closing']]);
        $this->assertSame('0.0001', $this->open(self::TODAY));
    }

    /* ---------------------------------------------------------------- helpers */

    /** October: +1000 (5th), -400 (20th). November: +500 (10th), -200 advance (15th). */
    private function scenarioOverTwoMonths(): void
    {
        $this->on('2026-10-05');
        $first = $this->manual('1000');
        $this->on('2026-10-20');
        $this->payment('400', [[$first, '400']]);
        $this->on('2026-11-10');
        $this->manual('500', ['due_date' => '2027-02-15']);
        $this->on('2026-11-15');
        $this->advance('200');
        $this->on(self::TODAY);
        $this->assertDatabaseCount('finance_outgoing_payments', 2);
        $this->assertSame(2, DB::table('finance_obligations')->where('organization_id', $this->organization->id)->count());
    }

    /**
     * @param  ?list<int>  $storeIds
     * @return array<string, mixed>
     */
    private function statement(string $from, string $to, string $currency = 'MAD', ?array $storeIds = null): array
    {
        return app(SupplierStatementService::class)->build($this->organization, $this->supplier, $currency, $from, $to, $storeIds);
    }

    /**
     * @param  ?list<int>  $storeIds
     * @return array<string, mixed>
     */
    private function aging(string $asOf, ?array $storeIds = null): array
    {
        return app(SupplierAgingReport::class)->build($this->organization, $asOf, null, $storeIds);
    }

    private function open(string $asOf): string
    {
        return $this->aging($asOf)['totals']['MAD']['open'];
    }

    private function allocateCredit($note, FinanceObligation $obligation, string $amount): void
    {
        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $note->fresh(), [['obligation_id' => $obligation->id, 'amount' => $amount]]);
    }
}
