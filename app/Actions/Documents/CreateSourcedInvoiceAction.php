<?php

namespace App\Actions\Documents;

use App\Actions\Documents\Concerns\AuthorizesDocumentAction;
use App\Enums\DeliveryNoteStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SalesOrderDiscountType;
use App\Enums\SalesOrderStatus;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\InvoiceFamily;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineSource;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Documents\InvoicedQuantityLedger;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentSnapshotVerifier;
use App\Services\DocumentTemplateRegistry;
use App\Services\Policies\CommercialPolicyResolver;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CP-04: a partial or consolidated invoice draft, built from delivered quantities or issued delivery notes.
 *
 * Each invoice is its own family (own number, own correction history). Quantities come from the InvoicedQuantityLedger
 * under the row locks of every order involved (ascending id), so concurrent drafts can never bill the same unit.
 * Amounts are the order-line snapshot pro rata; the invoice that completes a line takes the exact remainder, so the
 * parts always add up to the order line to the centime (discounts, promotions and VAT included). Never mixes with a
 * full invoice on the same order.
 */
class CreateSourcedInvoiceAction
{
    use AuthorizesDocumentAction;

    public function __construct(
        private readonly InvoicedQuantityLedger $ledger,
        private readonly CommercialPolicyResolver $policies,
        private readonly DocumentSnapshotVerifier $verifier,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly DocumentTemplateRegistry $templates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  delivery_note_ids: list<int> | lines: list<array{sales_order_line_id: int, quantity: string}>,
     *                                      invoice_date, notes, representative_name, payment_method_summary
     */
    public function execute(User $actor, array $data): Invoice
    {
        $organizationId = (int) $actor->active_organization_id;
        [$requested, $noteLines] = $this->requested($organizationId, $data);
        $orderIds = collect($requested)->pluck('sales_order_id')->unique()->sort()->values();
        $first = SalesOrder::query()->where('organization_id', $organizationId)->whereKey($orderIds->first())->with('organization')->firstOrFail();
        foreach (SalesOrder::query()->where('organization_id', $organizationId)->whereIn('id', $orderIds)->get() as $order) {
            $this->authorizeOrderDocument($actor, $order, 'invoices.create');
        }
        $invoiceDate = $data['invoice_date'] ?? BusinessTime::today($first->organization);
        $this->authorizeBusinessDate($actor, $first->organization, $invoiceDate, 'invoices.backdate');

        return DB::transaction(function () use ($actor, $data, $requested, $noteLines, $orderIds, $organizationId, $invoiceDate) {
            /** @var Collection<int, SalesOrder> $orders */
            $orders = SalesOrder::query()->where('organization_id', $organizationId)->whereIn('id', $orderIds)->orderBy('id')
                ->lockForUpdate()->with(['lines', 'customer', 'organization', 'store', 'createdBy', 'currentRevision'])->get()->keyBy('id');
            $primary = $orders->first();
            $this->assertCompatible($orders, $noteLines);
            $consolidated = $orders->count() > 1 || collect($noteLines)->pluck('delivery_note_id')->unique()->count() > 1;

            // Quantities per order line, bounded by the ledger (and by each delivery-note line).
            $quantities = [];
            foreach ($requested as $row) {
                $quantities[$row['sales_order_line_id']] = InventoryQuantity::add($quantities[$row['sales_order_line_id']] ?? '0', $row['quantity']);
            }
            $available = $orders->flatMap(fn (SalesOrder $order) => $this->ledger->rows($order))->keyBy('sales_order_line_id');
            foreach ($quantities as $lineId => $quantity) {
                $row = $available->get($lineId);
                if ($row === null || InventoryQuantity::compare($quantity, $row['available']) > 0) {
                    throw ValidationException::withMessages(['lines' => sprintf('« %s » : %s à facturer, %s livré(s) et non encore facturé(s).',
                        $row['description'] ?? '#'.$lineId, $quantity, $row['available'] ?? '0')]);
                }
            }
            if ($noteLines !== []) {
                $already = $this->ledger->invoicedByDeliveryNoteLine($organizationId, array_keys($noteLines));
                foreach ($noteLines as $noteLineId => $noteLine) {
                    if (InventoryQuantity::compare(InventoryQuantity::add($already[$noteLineId] ?? '0', $noteLine['quantity']), $noteLine['documented']) > 0) {
                        throw ValidationException::withMessages(['delivery_note_ids' => 'Une ligne de bon de livraison est déjà facturée.']);
                    }
                }
            }

            $family = new InvoiceFamily;
            $family->organization_id = $organizationId;
            $family->canonical_invoice_number = null;
            $family->save();

            $invoice = new Invoice;
            $invoice->organization_id = $organizationId;
            $invoice->invoice_family_id = $family->getKey();
            $invoice->store_id = $primary->store_id;
            $invoice->sales_order_id = $primary->getKey();
            $invoice->scope = $consolidated ? Invoice::SCOPE_CONSOLIDATED : Invoice::SCOPE_PARTIAL;
            $invoice->customer_id = $primary->customer_id;
            $invoice->version = 1;
            $invoice->status = InvoiceStatus::Draft;
            $invoice->currency_code = $primary->currency_code;
            $invoice->invoice_date = $invoiceDate;
            foreach (['customer_name', 'customer_company', 'customer_email', 'customer_phone', 'customer_whatsapp_username'] as $field) {
                $invoice->{$field} = $primary->{$field};
            }
            $invoice->customer_tax_identifier = $primary->customer?->tax_identifier;
            $invoice->billing_address = $primary->customer?->billing_address;
            $invoice->representative_name = $data['representative_name'] ?? $primary->createdBy?->name;
            $invoice->payment_method_summary = $data['payment_method_summary'] ?? null;
            $invoice->notes = $data['notes'] ?? null;
            $invoice->seller_snapshot = $this->sellerProfile->snapshot($primary->organization, $primary->store);
            $invoice->template_version = $this->templates->currentInvoiceVersion();
            foreach (['subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax'] as $field) {
                $invoice->{$field} = '0.0000';
            }
            $invoice->save();

            $invoiced = $this->ledger->invoiced($organizationId, array_keys($quantities));
            $totals = ['subtotal_excl_tax' => '0.0000', 'discount_total' => '0.0000', 'tax_total' => '0.0000', 'total_incl_tax' => '0.0000'];
            $cartShare = '0.0000';
            $position = 0;
            foreach ($orders as $order) {
                foreach ($order->lines->sortBy('position') as $source) {
                    $quantity = $quantities[(int) $source->getKey()] ?? null;
                    if ($quantity === null) {
                        continue;
                    }
                    $amounts = $this->prorate($source, $quantity, $invoiced[(int) $source->getKey()] ?? null);
                    $line = new InvoiceLine;
                    $line->organization_id = $organizationId;
                    $line->invoice_id = $invoice->getKey();
                    $line->sales_order_line_id = $source->getKey();
                    $line->product_variant_id = $source->product_variant_id;
                    $line->position = ++$position;
                    $line->line_type = $source->line_type;
                    $line->description = $source->product_name;
                    foreach (['product_name', 'variant_name', 'sku', 'reference', 'unit_label', 'unit_price_excl_tax', 'unit_price_incl_tax', 'discount_type', 'discount_value', 'tax_name', 'tax_rate'] as $field) {
                        $line->{$field} = $source->{$field};
                    }
                    $line->quantity = $quantity;
                    foreach ($amounts as $field => $value) {
                        $line->{$field} = $value;
                    }
                    if ($source->discount_type === SalesOrderDiscountType::Fixed) {
                        $line->discount_value = $amounts['discount_amount'];
                    }
                    $line->promotion_id = $source->promotion_id;
                    $line->promotion_name = $source->promotion_name;
                    $line->promotion_snapshot = $source->promotion_snapshot;
                    $line->is_bonus = (bool) $source->is_bonus;
                    $sourceDiscount = Decimal::normalize((string) $source->discount_amount);
                    $line->promotion_discount_amount = Decimal::compare($sourceDiscount, '0') > 0
                        ? Decimal::divide(Decimal::multiply(Decimal::normalize((string) $source->promotion_discount_amount), $amounts['discount_amount']), $sourceDiscount)
                        : '0.0000';
                    $line->save();

                    $this->sources($invoice, $line, $source, $quantity, $amounts, $noteLines);
                    $totals['subtotal_excl_tax'] = Decimal::add($totals['subtotal_excl_tax'], $amounts['subtotal_excl_tax']);
                    $totals['discount_total'] = Decimal::add($totals['discount_total'], $amounts['discount_amount']);
                    $totals['tax_total'] = Decimal::add($totals['tax_total'], $amounts['tax_amount']);
                    $totals['total_incl_tax'] = Decimal::add($totals['total_incl_tax'], $amounts['total_incl_tax']);
                    $share = (string) data_get($order->cart_promotion_snapshot, 'allocation.'.$source->getKey(), '0');
                    if (Decimal::compare($share, '0') > 0 && Decimal::compare((string) $source->quantity, '0') > 0) {
                        $cartShare = Decimal::add($cartShare, Decimal::divide(Decimal::multiply($share, $quantity), (string) $source->quantity));
                    }
                }
            }
            foreach ($totals as $field => $value) {
                $invoice->{$field} = $value;
            }
            if (Decimal::compare($cartShare, '0') > 0 && $orders->count() === 1) {
                $invoice->cart_promotion_id = $primary->cart_promotion_id;
                $invoice->cart_promotion_name = $primary->cart_promotion_name;
                $invoice->cart_promotion_amount = $cartShare;
                $invoice->cart_promotion_snapshot = $primary->cart_promotion_snapshot;
            }
            $invoice->save();

            $this->verifier->verifyInvoice($invoice->fresh(['lines', 'sources', 'family']));
            $this->audit->record('invoice.draft_created', $actor, $primary->organization, $primary->store, $invoice, newValues: [
                'scope' => $invoice->scope, 'sales_order_numbers' => $orders->pluck('order_number')->values()->all(),
                'delivery_note_ids' => collect($noteLines)->pluck('delivery_note_id')->unique()->values()->all(),
                'quantities' => $quantities, 'invoice_date' => $invoiceDate, 'status' => InvoiceStatus::Draft->value,
                'total_incl_tax' => $invoice->total_incl_tax,
            ]);

            return $invoice->load(['lines', 'sources', 'salesOrder']);
        });
    }

    /**
     * @return array{0: list<array{sales_order_id: int, sales_order_line_id: int, quantity: string, delivery_note_line_id: ?int}>, 1: array<int, array<string, mixed>>}
     */
    private function requested(int $organizationId, array $data): array
    {
        $rows = [];
        $noteLines = [];
        if (! empty($data['delivery_note_ids'])) {
            $notes = DeliveryNote::query()->where('organization_id', $organizationId)->whereIn('id', (array) $data['delivery_note_ids'])
                ->with('lines')->get();
            if ($notes->count() !== count(array_unique((array) $data['delivery_note_ids']))) {
                throw ValidationException::withMessages(['delivery_note_ids' => 'Bon de livraison introuvable.']);
            }
            foreach ($notes as $note) {
                if ($note->status !== DeliveryNoteStatus::Issued || $note->sandbox_id !== null) {
                    throw ValidationException::withMessages(['delivery_note_ids' => 'Seuls les bons de livraison émis peuvent être facturés.']);
                }
            }
            // UAT-FIX-01: a partly invoiced note brings what is still invoiceable through it, bounded by its order line
            // (quantities already invoiced on the order without a note, returns); the notes share that availability. The
            // locked re-check in execute() still refuses anything a concurrent invoice took in the meantime.
            $invoiceable = $this->ledger->deliveryNoteInvoiceable($organizationId, $notes->pluck('id')->all());
            foreach ($notes as $note) {
                foreach ($note->lines as $line) {
                    $left = $invoiceable[$note->getKey()]['lines'][$line->getKey()]['remaining'] ?? InventoryQuantity::ZERO;
                    if (InventoryQuantity::compare($left, '0') <= 0) {
                        continue;
                    }
                    $rows[] = ['sales_order_id' => (int) $note->sales_order_id, 'sales_order_line_id' => (int) $line->sales_order_line_id,
                        'quantity' => $left, 'delivery_note_line_id' => (int) $line->getKey()];
                    $noteLines[(int) $line->getKey()] = ['delivery_note_id' => (int) $note->getKey(), 'sales_order_line_id' => (int) $line->sales_order_line_id,
                        'quantity' => $left, 'documented' => InventoryQuantity::normalize((string) $line->quantity)];
                }
            }
        } else {
            $lines = SalesOrderLine::query()->where('organization_id', $organizationId)
                ->whereIn('id', collect($data['lines'] ?? [])->pluck('sales_order_line_id'))->get()->keyBy('id');
            foreach ($data['lines'] ?? [] as $row) {
                $line = $lines->get((int) ($row['sales_order_line_id'] ?? 0));
                if ($line === null) {
                    throw ValidationException::withMessages(['lines' => 'Ligne de commande introuvable.']);
                }
                if (InventoryQuantity::compare(InventoryQuantity::normalize((string) ($row['quantity'] ?? '0')), '0') === 0) {
                    continue;
                }
                $rows[] = ['sales_order_id' => (int) $line->sales_order_id, 'sales_order_line_id' => (int) $line->getKey(),
                    'quantity' => InventoryQuantity::positive((string) $row['quantity']), 'delivery_note_line_id' => null];
            }
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['lines' => 'Rien à facturer : aucune quantité livrée et non facturée n’a été sélectionnée.']);
        }

        return [$rows, $noteLines];
    }

