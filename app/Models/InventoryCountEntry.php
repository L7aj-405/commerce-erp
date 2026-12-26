<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** INV-01 C1-5: append-only physical count; a correction is a void row (voids_entry_id), never an edit. */
class InventoryCountEntry extends Model
{
    use ScopesToActiveOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Inventory count entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Inventory count entries are immutable.'));
    }

    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'quantity' => 'decimal:4',
            'on_hand_at_entry' => 'decimal:4',
            'in_transit_at_entry' => 'decimal:4',
        ];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(InventoryCountLine::class, 'inventory_count_line_id');
    }

    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by_user_id');
    }
}
