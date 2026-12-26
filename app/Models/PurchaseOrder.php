<?php

namespace App\Models;

use App\Enums\PurchaseOrderStatus;
use App\Models\Concerns\RoutesToSandboxInventory;
use App\Models\Concerns\ScopesToActiveOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier purchase order (BCF-000001): the actual procurement commitment for
 * one or more procurement requirements of the same supplier and store. A
 * quotation supplier availability answer is never a purchase order.
 */
class PurchaseOrder extends Model
{
    use RoutesToSandboxInventory;
    use ScopesToActiveOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'status' => PurchaseOrderStatus::class,
            'order_date' => 'date',
            'exchange_rate' => 'decimal:8',
            'exchange_rate_date' => 'date',
            'expected_delivery_date' => 'date',
            'ordered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'closed_short_at' => 'datetime',
            'subtotal_ht' => 'decimal:4',
            'discount_total' => 'decimal:4',
            'freight_ht' => 'decimal:4',
            'tax_total' => 'decimal:4',
            'total_ttc' => 'decimal:4',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'current_revision' => 'integer',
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

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('position')->orderBy('id');
    }

    /** Live-only: the issued versions of this order (0 = never issued). */
    public function revisions(): HasMany
    {
        return $this->hasMany(PurchaseOrderRevision::class)->orderBy('revision_number');
    }

    /** Live-only: the goods receipts (BR) recorded against this order. */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class)->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
