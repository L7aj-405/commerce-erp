<?php

namespace App\Models;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\Concerns\ScopesToActiveOrganization;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Promotion extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'type' => PromotionType::class,
            'status' => PromotionStatus::class,
            'conflict_mode' => PromotionConflictMode::class,
            'value' => 'decimal:4',
            'conditions' => 'array',
            'channels' => 'array',
            'appearance' => 'array',
            'applies_to_all' => 'boolean',
            'sync_to_woocommerce' => 'boolean',
            'allows_manual_discount' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(PromotionTarget::class);
    }

    /**
     * Live = activated, inside its schedule window. Evaluated against the clock on every
     * pricing call, so a campaign that ends simply stops applying — no scheduler required.
     */
    public function scopeLive(Builder $query, CarbonInterface $now): Builder
    {
        return $query->where('status', PromotionStatus::Active->value)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function isLive(CarbonInterface $now): bool
    {
        return $this->lifecycle($now) === 'active';
    }

    /** draft | scheduled | active | expired | paused | archived */
    public function lifecycle(CarbonInterface $now): string
    {
        if ($this->status === PromotionStatus::Active) {
            if ($this->starts_at && $this->starts_at->gt($now)) {
                return 'scheduled';
            }
            if ($this->ends_at && $this->ends_at->lte($now)) {
                return 'expired';
            }

            return 'active';
        }

        return $this->status->value;
    }
}
