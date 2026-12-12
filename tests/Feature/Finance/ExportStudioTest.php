<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\AuditLog;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Exports\ExportReportRegistry;
use App\Services\Finance\FinanceCaEncaisseService;
use App\Services\Finance\FinancePeriod;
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
            $cases[$key] = [$key];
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
            'inventory' => ['inventory_stock', 'inventory_movements'],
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

    public function test_arabic_text_is_refused_in_pdf_and_kept_in_excel(): void
    {
        $this->invoice(['customer_name' => 'محمد العلوي']);
        $columns = ['number', 'customer'];

        $this->postJson('/exports/invoices/preview', ['config' => $this->config('pdf', $columns)])->assertStatus(422)->assertJsonValidationErrors('content');
        $sheet = $this->sheet($this->postJson('/exports/invoices/download', ['config' => $this->config('xlsx', $columns, ['mode' => 'raw'])])->assertOk());
        $this->assertSame('محمد العلوي', $sheet[1][1]);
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

    /** One row at least for every report. */
    private function everything(): void
    {
        $invoice = $this->invoice();
        $this->pay($invoice, '40.0000');
        $this->returnableInvoice('FAC-2026-9000');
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
