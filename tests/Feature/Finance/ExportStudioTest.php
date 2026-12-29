<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Exports\ExportReportRegistry;
use App\Services\Exports\RtlText;
use App\Services\Finance\FinanceCaEncaisseService;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InvoiceRegisterTestCase;

/** EX-01: the Export Studio — one authorized dataset for preview, PDF and XLSX. */
class ExportStudioTest extends InvoiceRegisterTestCase
{
    /** @return array<string, array{string}> */
    public static function reports(): array
    {
        $cases = [];
        foreach (ExportReportRegistry::keys() as $key) {
            // PUR-06: needs an approved supplier invoice matched to a receipt; every template and format of this report is
            // exercised by ValuationExportsPur06Test.
            // PUR-07: the fixtures have no supplier return nor credit note; SupplierReturnExportsPur07Test covers both reports.
            // PUR-08: nor any supplier invoice, installment or supplier-linked payment; PurchaseReportsPur08Test covers the six.
            // INV-02: nor any stock movement, closing or count session; the inventory history tests cover these five.
            if (! in_array($key, ['purchase_price_differences', 'supplier_returns', 'supplier_credit_notes', 'purchase_journal', 'purchase_vat',
                'supplier_ledger', 'supplier_invoices', 'supplier_installment_plans', 'supplier_aging',
                'inventory_as_of', 'inventory_period_reconciliation', 'inventory_annual_comparison', 'inventory_period_snapshot', 'inventory_count_variances'], true)) {
                $cases[$key] = [$key];
            }
        }

        return $cases;
    }

    #[DataProvider('reports')]
    public function test_every_report_previews_and_downloads_in_both_formats(string $report): void
    {
        $this->everything();
        $options = $this->getJson("/exports/{$report}/options")->assertOk();

        foreach (['xlsx', 'pdf'] as $format) {
            foreach ($options->json("formats.{$format}.templates") as $template) {
                // The unbilled register opens on finalized sales only; the fixtures are still to be collected.
                $body = ['config' => $template['config'], 'filters' => $report === 'unbilled_orders' ? ['u_category' => 'all'] : []];
                $preview = $this->postJson("/exports/{$report}/preview", $body);
                $preview->assertOk();
                $download = $this->postJson("/exports/{$report}/download", $body);
                $download->assertOk();
                if ($format === 'pdf') {
                    $this->assertStringStartsWith('%PDF-', $preview->getContent(), "{$report} {$template['id']}");
                    $this->assertStringStartsWith('%PDF-', $download->getContent(), "{$report} {$template['id']}");

                    continue;
                }
                $sheet = $this->sheet($download);
                $columns = array_column($preview->json('columns'), 'label');
                $this->assertContains($columns, array_map(fn (array $row) => array_slice($row, 0, count($columns)), $sheet), "{$report} header row");
                $this->assertGreaterThan(0, $preview->json('records'), $report);
            }
        }
    }

