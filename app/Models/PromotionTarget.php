<?php

namespace App\Models;

use App\Enums\PromotionTargetType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromotionTarget extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['target_type' => PromotionTargetType::class, 'is_exclusion' => 'boolean'];
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }
}
