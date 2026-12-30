<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PUR-06: weighted-average cost state of one variant in one organisation (D-C1). Written only by InventoryCostEngine
 * (architecture test). valued + unvalued quantity = Σ on_hand of the variant over live warehouses (V-1).
 */
class InventoryCostState extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'valued_quantity' => 'decimal:4',
            'unvalued_quantity' => 'decimal:4',
            'total_value' => 'decimal:4',
            'average_cost' => 'decimal:4',
            'row_version' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
