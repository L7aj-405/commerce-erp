<?php

namespace App\Models;

use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PUR-07: part of an approved supplier credit applied to a payable (finance obligation); reversed by a flag, never deleted. */
class SupplierCreditAllocation extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'allocated_on' => 'date',
            'reversed_at' => 'datetime',
        ];
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(SupplierCreditNote::class, 'supplier_credit_note_id');
    }

    public function obligation(): BelongsTo
    {
        return $this->belongsTo(FinanceObligation::class, 'obligation_id');
    }
}
