<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** INV-02 (R-21): one inventory period closing. Only its status moves closed → reopened (with actor and reason). */
class InventoryPeriodClosure extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (self $closure) {
            $allowed = ['status', 'reopened_by_user_id', 'reopened_at', 'reopen_reason', 'updated_at'];
            if ($closure->getRawOriginal('status') !== 'closed' || array_diff(array_keys($closure->getDirty()), $allowed) !== []) {
                throw new LogicException('An inventory period closing can only be reopened.');
            }
        });
        static::deleting(fn () => throw new LogicException('Inventory period closings are never deleted.'));
    }

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'closed_at' => 'datetime',
            'reopened_at' => 'datetime',
            'total_quantity' => 'decimal:4',
            'valued_quantity' => 'decimal:4',
            'unvalued_quantity' => 'decimal:4',
            'untracked_quantity' => 'decimal:4',
            'total_value' => 'decimal:4',
            'snapshot_rows' => 'integer',
        ];
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(InventoryPeriodSnapshot::class)->orderBy('id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by_user_id');
    }
}
