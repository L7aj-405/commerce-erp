<?php

namespace App\Services\Exports;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * One pipeline for preview and download: authorized columns, validated configuration, authorized dataset, one document.
 */
class ExportStudio
{
    /** Dompdf lays out the whole table in memory: the ceiling of the existing register reports. */
    public const PDF_MAX_RECORDS = 500;

    public const PDF_MAX_ROWS = 1500;

    public const XLSX_MAX_RECORDS = 20000;

    public const PREVIEW_ROWS = 100;

    public function __construct(
        private readonly ExportDocumentBuilder $builder,
        private readonly ExportCellFormatter $formatter,
        private readonly ExportPdfRenderer $pdf,
        private readonly ExportXlsxRenderer $xlsx,
    ) {}

    /**
     * @param  array<string, mixed>  $configInput
     * @param  array<string, mixed>  $filters
     * @return array{config: ExportConfig, document: ExportDocument}
     */
    public function document(User $user, Organization $organization, ExportReport $report, array $configInput, array $filters): array
    {
        $columns = $report->columns($user, $organization);
        $config = ExportConfig::fromInput($configInput, $columns);
        $limit = $config->format === 'pdf' ? self::PDF_MAX_RECORDS : self::XLSX_MAX_RECORDS;
        $data = $report->dataset($user, $organization, $filters, $limit);
        if ($data->records === []) {
            throw ValidationException::withMessages(['rows' => 'Aucune ligne ne correspond aux filtres sélectionnés.']);
        }
        $document = $this->builder->build($organization, $report, $data, $config, $columns);
        if ($config->format === 'pdf' && count($document->rows) > self::PDF_MAX_ROWS) {
            throw ValidationException::withMessages(['rows' => 'Le détail est trop long pour un PDF. Masquez les colonnes de détail, réduisez la période ou exportez en Excel.']);
        }

        return ['config' => $config, 'document' => $document];
    }

    /** @return array<string, mixed> */
    public function spreadsheetPreview(ExportDocument $document, ExportConfig $config): array
    {
        return $this->formatter->preview($document, $config, self::PREVIEW_ROWS);
    }

    /** @return array{bytes: string, font_size: float} */
    public function pdf(ExportDocument $document, ExportConfig $config): array
    {
        return $this->pdf->render($document, $config);
    }

    public function xlsxFile(ExportDocument $document, ExportConfig $config): string
    {
        return $this->xlsx->render($document, $config);
    }
}
