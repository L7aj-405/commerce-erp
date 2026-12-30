<?php

namespace App\Services\Finance\Export;

use App\Enums\SupplierInvoiceStatus;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\Exports\ExportConfig;
use App\Services\Exports\ExportReportRegistry;
use App\Services\Exports\ExportStudio;
use App\Services\Finance\FinancePeriod;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * PUR-08 P8-10: the supplier side of the accountant dossier — purchase journal, purchase VAT, supplier-invoice register
 * (the Export Studio reports, full template, Excel) and the attachments of the period's approved supplier invoices.
 * Optional parts of the existing package; each one needs exactly the permissions of its standalone report.
 */
class SupplierAccountantParts
{
    public const PARTS = ['purchase_journal', 'purchase_vat', 'supplier_invoice_register', 'supplier_invoice_attachments'];

    private const REPORTS = [
        'purchase_journal' => ['purchase_journal', 'Journal_achats'],
        'purchase_vat' => ['purchase_vat', 'TVA_achats'],
        'supplier_invoice_register' => ['supplier_invoices', 'Registre_factures_fournisseurs'],
    ];

    /** A ZIP is built in memory: attachments beyond these bounds are listed, not copied. */
    private const MAX_ATTACHMENTS = 300;

    private const MAX_ATTACHMENT_BYTES = 100 * 1024 * 1024;

    public function __construct(
        private readonly ExportReportRegistry $reports,
        private readonly ExportStudio $studio,
        private readonly SupplierInvoiceStoreAccess $stores,
    ) {}

    /** Refuses (403) a selected part the member may not export, before anything is built. */
    public function authorize(User $user, Organization $organization, array $parts): void
    {
        foreach (array_intersect(self::PARTS, $parts) as $part) {
            $this->reports->forMember(self::REPORTS[$part][0] ?? 'supplier_invoices', $user, $organization);
        }
    }

    /**
     * @param  list<string>  $parts
     * @return array<string, string> file name => bytes
     */
    public function files(User $user, Organization $organization, FinancePeriod $period, ?Store $store, array $parts): array
    {
        $files = [];
        $filters = ['from' => $period->start->toDateString(), 'to' => $period->end->toDateString(), 'store_id' => $store?->getKey()];
        foreach (self::REPORTS as $part => [$key, $stem]) {
            if (! in_array($part, $parts, true)) {
                continue;
            }
            $report = $this->reports->forMember($key, $user, $organization);
            $columns = $report->columns($user, $organization);
            $config = ExportConfig::builtIns($columns, 'xlsx')[0]['config'];
            try {
                ['config' => $built, 'document' => $document] = $this->studio->document($user, $organization, $report, $config, $filters);
            } catch (ValidationException $e) {
                // An empty part never breaks the package: its absence is stated (as the customer invoice register does).
                $files["{$stem}_{$period->month}_VIDE.txt"] = "Aucune ligne pour {$period->month}".($store ? ' — '.$store->name : ' — tous les magasins visibles').".\n";

                continue;
            }
            $path = $this->studio->xlsxFile($document, $built);
            $files["{$stem}_{$period->month}.xlsx"] = (string) file_get_contents($path);
            @unlink($path);
        }
        if (in_array('supplier_invoice_attachments', $parts, true)) {
            $files += $this->attachments($user, $organization, $period, $store);
        }

        return $files;
    }

    /** @return array<string, string> */
    private function attachments(User $user, Organization $organization, FinancePeriod $period, ?Store $store): array
    {
        $visible = $this->stores->visibleStoreIds($user, $organization);
        $storeIds = $store === null ? $visible : array_values(array_intersect($visible, [(int) $store->getKey()]));
        $rows = DB::table('supplier_invoice_attachments as a')
            ->join('supplier_invoices as i', fn ($join) => $join->on('i.id', '=', 'a.supplier_invoice_id')->on('i.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organization->getKey())->whereIn('i.store_id', $storeIds === [] ? [0] : $storeIds)
            ->where('i.status', SupplierInvoiceStatus::Approved->value)
            ->whereDate('i.invoice_date', '>=', $period->start->toDateString())->whereDate('i.invoice_date', '<=', $period->end->toDateString())
            ->orderBy('i.internal_number')->orderBy('a.id')
            ->get(['a.id', 'a.disk', 'a.storage_key', 'a.original_name', 'a.size_bytes', 'i.internal_number']);

        $files = [];
        $skipped = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $name = 'Pieces_fournisseurs/'.preg_replace('/[^A-Za-z0-9._-]+/', '_', "{$row->internal_number}_{$row->id}_{$row->original_name}");
            $disk = Storage::disk((string) $row->disk);
            if (count($files) >= self::MAX_ATTACHMENTS || $bytes + (int) $row->size_bytes > self::MAX_ATTACHMENT_BYTES || ! $disk->exists((string) $row->storage_key)) {
                $skipped[] = "{$row->internal_number} — {$row->original_name}";

                continue;
            }
            $files[$name] = (string) $disk->get((string) $row->storage_key);
            $bytes += (int) $row->size_bytes;
        }
        if ($rows->isEmpty()) {
            $files["Pieces_fournisseurs_{$period->month}_VIDE.txt"] = "Aucune pièce jointe de facture fournisseur approuvée pour {$period->month}.\n";
        } elseif ($skipped !== []) {
            $files['Pieces_fournisseurs/A_TELECHARGER_SEPAREMENT.txt'] = "Pièces non incluses (taille du dossier ou fichier introuvable) — à télécharger depuis la fiche facture :\n- ".implode("\n- ", $skipped)."\n";
        }

        return $files;
    }
}
