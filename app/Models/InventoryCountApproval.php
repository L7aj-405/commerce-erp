<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** INV-01 D-C7: one approval level of one line's final round. Immutable. */
class InventoryCountApproval extends Model
{
    use ScopesToActiveOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Inventory count approvals are immutable.'));
        static::deleting(fn () => throw new LogicException('Inventory count approvals are immutable.'));
    }

    protected function casts(): array
    {
        return ['round' => 'integer', 'level' => 'integer'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(InventoryCountLine::class, 'inventory_count_line_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
