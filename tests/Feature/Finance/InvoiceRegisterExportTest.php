<?php

namespace Tests\Feature\Finance;

use App\Contracts\PdfGenerator;
use App\Models\DocumentStampApposition;
use App\Models\User;
use App\Services\Finance\Export\FinanceInvoiceRegisterPdfExport;
use App\Services\Finance\Export\FinanceInvoiceRegisterZipExport;
use App\Services\Finance\Export\InvoiceRegisterColumns;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\InvoiceRegisterFilters;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Tests\Support\InvoiceRegisterTestCase;
use ZipArchive;

/** FC-03.1: the XLSX, PDF report and official-PDF ZIP of the filtered invoice register. */
class InvoiceRegisterExportTest extends InvoiceRegisterTestCase
{
    private function filters(?string $status = null, ?string $search = null): InvoiceRegisterFilters
    {
        return new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null, search: $search, status: $status);
    }

    /** @return array{rows: list<list<mixed>>, xml: string, filename: string} */
    private function workbook(array $query = []): array
    {
        $response = $this->get(route('finance.invoices.export.xlsx', $query + ['month' => '2026-11']))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $filename = (string) $response->headers->get('Content-Disposition');
        @unlink($path);

        return compact('rows', 'xml', 'filename');
    }

    /** @return array{list<list<mixed>>, list<list<mixed>>} data rows and totals rows below the header */
    private function sections(array $rows): array
    {
        $header = array_search('N° facture', array_map(fn ($row) => $row[0] ?? null, $rows), true);
        $data = $totals = [];
        foreach (array_slice($rows, $header + 1) as $row) {
            $first = (string) ($row[0] ?? '');
            if (str_starts_with($first, 'Totaux')) {
                $totals[] = $row;
            } elseif ($first !== '') {
                $data[] = $row;
            }
        }

        return [$data, $totals];
    }

    private function html(array $query = []): string
    {
        $this->get(route('finance.invoices.export.pdf', $query + ['month' => '2026-11']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        return end($this->renderer->calls)['html'];
    }

    /** @return list<string> */
    private function headings(string $html): array
    {
        preg_match_all('/<th [^>]*>(.*?)<\/th>/u', $html, $matches);

        return array_map(fn (string $text) => html_entity_decode($text), $matches[1]);
    }

    /** @return array<string, string> entry name => content */
    private function archive(array $query = []): array
    {
        $response = $this->get(route('finance.invoices.export.zip', $query + ['month' => '2026-11']))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $entries;
    }

    private function temporaryDirectories(): array
    {
        return glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'finance-register-zip'.DIRECTORY_SEPARATOR."org{$this->org->id}-*") ?: [];
    }

    public function test_export_routes_stay_rate_limited(): void
    {
        foreach (['xlsx', 'pdf', 'zip'] as $format) {
            $this->assertContains('throttle:10,1', app('router')->getRoutes()->getByName('finance.invoices.export.'.$format)->gatherMiddleware());
        }
    }

    // --- XLSX ---------------------------------------------------------------------------------------------------

    public function test_xlsx_contains_every_matching_invoice_with_twelve_typed_columns_and_exact_totals(): void
    {
        $paid = $this->invoice(['invoice_number' => '0001', 'customer_company' => '=HYPERLINK("http://evil.test")'], '1000.0000');
        $this->pay($paid, '400.0000');
        for ($i = 0; $i < 31; $i++) {
            $this->invoice(['due_date' => $i === 0 ? null : '2026-12-10'], '10.1000');
        }

        $book = $this->workbook();
        $this->assertStringContainsString('Facturation_2026-11.xlsx', $book['filename']);
        $this->assertSame('Atlas Distribution', $book['rows'][0][0]);
        [$data, $totals] = $this->sections($book['rows']);
        $this->assertCount(32, $data, 'every page of the register, not the first');
        $this->assertContains(array_values(array_column(InvoiceRegisterColumns::all(), 'label')), $book['rows']);

        $row = collect($data)->firstWhere(0, '0001');
        $this->assertSame('0001', $row[0], 'the invoice number stays text');
        $this->assertInstanceOf(DateTimeInterface::class, $row[1]);
        $this->assertSame('2026-11-10', $row[1]->format('Y-m-d'));
        $this->assertSame('2026-12-10', $row[3]->format('Y-m-d'));
        $this->assertSame('\'=HYPERLINK("http://evil.test")', $row[2]);
        $this->assertStringNotContainsString('<f>', $book['xml'], 'no formula cell');
        foreach (range(4, 10) as $column) {
            $this->assertTrue(is_int($row[$column]) || is_float($row[$column]), "column {$column} is numeric");
        }
        $this->assertEquals(1000, $row[6]);
        $this->assertEquals(400, $row[9]);
        $this->assertEquals(600, $row[10]);
        $this->assertSame('Partiellement réglée', $row[11]);

        $this->assertCount(1, $totals);
        $this->assertSame('Totaux MAD', $totals[0][0]);
        $this->assertEquals(1313.1, $totals[0][6]);
        $this->assertEquals(400, $totals[0][9]);
        $this->assertEquals(913.1, $totals[0][10]);
        $this->assertStringContainsString('<autoFilter ref="A', $book['xml']);
        $this->assertStringContainsString('state="frozen"', $book['xml']);
    }

    public function test_xlsx_follows_the_filters_separates_currencies_and_signs_credit_notes_like_the_register(): void
    {
        $this->invoice(['invoice_number' => 'MAD-1'], '100.0000');
        $this->invoice(['invoice_number' => 'EUR-1', 'currency_code' => 'EUR'], '50.0000');
        $credited = $this->returnableInvoice('CREDIT');
        $this->creditUnits($credited, '1.0000');

        [$data, $totals] = $this->sections($this->workbook()['rows']);
        $this->assertSame(['Totaux EUR', 'Totaux MAD'], array_column($totals, 0), 'currencies are never added together');
        $this->assertEquals(50, $totals[0][6]);
        $row = collect($data)->firstWhere(0, 'CREDIT');
        $this->assertLessThan(0, $row[7], 'credit notes reduce, as on screen');
        $this->assertEquals($row[6] + $row[7], $row[8]);

        $book = $this->workbook(['search' => 'EUR-']);
        [$filtered] = $this->sections($book['rows']);
        $this->assertSame(['EUR-1'], array_column($filtered, 0));
        $this->assertContains(['Recherche', 'EUR-'], array_map(fn ($line) => array_slice($line, 0, 2), $book['rows']));
    }

    public function test_an_empty_selection_produces_no_file_in_any_format(): void
    {
        $this->invoice();
        foreach (['xlsx', 'pdf', 'zip'] as $format) {
            $this->getJson(route('finance.invoices.export.'.$format, ['month' => '2026-11', 'search' => 'inexistant']))
                ->assertUnprocessable()->assertJsonPath('message', 'Aucune facture ne correspond aux filtres sélectionnés.');
        }
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'finance_clients.invoice_register_exported')->count());
    }

    // --- PDF ----------------------------------------------------------------------------------------------------

    public function test_pdf_default_columns_landscape_totals_and_configured_branding_only(): void
    {
        $this->recordPdfRendering();
        $settings = $this->org->settings ?? [];
        $settings['document_profile'] = ['legal_name' => 'Atlas Distribution SARL', 'address' => '1 rue Fictive', 'tax_identifier' => '000111222', 'additional_identifiers' => [['label' => 'IF', 'value' => '998877']]];
        $this->org->settings = $settings;
        $this->org->save();
        $this->invoice(['customer_company' => '<script>alert(1)</script>', 'due_date' => '2026-12-24'], '1234.5000');

        $html = $this->html();

        $this->assertSame('landscape', $this->renderer->calls[0]['options']['orientation']);
        $this->assertTrue($this->renderer->calls[0]['options']['pageNumbers']);
        $this->assertSame(['N° facture', 'Date de facturation', 'Client', 'Montant HT', 'TVA', 'Montant TTC', 'Montant réglé', 'Reste à payer'], $this->headings($html));
        foreach (['RAPPORT DE FACTURATION', 'Atlas Distribution SARL', 'ICE : 000111222', 'IF : 998877', 'Totaux (MAD)', '1 234,50', 'Soldes arrêtés au</td><td class="value">30/11/2026', 'Novembre 2026'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['RC :', 'TP :', 'Tél :', '<img', '24/12/2026', '<script>', '<tfoot'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('Rapport_Facturation_2026-11.pdf', (string) $this->get(route('finance.invoices.export.pdf', ['month' => '2026-11']))->headers->get('Content-Disposition'));
    }

    public function test_pdf_custom_columns_keep_register_order_and_expose_nothing_excluded(): void
    {
        $this->recordPdfRendering();
        $invoice = $this->invoice([], '987.0000');
        $this->pay($invoice, '123.0000');

        $html = $this->html(['columns' => ['paid', 'number', 'customer', 'invoice_date'], 'orientation' => 'portrait']);
        $this->assertSame(['N° facture', 'Date de facturation', 'Client', 'Montant réglé'], $this->headings($html));
        $this->assertSame('portrait', $this->renderer->calls[0]['options']['orientation']);
        $this->assertStringContainsString('123,00', $html);
        $this->assertStringNotContainsString('987,00', $html, 'an excluded amount appears nowhere, totals included');
        $this->assertStringNotContainsString('864,00', $html);
        preg_match_all('/<th [^>]*width: ([\d.]+)%/', $html, $widths);
        $this->assertEqualsWithDelta(100, array_sum($widths[1]), 0.5, 'the chosen columns share the whole page');

        $without = $this->html(['columns' => ['number', 'ttc'], 'totals' => '0']);
        $this->assertStringNotContainsString('Totaux', $without);
        $this->assertSame(1, substr_count($without, '987,00'));

        // An amount in the first column still gets a labelled total.
        $amountFirst = $this->html(['columns' => ['ttc']]);
        $this->assertStringContainsString('<td colspan="1">Totaux (MAD)</td>', $amountFirst);
        $this->assertSame(2, substr_count($amountFirst, '987,00'));
        // No amount chosen: nothing to total.
        $this->assertStringNotContainsString('Totaux', $this->html(['columns' => ['number', 'customer']]));
    }

    public function test_pdf_refuses_unknown_empty_duplicate_or_illegible_selections(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $get = fn (array $query) => $this->getJson(route('finance.invoices.export.pdf', $query + ['month' => '2026-11']));

        $get(['columns' => ['number', 'seller_snapshot']])->assertUnprocessable()->assertJsonValidationErrors('columns.1');
        $get(['columns' => ['number', 'number']])->assertUnprocessable();
        $get(['columns' => ''])->assertUnprocessable()->assertJsonValidationErrors('columns');
        $get(['columns' => 'number'])->assertUnprocessable();
        $get(['orientation' => 'sideways'])->assertUnprocessable()->assertJsonValidationErrors('orientation');
        $get(['totals' => 'maybe'])->assertUnprocessable();
        $get(['columns' => InvoiceRegisterColumns::keys(), 'orientation' => 'portrait'])->assertUnprocessable()->assertJsonValidationErrors('columns');
        $this->assertSame([], $this->renderer->calls, 'nothing was rendered');

        $get(['columns' => InvoiceRegisterColumns::keys(), 'orientation' => 'landscape'])->assertOk();
        $get(['columns' => InvoiceRegisterColumns::defaults(), 'orientation' => 'portrait'])->assertOk();
    }

    public function test_pdf_refuses_more_rows_than_it_can_lay_out_and_never_truncates(): void
    {
        $register = Mockery::mock(FinanceInvoiceRegister::class);
        $register->shouldReceive('rows')->andReturn(Collection::range(1, FinanceInvoiceRegisterPdfExport::MAX_ROWS + 1));
        $this->app->instance(FinanceInvoiceRegister::class, $register);

        $this->getJson(route('finance.invoices.export.pdf', ['month' => '2026-11']))->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, (string) (FinanceInvoiceRegisterPdfExport::MAX_ROWS + 1)));
    }

    public function test_a_long_report_renders_on_several_pages_through_the_real_pdf_engine(): void
    {
        $this->invoice();
        $row = app(FinanceInvoiceRegister::class)->rows($this->org, $this->filters())->first();
        $export = app(FinanceInvoiceRegisterPdfExport::class);
        $html = $export->html($this->org, $this->filters(), collect(array_fill(0, 90, $row)), InvoiceRegisterColumns::defaults(), 'landscape', true, '2026-11-30');
        $bytes = app(PdfGenerator::class)->generate($html, ['pageNumbers' => true, 'orientation' => 'landscape']);

        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertGreaterThanOrEqual(2, preg_match_all('#/Type\s*/Page(?![s])#', $bytes));
        $this->assertStringContainsString('thead { display: table-header-group; }', $html);
        $this->assertSame(1, substr_count($html, 'Totaux (MAD)'));
    }

    // --- ZIP ----------------------------------------------------------------------------------------------------

    public function test_zip_holds_one_official_pdf_per_matching_invoice_and_no_credit_note(): void
    {
        $this->recordPdfRendering();
        $this->invoice(['invoice_number' => '001/2026']);
        $this->invoice(['invoice_number' => '002/2026', 'version' => 2]);
        $this->invoice(['invoice_number' => '001-2026', 'customer_company' => 'Collision']);
        $paid = $this->invoice(['invoice_number' => '../../etc']);
        $this->pay($paid, (string) $paid->total_incl_tax);
        $credited = $this->returnableInvoice('003/2026');
        $this->creditUnits($credited, '2.0000');
        foreach (['draft', 'cancelled', 'superseded'] as $status) {
            $this->invoice(['invoice_number' => strtoupper($status), 'status' => $status]);
        }
        $this->invoice(['invoice_number' => 'OCTOBER', 'invoice_date' => '2026-10-02']);
        $this->renderer->calls = [];

        $names = array_keys($this->archive());
        sort($names);

        $collision = DB::table('invoices')->where('invoice_number', '001-2026')->value('id');
        $expected = ['Facture_001-2026.pdf', "Facture_001-2026_{$collision}.pdf", 'Facture_002-2026_V2.pdf', 'Facture_003-2026.pdf', 'Facture_etc.pdf'];
        sort($expected);
        $this->assertSame($expected, $names);
        $this->assertCount(5, $this->renderer->calls, 'one separate document per invoice, nothing merged');
        foreach ($names as $name) {
            $this->assertStringNotContainsString('/', $name);
        }

        $this->assertSame(['Facture_etc.pdf'], array_keys($this->archive(['status' => 'paid'])), 'the ZIP follows the register filters');
        $this->assertSame([], $this->temporaryDirectories());
    }

    public function test_zip_renders_the_issued_snapshot_with_its_existing_stamp_and_modifies_nothing(): void
    {
        Storage::fake('local');
        $this->configureOrganizationStamp($this->org);
        $stamped = $this->invoice(['invoice_number' => 'STAMPED']);
        $this->post(route('invoices.stamp', $stamped))->assertRedirect();
        $this->invoice(['invoice_number' => 'PLAIN']);
        // The company renames itself after issuance: the official documents must not follow.
        $settings = $this->org->fresh()->settings ?? [];
        $settings['document_profile'] = ['legal_name' => 'RENAMED AFTER ISSUE'];
        DB::table('organizations')->where('id', $this->org->id)->update(['settings' => json_encode($settings)]);
        $this->recordPdfRendering();
        $snapshot = fn () => [DB::table('invoices')->orderBy('id')->get()->toJson(), DB::table('invoice_lines')->orderBy('id')->get()->toJson(),
            DocumentStampApposition::query()->orderBy('id')->get()->toJson(), DB::table('payments')->orderBy('id')->get()->toJson(), DB::table('invoice_families')->orderBy('id')->get()->toJson()];
        $before = $snapshot();

        $this->assertCount(2, $this->archive());

        $this->assertSame($before, $snapshot());
        $this->assertSame(1, DocumentStampApposition::query()->count());
        $documents = array_column($this->renderer->calls, 'html');
        $this->assertCount(2, $documents);
        foreach ($documents as $html) {
            $this->assertStringNotContainsString('RENAMED AFTER ISSUE', $html);
            $this->assertStringContainsString('Atlas Distribution', $html);
        }
        $this->assertNotSame(substr_count($documents[0], '<img'), substr_count($documents[1], '<img'), 'only the stamped invoice carries the stamp image');
    }

    public function test_zip_leaves_no_temporary_file_when_rendering_fails(): void
    {
        $this->invoice();
        $generator = Mockery::mock(PdfGenerator::class);
        $generator->shouldReceive('generate')->andThrow(new RuntimeException('boom'));
        $this->app->instance(PdfGenerator::class, $generator);

        try {
            app(FinanceInvoiceRegisterZipExport::class)->build($this->org, $this->filters());
            $this->fail('The failure must surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame([], $this->temporaryDirectories());
    }

    public function test_zip_is_refused_above_its_limit_instead_of_being_truncated(): void
    {
        $register = Mockery::mock(FinanceInvoiceRegister::class);
        $register->shouldReceive('ids')->andReturn(range(1, FinanceInvoiceRegisterZipExport::MAX_INVOICES + 1));
        $this->app->instance(FinanceInvoiceRegister::class, $register);

        $this->getJson(route('finance.invoices.export.zip', ['month' => '2026-11']))->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, (string) (FinanceInvoiceRegisterZipExport::MAX_INVOICES + 1)));
    }

    public function test_exports_never_contain_another_organizations_invoices_or_branding(): void
    {
        $this->recordPdfRendering();
        $this->invoice(['invoice_number' => 'MINE']);
        $foreignOwner = User::factory()->create();
        $foreign = $this->createOrganization($foreignOwner, 'Foreign Branding SA');
        $this->createStore($foreign, $foreignOwner, 'Foreign store');

        $this->assertStringNotContainsString('Foreign Branding SA', $this->html());
        $this->renderer->calls = [];
        $this->assertSame(['Facture_MINE.pdf'], array_keys($this->archive()));
    }
}
