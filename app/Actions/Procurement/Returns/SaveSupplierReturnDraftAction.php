<?php

namespace App\Actions\Procurement\Returns;

use App\Actions\Procurement\Returns\Concerns\AuthorizesSupplierReturn;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierReturnLineSource;
use App\Enums\SupplierReturnResolution;
use App\Enums\SupplierReturnStatus;
use App\Models\GoodsReceiptLine;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Procurement\Returns\SupplierDocumentNumberGenerator;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-07 T02: create or replace a supplier-return draft (RF-). A draft moves nothing: quantities are checked again, under
 * locks, when the return is shipped. Every line belongs to the return's purchase order; a quarantine line names the posted
 * goods-receipt line it takes from (same order line, same warehouse, the received variant); a stock line returns the
 * ordered variant or a variant received on that order line.
 */
class SaveSupplierReturnDraftAction
{
    use AuthorizesSupplierReturn;

    public function __construct(
        private readonly SupplierDocumentNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{purchase_order_id?: mixed, warehouse_id?: mixed, return_date?: mixed, reason?: mixed, carrier_reference?: mixed, notes?: mixed, row_version?: mixed, lines?: mixed}  $input
     */
    public function execute(User $actor, Organization $organization, array $input, ?SupplierReturn $existing = null): SupplierReturn
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);

        $orgId = (int) $organization->getKey();
        if ($existing !== null && (int) $existing->organization_id !== $orgId) {
            abort(404);
        }
        $purchaseOrderId = $existing?->purchase_order_id ?? (is_numeric($input['purchase_order_id'] ?? null) ? (int) $input['purchase_order_id'] : 0);
        $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey($purchaseOrderId)->with('store')->first();
        if ($purchaseOrder === null) {
            throw ValidationException::withMessages(['purchase_order_id' => 'Choisissez la commande fournisseur concernée.']);
        }
        $this->authorizeSupplierDocument($actor, $organization, $purchaseOrder->store, 'procurement.returns.manage');
        if (! in_array($purchaseOrder->status, [PurchaseOrderStatus::Ordered, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received], true)) {
            throw ValidationException::withMessages(['purchase_order_id' => 'Seule une commande passée (et reçue au moins en partie) peut faire l’objet d’un retour.']);
        }
        $data = $this->validated($organization, $purchaseOrder, $input);

