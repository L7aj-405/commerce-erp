<?php

namespace App\Models;

use App\Enums\SupplierConsultationStatus;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** PUR-04: request for quotation sent to one or more suppliers (CF-000001). Live-only. */
class SupplierConsultation extends Model
{
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status' => SupplierConsultationStatus::class,
            'reply_by' => 'date',
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierConsultationLine::class)->orderBy('position')->orderBy('id');
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(SupplierConsultationSupplier::class)->orderBy('id');
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(SupplierQuotation::class)->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
