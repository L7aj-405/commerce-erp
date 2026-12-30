<?php

namespace App\Console\Commands;

use App\Enums\TransferRequestReason;
use App\Enums\TransferRequestStatus;
use App\Models\TransferRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * CP-07 / MA-00 D-01 predeployment check. READ-ONLY: lists transfer requests already SHIPPED before the transit hold
 * existed (no active TransferRequest reservation at the source). Their units are still counted as available at the
 * source until reception. It never creates, releases or edits anything: the operator decides (receive the transfer,
 * or review the source stock) after reading the report.
 */
class TransferTransitHoldReportCommand extends Command
{
    protected $signature = 'inventory:transit-hold-report {--organization= : Limit to one organization id} {--json : Machine-readable output}';

    protected $description = 'Read-only report of shipped transfers whose free lines have no transit hold (legacy, pre MA-00).';

    public function handle(): int
    {
        $rows = DB::table('transfer_requests as tr')
            ->join('transfer_request_lines as l', fn ($j) => $j->on('l.transfer_request_id', '=', 'tr.id')->on('l.organization_id', '=', 'tr.organization_id'))
            ->where('tr.status', TransferRequestStatus::Shipped->value)
            ->where('l.reason', '!=', TransferRequestReason::OrderFulfillment->value)
            ->when($this->option('organization'), fn ($q, $id) => $q->where('tr.organization_id', (int) $id))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('inventory_reservations as r')
                ->whereColumn('r.organization_id', 'tr.organization_id')->whereColumn('r.warehouse_id', 'tr.source_warehouse_id')
                ->whereColumn('r.reference_id', 'tr.id')->whereColumn('r.product_variant_id', 'l.product_variant_id')
                ->where('r.reference_type', TransferRequest::class)->where('r.status', 'active'))
            ->orderBy('tr.organization_id')->orderBy('tr.id')
            ->get(['tr.organization_id', 'tr.id', 'tr.request_number', 'tr.source_warehouse_id', 'tr.shipped_at', 'l.product_variant_id', 'l.quantity']);

        if ($this->option('json')) {
            $this->line((string) json_encode(['count' => $rows->count(), 'rows' => $rows], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        if ($rows->isEmpty()) {
            $this->info('Aucun transfert expédié sans réservation de transit. Rien à traiter.');

            return self::SUCCESS;
        }
        $this->warn($rows->count().' ligne(s) de transfert expédiées sans réservation de transit (lecture seule, rien n’a été modifié) :');
        $this->table(['Org', 'Transfert', 'N°', 'Dépôt source', 'Expédié le', 'Variante', 'Quantité'], $rows->map(fn ($r) => (array) $r)->all());
        $this->line('Action conseillée : réceptionner ces transferts, ou vérifier le stock disponible au dépôt source.');

        return self::SUCCESS;
    }
}
