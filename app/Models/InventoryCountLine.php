<?php

namespace App\Models;

use App\Enums\InventoryCountLineStatus;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** INV-01: one variant of a count session, with its frozen snapshot and its variance. */
class InventoryCountLine extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            if ($line->getRawOriginal('status') === InventoryCountLineStatus::Posted->value) {
                throw new LogicException('Posted inventory count lines are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Inventory count lines are never deleted.'));
    }

    protected function casts(): array
    {
        return [
            'status' => InventoryCountLineStatus::class,
            'added_during_count' => 'boolean',
            'round' => 'integer',
            'snapshot_on_hand' => 'decimal:4',
            'snapshot_reserved' => 'decimal:4',
            'snapshot_in_transit' => 'decimal:4',
            'snapshot_quarantine' => 'decimal:4',
            'snapshot_average_cost' => 'decimal:4',
            'expected_quantity' => 'decimal:4',
            'counted_quantity' => 'decimal:4',
            'variance_quantity' => 'decimal:4',
            'variance_unit_cost' => 'decimal:4',
            'variance_value' => 'decimal:4',
            'approvals_required' => 'integer',
            'row_version' => 'integer',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(InventoryCountSession::class, 'inventory_count_session_id');
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(InventoryCountEntry::class)->orderBy('id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(InventoryCountApproval::class)->orderBy('id');
    }

    public function postedMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'posted_movement_id');
    }
}
