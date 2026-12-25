<?php

namespace App\Models;

use App\Models\Concerns\RoutesToSandboxInventory;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One ordered quantity of one procurement requirement (and so of one Sales Order line). */
class PurchaseOrderLine extends Model
{
    use RoutesToSandboxInventory;

    public function sandboxRootLinks(): array
    {
        return ['sales_order_id' => 'sales_orders'];
    }

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'received_quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'price_updated_at' => 'datetime',
            'closed_quantity' => 'decimal:4',
            'closed_at' => 'datetime',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function procurement(): BelongsTo
    {
        return $this->belongsTo(SalesOrderProcurement::class, 'sales_order_procurement_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function salesOrderLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    /** Quantity still expected from the supplier: ordered - received - closed short (never negative). */
    public function openQuantity(): string
    {
        $open = Decimal::subtract(Decimal::subtract((string) $this->quantity, (string) ($this->received_quantity ?? '0')), (string) ($this->closed_quantity ?? '0'));

        return Decimal::compare($open, '0') > 0 ? $open : '0.0000';
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(ProcurementReceipt::class)->orderBy('id');
    }
}
