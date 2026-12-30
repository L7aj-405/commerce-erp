<?php

namespace Tests\Feature\Finance;

use App\Contracts\PdfGenerator;
use App\Services\Finance\Export\FinanceUnbilledOrderExcelExport;
use App\Services\Finance\Export\FinanceUnbilledOrderPdfExport;
use App\Services\Finance\Export\UnbilledOrderColumns;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Mockery;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\UnbilledRegisterTestCase;
use ZipArchive;

/** FC-03.2: XLSX and PDF exports of the unbilled sales register. */
class UnbilledSalesRegisterExportTest extends UnbilledRegisterTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function url(string $format, array $query = []): string
    {
        return route('finance.invoices.unbilled.export.'.$format, $query + ['month' => '2026-11', 'u_category' => 'all']);
    }

    /** @return array{rows: list<list<mixed>>, parts: array<string, string>, filename: string} */
    private function workbook(array $query = []): array
    {
        $response = $this->get($this->url('xlsx', $query))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parts[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        return ['rows' => $rows, 'parts' => $parts, 'filename' => (string) $response->headers->get('Content-Disposition')];
    }

    private function html(array $query = []): string
    {
        $this->get($this->url('pdf', $query))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        return end($this->renderer->calls)['html'];
    }

    /** @return list<string> */
    private function headings(string $html): array
    {
        preg_match_all('/<th [^>]*>([^<]*)<\/th>/', $html, $matches);

        return array_map('html_entity_decode', $matches[1]);
    }

    public function test_excel_holds_every_selected_order_with_typed_cells_and_exact_totals(): void
    {
        $paid = $this->sale('1234.5000');
        DB::table('sales_orders')->where('id', $paid->id)->update(['customer_company' => '=HYPERLINK("http://example.test")']);
        $this->payOrder($paid, '1234.5000');
        $this->handOver($paid);
        $open = $this->sale('100.2500');
        $this->payOrder($open, '40.0000');

        $book = $this->workbook();

        $this->assertStringContainsString('Commandes_non_facturees_2026-11.xlsx', $book['filename']);
        $flat = collect($book['rows'])->map(fn (array $row) => implode('|', array_map(fn ($value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : (string) $value, $row)));
        foreach (['REGISTRE DES COMMANDES NON FACTURÉES', 'Atlas Distribution', 'Période de vente|Novembre 2026', 'Catégorie|Toutes', 'Nombre de commandes|2', 'Situation financière au|30/11/2026', 'Magasin|Tous les magasins'] as $text) {
            $this->assertTrue($flat->contains(fn (string $line) => str_contains($line, $text)), $text);
        }
        $header = $flat->search(fn (string $line) => str_starts_with($line, 'N° commande|'));
        $this->assertSame(array_column(UnbilledOrderColumns::all(), 'label'), $book['rows'][$header]);
        $columns = array_flip(array_keys(UnbilledOrderColumns::all()));
        $first = $book['rows'][$header + 1];
        $this->assertSame($paid->order_number, $first[$columns['number']]);
        $this->assertInstanceOf(DateTimeInterface::class, $first[$columns['sale_date']]);
        $this->assertSame('2026-11-20', $first[$columns['settlement_date']]->format('Y-m-d'));
        $this->assertEqualsWithDelta(1234.5, $first[$columns['collected']], 0.00001);
        $this->assertSame(10, (int) $first[$columns['age']]);
        $this->assertSame('Remise directe confirmée', $first[$columns['delivery_status']]);
        $this->assertStringStartsWith("'=", $first[$columns['customer']], 'never a formula');
        $this->assertSame('', (string) $book['rows'][$header + 2][$columns['settlement_date']]);

        $totals = collect($book['rows'])->first(fn (array $row) => ($row[0] ?? '') === 'Totaux MAD');
        $this->assertEqualsWithDelta(1334.75, $totals[$columns['ttc']], 0.00001);
        $this->assertEqualsWithDelta(1274.5, $totals[$columns['collected']], 0.00001);
        $this->assertEqualsWithDelta(60.25, $totals[$columns['outstanding']], 0.00001);

        $sheet = $book['parts']['xl/worksheets/sheet1.xml'];
        $this->assertStringContainsString('<autoFilter', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('paperSize="8"', $sheet);
        $this->assertMatchesRegularExpression('/_xlnm\.Print_Titles" localSheetId="0">(?:Registre|\'Registre\')!\$\d+:\$\d+</', $book['parts']['xl/workbook.xml']);
        $this->assertStringNotContainsString('<drawing', $sheet, 'no logo configured: the company name');

        $this->assertSame(1, DB::table('audit_logs')->where('event', 'finance_clients.unbilled_register_exported')->count());
    }

    public function test_exports_follow_the_page_filters_across_all_pages(): void
    {
        foreach (range(1, 32) as $index) {
            $this->sale('10.0000');
        }
        $paid = $this->sale('99.0000');
        $this->payOrder($paid, '99.0000');
        $this->recordPdfRendering();

        $book = $this->workbook(['u_category' => 'to_collect']);
        $this->assertSame(32, collect($book['rows'])->filter(fn (array $row) => str_starts_with((string) ($row[0] ?? ''), 'SO-'))->count());
        $html = $this->html(['u_category' => 'to_collect', 'columns' => ['number', 'outstanding']]);
        $this->assertSame(32, substr_count($html, '<td class="fixed" style="width'));
        $this->assertStringNotContainsString($paid->order_number, $html);
        $this->assertStringContainsString('320,00', $html);
    }

    public function test_pdf_prints_only_the_chosen_columns_with_the_company_logo(): void
    {
        $image = imagecreatetruecolor(200, 50);
        ob_start();
        imagepng($image);
        Storage::disk('public')->put('document-profiles/logo.png', (string) ob_get_clean());
        $settings = $this->org->settings ?? [];
        $settings['document_profile'] = ['legal_name' => 'Atlas Distribution SARL', 'logo_path' => 'document-profiles/logo.png'];
        $this->org->forceFill(['settings' => $settings])->save();
        $order = $this->sale('987.0000');
        $this->payOrder($order, '123.0000');
        $this->recordPdfRendering();

        $html = $this->html(['columns' => ['collected', 'number', 'delivery_status']]);
        $this->assertSame(['N° commande', 'Encaissé net', 'Livraison'], $this->headings($html));
        foreach (['REGISTRE DES COMMANDES NON FACTURÉES', 'Atlas Distribution SARL', '<img class="logo" src="data:image/png;base64,', '123,00', 'Totaux (MAD)', 'Non livrée'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('987,00', $html, 'a deselected amount appears nowhere');
        $this->assertStringNotContainsString('864,00', $html);
        $this->assertSame('landscape', end($this->renderer->calls)['options']['orientation']);
        $this->assertStringNotContainsString('Totaux', $this->html(['columns' => ['number', 'ttc'], 'totals' => '0']));
        $this->assertArrayHasKey('xl/media/logo.png', $this->workbook()['parts']);

        // A broken logo never fails an export.
        Storage::disk('public')->put('document-profiles/logo.png', 'not an image');
        $this->assertStringContainsString('<div class="company-heading">Atlas Distribution SARL</div>', $this->html());
        $this->assertArrayNotHasKey('xl/media/logo.png', $this->workbook()['parts']);
    }

    public function test_every_pdf_column_fits_landscape_and_impossible_selections_are_refused(): void
    {
        $this->recordPdfRendering();
        $order = $this->sale('1250000.0000');
        $this->payOrder($order, '1250000.0000');
        $this->handOver($order);
        $get = fn (array $query) => $this->getJson($this->url('pdf', $query));
        $all = array_keys(UnbilledOrderColumns::pdf());

        $get(['columns' => $all])->assertOk();
        $this->assertCount(count($all), $this->headings(end($this->renderer->calls)['html']));
        $this->assertStringContainsString('font-size: 6.3pt', end($this->renderer->calls)['html'], 'the dense layout');
        $get(['columns' => $all, 'orientation' => 'portrait'])->assertUnprocessable()->assertJsonValidationErrors('columns');
        $get(['columns' => ['number', 'customer', 'net'], 'orientation' => 'portrait'])->assertOk();
        $get(['columns' => ['number', 'refunds']])->assertUnprocessable()->assertJsonValidationErrors('columns.1');
        $get(['columns' => ['number', 'seller_snapshot']])->assertUnprocessable();
        $get(['columns' => ''])->assertUnprocessable()->assertJsonValidationErrors('columns');
    }

    public function test_a_long_report_renders_through_the_real_pdf_engine_and_arabic_is_refused(): void
    {
        $order = $this->sale('10.0000');
        $row = app(FinanceUnbilledOrderRegister::class)->selection($this->org, $this->filters())['rows']->first();
        $export = app(FinanceUnbilledOrderPdfExport::class);
        $html = $export->html($this->org, $this->filters(), collect(array_fill(0, 80, $row)), array_keys(UnbilledOrderColumns::pdf()), 'landscape', true, '2026-11-30');
        $bytes = app(PdfGenerator::class)->generate($html, ['pageNumbers' => true, 'orientation' => 'landscape']);
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertGreaterThanOrEqual(2, preg_match_all('#/Type\s*/Page(?![s])#', $bytes));
        $this->assertSame(1, substr_count($html, 'Totaux (MAD)'));

        DB::table('sales_orders')->where('id', $order->id)->update(['customer_name' => 'شركة الأطلس']);
        $this->getJson($this->url('pdf'))->assertUnprocessable()->assertJsonValidationErrors('content');
        $this->getJson($this->url('pdf', ['columns' => ['number', 'ttc']]))->assertOk();
        $this->workbook();
    }

    public function test_empty_oversized_and_invalid_selections_are_refused_not_truncated(): void
    {
        foreach (['xlsx', 'pdf'] as $format) {
            $this->getJson($this->url($format))->assertUnprocessable()->assertJsonPath('message', 'Aucune commande ne correspond aux filtres sélectionnés.');
            $this->getJson($this->url($format, ['u_category' => 'bogus']))->assertUnprocessable()->assertJsonValidationErrors('u_category');
            $this->getJson($this->url($format, ['u_date_from' => '2026-01-01']))->assertUnprocessable()->assertJsonValidationErrors('u_date_from');
        }
        foreach (['xlsx' => FinanceUnbilledOrderExcelExport::MAX_ROWS, 'pdf' => FinanceUnbilledOrderPdfExport::MAX_ROWS] as $format => $limit) {
            $register = Mockery::mock(FinanceUnbilledOrderRegister::class);
            $register->shouldReceive('selection')->andReturn(['rows' => Collection::range(1, $limit + 1), 'counts' => [], 'indicators' => [], 'as_of' => '2026-11-30']);
            $this->app->instance(FinanceUnbilledOrderRegister::class, $register);
            $this->getJson($this->url($format))->assertUnprocessable()
                ->assertJsonPath('message', fn (string $message) => str_contains($message, (string) ($limit + 1)));
        }
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'finance_clients.unbilled_register_exported')->count());
    }

    public function test_exports_need_view_and_export_permissions_and_are_rate_limited(): void
    {
        $this->sale();
        foreach ([['finance.view'], ['finance.export'], ['sales_orders.view']] as $permissions) {
            $user = $this->member($permissions);
            foreach (['xlsx', 'pdf'] as $format) {
                $this->actingAs($user)->getJson($this->url($format))->assertForbidden();
            }
        }
        $this->recordPdfRendering();
        $user = $this->member(['finance.view', 'finance.export']);
        $this->actingAs($user)->get($this->url('xlsx'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($user)->get($this->url('pdf'))->assertOk();
        foreach (['xlsx', 'pdf'] as $format) {
            $this->assertContains('throttle:10,1', Route::getRoutes()->getByName('finance.invoices.unbilled.export.'.$format)->gatherMiddleware());
        }
    }
}
