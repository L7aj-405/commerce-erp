<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PUR-04: the supplier's answer to one consultation line. */
class SupplierQuotationLine extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'available' => 'boolean',
            'offered_quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'discount_rate' => 'decimal:4',
            'tax_rate' => 'decimal:4',
            'awarded' => 'boolean',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(SupplierQuotation::class, 'supplier_quotation_id');
    }

    public function consultationLine(): BelongsTo
    {
        return $this->belongsTo(SupplierConsultationLine::class, 'supplier_consultation_line_id');
    }
}
