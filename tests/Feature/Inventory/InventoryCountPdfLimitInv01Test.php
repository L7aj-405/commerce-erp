<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\Counts\CloseInventoryCountAction;
use App\Contracts\PdfGenerator;
use App\Models\InventoryCountSession;
use App\Services\InventoryCountDocumentRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\InventoryExportTestCase;

/**
 * INV-01: the 2000-line PDF ceiling. Lines beyond the plug one are raw copies (no domain action), and the PDF engine is
 * replaced by a recorder: the rules under test are what is refused and what HTML is handed to it.
 */
class InventoryCountPdfLimitInv01Test extends InventoryExportTestCase
{
    private const REFUSAL = 'Trop de lignes pour un PDF. Utilisez l’export Excel.';

    private object $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->owner);
        $this->pdf = new class implements PdfGenerator
        {
            /** @var list<string> */
            public array $documents = [];

            public function generate(string $html, array $options = []): string
            {
                $this->documents[] = $html;

                return '%PDF-fake';
            }
        };
        $this->app->instance(PdfGenerator::class, $this->pdf);
    }

    public function test_a_sheet_of_exactly_the_limit_is_still_printed(): void
    {
        $session = $this->sessionWithLines(InventoryCountDocumentRenderer::PDF_MAX_LINES);

        $this->get(route('inventory.counts.sheet', [$session->id, 'pdf']))->assertOk();

        $this->assertCount(1, $this->pdf->documents);
    }

    public function test_a_sheet_over_the_limit_points_to_excel_which_holds_every_line(): void
    {
        $session = $this->sessionWithLines(InventoryCountDocumentRenderer::PDF_MAX_LINES + 1);

        $this->getJson(route('inventory.counts.sheet', [$session->id, 'pdf']))
            ->assertStatus(422)->assertJsonPath('errors.lines.0', self::REFUSAL);

        $this->assertSame([], $this->pdf->documents, 'no shortened PDF is produced');
        $rows = $this->workbook($this->get(route('inventory.counts.sheet', [$session->id, 'xlsx']))->assertOk());
        $this->assertCount(2001, $this->articleRows($rows));
    }

    public function test_a_variance_report_over_the_limit_points_to_excel_which_holds_every_line(): void
    {
        $session = $this->sessionWithLines(InventoryCountDocumentRenderer::PDF_MAX_LINES + 1, 'review');

        $this->getJson(route('inventory.counts.variance', [$session->id, 'pdf']))
            ->assertStatus(422)->assertJsonPath('errors.lines.0', self::REFUSAL);

        $this->assertSame([], $this->pdf->documents);
        $rows = $this->workbook($this->get(route('inventory.counts.variance', [$session->id, 'xlsx']))->assertOk());
        $this->assertCount(2001, $this->articleRows($rows));
    }

    public function test_closing_over_the_limit_archives_totals_of_all_lines_and_says_what_is_omitted(): void
    {
        Storage::fake(CloseInventoryCountAction::disk());
        $session = $this->sessionWithLines(InventoryCountDocumentRenderer::PDF_MAX_LINES + 1, 'posted');

        $closed = app(CloseInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();

        Storage::disk(CloseInventoryCountAction::disk())->assertExists($closed->archive_path);
        $html = $this->pdf->documents[0];
        $this->assertStringContainsString('<td>2001</td><td>2001</td>', $html, 'line totals cover every line');
        $this->assertStringContainsString('<td class="num">2001.0000</td>', $html, 'net quantity of all lines');
        $this->assertStringContainsString('<td class="num">4002.0000</td>', $html, 'known value of all lines');
        $this->assertStringContainsString('1 ligne(s) supplémentaire(s) avec écart non imprimée(s)', $html);
        // Sorted by article name: the 2000 bulk articles are printed, the plug ("Fiche XLR") is the omitted one.
        $this->assertSame(2000, substr_count($html, '<td>BULK-'));
        $this->assertStringNotContainsString('<td>PLG-XLR</td>', $html);
    }

    /** A session of `$lines` lines, each with a variance of 1 worth 2.00. */
    private function sessionWithLines(int $lines, ?string $status = null): InventoryCountSession
    {
        $session = $this->started([$this->plug]);
        DB::table('inventory_count_lines')->where('inventory_count_session_id', $session->id)->update([
            'expected_quantity' => '0', 'counted_quantity' => '1', 'variance_quantity' => '1', 'variance_value' => '2',
        ]);
        $this->bulkCountLines($session, $this->bulkVariants($lines - 1));
        if ($status !== null) {
            DB::table('inventory_count_sessions')->where('id', $session->id)->update(['status' => $status]);
        }

        return $session->fresh();
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return list<list<mixed>>
     */
    private function articleRows(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row) => preg_match('/^(BULK-\d{5}|PLG-XLR)$/', (string) (is_string($row[0] ?? null) ? $row[0] : '')) === 1));
    }
}
