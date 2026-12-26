<?php

namespace App\Models;

use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** INV-01: one physical count of one warehouse (INV-YYYY-####). Live only; lock level 12. */
class InventoryCountSession extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        // D-C7e: a posted session only moves to closed (archive columns); a closed or cancelled one never changes.
        static::updating(function (self $session) {
            $original = InventoryCountStatus::tryFrom((string) $session->getRawOriginal('status'));
            if ($original === InventoryCountStatus::Closed || $original === InventoryCountStatus::Cancelled) {
                throw new LogicException('Closed and cancelled inventory count sessions are immutable.');
            }
            if ($original === InventoryCountStatus::Posted) {
                $allowed = ['status', 'closed_at', 'closed_by_user_id', 'archive_path', 'archive_sha256', 'row_version', 'updated_at'];
                if (array_diff(array_keys($session->getDirty()), $allowed) !== [] || $session->status !== InventoryCountStatus::Closed) {
                    throw new LogicException('A posted inventory count session can only be closed.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('Inventory count sessions are never deleted; cancel them.'));
    }

    protected function casts(): array
    {
        return [
            'status' => InventoryCountStatus::class,
            'mode' => InventoryCountMode::class,
            'blind' => 'boolean',
            'count_date' => 'date',
            'scope' => 'array',
            'line_count' => 'integer',
            'row_version' => 'integer',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryCountLine::class)->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