        return DB::transaction(function () use ($actor, $organization, $orgId, $purchaseOrder, $existing, $data, $input) {
            if ($existing !== null) {
                $return = SupplierReturn::query()->where('organization_id', $orgId)->whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
                if ($return->status !== SupplierReturnStatus::Draft) {
                    throw ValidationException::withMessages(['supplier_return' => 'Seul un brouillon peut être modifié.']);
                }
                if (! is_numeric($input['row_version'] ?? null) || (int) $input['row_version'] !== (int) $return->row_version) {
                    throw ValidationException::withMessages(['supplier_return' => 'Ce retour a été modifié entre-temps. Rechargez la page.']);
                }
                $old = ['warehouse_id' => (int) $return->warehouse_id, 'lines' => $return->lines()->count()];
                SupplierReturnLine::query()->where('organization_id', $orgId)->where('supplier_return_id', $return->getKey())->delete();
                $return->row_version = (int) $return->row_version + 1;
            } else {
                $return = new SupplierReturn;
                $return->organization_id = $orgId;
                $return->store_id = $purchaseOrder->store_id;
                $return->supplier_id = $purchaseOrder->supplier_id;
                $return->purchase_order_id = $purchaseOrder->getKey();
                $return->status = SupplierReturnStatus::Draft;
                $return->created_by_user_id = $actor->getKey();
                $return->return_number = $this->numbers->nextReturn($organization);
                $old = null;
            }
            $return->warehouse_id = $data['warehouse_id'];
            $return->return_date = $data['return_date'];
            $return->reason = $data['reason'];
            $return->carrier_reference = $data['carrier_reference'];
            $return->notes = $data['notes'];
            $return->save();

            foreach ($data['lines'] as $index => $line) {
                $row = new SupplierReturnLine;
                $row->organization_id = $orgId;
                $row->supplier_return_id = $return->getKey();
                $row->position = $index + 1;
                $row->purchase_order_line_id = $line['purchase_order_line_id'];
                $row->product_variant_id = $line['product_variant_id'];
                $row->source = $line['source'];
                $row->goods_receipt_line_id = $line['goods_receipt_line_id'];
                $row->quantity = $line['quantity'];
                $row->resolution = $line['resolution'];
                $row->credited_quantity = '0';
                $row->reason = $line['reason'];
                $row->save();
            }

            $this->audit->record($old === null ? 'supplier_return.created' : 'supplier_return.updated', $actor, $organization, $purchaseOrder->store, $return,
                oldValues: $old ?? [], newValues: ['return_number' => $return->return_number, 'purchase_order_number' => $purchaseOrder->purchase_order_number,
                    'warehouse_id' => $data['warehouse_id'], 'lines' => $data['lines']]);

            return $return->refresh();
        });
    }

    private function validated(Organization $organization, PurchaseOrder $purchaseOrder, array $input): array
    {
        $orgId = (int) $organization->getKey();
        $warehouse = is_numeric($input['warehouse_id'] ?? null) ? Warehouse::query()->where('organization_id', $orgId)->whereKey((int) $input['warehouse_id'])->first() : null;
        if ($warehouse === null) {
            throw ValidationException::withMessages(['warehouse_id' => 'Choisissez l’entrepôt d’où partent les articles.']);
        }
        $date = trim((string) ($input['return_date'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $date > BusinessTime::today($organization)) {
            throw ValidationException::withMessages(['return_date' => 'La date du retour doit être une date valide, au plus tard aujourd’hui.']);
        }
        $reason = trim(mb_substr((string) ($input['reason'] ?? ''), 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif du retour.']);
        }
        $lines = is_array($input['lines'] ?? null) ? array_values($input['lines']) : [];
        if ($lines === [] || count($lines) > 200) {
            throw ValidationException::withMessages(['lines' => 'Ajoutez entre 1 et 200 lignes.']);
        }

        $orderLines = PurchaseOrderLine::query()->where('organization_id', $orgId)->where('purchase_order_id', $purchaseOrder->getKey())->get()->keyBy('id');
        $grnLines = GoodsReceiptLine::query()->where('goods_receipt_lines.organization_id', $orgId)
            ->join('goods_receipts as r', fn ($join) => $join->on('r.id', '=', 'goods_receipt_lines.goods_receipt_id')->on('r.organization_id', '=', 'goods_receipt_lines.organization_id'))
            ->where('r.purchase_order_id', $purchaseOrder->getKey())->where('r.status', GoodsReceiptStatus::Posted->value)
            ->get(['goods_receipt_lines.*', 'r.warehouse_id as receipt_warehouse_id', 'r.receipt_number'])->keyBy('id');

        $clean = [];
        $seen = [];
        foreach ($lines as $index => $line) {
            $key = "lines.{$index}";
            $line = is_array($line) ? $line : [];
            $orderLine = is_numeric($line['purchase_order_line_id'] ?? null) ? $orderLines->get((int) $line['purchase_order_line_id']) : null;
            if ($orderLine === null) {
                throw ValidationException::withMessages(["{$key}.purchase_order_line_id" => 'Ligne de commande inconnue pour cette commande.']);
            }
            $source = SupplierReturnLineSource::tryFrom((string) ($line['source'] ?? ''));
            $resolution = SupplierReturnResolution::tryFrom((string) ($line['resolution'] ?? SupplierReturnResolution::Credit->value));
            if ($source === null) {
                throw ValidationException::withMessages(["{$key}.source" => 'Indiquez si les articles partent du stock ou de la quarantaine.']);
            }
            if ($resolution === null) {
                throw ValidationException::withMessages(["{$key}.resolution" => 'Choisissez avoir ou remplacement.']);
            }
            $quantity = (string) ($line['quantity'] ?? '');
            if (! is_numeric($quantity) || preg_match('/^\d+(\.\d{1,4})?$/D', trim($quantity)) !== 1 || Decimal::compare(Decimal::normalize($quantity), '0') <= 0) {
                throw ValidationException::withMessages(["{$key}.quantity" => 'La quantité doit être positive (4 décimales au plus).']);
            }
            $variantId = is_numeric($line['product_variant_id'] ?? null) ? (int) $line['product_variant_id'] : (int) $orderLine->product_variant_id;
            $grnLineId = null;
            if ($source === SupplierReturnLineSource::Quarantine) {
                $grnLine = is_numeric($line['goods_receipt_line_id'] ?? null) ? $grnLines->get((int) $line['goods_receipt_line_id']) : null;
                if ($grnLine === null || (int) $grnLine->purchase_order_line_id !== (int) $orderLine->getKey()
                    || (int) $grnLine->receipt_warehouse_id !== (int) $warehouse->getKey() || (int) $grnLine->received_variant_id !== $variantId) {
                    throw ValidationException::withMessages(["{$key}.goods_receipt_line_id" => 'Choisissez la ligne de réception en quarantaine (même ligne de commande, même entrepôt).']);
                }
                $grnLineId = (int) $grnLine->getKey();
            } else {
                $received = $grnLines->contains(fn ($grnLine) => (int) $grnLine->purchase_order_line_id === (int) $orderLine->getKey() && (int) $grnLine->received_variant_id === $variantId);
                if ($variantId !== (int) $orderLine->product_variant_id && ! $received) {
                    throw ValidationException::withMessages(["{$key}.product_variant_id" => 'Cet article n’a pas été reçu sur cette ligne de commande.']);
                }
            }
            $dedupe = implode(':', [$orderLine->getKey(), $variantId, $source->value, $grnLineId, $resolution->value]);
            if (isset($seen[$dedupe])) {
                throw ValidationException::withMessages(["{$key}.purchase_order_line_id" => 'Cette ligne est saisie deux fois : regroupez les quantités.']);
            }
            $seen[$dedupe] = true;
            $lineReason = trim(mb_substr((string) ($line['reason'] ?? ''), 0, 1000));
            $clean[] = [
                'purchase_order_line_id' => (int) $orderLine->getKey(),
                'product_variant_id' => $variantId,
                'source' => $source,
                'goods_receipt_line_id' => $grnLineId,
                'quantity' => InventoryQuantity::normalize($quantity),
                'resolution' => $resolution,
                'reason' => $lineReason === '' ? null : $lineReason,
            ];
        }

        $notes = trim((string) ($input['notes'] ?? ''));
        $carrier = trim(mb_substr((string) ($input['carrier_reference'] ?? ''), 0, 255));

        return [
            'warehouse_id' => (int) $warehouse->getKey(),
            'return_date' => $date,
            'reason' => $reason,
            'carrier_reference' => $carrier === '' ? null : $carrier,
            'notes' => $notes === '' ? null : mb_substr($notes, 0, 5000),
            'lines' => $clean,
        ];
    }
}
