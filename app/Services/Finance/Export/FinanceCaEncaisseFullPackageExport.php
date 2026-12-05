<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use App\Models\Store;
use App\Services\DocumentPdfService;
use App\Services\Finance\FinanceAccountingDocumentSelector;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinancePeriod;
use App\Support\SpreadsheetSafeText;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class FinanceCaEncaisseFullPackageExport
{
    /** Same synchronous ceiling as the invoice ZIP: one request renders at most this many official PDFs. */
    private const MAX_DOCUMENTS = 500;

    public function __construct(
        private readonly FinanceCaEncaisseExcelExport $caExcel,
        private readonly FinanceAccountantWorkbookExport $dossier,
        private readonly FinanceAccountingDocumentSelector $selector,
        private readonly FinanceCustomerMovementRegister $register,
        private readonly FinanceInvoiceExcelExport $invoiceExcel,
        private readonly DocumentPdfService $documents,
    ) {}

    /**
     * Accounting package of a month: the accountant workbook, the legacy formatted CA report, every official invoice /
     * credit-note PDF of the month plus older documents the month's movements refer to (kept in a separate folder, never
     * duplicated), and a manifest. A month with only advances, only refunds or no issued document is a valid package:
     * it simply contains no PDF. Nothing is generated to fill a gap and nothing is modified (read-only).
     *
     * @return array{path: string, filename: string}
     */
    public function build(Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $selection = $this->selector->select($organization, $period, $store);
        $invoices = $selection['invoices'];
        $creditNotes = $selection['creditNotes'];
        $scopes = $selection['scopes'];
        if ($invoices->count() + $creditNotes->count() > self::MAX_DOCUMENTS) {
            abort(422, sprintf(
                'Cette sélection contient %d documents, au-delà de la limite de %d pour un export synchrone. Filtrez par magasin pour réduire la sélection.',
                $invoices->count() + $creditNotes->count(),
                self::MAX_DOCUMENTS,
            ));
        }

        $workingDir = $this->workingDirectory($organization);
        $zipPath = tempnam(sys_get_temp_dir(), 'finance_ca_package_');
        if ($zipPath === false) {
            $this->cleanup($workingDir);
            throw new RuntimeException('Impossible de préparer le fichier temporaire du package.');
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            $this->cleanup($workingDir);
            @unlink($zipPath);
            throw new RuntimeException('Impossible de créer le package ZIP.');
        }

        $root = 'Package_CA_'.$period->month.'/';
        $tempFiles = [];
        $usedNames = [];
        $manifestRows = [];
        $completed = false;
        $closed = false;

        try {
            if (! $zip->addFromString($root.'Dossier_Comptable_'.$period->month.'.xlsx', $this->dossier->build($organization, $period, $store))) {
                throw new RuntimeException('Impossible d’ajouter le dossier comptable au package ZIP.');
            }
            if (! $zip->addFromString($root.'CA_Encaisse_'.$period->month.'.xlsx', $this->caExcel->build($organization, $period, $store))) {
                throw new RuntimeException('Impossible d’ajouter le rapport CA au package ZIP.');
            }

            $creditNotesByInvoice = $creditNotes->groupBy('invoice_id');
            foreach ($invoices as $invoice) {
                $scope = $scopes['invoice:'.$invoice->id] ?? 'referenced';
                $folder = $scope === 'issued' ? '' : 'Documents_references_hors_mois/';
                $relatedCreditNotes = $creditNotesByInvoice->get($invoice->id, collect());

                $pdf = $this->documents->invoice($invoice);
                $pdfName = $this->uniqueEntryName($root.$folder.'Factures_PDF/'.$pdf['filename'], $invoice->id, $usedNames);
                $this->addFile($zip, $this->writeTemp($workingDir, $pdf['bytes'], 'pdf', $tempFiles), $pdfName);
                unset($pdf);
                $manifestRows[] = ['Facture', (string) $invoice->invoice_number, $invoice->invoice_date->toDateString(), $scope === 'issued' ? 'Émis dans le mois' : 'Référencé hors mois',
                    trim($invoice->customer_company ?: $invoice->customer_name ?: '') ?: '—', (string) $invoice->total_incl_tax, $pdfName];

                $xlsxName = $this->uniqueEntryName($root.$folder.'Factures_Excel/'.$this->excelFilename('Facture', $invoice->invoice_number), $invoice->id, $usedNames);
                $this->addFile($zip, $this->writeTemp($workingDir, $this->invoiceExcel->build($invoice, $relatedCreditNotes), 'xlsx', $tempFiles), $xlsxName);
            }

            foreach ($creditNotes as $creditNote) {
                $scope = $scopes['credit_note:'.$creditNote->id] ?? 'referenced';
                $folder = $scope === 'issued' ? '' : 'Documents_references_hors_mois/';
                $creditPdf = $this->documents->creditNote($creditNote);
                $creditPdfName = $this->uniqueEntryName($root.$folder.'Factures_PDF/'.$creditPdf['filename'], $creditNote->id, $usedNames);
                $this->addFile($zip, $this->writeTemp($workingDir, $creditPdf['bytes'], 'pdf', $tempFiles), $creditPdfName);
                unset($creditPdf);
                $manifestRows[] = ['Avoir', (string) $creditNote->credit_note_number, $creditNote->credit_note_date->toDateString(), $scope === 'issued' ? 'Émis dans le mois' : 'Référencé hors mois',
                    'Facture '.($creditNote->invoice?->invoice_number ?? '—'), (string) $creditNote->total_incl_tax, $creditPdfName];
            }

            $totals = $this->register->totals($organization, $period, $store);
            $zip->addFromString($root.'Manifeste.csv', $this->manifest($manifestRows));
            $zip->addFromString($root.'Perimetre.json', json_encode([
                'organisation' => $organization->name,
                'periode' => $period->month,
                'du' => $period->start->toDateString(),
                'au' => $period->end->toDateString(),
                'magasin' => $store?->name ?? 'Tous les magasins',
                'genere_le' => now()->toIso8601String(),
                'mouvements' => ['encaisses' => $totals['in_count'], 'rembourses' => $totals['out_count'], 'encaissements_bruts' => $totals['gross'], 'remboursements_executes' => $totals['refunds'], 'flux_net' => $totals['net']],
                'documents' => ['factures_emises_dans_le_mois' => $invoices->filter(fn ($i) => ($scopes['invoice:'.$i->id] ?? '') === 'issued')->count(),
                    'avoirs_emis_dans_le_mois' => $creditNotes->filter(fn ($n) => ($scopes['credit_note:'.$n->id] ?? '') === 'issued')->count(),
                    'documents_references_hors_mois' => collect($scopes)->filter(fn ($v) => $v === 'referenced')->count()],
                'regles' => [
                    'Mouvements: date réelle du paiement ou du remboursement. Une réception de novembre reste en novembre même si elle est remboursée en décembre.',
                    'Documents: date d’émission. Les documents hors mois sont ceux auxquels un mouvement du mois renvoie.',
                    'Aucun document n’est créé pour combler un mois sans facture; un mois d’avances seules ou de remboursements seuls est valide.',
                    'Il n’existe pas de document PDF de remboursement distinct: le détail figure dans le registre des mouvements; les avoirs sont fournis lorsqu’ils existent.',
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $completed = true;
        } finally {
            $closed = $zip->close();
            foreach ($tempFiles as $path) {
                @unlink($path);
            }
            @rmdir($workingDir);
            if ((! $completed || ! $closed) && is_file($zipPath)) {
                @unlink($zipPath);
            }
        }

        if (! $closed) {
            throw new RuntimeException('Impossible de finaliser le package ZIP.');
        }

        return [
            'path' => $zipPath,
            'filename' => 'Package_CA_'.$period->month.'.zip',
        ];
    }

    /** @param list<list<string>> $rows */
    private function manifest(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['Type', 'Numéro', 'Date', 'Portée', 'Client / référence', 'Total TTC', 'Fichier'], ';');
        foreach ($rows as $row) {
            fputcsv($handle, SpreadsheetSafeText::row($row), ';');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    private function workingDirectory(Organization $organization): string
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'finance-ca-package';
        $dir = $base.DIRECTORY_SEPARATOR.'org'.$organization->getKey().'-'.Str::random(32);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Impossible de préparer le répertoire temporaire du package.');
        }

        return $dir;
    }

    /** @param list<string> $tempFiles */
    private function writeTemp(string $dir, string $bytes, string $extension, array &$tempFiles): string
    {
        $path = $dir.DIRECTORY_SEPARATOR.Str::random(24).'.'.$extension;
        $written = file_put_contents($path, $bytes, LOCK_EX);
        if ($written === false || $written !== strlen($bytes)) {
            @unlink($path);
            throw new RuntimeException('Impossible d’écrire un fichier temporaire du package.');
        }
        $tempFiles[] = $path;

        return $path;
    }

    private function addFile(ZipArchive $zip, string $path, string $entry): void
    {
        if (! $zip->addFile($path, $entry)) {
            throw new RuntimeException('Impossible d’ajouter un document au package ZIP.');
        }
    }

    private function cleanup(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** @param array<string, true> $used */
    private function uniqueEntryName(string $name, int $id, array &$used): string
    {
        if (! isset($used[$name])) {
            $used[$name] = true;

            return $name;
        }

        $dir = pathinfo($name, PATHINFO_DIRNAME);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $fallback = pathinfo($name, PATHINFO_FILENAME).'-'.$id.($extension ? '.'.$extension : '');
        if ($dir !== '.' && $dir !== '') {
            $fallback = $dir.'/'.$fallback;
        }
        $used[$fallback] = true;

        return $fallback;
    }

    private function excelFilename(string $prefix, ?string $number): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $number), '-') ?: 'document';

        return $prefix.'_'.$safe.'.xlsx';
    }
}
