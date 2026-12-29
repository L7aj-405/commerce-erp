<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PUR-05: accepted / quarantine / rejected quantities of one purchase-order line on a goods receipt. */
class GoodsReceiptLine extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'accepted_quantity' => 'decimal:4',
            'quarantine_quantity' => 'decimal:4',
            'rejected_quantity' => 'decimal:4',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function orderedVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'ordered_variant_id');
    }

    public function receivedVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'received_variant_id');
    }

    public function substitution(): BelongsTo
    {
        return $this->belongsTo(PurchaseSubstitution::class, 'purchase_substitution_id');
    }

    public function procurementReceipts(): HasMany
    {
        return $this->hasMany(ProcurementReceipt::class)->orderBy('id');
    }
}