    /** Same organization, customer, currency, store (seller identity); confirmed orders; policy; no full invoice. */
    private function assertCompatible(Collection $orders, array $noteLines): void
    {
        $primary = $orders->first();
        foreach ($orders as $order) {
            if ($order->status !== SalesOrderStatus::Confirmed || $order->sandbox_id !== null) {
                throw ValidationException::withMessages(['order' => "La commande {$order->order_number} n’est pas confirmée."]);
            }
            if ($order->currentRevision && $order->currentRevision->status !== 'completed') {
                throw ValidationException::withMessages(['order' => 'La correction commerciale doit être confirmée avant de facturer.']);
            }
            if ($order->customer_id !== $primary->customer_id || $order->currency_code !== $primary->currency_code || $order->store_id !== $primary->store_id) {
                throw ValidationException::withMessages(['order' => 'Une facture groupée réunit des commandes du même client, de la même devise et du même magasin.']);
            }
            if ($this->ledger->hasActiveFullInvoice($order)) {
                throw ValidationException::withMessages(['order' => "La commande {$order->order_number} possède déjà une facture complète : facturer partiellement compterait les quantités deux fois."]);
            }
            if ($order->customerExchanges()->whereIn('status', ['awaiting_return_receipt', 'awaiting_replacement'])->exists()) {
                throw ValidationException::withMessages(['order' => __('invoices.exchange_in_progress')]);
            }
            if (($refusal = $this->policies->invoiceRefusal($order, issuing: false)) !== null) {
                throw ValidationException::withMessages(['order' => $orders->count() > 1 ? "Commande {$order->order_number} : {$refusal}" : $refusal]);
            }
        }
        if ($orders->count() > 1 && $primary->customer_id === null) {
            throw ValidationException::withMessages(['order' => 'Une facture groupée exige un client identifié.']);
        }
        $modes = $this->policies->invoicingModes($primary->organization, $primary->customer);
        $consolidated = $orders->count() > 1 || collect($noteLines)->pluck('delivery_note_id')->unique()->count() > 1;
        if (! $modes['partial'] || ($consolidated && ! $modes['consolidated'])) {
            throw ValidationException::withMessages(['order' => $consolidated
                ? 'La facturation groupée n’est pas activée pour ce client (Paramètres commerciaux).'
                : 'La facturation partielle n’est pas activée pour ce client (Paramètres commerciaux).']);
        }
    }

