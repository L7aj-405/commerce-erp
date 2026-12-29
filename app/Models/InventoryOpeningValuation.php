<?php

namespace App\Models;

use App\Enums\InventoryOpeningValuationStatus;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PUR-06: L2 authorised opening valuation (VO-000001) of unvalued stock (D-C4). Live-only. */
class InventoryOpeningValuation extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status' => InventoryOpeningValuationStatus::class,
            'cut_off_date' => 'date',
            'effective_date' => 'date',
            'approved_at' => 'datetime',
            'reversed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'row_version' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryOpeningValuationLine::class)->orderBy('id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }
}
