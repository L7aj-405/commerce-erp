<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\Customers\ManageCustomerOpeningBalanceAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Services\Dashboards\ExecutiveDashboardService;
use App\Services\Finance\CustomerCollectionForecast;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\CustomerProfitabilityReport;
use App\Services\Finance\Export\FinanceAccountantWorkbookExport;
use App\Services\Finance\Export\FinanceCaEncaisseExcelExport;
use App\Services\Finance\Export\FinanceMonthlySituationExcelExport;
use App\Services\Finance\Export\FinanceSituationExcelExport;
use App\Services\Finance\FinanceBillingReconciliation;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinanceMonthlyReportService;
use App\Services\Finance\FinancePeriod;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SimpleXMLElement;
use Tests\Support\InvoiceRegisterTestCase;
use ZipArchive;

/**
 * UX-R11 — amounts of different currencies are never added, converted or relabelled: aggregates stay one figure per currency,
 * reconcile with the underlying records, and every spreadsheet cell is formatted in the currency of its own record.
 */
class MultiCurrencyIntegrityTest extends InvoiceRegisterTestCase
{
    private ?FinancialAccount $euroAccount = null;

    private function euroAccount(): FinancialAccount
    {
        return $this->euroAccount ??= $this->createFinancialAccount($this->org, ['name' => 'Banque EUR', 'code' => 'BQEUR', 'currency_code' => 'EUR']);
    }

