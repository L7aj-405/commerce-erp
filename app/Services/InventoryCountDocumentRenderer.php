<?php

namespace App\Services;

use App\Models\InventoryCountSession;
use App\Services\Inventory\Counts\InventoryCountReport;
use App\Support\BusinessTime;
use Illuminate\Validation\ValidationException;

/**
 * INV-01: counting sheet, variance report and final count report. Internal documents of a warehouse (no store, no stamp):
 * they carry the organisation's current report identity.
 */
class InventoryCountDocumentRenderer
{
    /** Dompdf lays out the whole table in memory. */
    public const PDF_MAX_LINES = 2000;

    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly InventoryCountReport $report,
    ) {}

    public function sheetHtml(InventoryCountSession $session): string
    {
        $blind = (bool) $session->blind;
        $rows = $this->report->sheet($session, $blind);
        $this->assertPrintable(count($rows));

        return view($this->templates->inventoryCountSheetView($this->templates->currentInventoryCountSheetVersion()), $this->header($session, 'Feuille de comptage') + [
            'blind' => $blind,
            'rows' => $rows,
        ])->render();
    }

    public function varianceHtml(InventoryCountSession $session, bool $costs): string
    {
        $data = $this->report->variance($session, $costs);
        $this->assertPrintable(count($data['rows']));

        return $this->reportHtml($session, 'Rapport des écarts d’inventaire', $data, $costs, 0);
    }

    /** The archived report: lines with a variance, session totals. Never refused (closing must not fail on size). */
    public function finalHtml(InventoryCountSession $session): string
    {
        $data = $this->report->variance($session, true, true);
        $omitted = max(0, count($data['rows']) - self::PDF_MAX_LINES);
        $data['rows'] = array_slice($data['rows'], 0, self::PDF_MAX_LINES);

        return $this->reportHtml($session, 'Rapport final d’inventaire', $data, true, $omitted);
    }

    private function reportHtml(InventoryCountSession $session, string $title, array $data, bool $costs, int $omitted): string
    {
        return view($this->templates->inventoryCountReportView($this->templates->currentInventoryCountReportVersion()), $this->header($session, $title) + [
            'rows' => $data['rows'],
            'totals' => $data['totals'],
            'counters' => $data['counters'],
            'costs' => $costs,
            'omitted' => $omitted,
        ])->render();
    }

    private function assertPrintable(int $lines): void
    {
        if ($lines > self::PDF_MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'Trop de lignes pour un PDF. Utilisez l’export Excel.']);
        }
    }

    /** @return array<string, mixed> */
    private function header(InventoryCountSession $session, string $title): array
    {
        $session->loadMissing(['organization', 'warehouse', 'createdBy', 'startedBy', 'submittedBy', 'postedBy', 'closedBy']);
        $when = fn ($date) => $date === null ? null : BusinessTime::toLocal($session->organization, $date)->format('d/m/Y H:i');

        return [
            'title' => $title,
            'identity' => $this->sellerProfile->reportIdentity($session->organization),
            'session' => [
                'number' => $session->session_number,
                'title' => $session->title,
                'warehouse' => $session->warehouse?->name,
                'mode' => $session->mode->value === 'frozen' ? 'Stock gelé' : 'Arrêté de stock (opérations maintenues)',
                'status' => $session->status->label(),
                'count_date' => $session->count_date->format('d/m/Y'),
                'blind' => (bool) $session->blind,
                'steps' => array_values(array_filter([
                    ['Créé', $session->createdBy?->name, $when($session->created_at)],
                    ['Démarré', $session->startedBy?->name, $when($session->started_at)],
                    ['Soumis', $session->submittedBy?->name, $when($session->submitted_at)],
                    ['Approuvé', null, $when($session->approved_at)],
                    ['Comptabilisé', $session->postedBy?->name, $when($session->posted_at)],
                    ['Clôturé', $session->closedBy?->name, $when($session->closed_at)],
                ], fn (array $step) => $step[2] !== null)),
            ],
        ];
    }
}
