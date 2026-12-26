<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PUR-04: one article and quantity asked of the consulted suppliers. */
class SupplierConsultationLine extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'decimal:4',
        ];
    }

    public function consultation(): BelongsTo
    {
        return $this->belongsTo(SupplierConsultation::class, 'supplier_consultation_id');
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function purchaseRequestLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequestLine::class);
    }

    public function quotationLines(): HasMany
    {
        return $this->hasMany(SupplierQuotationLine::class)->orderBy('id');
    }
}
