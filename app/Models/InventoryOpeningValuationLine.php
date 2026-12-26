<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PUR-06: one declared variant of an opening valuation; zero cost only with zero_declared (D-C4). */
class InventoryOpeningValuationLine extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'zero_declared' => 'boolean',
        ];
    }

    public function openingValuation(): BelongsTo
    {
        return $this->belongsTo(InventoryOpeningValuation::class, 'inventory_opening_valuation_id');
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