    private function sale(string $amount, string $currency, ?Store $store = null, string $date = '2026-11-05'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $store ?? $this->store, null, ['sale_date' => $date, 'currency_code' => $currency]);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $amount]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    private function billed(SalesOrder $order): Invoice
    {
        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order));

        return $this->alter($invoice, ['invoice_number' => 'F-'.Str::random(8), 'invoice_date' => '2026-11-10', 'due_date' => '2026-12-10']);
    }

    private function receive(SalesOrder $order, string $amount): void
    {
        $account = $order->currency_code === 'EUR' ? $this->euroAccount() : $this->cash;
        $this->recordPayment($this->owner, $order, $account, $amount, ['payment_date' => '2026-11-20']);
    }

    /** @return array{0: SalesOrder, 1: SalesOrder} */
    private function mixedMonth(): array
    {
        $mad = $this->sale('34650.0000', 'MAD');
        $eur = $this->sale('2500.0000', 'EUR');
        $this->billed($mad);
        $this->billed($eur);
        $this->receive($mad, '10000.0000');
        $this->receive($eur, '700.0000');

        return [$mad, $eur];
    }

    private function period(): FinancePeriod
    {
        return FinancePeriod::fromMonth('2026-11');
    }

    private function situation(?Store $store = null): array
    {
        return app(FinanceMonthlyReportService::class)->situation($this->org, $this->period(), $store);
    }

    public function test_a_dirham_only_organization_keeps_plain_figures(): void
    {
        $order = $this->sale('1000.0000', 'MAD');
        $this->billed($order);
        $this->receive($order, '400.0000');

        $s = $this->situation();

        $this->assertSame('1000.0000', $s['ventes']);
        $this->assertSame('1000.0000', $s['facturation']);
        $this->assertSame('400.0000', $s['net_encaisse']);
        $this->assertSame('600.0000', $s['creances_fin']);
        $this->assertSame('400.0000', app(FinanceCustomerMovementRegister::class)->totals($this->org, $this->period(), null)['net']);
    }

    public function test_a_euro_only_organization_is_never_presented_as_dirhams(): void
    {
        $order = $this->sale('2500.0000', 'EUR');
        $this->billed($order);
        $this->receive($order, '700.0000');

        $s = $this->situation();

        $this->assertSame(['EUR' => '2500.0000'], $s['ventes']);
        $this->assertSame(['EUR' => '700.0000'], $s['encaissements']);
        $this->assertSame(['EUR' => '1800.0000'], $s['creances_fin']);
    }

    public function test_monthly_figures_stay_separate_per_currency_and_reconcile_with_the_records(): void
    {
        $this->mixedMonth();

        $s = $this->situation();

        $this->assertSame(['EUR' => '2500.0000', 'MAD' => '34650.0000'], $s['ventes']);
        $this->assertSame(['EUR' => '2500.0000', 'MAD' => '34650.0000'], $s['facturation']);
        $this->assertSame(['EUR' => '700.0000', 'MAD' => '10000.0000'], $s['encaissements']);
        $this->assertSame(['EUR' => '1800.0000', 'MAD' => '24650.0000'], $s['creances_fin']);
        foreach (['EUR', 'MAD'] as $currency) {
            $this->assertSame(Decimal::normalize((string) DB::table('invoices')->where('currency_code', $currency)->sum('total_incl_tax')), $s['facturation'][$currency]);
            $this->assertSame(Decimal::normalize((string) DB::table('payments')->where('status', 'posted')->where('currency_code', $currency)->sum('amount')), $s['encaissements'][$currency]);
        }

        $totals = app(FinanceCustomerMovementRegister::class)->totals($this->org, $this->period(), null);
        $this->assertSame(['EUR' => '700.0000', 'MAD' => '10000.0000'], $totals['net']);
        $this->assertSame(['EUR', 'MAD'], collect($totals['by_account'])->pluck('currency_code')->sort()->values()->all());

        $vat = app(FinanceBillingReconciliation::class)->forPage($this->org, $this->period(), null);
        $this->assertSame(['EUR' => '2500.0000', 'MAD' => '34650.0000'], collect($vat['by_currency'])->mapWithKeys(fn ($r) => [$r['currency'] => $r['net']['ttc']])->all());
    }

    public function test_credit_notes_and_refunds_stay_in_their_own_currency(): void
    {
        $this->mixedMonth();
        $invoice = $this->returnableInvoice('F-RET');
        $this->pay($invoice, '200.0000');
        $this->creditUnits($invoice, '1.0000');

        $s = $this->situation();

        $this->assertSame('100.0000', $s['avoirs']['MAD']);
        $this->assertSame('0.0000', $s['avoirs']['EUR']);
        $this->assertSame(['EUR' => '2500.0000', 'MAD' => '34750.0000'], $s['facturation']);
        $this->assertSame(['EUR' => '2500.0000', 'MAD' => '34750.0000'], $s['ventes_nettes']);
    }

    public function test_store_and_organization_boundaries_are_preserved(): void
    {
        $this->mixedMonth();
        $other = $this->createStore($this->org, $this->owner, 'Rabat');
        $this->sale('90.0000', 'EUR', $other);

        $this->assertSame(['EUR' => '90.0000'], $this->situation($other)['ventes']);
        $this->assertSame(['EUR' => '2590.0000', 'MAD' => '34650.0000'], $this->situation()['ventes']);

        $stranger = $this->createOrganization($this->owner, 'Autre société');
        $s = app(FinanceMonthlyReportService::class)->situation($stranger, $this->period(), null);
        $this->assertSame('0.0000', $s['ventes']);
    }

    public function test_pages_and_dashboards_receive_one_figure_and_one_series_per_currency(): void
    {
        $this->mixedMonth();

        $package = $this->get(route('finance.accounting-package', ['month' => '2026-11']))->assertOk()->viewData('page')['props'];
        $this->assertSame(['EUR' => '700.0000', 'MAD' => '10000.0000'], $package['summary']['net']);

        $dashboard = app(ExecutiveDashboardService::class)->finance($this->org, $this->period(), null);
        $this->assertSame(['EUR' => '700.0000', 'MAD' => '10000.0000'], $dashboard['primary']['net_collections']);
        $this->assertSame(['EUR', 'MAD'], array_column($dashboard['charts']['sales_vs_collections'], 'currency'));

        $overview = $this->get(route('finance.clients.overview', ['month' => '2026-11']))->assertOk()->viewData('page')['props']['dashboard'];
        $this->assertSame(['EUR' => '2500.0000', 'MAD' => '34650.0000'], $overview['flows']['sales_ht']);
        $this->assertSame(['EUR', 'MAD'], array_column($overview['trend'], 'currency'));
    }

    public function test_profitability_never_subtracts_dirham_costs_from_another_currency(): void
    {
        // Profitability reads catalogue lines (they carry the cost snapshot), so sell a product in each currency.
        $warehouse = $this->createWarehouse($this->org, 'Dépôt');
        $variant = $this->createProduct($this->org, 'Lampe', 'LMP-1', ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($this->owner, $this->org, $warehouse, $variant, '100.0000');
        $customer = $this->createCustomer($this->org, 'Client EUR rentabilité');
        foreach (['MAD' => '3.0000', 'EUR' => '2.0000'] as $currency => $quantity) {
            $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => '2026-11-05', 'currency_code' => $currency]);
            $this->addCatalogLine($this->owner, $order, $variant, $warehouse, ['quantity' => $quantity, 'unit_price_excl_tax' => '100.0000']);
            app(ConfirmSalesOrderAction::class)->execute($this->owner, $order);
        }

        $report = app(CustomerProfitabilityReport::class)->build($this->org, '2026-11-01', '2026-11-30', null);

        $this->assertNull($report['totals']);
        $this->assertSame('200.0000', $report['totals_by_currency']['EUR']['revenue']);
        $this->assertNull($report['totals_by_currency']['EUR']['margin']);
        $this->assertSame('300.0000', $report['totals_by_currency']['MAD']['revenue']);
        $this->assertSame(['EUR', 'MAD'], collect($report['rows'])->pluck('currency_code')->sort()->values()->all());
    }

    public function test_the_accountant_workbook_formats_every_amount_in_the_currency_of_its_record(): void
    {
        $this->mixedMonth();
        // The first financial account is the dirham cash box: it must not decide any other record's currency.
        $sheets = $this->workbook(app(FinanceAccountantWorkbookExport::class)->build($this->org, $this->period(), null));

        foreach ($sheets as $name => $rows) {
            foreach ($rows as $row) {
                foreach ($row as [$value, $format]) {
                    $this->assertNotSame('37150', $value, "{$name}: currencies were added");
                    if (in_array((float) $value, [2500.0, 700.0, 1800.0], true) && $format !== null) {
                        $this->assertStringContainsString('EUR', $format, "{$name}: {$value}");
                    }
                    if (in_array((float) $value, [34650.0, 10000.0, 24650.0], true) && $format !== null) {
                        $this->assertStringContainsString('MAD', $format, "{$name}: {$value}");
                    }
                }
            }
        }
        $labels = fn (string $sheet) => array_map(fn (array $row) => (string) ($row[0][0] ?? ''), $sheets[$sheet]);
        $this->assertContains('TOTAL EUR', $labels('Mouvements clients'));
        $this->assertContains('TOTAL MAD', $labels('Mouvements clients'));
        $this->assertContains('Facturation nette du mois (TTC) — EUR', $labels('Factures et avoirs'));
        $this->assertSame('Devise', end($sheets['Factures et avoirs'][0])[0]);
    }

    public function test_the_other_monthly_workbooks_keep_numeric_cells_and_name_currencies(): void
    {
        $this->mixedMonth();

        $ca = $this->workbook(app(FinanceCaEncaisseExcelExport::class)->build($this->org, $this->period(), null));
        $formats = $this->formatsByValue($ca);
        $this->assertStringContainsString('EUR', $formats['700'] ?? '');
        $this->assertStringContainsString('DH', $formats['10000'] ?? '');
        $this->assertArrayNotHasKey('10700', $formats);

        $situation = $this->workbook(app(FinanceSituationExcelExport::class)->build($this->org, $this->period(), null));
        $this->assertSame('Devise', end($situation['Ventes'][0])[0]);
        $this->assertArrayNotHasKey('37150', $this->formatsByValue($situation));

        $monthEnd = $this->workbook(app(FinanceMonthlySituationExcelExport::class)->build($this->org, $this->period(), null, []));
        $this->assertArrayHasKey('Situation', $monthEnd);
    }

    public function test_the_forecast_states_what_is_contractually_overdue_but_expected_later(): void
    {
        $order = $this->sale('1000.0000', 'MAD', null, '2026-11-01');
        $customer = $this->createCustomer($this->org, 'Client prévision');
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => '2026-11-20', 'customer_id' => $customer->id]);
        $today = Carbon::parse('2026-11-30');
        $forecast = app(CustomerCollectionForecast::class);

        $this->assertSame([], $forecast->build($this->org, null, $today)['rescheduled_overdue']);

        DB::table('customer_payment_promises')->insert(['organization_id' => $this->org->id, 'customer_id' => $customer->id, 'sales_order_id' => $order->id, 'amount' => '600.0000',
            'currency_code' => 'MAD', 'promised_date' => '2026-12-02', 'status' => 'open', 'created_by_user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $plan = $forecast->build($this->org, null, $today);

        $this->assertSame(['MAD' => '600.0000'], $plan['rescheduled_overdue']);
        $this->assertSame('400.0000', $plan['by_currency']['MAD']['overdue']);
        $this->assertSame('600.0000', $plan['by_currency']['MAD']['w1']);
    }

    public function test_a_customer_without_documents_keeps_the_currency_of_its_balances(): void
    {
        $record = fn ($customer, string $amount, string $currency, string $reference) => app(ManageCustomerOpeningBalanceAction::class)
            ->record($this->owner, $customer, ['effective_date' => '2026-11-01', 'amount' => $amount, 'currency_code' => $currency, 'reference' => $reference, 'reason' => 'Reprise']);
        $euro = $this->createCustomer($this->org, 'Ouverture EUR');
        $record($euro, '90.0000', 'EUR', 'REP-EUR');
        $both = $this->createCustomer($this->org, 'Ouverture deux devises');
        $record($both, '40.0000', 'EUR', 'REP-E2');
        $record($both, '500.0000', 'MAD', 'REP-M2');

        $positions = app(CustomerFinancialPositionService::class)->forCustomers($this->org, [$euro->id, $both->id], $this->owner);

        $this->assertSame('EUR', $positions[$euro->id]['currency_code']);
        $this->assertSame('90.0000', $positions[$euro->id]['total_to_collect']);
        $this->assertTrue($positions[$both->id]['mixed_currency']);
        $this->assertNull($positions[$both->id]['total_to_collect']);
        $this->assertNull($positions[$both->id]['opening_balance']);
        $this->assertSame('40.0000', $positions[$both->id]['by_currency']['EUR']['total_to_collect']);
        $this->assertSame('500.0000', $positions[$both->id]['by_currency']['MAD']['total_to_collect']);
    }

    /**
     * Reads a generated XLSX file itself.
     *
     * @return array<string, list<list<array{0: string, 1: ?string}>>> sheet name => rows of [value, number format]
     */
    private function workbook(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx_test_');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = fn (string $name): ?SimpleXMLElement => ($content = $zip->getFromName($name)) === false ? null : simplexml_load_string($content);

        $styles = $xml('xl/styles.xml');
        $codes = [];
        foreach ($styles->numFmts->numFmt ?? [] as $format) {
            $codes[(string) $format['numFmtId']] = (string) $format['formatCode'];
        }
        $formats = [];
        foreach ($styles->cellXfs->xf as $xf) {
            $formats[] = $codes[(string) $xf['numFmtId']] ?? null;
        }
        $strings = [];
        foreach ($xml('xl/sharedStrings.xml')->si ?? [] as $si) {
            $strings[] = (string) $si->t;
        }

        $sheets = [];
        $index = 1;
        foreach ($xml('xl/workbook.xml')->sheets->sheet as $sheet) {
            $rows = [];
            foreach ($xml('xl/worksheets/sheet'.$index++.'.xml')->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $cell) {
                    $value = match ((string) $cell['t']) {
                        's' => $strings[(int) $cell->v] ?? '',
                        'inlineStr' => (string) $cell->is->t,
                        default => (string) $cell->v,
                    };
                    $cells[] = [$value, $formats[(int) $cell['s']] ?? null];
                }
                $rows[] = $cells;
            }
            $sheets[(string) $sheet['name']] = $rows;
        }
        $zip->close();
        @unlink($path);

        return $sheets;
    }

    /** @return array<string, string> numeric cell value => its number format */
    private function formatsByValue(array $sheets): array
    {
        $out = [];
        foreach ($sheets as $rows) {
            foreach ($rows as $row) {
                foreach ($row as [$value, $format]) {
                    if (is_numeric($value)) {
                        $out[(string) (float) $value] = (string) $format;
                    }
                }
            }
        }

        return $out;
    }
}