    /**
     * Pro rata of the order-line snapshot; the part that completes the line takes the exact remainder.
     *
     * @param  array<string, string>|null  $already  quantity + amounts already on active sourced invoices
     * @return array<string, string>
     */
    private function prorate(SalesOrderLine $source, string $quantity, ?array $already): array
    {
        $ordered = InventoryQuantity::normalize((string) $source->quantity);
        $completes = InventoryQuantity::compare(InventoryQuantity::add($already['quantity'] ?? '0', $quantity), $ordered) === 0;
        $amounts = [];
        foreach (InvoicedQuantityLedger::AMOUNTS as $field) {
            $full = Decimal::normalize((string) $source->{$field});
            $amounts[$field] = $completes
                ? Decimal::subtract($full, $already[$field] ?? '0')
                : Decimal::divide(Decimal::multiply($full, $quantity), $ordered);
        }
        // Keep the line arithmetic exact: taxable = subtotal - discount, total = taxable + tax.
        $amounts['taxable_amount'] = Decimal::subtract($amounts['subtotal_excl_tax'], $amounts['discount_amount']);
        $amounts['total_incl_tax'] = Decimal::add($amounts['taxable_amount'], $amounts['tax_amount']);

        return $amounts;
    }

    /** @param array<int, array<string, mixed>> $noteLines */
    private function sources(Invoice $invoice, InvoiceLine $line, SalesOrderLine $source, string $quantity, array $amounts, array $noteLines): void
    {
        $parts = collect($noteLines)->filter(fn (array $n) => $n['sales_order_line_id'] === (int) $source->getKey());
        $parts = $parts->isEmpty() ? collect([null => ['quantity' => $quantity]]) : $parts;
        $remaining = $amounts;
        $left = $quantity;
        foreach ($parts as $noteLineId => $part) {
            $last = InventoryQuantity::compare($part['quantity'], $left) === 0;
            $row = new InvoiceLineSource;
            $row->organization_id = $invoice->organization_id;
            $row->invoice_id = $invoice->getKey();
            $row->invoice_line_id = $line->getKey();
            $row->sales_order_id = $source->sales_order_id;
            $row->sales_order_line_id = $source->getKey();
            $row->delivery_note_line_id = $noteLineId ?: null;
            $row->quantity = $part['quantity'];
            foreach (InvoicedQuantityLedger::AMOUNTS as $field) {
                $row->{$field} = $last ? $remaining[$field] : Decimal::divide(Decimal::multiply($amounts[$field], $part['quantity']), $quantity);
                $remaining[$field] = Decimal::subtract($remaining[$field], $row->{$field});
            }
            $left = InventoryQuantity::subtract($left, $part['quantity']);
            $row->save();
        }
    }
}
