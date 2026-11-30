<?php

namespace Tests\Feature\Finance;

use App\Contracts\PdfGenerator;
use App\Models\User;
use App\Services\Finance\Export\ReportLogoResolver;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Services\Pdf\DompdfPdfGenerator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Tests\Support\InvoiceRegisterTestCase;
use ZipArchive;

/** FC-03.1: company branding of the XLSX and PDF register, its fallback, its tenant isolation, and the Arabic refusal. */
class InvoiceRegisterBrandingTest extends InvoiceRegisterTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /** @param  array{int, int, int}  $rgb */
    private function image(string $format = 'png', int $width = 400, int $height = 100, array $rgb = [20, 90, 70]): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, imagecolorallocate($image, ...$rgb));
        ob_start();
        ('image'.$format)($image);

        return (string) ob_get_clean();
    }

    /** @param  array<string, mixed>  $profile */
    private function profile(array $profile): void
    {
        $organization = $this->org->fresh();
        $settings = $organization->settings ?? [];
        $settings['document_profile'] = $profile;
        $organization->settings = $settings;
        $organization->save();
        $this->org = $organization;
    }

    private function logo(string $path, ?string $bytes, array $profile = []): void
    {
        if ($bytes !== null) {
            Storage::disk('public')->put($path, $bytes);
        }
        $this->profile($profile + ['legal_name' => 'Atlas Distribution SARL', 'logo_path' => $path]);
    }

    private function pdfHtml(array $query = []): string
    {
        $this->get(route('finance.invoices.export.pdf', $query + ['month' => '2026-11']))->assertOk();

        return end($this->renderer->calls)['html'];
    }

    /** @return array{parts: array<string, string>, rows: list<list<mixed>>} the workbook package and its cells */
    private function workbook(array $query = []): array
    {
        $response = $this->get(route('finance.invoices.export.xlsx', $query + ['month' => '2026-11']))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $parts[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        foreach ($parts as $name => $content) {
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $this->assertNotFalse(simplexml_load_string($content), $name.' is well-formed XML');
            }
        }
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($path);

        return compact('parts', 'rows');
    }

    /** @return array{width: int, height: int, rgb: array{int, int, int}, bytes: string} the image embedded in the PDF HTML */
    private function pdfLogo(string $html): array
    {
        $this->assertSame(1, preg_match('#<img class="logo" src="data:image/png;base64,([^"]+)"#', $html, $match), 'the PDF embeds the logo');

        return $this->inspect((string) base64_decode($match[1]));
    }

    private function inspect(string $png): array
    {
        $image = imagecreatefromstring($png);
        $color = imagecolorsforindex($image, imagecolorat($image, 2, 2));

        return ['width' => imagesx($image), 'height' => imagesy($image), 'rgb' => [$color['red'], $color['green'], $color['blue']], 'bytes' => $png];
    }

    public function test_the_configured_logo_is_embedded_in_both_reports_with_its_aspect_ratio(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $this->logo('document-profiles/logo.png', $this->image(width: 400, height: 100), ['address' => '1 rue Fictive', 'tax_identifier' => '0001']);

        $html = $this->pdfHtml();
        $embedded = $this->pdfLogo($html);
        $this->assertSame([400, 100], [$embedded['width'], $embedded['height']]);
        $this->assertSame([20, 90, 70], $embedded['rgb']);
        $this->assertSame(1, preg_match('#style="width: ([\d.]+)mm; height: ([\d.]+)mm;"#', $html, $size));
        $this->assertEqualsWithDelta(4.0, $size[1] / $size[2], 0.01);
        $this->assertLessThanOrEqual(55, (float) $size[1]);
        $this->assertLessThanOrEqual(19, (float) $size[2]);
        $this->assertStringContainsString('Atlas Distribution SARL', $html);
        $this->assertStringNotContainsString('document-profiles', $html, 'never a path or a URL');

        $book = $this->workbook();
        $media = $this->inspect($book['parts']['xl/media/logo.png']);
        $this->assertSame([400, 100], [$media['width'], $media['height']]);
        $this->assertSame([20, 90, 70], $media['rgb']);
        $transparent = imagecreatefromstring($media['bytes']);
        $this->assertSame(127, imagecolorsforindex($transparent, imagecolorat($transparent, 399, 50))['alpha'], 'transparency is kept');

        $sheet = $book['parts']['xl/worksheets/sheet1.xml'];
        $this->assertStringContainsString('<drawing r:id="rIdHeaderImage"/><legacyDrawing', $sheet);
        $this->assertStringContainsString('Target="../drawings/drawing1.xml"', $book['parts']['xl/worksheets/_rels/sheet1.xml.rels']);
        $this->assertStringContainsString('Target="../media/logo.png"', $book['parts']['xl/drawings/_rels/drawing1.xml.rels']);
        $this->assertStringContainsString('/xl/drawings/drawing1.xml', $book['parts']['[Content_Types].xml']);
        $this->assertSame(1, preg_match('#<xdr:ext cx="(\d+)" cy="(\d+)"/>#', $book['parts']['xl/drawings/drawing1.xml'], $extent));
        $this->assertEqualsWithDelta(4.0, $extent[1] / $extent[2], 0.01);
        $this->assertStringNotContainsString('TargetMode="External"', implode('', array_filter($book['parts'], fn ($name) => str_ends_with($name, '.rels'), ARRAY_FILTER_USE_KEY)));
        // The company text starts beside the picture, never under it.
        $this->assertSame('', (string) $book['rows'][0][0]);
        $this->assertSame('Atlas Distribution SARL', $book['rows'][0][2]);
        $this->assertSame('RAPPORT DE FACTURATION', $book['rows'][0][8]);
    }

    public function test_the_workbook_is_ready_to_print_and_stays_editable(): void
    {
        $this->invoice();
        $this->profile(['legal_name' => 'Fils & Frères <SA>']);

        $book = $this->workbook();
        $sheet = $book['parts']['xl/worksheets/sheet1.xml'];

        $this->assertMatchesRegularExpression('/<pageSetup[^>]*orientation="landscape"/', $sheet);
        $this->assertMatchesRegularExpression('/<pageSetup[^>]*paperSize="9"/', $sheet);
        $this->assertMatchesRegularExpression('/<pageSetup[^>]*fitToHeight="0"/', $sheet);
        $this->assertMatchesRegularExpression('/<pageSetup[^>]*fitToWidth="1"/', $sheet);
        $this->assertStringContainsString('Page &amp;P / &amp;N', $sheet);
        $this->assertStringContainsString('Fils &amp;&amp; Frères &lt;SA&gt;', $sheet, 'an ampersand in the name is not a footer code');
        $this->assertStringContainsString('_xlnm.Print_Titles', $book['parts']['xl/workbook.xml']);
        $this->assertStringContainsString('<autoFilter', $sheet);
        $this->assertStringNotContainsString('<sheetProtection', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);
    }

    public function test_jpeg_gif_and_webp_logos_are_normalised_to_png_and_a_huge_one_is_scaled_down(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        foreach (['jpeg' => 'jpg', 'gif' => 'gif', 'webp' => 'webp'] as $format => $extension) {
            if (! function_exists('image'.$format) || ($format === 'webp' && ! (gd_info()['WebP Support'] ?? false))) {
                continue;
            }
            $this->logo("document-profiles/logo.{$extension}", $this->image($format, 300, 150));
            $this->assertSame(300, $this->pdfLogo($this->pdfHtml())['width'], $format);
        }
        $this->logo('document-profiles/big.png', $this->image(width: 3000, height: 600));
        $big = $this->pdfLogo($this->pdfHtml());
        $this->assertSame([1200, 240], [$big['width'], $big['height']]);
    }

    public function test_every_unusable_logo_falls_back_to_the_company_name_in_both_reports(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $png = $this->image();
        // A well-formed header announcing an image too large to decode safely.
        $oversized = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 60000, 60000, 8, 2, 0, 0, 0).pack('N', 0);
        $cases = [
            'not configured' => [null, null],
            'empty path' => ['', null],
            'blank path' => ['   ', null],
            'missing file' => ['document-profiles/missing.png', null],
            'changed path' => ['old-storage/document-profiles/logo.png', null],
            'traversal' => ['../../.env', null],
            'remote url' => ['https://example.test/logo.png', null],
            'absolute path' => ['/etc/passwd', null],
            'not an image' => ['document-profiles/text.png', 'definitely not an image'],
            'empty file' => ['document-profiles/empty.png', ''],
            'corrupted' => ['document-profiles/corrupt.png', substr($png, 0, 60)],
            'unsupported format' => ['document-profiles/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'],
            'oversized dimensions' => ['document-profiles/huge.png', $oversized],
            'oversized file' => ['document-profiles/heavy.png', $png.str_repeat('0', 6 * 1024 * 1024)],
        ];
        foreach ($cases as $case => [$path, $bytes]) {
            $this->logo((string) $path, $bytes, $path === null ? ['logo_path' => null] : []);

            $html = $this->pdfHtml();
            $this->assertStringNotContainsString('<img', $html, $case);
            $this->assertStringContainsString('<div class="company-heading">Atlas Distribution SARL</div>', $html, $case);
            $book = $this->workbook();
            $this->assertArrayNotHasKey('xl/media/logo.png', $book['parts'], $case);
            $this->assertArrayNotHasKey('xl/drawings/drawing1.xml', $book['parts'], $case);
            $this->assertSame('Atlas Distribution SARL', $book['rows'][0][0], $case.': no space is kept for the missing logo');
        }

        $this->logo('document-profiles/deleted.png', $png);
        Storage::disk('public')->delete('document-profiles/deleted.png');
        $this->assertStringNotContainsString('<img', $this->pdfHtml());

        $this->profile([]);
        $this->assertStringContainsString('<div class="company-heading">Atlas Distribution</div>', $this->pdfHtml(), 'no legal name: the organization name');
    }

    public function test_a_failing_storage_disk_never_blocks_a_report_and_the_log_names_no_path(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $this->logo('document-profiles/private-name.png', $this->image());
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andThrow(new RuntimeException('Cannot read /srv/private/document-profiles/private-name.png'));
        Storage::set('public', $disk);
        Log::spy();

        $this->assertStringContainsString('company-heading', $this->pdfHtml());
        $this->assertArrayNotHasKey('xl/media/logo.png', $this->workbook()['parts']);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context['organization_id'] === $this->org->id
            && ! str_contains($message.json_encode($context), 'private-name'));
    }

    public function test_the_logo_is_read_from_the_profile_upload_disk_only(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('document-profiles/logo.png', $this->image());
        $this->logo('document-profiles/logo.png', null);

        $this->assertNull(app(ReportLogoResolver::class)->resolve($this->org));
    }

    public function test_each_organization_gets_only_its_own_branding_whatever_the_request_says(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $this->logo('document-profiles/mine.png', $this->image(rgb: [200, 0, 0]));
        $foreignOwner = User::factory()->create();
        $foreign = $this->createOrganization($foreignOwner, 'Foreign');
        Storage::disk('public')->put('document-profiles/theirs.png', $this->image(rgb: [0, 0, 200]));
        $foreign->settings = ['document_profile' => ['legal_name' => 'Foreign Legal SA', 'logo_path' => 'document-profiles/theirs.png', 'tax_identifier' => 'FOREIGN-ICE']];
        $foreign->save();

        $query = ['logo_path' => 'document-profiles/theirs.png', 'logo' => 'https://example.test/x.png', 'organization_id' => $foreign->id];
        $html = $this->pdfHtml($query);
        $this->assertSame([200, 0, 0], $this->pdfLogo($html)['rgb']);
        $this->assertStringNotContainsString('Foreign Legal SA', $html);
        $this->assertStringNotContainsString('FOREIGN-ICE', $html);
        $book = $this->workbook($query);
        $this->assertSame([200, 0, 0], $this->inspect($book['parts']['xl/media/logo.png'])['rgb']);
        $this->assertStringNotContainsString('Foreign', implode('', $book['parts']));
        $this->assertSame([0, 0, 200], $this->inspect(app(ReportLogoResolver::class)->resolve($foreign)->png)['rgb']);
    }

    public function test_a_new_logo_brands_new_reports_while_issued_invoices_keep_their_snapshot(): void
    {
        $old = $this->image(rgb: [10, 20, 30]);
        $this->logo('document-profiles/old.png', $old, ['legal_name' => 'Old Legal Name']);
        $this->invoice();
        $new = $this->image(rgb: [220, 110, 0]);
        Storage::disk('public')->delete('document-profiles/old.png');
        $this->logo('document-profiles/new.png', $new, ['legal_name' => 'New Legal Name']);
        $this->recordPdfRendering();

        $report = $this->pdfHtml();
        $this->assertSame([220, 110, 0], $this->pdfLogo($report)['rgb']);
        $this->assertStringContainsString('New Legal Name', $report);

        $before = DB::table('invoices')->value('seller_snapshot');
        $response = $this->get(route('finance.invoices.export.zip', ['month' => '2026-11']))->assertOk();
        @unlink($response->baseResponse->getFile()->getPathname());
        $official = end($this->renderer->calls)['html'];
        $this->assertStringContainsString(base64_encode($old), $official, 'the logo frozen at issuance');
        $this->assertStringContainsString('Old Legal Name', $official);
        $this->assertStringNotContainsString(base64_encode($new), $official);
        $this->assertStringNotContainsString('New Legal Name', $official);
        $this->assertSame($before, DB::table('invoices')->value('seller_snapshot'));
    }

    public function test_identity_order_optional_fields_and_a_light_accent(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $this->profile(['legal_name' => 'Atlas', 'tax_identifier' => '111', 'registration_number' => '222', 'accent_color' => '#fff8c4',
            'additional_identifiers' => [['label' => 'CNSS', 'value' => '444'], ['label' => 'IF', 'value' => '333']]]);

        $html = $this->pdfHtml();

        $this->assertStringContainsString('ICE : 111   ·   IF : 333   ·   RC : 222   ·   CNSS : 444', $html);
        foreach (['TP :', 'Tél :', '#fff8c4'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('Tous les magasins', $html);
        $this->assertStringContainsString('Généré par 10xScale ERP', $html);
    }

    public function test_long_names_multi_page_portrait_and_reduced_columns_render_through_the_real_engine(): void
    {
        $this->invoice(['customer_company' => str_repeat('Compagnie Interminable ', 9)]);
        $this->logo('document-profiles/logo.png', $this->image(width: 900, height: 120), ['legal_name' => str_repeat('Société Au Nom Très Long ', 8)]);
        $row = app(FinanceInvoiceRegister::class)->rows($this->org, new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null))->first();
        $register = Mockery::mock(FinanceInvoiceRegister::class);
        $register->shouldReceive('rows')->andReturn(collect(array_fill(0, 70, $row)));
        $this->app->instance(FinanceInvoiceRegister::class, $register);

        foreach ([['orientation' => 'portrait'], ['orientation' => 'landscape', 'columns' => ['number', 'ttc']]] as $query) {
            $bytes = $this->get(route('finance.invoices.export.pdf', $query + ['month' => '2026-11']))->assertOk()->getContent();
            $this->assertStringStartsWith('%PDF', $bytes);
            $this->assertGreaterThanOrEqual(2, preg_match_all('#/Type\s*/Page(?![s])#', $bytes));
        }
        $this->assertInstanceOf(DompdfPdfGenerator::class, app(PdfGenerator::class));
    }

    public function test_a_large_workbook_keeps_every_row_and_its_logo(): void
    {
        $this->invoice();
        $this->logo('document-profiles/logo.png', $this->image());
        $row = app(FinanceInvoiceRegister::class)->rows($this->org, new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null))->first();
        $register = Mockery::mock(FinanceInvoiceRegister::class);
        $register->shouldReceive('rows')->andReturn(collect(array_fill(0, 3000, $row)));
        $this->app->instance(FinanceInvoiceRegister::class, $register);

        $book = $this->workbook();

        $this->assertArrayHasKey('xl/media/logo.png', $book['parts']);
        $this->assertCount(3000, array_filter($book['rows'], fn (array $cells) => ($cells[0] ?? null) === $row['invoice_number']));
        $totals = collect($book['rows'])->firstWhere(0, 'Totaux MAD');
        $this->assertEquals(300000, $totals[6]);
    }

    public function test_arabic_is_refused_by_the_pdf_and_preserved_by_the_workbook(): void
    {
        $this->recordPdfRendering();
        $this->invoice(['invoice_number' => 'LATIN-1']);
        $this->invoice(['invoice_number' => 'ARAB-1', 'customer_company' => 'شركة الأطلس للتجارة']);

        $this->getJson(route('finance.invoices.export.pdf', ['month' => '2026-11']))->assertUnprocessable()
            ->assertJsonPath('errors.content.0', fn (string $message) => str_contains($message, 'ARAB-1') && str_contains($message, 'Excel'));
        $this->getJson(route('finance.invoices.export.pdf', ['month' => '2026-11', 'search' => 'شركة', 'columns' => ['number']]))->assertUnprocessable();
        $this->assertSame([], $this->renderer->calls);

        // Nothing Arabic would be printed: the report is produced, and the stored name is untouched.
        $this->pdfHtml(['columns' => ['number', 'ttc']]);
        $this->pdfHtml(['search' => 'LATIN']);
        $this->assertContains('شركة الأطلس للتجارة', array_column($this->workbook()['rows'], 2));
        $this->assertDatabaseHas('invoices', ['invoice_number' => 'ARAB-1', 'customer_company' => 'شركة الأطلس للتجارة']);

        $this->profile(['legal_name' => 'شركة']);
        $this->getJson(route('finance.invoices.export.pdf', ['month' => '2026-11', 'columns' => ['number']]))->assertUnprocessable();
    }

    public function test_zip_names_stay_unique_when_a_number_looks_like_a_suffixed_name(): void
    {
        $this->recordPdfRendering();
        $this->invoice(['invoice_number' => 'A/1', 'invoice_date' => '2026-11-01']);
        $lookalike = $this->invoice(['invoice_number' => 'TEMP', 'invoice_date' => '2026-11-02']);
        $collides = $this->invoice(['invoice_number' => 'A-1', 'invoice_date' => '2026-11-03']);
        $this->alter($lookalike, ['invoice_number' => 'A-1_'.$collides->id]);

        $response = $this->get(route('finance.invoices.export.zip', ['month' => '2026-11']))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $zip->open($path);
        $names = array_map(fn (int $i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $zip->close();
        @unlink($path);

        $this->assertSame(['Facture_A-1.pdf', "Facture_A-1_{$collides->id}.pdf", "Facture_A-1_{$collides->id}_2.pdf"], $names);
    }
}
