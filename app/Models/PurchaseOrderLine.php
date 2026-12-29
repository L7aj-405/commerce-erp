<?php

namespace App\Models;

use App\Enums\PurchaseOrderLineDemandType;
use App\Models\Concerns\RoutesToSandboxInventory;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One ordered quantity. PUR-03: for a sales order line through its requirement (demand_type sales_order, the three sales
 * links set), or for stock / a new product (no sales link; a receipt reserves nothing).
 */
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
            'demand_type' => PurchaseOrderLineDemandType::class,
            'quantity' => 'decimal:4',
            'discount_rate' => 'decimal:4',
            'tax_rate' => 'decimal:4',
            'line_total_ht' => 'decimal:4',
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

    /** Live-only (purchase requests have no sandbox mirror); the link is held by the request line. */
    public function purchaseRequestLine(): HasOne
    {
        return $this->hasOne(PurchaseRequestLine::class);
    }

    /** Live-only: the quotation line a converted line was priced from. */
    public function supplierQuotationLine(): BelongsTo
    {
        return $this->belongsTo(SupplierQuotationLine::class);
    }

    /** Live-only: substitute articles requested for this line. */
    public function substitutions(): HasMany
    {
        return $this->hasMany(PurchaseSubstitution::class)->orderBy('id');
    }

    public function isForSalesOrder(): bool
    {
        return ($this->demand_type ?? PurchaseOrderLineDemandType::SalesOrder) === PurchaseOrderLineDemandType::SalesOrder;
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
