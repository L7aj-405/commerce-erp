<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** INV-02: immutable period-end row (warehouse quantity, or organisation valuation when warehouse_id is NULL). */
class InventoryPeriodSnapshot extends Model
{
    use ScopesToActiveOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Inventory period snapshots are immutable.'));
        static::deleting(fn () => throw new LogicException('Inventory period snapshots are immutable.'));
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'quarantine_quantity' => 'decimal:4', 'valued_quantity' => 'decimal:4',
            'unvalued_quantity' => 'decimal:4', 'untracked_quantity' => 'decimal:4', 'value' => 'decimal:4',
            'average_cost' => 'decimal:4', 'valuation_available' => 'boolean',
        ];
    }

    public function closure(): BelongsTo
    {
        return $this->belongsTo(InventoryPeriodClosure::class, 'inventory_period_closure_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
