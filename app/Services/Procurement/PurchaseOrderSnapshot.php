<?php

namespace App\Services\Procurement;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * PUR-04 T04 (R-08): the canonical, deterministic description of what the supplier is committed to. Its hash decides
 * whether a new revision may be issued, so it holds no received quantity, timestamp or volatile identifier.
 */
class PurchaseOrderSnapshot
{
    /**
     * @param  Collection<int, PurchaseOrderLine>|null  $lines  already locked lines (revision issue); read when null
     * @return array<string, mixed>
     */
    public function build(PurchaseOrder $purchaseOrder, ?Collection $lines = null): array
    {
        $supplier = $purchaseOrder->supplier()->first();
        $store = $purchaseOrder->store()->first();
        $lines ??= $purchaseOrder->lines()->get();
        $lines = $lines->sortBy([['position', 'asc'], ['id', 'asc']])->values();
        $lines->load([
            'salesOrderLine:id,product_name,variant_name',
            'productVariant:id,product_id,sku,label',
            'productVariant.product:id,name',
        ]);

        return [
            'number' => $purchaseOrder->purchase_order_number,
            'supplier' => [
                'name' => $supplier?->name,
                'ice' => $supplier?->ice,
                'address' => $supplier?->address,
                'phone' => $supplier?->phone,
                'email' => $supplier?->email,
            ],
            'store_name' => $store?->name,
            'currency' => $purchaseOrder->currency_code,
            'order_date' => $purchaseOrder->order_date?->toDateString(),
            'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString(),
            'notes' => $purchaseOrder->notes,
            'freight_ht' => $this->decimal($purchaseOrder->freight_ht ?? '0'),
            'totals' => [
                'subtotal_ht' => $this->decimal($purchaseOrder->subtotal_ht),
                'discount_total' => $this->decimal($purchaseOrder->discount_total),
                'tax_total' => $this->decimal($purchaseOrder->tax_total),
                'total_ttc' => $this->decimal($purchaseOrder->total_ttc),
            ],
            'lines' => $lines->map(fn (PurchaseOrderLine $line) => [
                'position' => (int) $line->position,
                'sku' => $line->productVariant?->sku,
                'supplier_sku' => $line->supplier_sku,
                'name' => $this->articleName($line),
                'quantity' => $this->decimal($line->quantity),
                'closed_quantity' => $this->decimal($line->closed_quantity ?? '0'),
                'unit_price' => $this->decimal($line->unit_price),
                'discount_rate' => $this->decimal($line->discount_rate ?? '0'),
                'tax_rate' => $this->decimal($line->tax_rate),
                'line_total_ht' => $this->decimal($line->line_total_ht),
            ])->all(),
        ];
    }

    /** @param array<string, mixed> $snapshot */
    public function contentHash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonical($snapshot),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Associative arrays are key-sorted (a JSON column does not keep key order); lists keep their order. */
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item) => $this->canonical($item), $value);
    }

    private function articleName(PurchaseOrderLine $line): string
    {
        $name = $line->salesOrderLine?->product_name ?? $line->productVariant?->product?->name;
        $variant = $line->salesOrderLine ? $line->salesOrderLine->variant_name : $line->productVariant?->label;

        return trim(($name ?? '').($variant ? ' — '.$variant : ''));
    }

    private function decimal(mixed $value): ?string
    {
        return $value === null ? null : Decimal::normalize((string) $value);
    }
}
