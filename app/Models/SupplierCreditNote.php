<?php

namespace App\Models;

use App\Enums\SupplierCreditNoteStatus;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PUR-07: supplier credit note (AVF-000001), mirrors a supplier invoice; reduces payables through allocations. */
class SupplierCreditNote extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status' => SupplierCreditNoteStatus::class,
            'credit_note_date' => 'date',
            'exchange_rate' => 'decimal:8',
            'exchange_rate_date' => 'date',
            'subtotal_ht' => 'decimal:4',
            'total_tva' => 'decimal:4',
            'total_ttc' => 'decimal:4',
            'approved_at' => 'datetime',
            'voided_at' => 'datetime',
            'row_version' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function supplierReturn(): BelongsTo
    {
        return $this->belongsTo(SupplierReturn::class);
    }

    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierCreditNoteLine::class)->orderBy('position');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierCreditAllocation::class);
    }
}
