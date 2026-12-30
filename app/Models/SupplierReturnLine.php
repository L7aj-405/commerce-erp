<?php

namespace App\Models;

use App\Enums\SupplierReturnLineSource;
use App\Enums\SupplierReturnResolution;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PUR-07: one returned PO line (from stock or a GRN quarantine line), credit or replacement resolution. */
class SupplierReturnLine extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'source' => SupplierReturnLineSource::class,
            'resolution' => SupplierReturnResolution::class,
            'quantity' => 'decimal:4',
            'credited_quantity' => 'decimal:4',
            'position' => 'integer',
        ];
    }

    public function supplierReturn(): BelongsTo
    {
        return $this->belongsTo(SupplierReturn::class);
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function goodsReceiptLine(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptLine::class);
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id');
    }
}
