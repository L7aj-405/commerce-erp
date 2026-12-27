<?php

namespace App\Actions\Procurement\Returns;

use App\Actions\Procurement\Returns\Concerns\AuthorizesSupplierReturn;
use App\Enums\SupplierCreditNoteLineKind;
use App\Enums\SupplierCreditNoteStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SupplierReturnResolution;
use App\Enums\SupplierReturnStatus;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\SupplierCreditNoteLine;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\Returns\SupplierDocumentNumberGenerator;
use App\Services\SupplierInvoices\SupplierInvoiceCalculator;
use App\Services\SupplierInvoices\SupplierInvoiceDuplicateGuard;
use App\Services\SupplierInvoices\SupplierInvoiceSettings;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\ExchangeRateSnapshot;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-07 T03: create or replace a supplier credit-note draft (AVF-). Lines (P7-3):
 * - `return`: credits goods of a shipped return line (resolution credit); quantity ≤ returned − already credited, checked
 *   again under lock at approval;
 * - `price`: rebate on a line of a purchase order of the supplier (revalues stock at approval, D-C2 coverage);
 * - `other`: any other credit (charges, penalties), never valued.
 * Amounts are positive (what the supplier owes back). The supplier's number + year is unique per supplier (as invoices).
 */
class SaveSupplierCreditNoteDraftAction
{
    use AuthorizesSupplierReturn;