    public function test_the_workbook_has_typed_cells_formula_safe_text_and_the_register_totals(): void
    {
        $first = $this->invoice(['customer_name' => '=HYPERLINK("http://evil")'], '1234.5678');
        $this->invoice([], '0.1000');
        $this->pay($first, '34.5678');

        $config = $this->config('xlsx', ['number', 'invoice_date', 'customer', 'ttc', 'paid', 'outstanding'], ['mode' => 'raw']);
        $sheet = $this->sheet($this->postJson('/exports/invoices/download', ['config' => $config])->assertOk());

        $this->assertSame(['N° facture', 'Date de facturation', 'Client', 'Montant TTC', 'Montant réglé', 'Reste à payer'], $sheet[0]);
        $this->assertCount(3, $sheet, 'raw data is the header and the rows only');
        $this->assertInstanceOf(\DateTimeInterface::class, $sheet[1][1]);
        $this->assertSame(1234.5678, $sheet[1][3]);
        $this->assertSame('\'=HYPERLINK("http://evil")', $sheet[1][2]);

        $preview = $this->postJson('/exports/invoices/preview', ['config' => ['mode' => 'professional'] + $config])->assertOk();
        $total = collect($preview->json('rows'))->firstWhere('kind', 'total')['cells'];
        $this->assertSame(['1 234,67', '34,57', '1 200,10'], array_map(fn (string $v) => preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $v), array_slice($total, 3)));
    }

    /** UAT-FIX-01 T29: the stock export's totals option produces totals (and per-warehouse subtotals) in PDF and XLSX. */
    public function test_stock_export_totals_are_real_in_both_formats(): void
    {
        $north = $this->createWarehouse($this->org, 'Dépôt Nord');
        $south = $this->createWarehouse($this->org, 'Dépôt Sud');
        $a = $this->createProduct($this->org, 'Stock Alpha', 'STK-A', ['default_sale_price' => '10.0000'])->variants->first();
        $b = $this->createProduct($this->org, 'Stock Beta', 'STK-B', ['default_sale_price' => '10.0000'])->variants->first();
        $this->openStock($this->owner, $this->org, $north, $a, '3.0000');
        $this->openStock($this->owner, $this->org, $north, $b, '4.0000');
        $this->openStock($this->owner, $this->org, $south, $a, '5.0000');
        $this->assertTrue(collect($this->getJson('/exports/inventory_stock/options')->assertOk()->json('columns'))->firstWhere('key', 'on_hand')['summable']);

        $columns = ['product', 'warehouse', 'on_hand', 'reserved', 'available'];
        $filters = ['search' => 'STK-'];
        $preview = collect($this->postJson('/exports/inventory_stock/preview', ['config' => $this->config('xlsx', $columns, ['subtotal_by' => 'warehouse']), 'filters' => $filters])->assertOk()->json('rows'));
        $this->assertSame(['7', '5'], $preview->where('kind', 'subtotal')->map(fn (array $row) => $row['cells'][2])->values()->all());
        $this->assertSame('12', $preview->firstWhere('kind', 'total')['cells'][2]);

        $sheet = $this->sheet($this->postJson('/exports/inventory_stock/download', ['config' => $this->config('xlsx', $columns), 'filters' => $filters])->assertOk());
        $total = collect($sheet)->first(fn (array $row) => ($row[0] ?? null) === 'Total');
        $this->assertNotNull($total, 'the workbook ends with a total row');
        $this->assertEquals([12, 0, 12], array_slice($total, 2, 3));

        $pdf = $this->pdfText($this->postJson('/exports/inventory_stock/download', ['config' => $this->config('pdf', $columns), 'filters' => $filters])->assertOk()->getContent());
        $this->assertStringContainsString($this->squash('Total'), $pdf);
        $this->assertStringContainsString('12', $pdf);

        // Unticked, nothing is added.
        $plain = collect($this->postJson('/exports/inventory_stock/preview', ['config' => $this->config('xlsx', $columns, ['totals' => false]), 'filters' => $filters])->json('rows'));
        $this->assertNull($plain->firstWhere('kind', 'total'));
    }

    public function test_a_payment_amount_appears_once_however_many_articles_were_sold(): void
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-01']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => '100.0000', 'product_name' => 'Chaise']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => '200.0000', 'product_name' => 'Table']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $this->recordPayment($this->owner, $order, $this->cash, '120.0000', ['payment_date' => '2026-11-05']);
        $this->recordPayment($this->owner, $order->fresh(), $this->cash, '180.0000', ['payment_date' => '2026-11-06']);

        $config = $this->config('xlsx', ['payment_date', 'designation', 'amount'], ['subtotal_by' => 'payment_date']);
        $preview = $this->postJson('/exports/collections/preview', ['config' => $config])->assertOk();

        $rows = collect($preview->json('rows'));
        $this->assertSame(['row', 'line', 'row', 'line'], $rows->whereIn('kind', ['row', 'line'])->pluck('kind')->values()->all());
        $this->assertSame(['', ''], $rows->where('kind', 'line')->map(fn (array $row) => $row['cells'][2])->values()->all());
        $this->assertCount(2, $rows->where('kind', 'subtotal'));
        $expected = app(FinanceCaEncaisseService::class)->total($this->org, FinancePeriod::fromMonth('2026-11'), null);
        $this->assertSame('300.0000', $expected);
        $this->assertSame('300,00', $rows->firstWhere('kind', 'total')['cells'][2]);
    }

    public function test_column_order_visibility_and_title_are_the_members_choice(): void
    {
        $this->invoice();
        $config = $this->config('xlsx', ['outstanding', 'number'], ['title' => 'Mon état', 'totals' => false]);

        $preview = $this->postJson('/exports/invoices/preview', ['config' => $config])->assertOk();

        $this->assertSame('Mon état', $preview->json('title'));
        $this->assertSame(['Reste à payer', 'N° facture'], array_column($preview->json('columns'), 'label'));
        $this->assertSame(['row'], array_column($preview->json('rows'), 'kind'));
    }

    public function test_unknown_columns_filters_and_reports_are_refused(): void
    {
        $this->invoice();
        $config = $this->config('xlsx', ['number']);

        $this->postJson('/exports/invoices/preview', ['config' => ['columns' => [['key' => 'cost_price', 'visible' => true]]] + $config])
            ->assertStatus(422)->assertJsonValidationErrors('columns');
        $this->postJson('/exports/invoices/preview', ['config' => $config, 'filters' => ['status' => 'whatever']])
            ->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson('/exports/invoices/preview', ['config' => $config, 'filters' => ['month' => '2026-13']])->assertStatus(422);
        $this->postJson('/exports/invoices/preview', ['config' => $config, 'filters' => ['month' => '2020-01']])
            ->assertStatus(422)->assertJsonValidationErrors('rows');
        $this->getJson('/exports/payroll/options')->assertNotFound();
    }

    public function test_each_report_requires_its_own_permissions(): void
    {
        $this->everything();
        $expected = [
            'finance' => ['collections', 'collection_movements', 'invoices', 'unbilled_orders', 'receivables_aging'],
            'month_end' => ['supplier_balances', 'supplier_obligations', 'disbursements'],
            // PUR-05: the condition ledger holds quantities only (no cost) and its export needs what its page needs.
            'inventory' => ['inventory_stock', 'inventory_movements', 'inventory_condition_ledger'],
        ];
        $members = [
            'finance' => $this->member(['finance.view', 'finance.export']),
            'month_end' => $this->member(['finance.monthly_situation.view', 'finance.monthly_situation.export']),
            'inventory' => $this->member(['inventory.view']),
        ];
        $viewer = $this->member(['finance.view', 'finance.monthly_situation.view', 'financial_accounts.view']);

        foreach ($members as $area => $member) {
            $this->activate($member, $this->org, $this->store);
            $this->actingAs($member);
            foreach (ExportReportRegistry::keys() as $key) {
                $status = $this->getJson("/exports/{$key}/options")->status();
                $this->assertSame(in_array($key, $expected[$area], true) ? 200 : 403, $status, "{$area} → {$key}");
            }
        }
        $this->activate($viewer, $this->org, $this->store);
        $this->actingAs($viewer);
        foreach (['invoices', 'supplier_balances', 'account_movements', 'inventory_stock'] as $key) {
            $this->postJson("/exports/{$key}/download", ['config' => ['format' => 'xlsx', 'columns' => []]])->assertForbidden();
        }
    }

    public function test_another_organizations_store_account_and_data_are_unreachable(): void
    {
        $this->invoice();
        $config = $this->config('xlsx', ['number']);
        $owner = User::factory()->create();
        $other = $this->createOrganization($owner, 'Autre société');
        $store = $this->createStore($other, $owner, 'Rabat');
        $account = $this->createFinancialAccount($other, ['name' => 'Coffre', 'code' => 'COFFRE']);

        $this->postJson('/exports/invoices/preview', ['config' => $config, 'filters' => ['store_id' => (string) $store->id]])->assertNotFound();
        $this->getJson('/exports/account_movements/options?filters[account]='.$account->id)->assertNotFound();

        $this->activate($owner, $other, $store);
        $this->actingAs($owner);
        $this->postJson('/exports/invoices/preview', ['config' => $config])->assertStatus(422)->assertJsonValidationErrors('rows');
    }

    public function test_templates_are_personal_and_the_last_configuration_is_restored(): void
    {
        $this->invoice();
        $config = $this->config('pdf', ['number', 'ttc'], ['orientation' => 'portrait', 'font_size' => 9]);

        $id = $this->postJson('/exports/invoices/templates', ['name' => 'Comptable', 'config' => $config])->assertCreated()->json('id');
        $this->postJson('/exports/invoices/templates', ['name' => 'Comptable', 'config' => $config])->assertStatus(422);
        $this->postJson('/exports/invoices/templates', ['name' => 'Rapport complet', 'config' => $config])->assertStatus(422);
        $this->putJson("/exports/invoices/templates/{$id}", ['name' => 'Cabinet', 'config' => ['orientation' => 'landscape'] + $config])
            ->assertOk()->assertJsonPath('name', 'Cabinet')->assertJsonPath('config.orientation', 'landscape');
        $this->postJson('/exports/invoices/download', ['config' => $config])->assertOk();

        $options = $this->getJson('/exports/invoices/options')->assertOk();
        $this->assertSame('pdf', $options->json('last_format'));
        $this->assertSame('portrait', $options->json('formats.pdf.last.orientation'));
        $this->assertSame(['Rapport complet', 'Rapport simplifié', 'Données brutes', 'Cabinet'], array_column($options->json('formats.pdf.templates'), 'name'));
        $this->assertCount(3, $options->json('formats.xlsx.templates'));
        $this->assertSame(1, AuditLog::query()->where('organization_id', $this->org->id)->where('event', 'report.exported')->count());

        $colleague = $this->member(['finance.view', 'finance.export']);
        $this->activate($colleague, $this->org, $this->store);
        $this->actingAs($colleague);
        $mine = $this->getJson('/exports/invoices/options')->assertOk();
        $this->assertCount(3, $mine->json('formats.pdf.templates'));
        $this->assertNull($mine->json('formats.pdf.last'));
        $this->putJson("/exports/invoices/templates/{$id}", ['name' => 'Volé'])->assertNotFound();
        $this->deleteJson("/exports/invoices/templates/{$id}")->assertNotFound();

        $this->activate($this->owner, $this->org, $this->store);
        $this->actingAs($this->owner);
        $this->deleteJson("/exports/invoices/templates/{$id}")->assertNoContent();
    }

    public function test_a_pdf_that_cannot_stay_legible_is_refused_instead_of_clipped(): void
    {
        $this->invoice([], '123456789.0000');
        $all = ['number', 'invoice_date', 'customer', 'due_date', 'ht', 'tva', 'ttc', 'credit_notes', 'net', 'paid', 'outstanding', 'status'];

        $this->postJson('/exports/invoices/preview', ['config' => $this->config('pdf', $all, ['orientation' => 'portrait', 'margin' => 25])])
            ->assertStatus(422)->assertJsonValidationErrors('columns');
        $this->postJson('/exports/invoices/preview', ['config' => $this->config('pdf', $all)])->assertOk();
    }

    public function test_arabic_text_is_rendered_in_pdf_and_kept_as_typed_in_excel(): void
    {
        $long = 'شركة الأطلس للتوزيع والخدمات التجارية بالدار البيضاء';
        $this->invoice(['customer_name' => 'محمد العلوي']);
        $this->invoice(['customer_name' => $long]);
        $columns = ['number', 'customer', 'ttc'];

        foreach (['professional', 'simple', 'raw'] as $mode) {
            $pdf = $this->pdfText($this->postJson('/exports/invoices/download', ['config' => $this->config('pdf', $columns, ['mode' => $mode, 'title' => 'تقرير الفواتير'])])->assertOk()->getContent());
            $this->assertStringContainsString($this->squash(RtlText::visual('محمد العلوي')), $pdf, $mode);
            // Every word of the long name is printed, wrapped or not.
            foreach (explode(' ', $long) as $word) {
                $this->assertStringContainsString(RtlText::visual($word), $pdf, $mode);
            }
        }
        $sheet = $this->sheet($this->postJson('/exports/invoices/download', ['config' => $this->config('xlsx', $columns, ['mode' => 'raw'])])->assertOk());
        $this->assertContains('محمد العلوي', array_column($sheet, 1));
        $this->assertContains($long, array_column($sheet, 1));
    }

    public function test_the_downloaded_files_hold_the_previewed_columns_filters_rows_and_totals(): void
    {
        $atlas = $this->invoice(['customer_name' => 'Atlas'], '1000.0000');
        $this->invoice(['customer_name' => 'Nadia'], '500.0000');
        $this->pay($atlas, '250.0000');
        $columns = ['outstanding', 'customer', 'number'];
        $filters = ['status' => 'partial'];

        $preview = $this->postJson('/exports/invoices/preview', ['config' => $this->config('xlsx', $columns), 'filters' => $filters])->assertOk();
        $sheet = $this->sheet($this->postJson('/exports/invoices/download', ['config' => $this->config('xlsx', $columns), 'filters' => $filters])->assertOk());
        $header = array_search(array_column($preview->json('columns'), 'label'), array_map(fn (array $row) => array_slice($row, 0, 3), $sheet), true);
        $body = array_slice($sheet, $header + 1);

        $this->assertSame(['Reste à payer', 'Client', 'N° facture'], array_column($preview->json('columns'), 'label'));
        $this->assertCount(count($preview->json('rows')), $body);
        $this->assertEquals([750, 'Atlas'], array_slice($body[0], 0, 2));
        $this->assertSame('Total MAD', $body[1][0]);
        $this->assertEquals(750, $body[2][0], 'the total is a number cell');
        $this->assertStringNotContainsString('Nadia', json_encode($sheet));

        $pdf = $this->pdfText($this->postJson('/exports/invoices/download', ['config' => $this->config('pdf', $columns), 'filters' => $filters])->assertOk()->getContent());
        foreach ($preview->json('rows') as $row) {
            foreach (array_filter($row['cells']) as $cell) {
                $this->assertStringContainsString($this->squash($cell), $pdf);
            }
        }
        $this->assertStringNotContainsString('Nadia', $pdf);
        $this->assertLessThan(strpos($pdf, $this->squash('Client')), strpos($pdf, $this->squash('Reste')));
    }

    public function test_the_pdf_limit_is_announced_and_never_truncates(): void
    {
        $this->assertSame(500, $this->getJson('/exports/inventory_movements/options')->assertOk()->json('limits.pdf.records'));
        $movement = (array) DB::table('inventory_movements')->first();
        if ($movement === []) {
            $this->returnableInvoice('FAC-2026-9001');
            $movement = (array) DB::table('inventory_movements')->first();
        }
        unset($movement['id']);
        $rows = [];
        for ($i = DB::table('inventory_movements')->count(); $i <= 500; $i++) {
            $rows[] = array_replace($movement, array_key_exists('uuid', $movement) ? ['uuid' => (string) Str::uuid()] : []);
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('inventory_movements')->insert($chunk);
        }

        $body = ['config' => $this->config('pdf', ['date', 'quantity'])];
        $body['config']['columns'] = [];
        foreach (['preview', 'download'] as $action) {
            $this->postJson("/exports/inventory_movements/{$action}", $body)->assertStatus(422)->assertJsonValidationErrors('rows');
        }
        $this->postJson('/exports/inventory_movements/download', ['config' => ['format' => 'xlsx', 'mode' => 'raw', 'columns' => []]])->assertOk();
    }

    public function test_saved_templates_survive_a_new_session_and_stay_inside_their_scope(): void
    {
        $this->invoice();
        foreach (['pdf', 'xlsx'] as $format) {
            $this->postJson('/exports/invoices/templates', ['name' => 'Mensuel', 'config' => $this->config($format, ['number'])])->assertCreated();
        }
        $this->post('/logout');
        $this->assertGuest();
        $this->activate($this->owner, $this->org, $this->store);
        $this->actingAs($this->owner);

        $options = $this->getJson('/exports/invoices/options')->assertOk();
        foreach (['pdf', 'xlsx'] as $format) {
            $this->assertContains('Mensuel', array_column($options->json("formats.{$format}.templates"), 'name'));
        }
        $this->assertCount(3, $this->getJson('/exports/receivables_aging/options')->json('formats.pdf.templates'));

        $other = $this->createOrganization($this->owner, 'Seconde société');
        $this->activate($this->owner, $other, $this->createStore($other, $this->owner, 'Fès'));
        $this->assertCount(3, $this->getJson('/exports/invoices/options')->assertOk()->json('formats.pdf.templates'));
    }

    public function test_the_supplier_filter_narrows_obligations_and_stays_in_the_organization(): void
    {
        $this->everything();
        $supplier = new Supplier;
        $supplier->organization_id = $this->org->id;
        $supplier->name = 'Fournisseur sans échéance';
        $supplier->save();
        $config = $this->config('xlsx', ['number']);

        $this->postJson('/exports/supplier_obligations/preview', ['config' => $config])->assertOk();
        $this->postJson('/exports/supplier_obligations/preview', ['config' => $config, 'filters' => ['supplier_id' => (string) $supplier->id]])
            ->assertStatus(422)->assertJsonValidationErrors('rows');

        $supplier->organization_id = $this->createOrganization(User::factory()->create(), 'Autre société')->id;
        $supplier->save();
        $this->postJson('/exports/supplier_obligations/preview', ['config' => $config, 'filters' => ['supplier_id' => (string) $supplier->id]])
            ->assertNotFound();
    }

    public function test_the_existing_export_urls_still_answer(): void
    {
        $this->invoice();

        $this->get('/finance/facturation/export/xlsx?month=2026-11')->assertOk();
        $this->get('/finance/facturation/export/pdf?month=2026-11')->assertOk();
        $this->get('/finance/ca-encaisse/export/dossier?month=2026-11')->assertOk();
    }

    /** The characters drawn by the PDF, in drawing order, without spaces (Dompdf writes UTF-16BE strings). */
    private function pdfText(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $text = '';
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            if ($content === false || ! str_contains($content, 'BT')) {
                continue;
            }
            preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\)/s', $content, $strings);
            foreach ($strings[1] as $string) {
                $bytes = preg_replace_callback('/\\\\(.)/s', fn (array $m) => $m[1] === 'r' ? "\r" : ($m[1] === 'n' ? "\n" : $m[1]), $string);
                $text .= mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
            }
        }

        return $this->squash($text);
    }

    private function squash(string $value): string
    {
        return preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value);
    }

    /** One row at least for every report. */
    private function everything(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, '40.0000');
        $returnable = $this->returnableInvoice('FAC-2026-9000')->salesOrder->fresh();
        // A real return held in quarantine: the source of the condition-ledger rows.
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $returnable, [[
            'sales_order_line_id' => $returnable->lines()->firstOrFail()->getKey(), 'quantity' => '1', 'disposition' => 'quarantine',
        ]], 'Contrôle qualité', 'restock', (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-12']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => '55.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $order);
        $customer = $this->createCustomer($this->org, 'Société Atlas');
        $debt = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => '2026-11-13']);
        $this->addCustomLine($this->owner, $debt, ['unit_price_excl_tax' => '75.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $debt);

        $obligation = app(ManageFinanceObligationAction::class)->create($this->owner, $this->org, [
            'category' => 'supplier', 'label' => 'Loyer dépôt', 'beneficiary_name' => 'Foncière Nord', 'due_date' => '2026-11-25',
            'planned_amount' => '500.0000', 'currency_code' => 'MAD',
        ]);
        app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->org, [
            'amount' => '200.0000', 'currency_code' => 'MAD', 'payment_date' => '2026-11-26', 'payment_method' => 'cash',
            'financial_account_id' => $this->cash->id, 'beneficiary_name' => 'Foncière Nord', 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['obligation_id' => $obligation->id, 'amount' => '200.0000']],
        ]);
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function config(string $format, array $columns, array $overrides = []): array
    {
        return $overrides + [
            'format' => $format, 'mode' => 'professional',
            'columns' => array_map(fn (string $key) => ['key' => $key, 'visible' => true], $columns),
        ];
    }

    /** @return list<list<mixed>> */
    private function sheet(TestResponse $response): array
    {
        $reader = new Reader;
        $reader->open($response->baseResponse->getFile()->getPathname());
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        return $rows;
    }
}
