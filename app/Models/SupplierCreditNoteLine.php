<?php

namespace App\Models;

use App\Enums\SupplierCreditNoteLineKind;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PUR-07: credit-note line (return, price or other). */
class SupplierCreditNoteLine extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'kind' => SupplierCreditNoteLineKind::class,
            'position' => 'integer',
            'quantity' => 'decimal:4',
            'unit_price_ht' => 'decimal:4',
            'tax_rate_percent' => 'decimal:4',
            'line_ht' => 'decimal:4',
            'line_tva' => 'decimal:4',
            'line_ttc' => 'decimal:4',
        ];
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(SupplierCreditNote::class, 'supplier_credit_note_id');
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function supplierReturnLine(): BelongsTo
    {
        return $this->belongsTo(SupplierReturnLine::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