    public function __construct(
        private readonly SupplierDocumentNumberGenerator $numbers,
        private readonly SupplierInvoiceCalculator $calculator,
        private readonly SupplierInvoiceDuplicateGuard $duplicates,
        private readonly SupplierInvoiceSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $actor, Organization $organization, array $input, ?SupplierCreditNote $existing = null): SupplierCreditNote
    {
        $orgId = (int) $organization->getKey();
        if ($existing !== null && (int) $existing->organization_id !== $orgId) {
            abort(404);
        }
        // Block C closure of Block B: creating or editing a credit note follows the supplier-invoice activation policy.
        // Existing notes stay readable, allocatable and voidable while the feature is off.
        if (! $this->settings->enabledFor($organization)) {
            throw ValidationException::withMessages(['supplier_id' => 'Les factures fournisseurs sont désactivées : aucun nouvel avoir fournisseur ne peut être saisi.']);
        }
        $supplierId = $existing?->supplier_id ?? (is_numeric($input['supplier_id'] ?? null) ? (int) $input['supplier_id'] : 0);
        $supplier = Supplier::query()->where('organization_id', $orgId)->whereKey($supplierId)->first();
        if ($supplier === null || ! $supplier->active) {
            throw ValidationException::withMessages(['supplier_id' => 'Le fournisseur sélectionné est invalide ou inactif.']);
        }
        [$return, $purchaseOrder, $invoice] = $this->references($orgId, $supplier, $input, $existing);
        $storeId = $return?->store_id ?? $purchaseOrder?->store_id ?? $invoice?->store_id ?? $existing?->store_id ?? (is_numeric($input['store_id'] ?? null) ? (int) $input['store_id'] : 0);
        $store = Store::query()->where('organization_id', $orgId)->whereKey($storeId)->first();
        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => 'Choisissez le magasin concerné.']);
        }
        $this->authorizeSupplierDocument($actor, $organization, $store, 'supplier_credit_notes.manage');

        $currency = strtoupper(trim((string) ($input['currency_code'] ?? $purchaseOrder?->currency_code ?? $invoice?->currency_code ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ValidationException::withMessages(['currency_code' => 'Indiquez la devise de l’avoir.']);
        }
        foreach ([$purchaseOrder?->currency_code, $invoice?->currency_code] as $documentCurrency) {
            if ($documentCurrency !== null && strtoupper((string) $documentCurrency) !== $currency) {
                throw ValidationException::withMessages(['currency_code' => "L’avoir doit être dans la devise du document d’origine ({$documentCurrency})."]);
            }
        }
        $exchange = ExchangeRateSnapshot::from($organization, $currency, $input['exchange_rate'] ?? null, $input['exchange_rate_date'] ?? null);
        $date = trim((string) ($input['credit_note_date'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $date > BusinessTime::today($organization)) {
            throw ValidationException::withMessages(['credit_note_date' => 'La date de l’avoir doit être une date valide, au plus tard aujourd’hui.']);
        }
        $number = trim((string) ($input['credit_note_number'] ?? ''));
        if ($number === '' || mb_strlen($number) > 64) {
            throw ValidationException::withMessages(['credit_note_number' => 'Indiquez le numéro de l’avoir du fournisseur (64 caractères au plus).']);
        }
        $dedupeKey = $this->duplicates->key($number, $date);
        $lines = $this->lines($orgId, $supplier, $currency, (int) $store->getKey(), $return, $purchaseOrder, is_array($input['lines'] ?? null) ? array_values($input['lines']) : []);
        $totals = $this->calculator->calculate(array_map(fn (array $line) => ['quantity' => $line['quantity'], 'unit_price_ht' => $line['unit_price_ht'],
            'tax_rate_percent' => $line['tax_rate_percent']], $lines), '0', $this->settings->roundingTolerance());
        $notes = trim((string) ($input['notes'] ?? ''));

        return DB::transaction(function () use ($actor, $organization, $orgId, $supplier, $store, $return, $purchaseOrder, $invoice, $currency, $exchange, $date, $number, $dedupeKey, $lines, $totals, $notes, $existing, $input) {
            if ($existing !== null) {
                $note = SupplierCreditNote::query()->where('organization_id', $orgId)->whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
                if ($note->status !== SupplierCreditNoteStatus::Draft) {
                    throw ValidationException::withMessages(['credit_note' => 'Seul un brouillon peut être modifié.']);
                }
                if (! is_numeric($input['row_version'] ?? null) || (int) $input['row_version'] !== (int) $note->row_version) {
                    throw ValidationException::withMessages(['credit_note' => 'Cet avoir a été modifié entre-temps. Rechargez la page.']);
                }
                $old = ['total_ttc' => (string) $note->total_ttc, 'lines' => $note->lines()->count()];
                SupplierCreditNoteLine::query()->where('organization_id', $orgId)->where('supplier_credit_note_id', $note->getKey())->delete();
                $note->row_version = (int) $note->row_version + 1;
            } else {
                $note = new SupplierCreditNote;
                $note->organization_id = $orgId;
                $note->supplier_id = $supplier->getKey();
                $note->status = SupplierCreditNoteStatus::Draft;
                $note->created_by_user_id = $actor->getKey();
                $note->internal_number = $this->numbers->nextCreditNote($organization);
                $note->row_version = 1;
                $old = null;
            }
            $duplicate = SupplierCreditNote::query()->where('organization_id', $orgId)->where('supplier_id', $supplier->getKey())->where('dedupe_key', $dedupeKey)
                ->when($note->exists, fn ($query) => $query->where('id', '!=', $note->getKey()))->first(['internal_number']);
            if ($duplicate) {
                throw ValidationException::withMessages(['credit_note_number' => "Un avoir n° {$number} existe déjà pour ce fournisseur cette année ({$duplicate->internal_number})."]);
            }
            $note->store_id = $store->getKey();
            $note->supplier_return_id = $return?->getKey();
            $note->purchase_order_id = $purchaseOrder?->getKey();
            $note->supplier_invoice_id = $invoice?->getKey();
            $note->credit_note_number = $number;
            $note->dedupe_key = $dedupeKey;
            $note->credit_note_date = $date;
            $note->currency_code = $currency;
            $note->exchange_rate = $exchange['exchange_rate'];
            $note->exchange_rate_date = $exchange['exchange_rate_date'];
            $note->subtotal_ht = $totals['subtotal_ht'];
            $note->total_tva = $totals['total_tva'];
            $note->total_ttc = $totals['total_ttc'];
            $note->notes = $notes === '' ? null : mb_substr($notes, 0, 5000);
            $note->last_saved_by_user_id = $actor->getKey();
            $note->save();

            foreach ($lines as $index => $line) {
                $row = new SupplierCreditNoteLine;
                $row->organization_id = $orgId;
                $row->supplier_credit_note_id = $note->getKey();
                $row->position = $index + 1;
                $row->kind = $line['kind'];
                $row->description = $line['description'];
                $row->purchase_order_line_id = $line['purchase_order_line_id'];
                $row->supplier_return_line_id = $line['supplier_return_line_id'];
                $row->product_variant_id = $line['product_variant_id'];
                $row->quantity = $line['quantity'];
                $row->unit_price_ht = $line['unit_price_ht'];
                $row->tax_rate_percent = $line['tax_rate_percent'];
                $row->line_ht = $totals['lines'][$index]['line_ht'];
                $row->line_tva = $totals['lines'][$index]['line_tva'];
                $row->line_ttc = $totals['lines'][$index]['line_ttc'];
                $row->save();
            }

            $this->audit->record($old === null ? 'supplier_credit_note.created' : 'supplier_credit_note.updated', $actor, $organization, $store, $note,
                oldValues: $old ?? [], newValues: ['internal_number' => $note->internal_number, 'credit_note_number' => $number, 'supplier_id' => (int) $supplier->getKey(),
                    'currency_code' => $currency, 'exchange_rate' => $exchange['exchange_rate'], 'total_ttc' => $totals['total_ttc'],
                    'lines' => array_map(fn (array $line) => ['kind' => $line['kind']->value] + array_diff_key($line, ['kind' => true]), $lines)]);

            return $note->refresh();
        });
    }

    /** @return array{0: ?SupplierReturn, 1: ?PurchaseOrder, 2: ?SupplierInvoice} */
    private function references(int $orgId, Supplier $supplier, array $input, ?SupplierCreditNote $existing): array
    {
        $returnId = array_key_exists('supplier_return_id', $input) ? $input['supplier_return_id'] : $existing?->supplier_return_id;
        $return = null;
        if (is_numeric($returnId)) {
            $return = SupplierReturn::query()->where('organization_id', $orgId)->whereKey((int) $returnId)->first();
            if ($return === null || (int) $return->supplier_id !== (int) $supplier->getKey() || $return->status !== SupplierReturnStatus::Shipped) {
                throw ValidationException::withMessages(['supplier_return_id' => 'Choisissez un retour expédié de ce fournisseur.']);
            }
        }
        $orderId = $return?->purchase_order_id ?? (array_key_exists('purchase_order_id', $input) ? $input['purchase_order_id'] : $existing?->purchase_order_id);
        $purchaseOrder = null;
        if (is_numeric($orderId)) {
            $purchaseOrder = PurchaseOrder::query()->where('organization_id', $orgId)->whereKey((int) $orderId)->first();
            if ($purchaseOrder === null || (int) $purchaseOrder->supplier_id !== (int) $supplier->getKey()) {
                throw ValidationException::withMessages(['purchase_order_id' => 'Choisissez une commande de ce fournisseur.']);
            }
        }
        $invoiceId = array_key_exists('supplier_invoice_id', $input) ? $input['supplier_invoice_id'] : $existing?->supplier_invoice_id;
        $invoice = null;
        if (is_numeric($invoiceId)) {
            $invoice = SupplierInvoice::query()->where('organization_id', $orgId)->whereKey((int) $invoiceId)->first();
            if ($invoice === null || (int) $invoice->supplier_id !== (int) $supplier->getKey() || $invoice->status !== SupplierInvoiceStatus::Approved) {
                throw ValidationException::withMessages(['supplier_invoice_id' => 'Choisissez une facture approuvée de ce fournisseur.']);
            }
        }

        return [$return, $purchaseOrder, $invoice];
    }

    /** @return list<array<string, mixed>> */
    private function lines(int $orgId, Supplier $supplier, string $currency, int $storeId, ?SupplierReturn $return, ?PurchaseOrder $purchaseOrder, array $input): array
    {
        if ($input === [] || count($input) > 200) {
            throw ValidationException::withMessages(['lines' => 'Ajoutez entre 1 et 200 lignes.']);
        }
        $clean = [];
        foreach ($input as $index => $line) {
            $key = "lines.{$index}";
            $line = is_array($line) ? $line : [];
            $kind = SupplierCreditNoteLineKind::tryFrom((string) ($line['kind'] ?? ''));
            if ($kind === null) {
                throw ValidationException::withMessages(["{$key}.kind" => 'Choisissez le type de ligne (retour, prix ou autre).']);
            }
            $quantity = trim((string) ($line['quantity'] ?? ''));
            if (preg_match('/^\d+(\.\d{1,4})?$/D', $quantity) !== 1 || Decimal::compare($quantity, '0') <= 0) {
                throw ValidationException::withMessages(["{$key}.quantity" => 'La quantité doit être positive (4 décimales au plus).']);
            }
            $unit = trim((string) ($line['unit_price_ht'] ?? ''));
            if (preg_match('/^\d+(\.\d{1,4})?$/D', $unit) !== 1) {
                throw ValidationException::withMessages(["{$key}.unit_price_ht" => 'Le prix unitaire HT doit être un montant positif (4 décimales au plus).']);
            }
            $tax = trim((string) ($line['tax_rate_percent'] ?? '0'));
            if (preg_match('/^\d{1,3}(\.\d{1,4})?$/D', $tax) !== 1 || Decimal::compare($tax, '100') > 0) {
                throw ValidationException::withMessages(["{$key}.tax_rate_percent" => 'Le taux de TVA doit être compris entre 0 et 100.']);
            }
            $description = trim(mb_substr((string) ($line['description'] ?? ''), 0, 255));
            $orderLineId = null;
            $returnLineId = null;
            $variantId = null;
            if ($kind === SupplierCreditNoteLineKind::Return) {
                $returnLine = is_numeric($line['supplier_return_line_id'] ?? null)
                    ? SupplierReturnLine::query()->where('organization_id', $orgId)->whereKey((int) $line['supplier_return_line_id'])->with(['supplierReturn', 'productVariant.product', 'purchaseOrderLine.purchaseOrder'])->first() : null;
                if ($returnLine === null || (int) $returnLine->supplierReturn->supplier_id !== (int) $supplier->getKey()
                    || (int) $returnLine->supplierReturn->store_id !== $storeId
                    || strtoupper((string) $returnLine->purchaseOrderLine?->purchaseOrder?->currency_code) !== $currency
                    || $returnLine->supplierReturn->status !== SupplierReturnStatus::Shipped || $returnLine->resolution !== SupplierReturnResolution::Credit
                    || ($return !== null && (int) $returnLine->supplier_return_id !== (int) $return->getKey())
                    || ($purchaseOrder !== null && (int) $returnLine->purchaseOrderLine?->purchase_order_id !== (int) $purchaseOrder->getKey())) {
                    throw ValidationException::withMessages(["{$key}.supplier_return_line_id" => 'Choisissez une ligne d’un retour expédié de ce fournisseur, à créditer (même magasin, devise de la commande).']);
                }
                $open = Decimal::subtract((string) $returnLine->quantity, (string) $returnLine->credited_quantity);
                if (Decimal::compare($quantity, $open) > 0) {
                    $open = InventoryQuantity::normalize($open);
                    throw ValidationException::withMessages(["{$key}.quantity" => "Il ne reste que {$open} à créditer sur cette ligne de retour."]);
                }
                $returnLineId = (int) $returnLine->getKey();
                $orderLineId = (int) $returnLine->purchase_order_line_id;
                $variantId = (int) $returnLine->product_variant_id;
                $description = $description !== '' ? $description : trim(($returnLine->productVariant?->product?->name ?? '').' '.($returnLine->productVariant?->sku ?? ''));
            } elseif ($kind === SupplierCreditNoteLineKind::Price) {
                $orderLine = is_numeric($line['purchase_order_line_id'] ?? null)
                    ? PurchaseOrderLine::query()->where('organization_id', $orgId)->whereKey((int) $line['purchase_order_line_id'])->with('purchaseOrder')->first() : null;
                if ($orderLine === null || (int) $orderLine->purchaseOrder->supplier_id !== (int) $supplier->getKey()
                    || strtoupper((string) $orderLine->purchaseOrder->currency_code) !== $currency
                    || ($purchaseOrder !== null && (int) $orderLine->purchase_order_id !== (int) $purchaseOrder->getKey())) {
                    throw ValidationException::withMessages(["{$key}.purchase_order_line_id" => 'Choisissez une ligne d’une commande de ce fournisseur, dans la devise de l’avoir.']);
                }
                if ((int) $orderLine->purchaseOrder->store_id !== $storeId) {
                    throw ValidationException::withMessages(["{$key}.purchase_order_line_id" => 'Cette ligne de commande appartient à un autre magasin.']);
                }
                // P7-3: a rebate corrects an invoiced price: the PO line must carry an approved supplier invoice, and the
                // quantity cannot exceed what the line received.
                $invoiced = DB::table('supplier_invoice_lines as l')
                    ->join('supplier_invoices as i', fn ($join) => $join->on('i.id', '=', 'l.supplier_invoice_id')->on('i.organization_id', '=', 'l.organization_id'))
                    ->where('l.organization_id', $orgId)->where('l.purchase_order_line_id', $orderLine->getKey())
                    ->where('i.status', SupplierInvoiceStatus::Approved->value)->exists();
                if (! $invoiced) {
                    throw ValidationException::withMessages(["{$key}.purchase_order_line_id" => 'Aucune facture fournisseur approuvée sur cette ligne de commande : une remise de prix corrige une facture.']);
                }
                if (Decimal::compare($quantity, (string) $orderLine->received_quantity) > 0) {
                    $received = InventoryQuantity::normalize((string) $orderLine->received_quantity);
                    throw ValidationException::withMessages(["{$key}.quantity" => "La quantité dépasse la quantité reçue sur la ligne de commande ({$received})."]);
                }
                $orderLineId = (int) $orderLine->getKey();
                $variantId = is_numeric($line['product_variant_id'] ?? null) ? (int) $line['product_variant_id'] : (int) $orderLine->product_variant_id;
                $received = $variantId === (int) $orderLine->product_variant_id || DB::table('goods_receipt_lines')->where('organization_id', $orgId)
                    ->where('purchase_order_line_id', $orderLineId)->where('received_variant_id', $variantId)->exists();
                if (! $received) {
                    throw ValidationException::withMessages(["{$key}.product_variant_id" => 'Cet article n’a pas été reçu sur cette ligne de commande.']);
                }
            }
            if ($description === '') {
                throw ValidationException::withMessages(["{$key}.description" => 'Indiquez le libellé de la ligne.']);
            }
            $clean[] = [
                'kind' => $kind,
                'description' => $description,
                'purchase_order_line_id' => $orderLineId,
                'supplier_return_line_id' => $returnLineId,
                'product_variant_id' => $variantId,
                'quantity' => InventoryQuantity::normalize($quantity),
                'unit_price_ht' => Decimal::normalize($unit),
                'tax_rate_percent' => Decimal::normalize($tax),
            ];
        }

        return $clean;
    }
}
