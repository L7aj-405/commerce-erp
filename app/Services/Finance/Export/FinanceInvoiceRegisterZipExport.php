<?php

namespace App\Services\Finance\Export;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Organization;
use App\Services\DocumentPdfService;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\InvoiceRegisterFilters;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * "Télécharger les factures PDF (.zip)" of the filtered register: one file per matching invoice, each rendered by the
 * canonical official renderer (DocumentPdfService::invoice(): issuance-time seller snapshot, template version, existing
 * stamp). Read-only: nothing is issued, stamped, renumbered or modified. Credit notes are not part of this archive.
 *
 * Same private temporary-file strategy as FinanceCaEncaisseInvoiceZipExport: invoices are loaded in small batches, one
 * PDF at a time is held in memory, written to a private directory and streamed into the archive from disk. The archive
 * is complete or it is not produced at all.
 */
class FinanceInvoiceRegisterZipExport
{
    /** Synchronous ceiling, from the benchmark recorded in the FC-03.1 document (request limit: 300 s). */
    public const MAX_INVOICES = 300;

    private const BATCH = 20;

    private const DIRECTORY = 'finance-register-zip';

    public function __construct(
        private readonly FinanceInvoiceRegister $register,
        private readonly DocumentPdfService $documents,
    ) {}

    /** @return array{path: string, filename: string, rows: int} a private temporary file: the caller sends then deletes it */
    public function build(Organization $organization, InvoiceRegisterFilters $filters): array
    {
        $ids = $this->register->ids($organization, $filters);
        abort_if($ids === [], 422, 'Aucune facture ne correspond aux filtres sélectionnés.');
        abort_if(count($ids) > self::MAX_INVOICES, 422, sprintf(
            'Cette sélection contient %d factures, au-delà de la limite de %d pour un téléchargement en une fois. '
            .'Filtrez par magasin ou par période (date de facturation) puis téléchargez en plusieurs archives.',
            count($ids), self::MAX_INVOICES,
        ));

        $workingDir = $this->workingDirectory($organization);
        $zipPath = $workingDir.DIRECTORY_SEPARATOR.Str::random(24).'.zip';
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            @rmdir($workingDir);
            throw new RuntimeException('Impossible de créer l’archive ZIP.');
        }

        $pdfPaths = [];
        // A fatal error (execution time, memory) skips "finally": the working files are removed at shutdown too.
        register_shutdown_function(static function () use ($workingDir): void {
            if (is_dir($workingDir)) {
                array_map('unlink', glob($workingDir.DIRECTORY_SEPARATOR.'*') ?: []);
                @rmdir($workingDir);
            }
        });
        $names = [];
        $completed = false;
        $final = null;
        try {
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                $invoices = Invoice::query()->where('organization_id', $organization->getKey())
                    ->where('status', InvoiceStatus::Issued->value)->whereIn('id', $batch)
                    ->with(['lines', 'stampApposition', 'salesOrder:id,order_number', 'issuedBy:id,name'])
                    ->orderBy('invoice_date')->orderBy('id')->get();
                // A document that left the selection meanwhile (corrected, cancelled) must not silently disappear.
                abort_if($invoices->count() !== count($batch), 422, 'Les factures ont changé pendant la préparation : relancez le téléchargement.');

                foreach ($invoices as $invoice) {
                    $path = $workingDir.DIRECTORY_SEPARATOR.Str::random(24).'.pdf';
                    $pdfPaths[] = $path;
                    $bytes = $this->documents->invoice($invoice)['bytes'];
                    if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
                        throw new RuntimeException('Impossible d’écrire un fichier PDF temporaire.');
                    }
                    unset($bytes);
                    if (! $zip->addFile($path, $this->entryName($invoice, $names))) {
                        throw new RuntimeException('Impossible d’ajouter un document à l’archive ZIP.');
                    }
                }
                unset($invoices);
                // Dompdf leaves reference cycles behind every document.
                gc_collect_cycles();
            }
            $completed = true;
        } finally {
            // addFile() reads the PDFs when the archive is closed: they are removed only afterwards.
            $closed = $zip->close();
            if ($completed && $closed) {
                // Out of the working directory (a private, unpredictable name), so the directory can go now.
                $final = tempnam(sys_get_temp_dir(), 'finance_register_zip_');
                if ($final !== false && ! rename($zipPath, $final)) {
                    @unlink($final);
                    $final = false;
                }
            }
            foreach ([...$pdfPaths, $zipPath] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            @rmdir($workingDir);
        }

        if (! is_string($final)) {
            throw new RuntimeException('Impossible de finaliser l’archive ZIP.');
        }
        // Also covers a request killed before the response removed the archive.
        register_shutdown_function(static fn () => is_file($final) && @unlink($final));

        return ['path' => $final, 'filename' => "Factures_{$filters->period->month}.zip", 'rows' => count($ids)];
    }

    /**
     * "Facture_<official number>[_V<version>].pdf", safe on every file system and unique in the archive.
     *
     * @param  array<string, true>  $used  lower-cased names already in the archive
     */
    private function entryName(Invoice $invoice, array &$used): string
    {
        $number = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->invoice_number), '-.') ?: 'document';
        $name = 'Facture_'.$number.($invoice->version > 1 ? '_V'.$invoice->version : '');
        // Only distinct numbers that sanitise to the same name ever need a suffix: the record id first, then a counter
        // in case another official number already looks like the suffixed name.
        $candidate = $name;
        for ($attempt = 1; isset($used[strtolower($candidate)]); $attempt++) {
            $candidate = $name.'_'.$invoice->getKey().($attempt > 1 ? '_'.$attempt : '');
        }
        $used[strtolower($candidate)] = true;

        return $candidate.'.pdf';
    }

    /** A fresh private directory per export; directories abandoned by a killed request are swept after an hour. */
    private function workingDirectory(Organization $organization): string
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.self::DIRECTORY;
        foreach (glob($base.DIRECTORY_SEPARATOR."org{$organization->getKey()}-*", GLOB_ONLYDIR) ?: [] as $stale) {
            if (filemtime($stale) < now()->subHour()->getTimestamp()) {
                array_map('unlink', glob($stale.DIRECTORY_SEPARATOR.'*') ?: []);
                @rmdir($stale);
            }
        }

        $directory = $base.DIRECTORY_SEPARATOR.'org'.$organization->getKey().'-'.Str::random(32);
        if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Impossible de préparer le répertoire temporaire d’export.');
        }

        return $directory;
    }
}
