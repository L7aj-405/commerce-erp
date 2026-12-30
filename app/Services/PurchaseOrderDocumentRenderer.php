<?php

namespace App\Services;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Services\Procurement\PurchaseOrderSnapshot;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * PUR-04 T04: the supplier and line data come from a snapshot (the frozen one of an issued revision, or the current
 * state); the buyer (seller block) comes from the current organisation settings.
 */
class PurchaseOrderDocumentRenderer
{
    public function __construct(
        private readonly DocumentTemplateRegistry $templates,
        private readonly DocumentValueFormatter $format,
        private readonly DocumentSellerProfile $sellerProfile,
        private readonly PurchaseOrderSnapshot $snapshots,
    ) {}

    /** @return array<string, mixed> */
    public function payload(PurchaseOrder $purchaseOrder, ?PurchaseOrderRevision $revision = null): array
    {
        $purchaseOrder->loadMissing(['organization', 'store']);
        $unissued = false;
        if ($revision !== null) {
            $snapshot = $revision->snapshot;
            $revisionNumber = $revision->revision_number;
        } else {
            $snapshot = $this->snapshots->build($purchaseOrder);
            $last = $purchaseOrder->revisions()->get()->last();
            $unissued = $last === null || $last->content_sha256 !== $this->snapshots->contentHash($snapshot);
            $revisionNumber = $unissued ? null : $last->revision_number;
        }
        $money = fn (?string $value) => $value === null ? null : $this->amount($value);

        return [
            'title' => 'Bon de commande fournisseur',
            'banner' => $unissued ? 'NON ÉMIS — brouillon' : null,
            'watermark' => $revision === null && $purchaseOrder->status === PurchaseOrderStatus::Cancelled ? 'ANNULÉE' : null,
            'seller' => $this->sellerProfile->snapshot($purchaseOrder->organization, $purchaseOrder->store),
            'supplier' => $snapshot['supplier'],
            'document' => [
                'number' => $snapshot['number'],
                'revision' => $revisionNumber === null ? null : 'Révision '.$revisionNumber,
                'store_name' => $snapshot['store_name'],
                'currency' => $snapshot['currency'],
                'order_date' => $this->date($snapshot['order_date']),
                'expected_delivery_date' => $this->date($snapshot['expected_delivery_date']),
                'notes' => $snapshot['notes'],
            ],
            'lines' => array_map(fn (array $line) => [
                'sku' => $line['sku'],
                'supplier_sku' => $line['supplier_sku'],
                'name' => $line['name'],
                'quantity' => $this->format->decimal($line['quantity']),
                'closed_quantity' => Decimal::compare($line['closed_quantity'], '0') > 0 ? $this->format->decimal($line['closed_quantity']) : null,
                'unit_price' => $money($line['unit_price']),
                'discount_rate' => Decimal::compare($line['discount_rate'], '0') > 0 ? $this->format->decimal($line['discount_rate']).'%' : null,
                'tax_rate' => $line['tax_rate'] === null ? null : $this->format->decimal($line['tax_rate']).'%',
                'line_total_ht' => $money($line['line_total_ht']),
            ], $snapshot['lines']),
            'totals' => [
                'subtotal_ht' => $money($snapshot['totals']['subtotal_ht']),
                'discount_total' => Decimal::compare($snapshot['totals']['discount_total'] ?? '0', '0') > 0 ? $money($snapshot['totals']['discount_total']) : null,
                'freight_ht' => Decimal::compare($snapshot['freight_ht'], '0') > 0 ? $money($snapshot['freight_ht']) : null,
                'tax_total' => $money($snapshot['totals']['tax_total']),
                'total_ttc' => $money($snapshot['totals']['total_ttc']),
            ],
            // Purchase orders have no stamp apposition: the shared partial renders nothing for null.
            'stamp' => null,
        ];
    }

    public function html(PurchaseOrder $purchaseOrder, ?PurchaseOrderRevision $revision = null): string
    {
        $version = $revision?->template_version ?? $this->templates->currentPurchaseOrderVersion();

        return view($this->templates->purchaseOrderView($version), $this->payload($purchaseOrder, $revision))->render();
    }

    /** Two decimals, unless the stored value carries more (a price is never silently rounded on an order). */
    private function amount(string $value): string
    {
        $normalized = Decimal::normalize($value);

        return str_ends_with($normalized, '00') ? $this->format->money($normalized) : $this->format->decimal($normalized);
    }

    private function date(?string $date): string
    {
        return $date === null ? '' : $this->format->date(CarbonImmutable::parse($date));
    }
}
