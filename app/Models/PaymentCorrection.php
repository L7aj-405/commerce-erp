<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only history: written once by CorrectPaymentAction, never edited. */
class PaymentCorrection extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['document_effects' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A payment correction record is immutable.'));
    }

    public function originalPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'original_payment_id');
    }

    public function replacementPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'replacement_payment_id');
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by_user_id');
    }
}
