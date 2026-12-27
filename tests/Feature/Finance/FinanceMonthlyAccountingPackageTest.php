<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\ManageCustomerAdvanceAction;
use App\Actions\Finance\Customers\ManageCustomerInstrumentAction;
use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Payments\RefundPaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\Export\FinanceAccountantWorkbookExport;
use App\Services\Finance\Export\FinanceCaEncaisseFullPackageExport;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use App\Services\PdfGenerator;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\DocumentTestCase;
use ZipArchive;

/**
 * FC-03.3-F: monthly customer movement register, refund destination override and the accountant package.
 */
class FinanceMonthlyAccountingPackageTest extends DocumentTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private FinancialAccount $bank;

    private FinancialAccount $cash;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->activate($this->owner, $this->org, $this->store);
        $this->bank = $this->createFinancialAccount($this->org, ['type' => 'bank', 'name' => 'Banque', 'code' => 'BNK', 'accepted_methods' => ['bank_transfer', 'cheque', 'card']]);
        $this->cash = $this->createFinancialAccount($this->org, ['type' => 'cash', 'name' => 'Caisse', 'code' => 'CSH', 'accepted_methods' => ['cash']]);
        $this->customer = $this->createCustomer($this->org, 'Atlas');
        $this->actingAs($this->owner);
    }

    private function order(string $total, int $lines = 1): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $this->customer);
        for ($i = 0; $i < $lines; $i++) {
            $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => Decimal::divide($total, (string) $lines)]);
        }

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    private function register(): FinanceCustomerMovementRegister
    {
        return app(FinanceCustomerMovementRegister::class);
    }

    private function movements(string $month, array $filters = []): array
    {
        return $this->register()->cursor($this->org, FinancePeriod::fromMonth($month), null, $filters)->all();
    }

    public function test_prior_month_receipt_and_current_month_refund_stay_in_their_own_months_with_real_cash_destination(): void
    {
        $order = $this->order('10000.0000');
        $payment = $this->recordPayment($this->owner, $order, $this->bank, '10000.0000', ['payment_date' => '2026-11-10', 'method' => 'bank_transfer']);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00', 'Africa/Casablanca'));

        $refund = app(RefundPaymentAction::class)->execute($this->owner, $payment, $order, 'Annulation client', $this->cash->id, 'cash');

        $this->assertSame('cash', $refund->method->value);
        $this->assertSame($this->cash->id, (int) $refund->financial_account_id);
        $this->assertSame('posted', Payment::query()->findOrFail($payment->id)->status->value, 'the original receipt is preserved');

        $november = $this->register()->totals($this->org, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame('10000.0000', $november['gross']);
        $this->assertSame('0.0000', $november['refunds']);

        $december = $this->register()->totals($this->org, FinancePeriod::fromMonth('2026-12'), null);
        $this->assertSame('0.0000', $december['gross']);
        $this->assertSame('10000.0000', $december['refunds']);
        $this->assertSame('-10000.0000', $december['net']);

        $row = $this->movements('2026-12')[0];
        $this->assertSame($refund->refund_number, $row['reference']);
        $this->assertSame($payment->payment_number, $row['original_payment_reference']);
        $this->assertSame('Caisse', $row['account']);
        $this->assertSame('10000.0000', $row['outgoing']);
        $this->assertSame('0.0000', $row['incoming']);

        // Both months together: bank +10 000, cash -10 000, net customer cash flow 0.
        $byAccount = collect($november['by_account'])->merge($december['by_account'])->groupBy('account')
            ->map(fn ($rows) => $rows->reduce(fn (string $sum, array $r) => Decimal::add($sum, $r['net']), '0.0000'));
        $this->assertSame(0, Decimal::compare($byAccount['Banque'], '10000.0000'));
        $this->assertSame(0, Decimal::compare($byAccount['Caisse'], '-10000.0000'));
        $this->assertSame(0, Decimal::compare(Decimal::add($november['net'], $december['net']), '0.0000'));
    }

    public function test_default_refund_still_uses_the_original_method_and_account(): void
    {
        $order = $this->order('500.0000');
        $payment = $this->recordPayment($this->owner, $order, $this->bank, '500.0000', ['method' => 'bank_transfer']);

        $refund = app(RefundPaymentAction::class)->execute($this->owner, $payment, $order, 'Annulation');

        $this->assertSame('bank_transfer', $refund->method->value);
        $this->assertSame($this->bank->id, (int) $refund->financial_account_id);
    }

    public function test_refund_override_is_validated_like_a_payment(): void
    {
        $order = $this->order('500.0000');
        $payment = $this->recordPayment($this->owner, $order, $this->bank, '500.0000', ['method' => 'bank_transfer']);
        $action = app(RefundPaymentAction::class);

        foreach ([
            'financial_account_id' => fn () => $action->execute($this->owner, $payment, $order, 'x', $this->cash->id, 'bank_transfer'), // method not accepted by account
        ] as $field => $attempt) {
            try {
                $attempt();
                $this->fail('incompatible destination is refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }

        $foreign = $this->createFinancialAccount($this->org, ['code' => 'EUR', 'currency_code' => 'EUR', 'accepted_methods' => ['cash']]);
        try {
            $action->execute($this->owner, $payment, $order, 'x', $foreign->id, 'cash');
            $this->fail('another currency is refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('financial_account_id', $e->errors());
        }

        $this->assertSame(0, DB::table('payment_refunds')->count());
    }

    public function test_multi_line_order_and_multi_allocation_payment_are_never_multiplied(): void
    {
        $orderA = $this->order('900.0000', lines: 3);
        $orderB = $this->order('600.0000', lines: 2);
        $payment = app(RecordCustomerSettlementAction::class)->execute($this->owner, $this->customer, [
            'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer', 'amount' => '1500.0000', 'payment_date' => '2026-11-20',
            'allocations' => [['sales_order_id' => $orderA->id, 'amount' => '900.0000'], ['sales_order_id' => $orderB->id, 'amount' => '600.0000']],
        ], (string) Str::uuid());

        $rows = $this->movements('2026-11');
        $this->assertCount(1, $rows, 'one transaction = one row, whatever the lines / allocations');
        $this->assertSame('1500.0000', $rows[0]['incoming']);
        $this->assertEqualsCanonicalizing([$orderA->order_number, $orderB->order_number], $rows[0]['order_numbers']);
        $this->assertSame('1500.0000', $this->register()->totals($this->org, FinancePeriod::fromMonth('2026-11'), null)['gross']);
        // The register reconciles with the existing monthly situation.
        $situation = app(FinanceMonthlyReportService::class)->situation($this->org, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame(0, Decimal::compare($situation['encaissements'], '1500.0000'));
        $this->assertSame($payment->payment_number, $rows[0]['reference']);
    }

    public function test_unallocated_advance_is_listed_once_and_its_later_allocation_is_not_counted_again(): void
    {
        $advance = app(RecordCustomerSettlementAction::class)->execute($this->owner, $this->customer, [
            'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer', 'amount' => '2000.0000', 'payment_date' => '2026-11-05',
        ], (string) Str::uuid());

        $rows = $this->movements('2026-11');
        $this->assertCount(1, $rows);
        $this->assertSame('advance', $rows[0]['type']);
        $this->assertSame('Atlas', $rows[0]['customer']);
        $this->assertSame('2000.0000', $rows[0]['unallocated']);

        $order = $this->order('1200.0000');
        app(ManageCustomerAdvanceAction::class)->allocate($this->owner, $advance->fresh(), [['sales_order_id' => $order->id, 'amount' => '1200.0000']], '2026-12-02');

        $this->assertSame('2000.0000', $this->register()->totals($this->org, FinancePeriod::fromMonth('2026-11'), null)['gross']);
        $this->assertSame('0.0000', $this->register()->totals($this->org, FinancePeriod::fromMonth('2026-12'), null)['gross'], 'the allocation is not a second collection');
    }

    public function test_pending_cheque_instrument_is_not_money_received_until_cleared(): void
    {
        $order = $this->order('400.0000');
        $id = app(ManageCustomerInstrumentAction::class)->receive($this->owner, $this->customer, [
            'type' => 'cheque', 'instrument_number' => 'CHQ-77', 'issuing_bank' => 'BMCE', 'amount' => '400.0000', 'received_date' => '2026-11-12',
            'financial_account_id' => $this->bank->id, 'sales_order_id' => $order->id,
        ], (string) Str::uuid());

        $period = FinancePeriod::fromMonth('2026-11');
        $this->assertSame('0.0000', $this->register()->totals($this->org, $period, null)['gross']);
        $pending = $this->register()->pendingInstruments($this->org, $period, null);
        $this->assertCount(1, $pending);
        $this->assertSame('CHQ-77', $pending[0]['number']);
        $this->assertSame('400.0000', $pending[0]['amount']);

        foreach (['submitted', 'cleared'] as $state) {
            app(ManageCustomerInstrumentAction::class)->transition($this->owner, $id, $state, '2026-11-20', null);
        }
        $this->assertSame('400.0000', $this->register()->totals($this->org, $period, null)['gross']);
        $this->assertSame([], $this->register()->pendingInstruments($this->org, $period, null));
        $this->assertStringContainsString('compensé', (string) $this->movements('2026-11')[0]['instrument_note']);
    }

    public function test_filters_and_tenant_isolation(): void
    {
        $order = $this->order('300.0000');
        $this->recordPayment($this->owner, $order, $this->bank, '300.0000', ['payment_date' => '2026-11-03', 'method' => 'bank_transfer']);

        $otherOwner = User::factory()->create();
        $otherOrg = $this->createOrganization($otherOwner);
        $this->assertSame('0.0000', $this->register()->totals($otherOrg, FinancePeriod::fromMonth('2026-11'), null)['gross']);

        $this->assertCount(1, $this->movements('2026-11', ['direction' => 'in']));
        $this->assertCount(0, $this->movements('2026-11', ['direction' => 'out']));
        $this->assertCount(0, $this->movements('2026-11', ['method' => 'cash']));
        $this->assertCount(1, $this->movements('2026-11', ['financial_account_id' => $this->bank->id]));
        $this->assertCount(0, $this->movements('2026-11', ['financial_account_id' => $this->cash->id]));
        $this->assertCount(0, $this->movements('2026-11', ['type' => 'refund']));
    }

    public function test_package_for_an_advance_only_month_is_valid_and_contains_the_accountant_files(): void
    {
        app(RecordCustomerSettlementAction::class)->execute($this->owner, $this->customer, [
            'financial_account_id' => $this->bank->id, 'method' => 'bank_transfer', 'amount' => '750.0000', 'payment_date' => '2026-11-09',
        ], (string) Str::uuid());

        $result = app(FinanceCaEncaisseFullPackageExport::class)->build($this->org, FinancePeriod::fromMonth('2026-11'), null);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['path']));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
        $zip->close();
        @unlink($result['path']);

        $this->assertContains('Package_CA_2026-11/Dossier_Comptable_2026-11.xlsx', $names);
        $this->assertContains('Package_CA_2026-11/Manifeste.csv', $names);
        $this->assertContains('Package_CA_2026-11/Perimetre.json', $names);
        $this->assertEmpty(array_filter($names, fn ($n) => str_ends_with($n, '.pdf')), 'no document is fabricated for a month without invoice');
    }

    public function test_accountant_workbook_has_the_five_separate_sheets(): void
    {
        $order = $this->order('100.0000');
        $this->recordPayment($this->owner, $order, $this->bank, '100.0000', ['payment_date' => '2026-11-03', 'method' => 'bank_transfer']);

        $bytes = app(FinanceAccountantWorkbookExport::class)->build($this->org, FinancePeriod::fromMonth('2026-11'), null);
        $path = tempnam(sys_get_temp_dir(), 'dossier_').'.xlsx';
        file_put_contents($path, $bytes);
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        $movementRows = 0;
        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[] = $sheet->getName();
            if ($sheet->getName() === 'Mouvements clients') {
                foreach ($sheet->getRowIterator() as $row) {
                    $movementRows++;
                }
            }
        }
        $reader->close();
        @unlink($path);

        $this->assertSame(['Résumé', 'Mouvements clients', 'Factures et avoirs', 'Avances et instruments', 'Comptes et modes'], $sheets);
        $this->assertGreaterThanOrEqual(2, $movementRows);
    }

    public function test_page_exposes_movements_summary_and_filters_scoped_to_the_store_and_tenant(): void
    {
        $order = $this->order('300.0000');
        $this->recordPayment($this->owner, $order, $this->bank, '300.0000', ['payment_date' => '2026-11-03', 'method' => 'bank_transfer']);
        $otherStore = $this->createStore($this->org, $this->owner, 'Rabat');
        $otherOwner = User::factory()->create();
        $otherOrg = $this->createOrganization($otherOwner);
        $otherStoreOfOtherOrg = $this->createStore($otherOrg, $otherOwner);

        $this->get(route('finance.ca-encaisse', ['month' => '2026-11']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.gross', '300.0000')->where('summary.refunds', '0.0000')->where('summary.net', '300.0000')
                ->has('movements.data', 1)->where('movements.data.0.method', 'bank_transfer'));
        $this->get(route('finance.ca-encaisse', ['month' => '2026-11', 'direction' => 'out']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.gross', '0.0000')->has('movements.data', 0));
        $this->get(route('finance.ca-encaisse', ['month' => '2026-11', 'store_id' => $otherStore->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.gross', '0.0000'));
        $this->get(route('finance.ca-encaisse', ['month' => '2026-11', 'store_id' => $otherStoreOfOtherOrg->id]))->assertNotFound();

        $this->get(route('finance.ca-encaisse.export.dossier', ['month' => '2026-11']))->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_accounting_package_page_and_personalized_export_respect_permissions_and_parts(): void
    {
        $order = $this->order('300.0000');
        $this->recordPayment($this->owner, $order, $this->bank, '300.0000', ['payment_date' => '2026-11-03', 'method' => 'bank_transfer']);

        $this->get(route('finance.accounting-package', ['month' => '2026-11']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Finance/AccountingPackage')->where('summary.gross', '300.0000')->where('can.situation', true));

        // Only the checked parts are packaged; the month-end situation is a separate, unchanged export.
        $response = $this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['dossier', 'situation']]))->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
        $zip->close();
        $this->assertContains('Package_CA_2026-11/Dossier_Comptable_2026-11.xlsx', $names);
        $this->assertContains('Package_CA_2026-11/Situation_fin_de_mois_2026-11.xlsx', $names);
        $this->assertNotContains('Package_CA_2026-11/CA_Encaisse_2026-11.xlsx', $names);

        $this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['nope']]))->assertSessionHasErrors('parts.0');
        $this->get(route('finance.accounting-package.export', ['month' => '2026-11']))->assertSessionHasErrors('parts');

        $viewer = User::factory()->create();
        $this->addOrganizationMember($this->org, $viewer, ['finance.view'], 'active', 'Viewer');
        $this->addStoreMember($this->store, $viewer);
        $this->activate($viewer, $this->org, $this->store);
        $this->actingAs($viewer)->get(route('finance.accounting-package'))->assertForbidden();
        $this->actingAs($viewer)->get(route('finance.accounting-package.export', ['parts' => ['dossier']]))->assertForbidden();

        $exporter = User::factory()->create();
        $this->addOrganizationMember($this->org, $exporter, ['finance.export'], 'active', 'Exporter');
        $this->addStoreMember($this->store, $exporter);
        $this->activate($exporter, $this->org, $this->store);
        $this->flushSession(); // a different member signs in: new session, nothing remembered from the owner's
        $this->actingAs($exporter)->get(route('finance.accounting-package'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.situation', false));
        $this->actingAs($exporter)->get(route('finance.accounting-package.export', ['parts' => ['situation']]))->assertForbidden();
    }

    /** @return list<string> entry names of the downloaded ZIP */
    private function zipEntries($response): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
        $zip->close();

        return $names;
    }

    public function test_every_personalized_part_succeeds_on_a_completely_empty_month_and_documents_the_empty_register(): void
    {
        foreach (FinanceCaEncaisseFullPackageExport::PARTS as $part) {
            $this->travel(61)->seconds(); // one export per throttle window: there are more parts than the 10/minute limit
            $names = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2027-02', 'parts' => [$part]]))->assertOk());
            $this->assertContains('Package_CA_2027-02/Perimetre.json', $names, $part);
        }
        $this->travel(61)->seconds();
        $all = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2027-02', 'parts' => FinanceCaEncaisseFullPackageExport::PARTS]))->assertOk());
        $this->assertContains('Package_CA_2027-02/Registre_factures_2027-02_VIDE.txt', $all);
        $this->assertContains('Package_CA_2027-02/Dossier_Comptable_2027-02.xlsx', $all);
        $this->assertContains('Package_CA_2027-02/Situation_fin_de_mois_2027-02.xlsx', $all);
        $this->assertEmpty(array_filter($all, fn ($n) => str_ends_with($n, '.pdf')));

        $this->get(route('finance.accounting-package', ['month' => '2027-02']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.gross', '0.0000')->where('summary.net', '0.0000')->where('documents.referenced', 0));
        $this->get(route('finance.accounting-package.export', ['month' => '2027-02', 'parts' => ['dossier', 'invoice_register']]))->assertOk();
        $full = app(FinanceCaEncaisseFullPackageExport::class)->build($this->org, FinancePeriod::fromMonth('2027-02'), null);
        $this->assertFileExists($full['path']);
        @unlink($full['path']);
    }

    public function test_invoice_register_part_is_a_workbook_when_populated_and_never_breaks_other_parts_when_empty(): void
    {
        $generator = \Mockery::mock(PdfGenerator::class);
        $generator->shouldReceive('generate')->andReturn('%PDF-1.4 fake');
        $this->app->instance(PdfGenerator::class, $generator);

        $order = $this->order('800.0000');
        $this->recordPayment($this->owner, $order, $this->bank, '800.0000', ['payment_date' => '2026-11-04', 'method' => 'bank_transfer']);
        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order, ['invoice_date' => '2026-11-04']));

        $populated = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['invoice_register', 'invoices_pdf', 'dossier']]))->assertOk());
        $this->assertContains('Package_CA_2026-11/Registre_factures_2026-11.xlsx', $populated);
        $this->assertNotContains('Package_CA_2026-11/Registre_factures_2026-11_VIDE.txt', $populated);
        $this->assertNotEmpty(array_filter($populated, fn ($n) => str_ends_with($n, '.pdf')), $invoice->invoice_number);

        $empty = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2026-10', 'parts' => ['invoice_register', 'dossier']]))->assertOk());
        $this->assertContains('Package_CA_2026-10/Registre_factures_2026-10_VIDE.txt', $empty);
        $this->assertContains('Package_CA_2026-10/Dossier_Comptable_2026-10.xlsx', $empty);
    }

    public function test_refund_only_month_and_store_scope_are_honoured_by_the_personalized_export(): void
    {
        $order = $this->order('600.0000');
        $payment = $this->recordPayment($this->owner, $order, $this->bank, '600.0000', ['payment_date' => '2026-10-10', 'method' => 'bank_transfer']);
        $this->travelTo(Carbon::parse('2026-11-12 10:00:00', 'Africa/Casablanca'));
        app(RefundPaymentAction::class)->execute($this->owner, $payment, $order, 'Annulation', $this->cash->id, 'cash');
        $otherStore = $this->createStore($this->org, $this->owner, 'Rabat');

        $this->get(route('finance.accounting-package', ['month' => '2026-11']))->assertInertia(fn (Assert $page) => $page
            ->where('summary.gross', '0.0000')->where('summary.refunds', '600.0000')->where('summary.net', '-600.0000'));
        $names = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['dossier']]))->assertOk());
        $this->assertContains('Package_CA_2026-11/Dossier_Comptable_2026-11.xlsx', $names);

        // The selected store scopes the page; another store of the same organization sees nothing.
        $this->get(route('finance.accounting-package', ['month' => '2026-11', 'store_id' => $otherStore->id]))->assertInertia(fn (Assert $page) => $page
            ->where('summary.refunds', '0.0000')->where('storeId', $otherStore->id)->where('period', '2026-11'));
        $this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'store_id' => 999999, 'parts' => ['dossier']]))->assertNotFound();
    }

    public function test_package_page_previews_and_every_individual_download_follow_their_existing_permissions(): void
    {
        $links = [
            'finance.accounting-package' => [],
            'finance.ca-encaisse.export.dossier' => [],
            'finance.ca-encaisse.export.xlsx' => [],
            'finance.ca-encaisse.export.pdf' => ['orientation' => 'landscape'],
            'finance.ca-encaisse.export.full-package' => [],
            'finance.invoices.export.xlsx' => [],
            'finance.invoices.export.pdf' => [],
            'finance.invoices.export.zip' => [],
        ];
        $member = function (array $permissions) {
            $user = User::factory()->create();
            $this->addOrganizationMember($this->org, $user, $permissions, 'active', 'R'.Str::random(6));
            $this->addStoreMember($this->store, $user);
            $this->activate($user, $this->org, $this->store);

            return $user;
        };
        $viewOnly = $member(['finance.view']);
        $exportOnly = $member(['finance.export']);
        $none = $member(['sales_orders.view']);
        foreach ($links as $name => $extra) {
            foreach ([$viewOnly, $none] as $user) {
                $this->actingAs($user)->get(route($name, ['month' => '2026-11'] + $extra))->assertForbidden();
            }
        }
        // finance.export alone: the package page and the package exports; registers keep requiring finance.view too.
        foreach (['finance.accounting-package', 'finance.ca-encaisse.export.dossier', 'finance.ca-encaisse.export.xlsx'] as $name) {
            $this->assertNotSame(403, $this->actingAs($exportOnly)->get(route($name, ['month' => '2026-11']))->getStatusCode(), $name);
        }
        foreach (['finance.invoices.export.xlsx', 'finance.invoices.export.pdf', 'finance.invoices.export.zip'] as $name) {
            $this->actingAs($exportOnly)->get(route($name, ['month' => '2026-11']))->assertForbidden();
        }
        $this->actingAs($exportOnly)->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['invoice_register']]))->assertForbidden();
    }
}
