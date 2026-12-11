<?php

namespace App\Models;

use App\Enums\DeliveryNoteStatus;
use App\Enums\FulfillmentStatus;
use App\Enums\InventoryReservationStatus;
use App\Enums\PosFulfillmentOrigin;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderPaymentStatus;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Models\Concerns\ScopesToActiveStore;
use App\Models\Concerns\ScopesToSandbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrder extends Model
{
    use ScopesToActiveStore;
    use ScopesToSandbox;

    /** Phase 4/5: Test orders may be confirmed (Test stock) and cancelled (Test refunds). */
    public function sandboxStatuses(): ?array
    {
        return ['draft', 'confirmed', 'cancelled'];
    }

    protected $guarded = ['*'];

    protected $hidden = ['client_operation_id', 'pos_checkout_hash'];

    protected function casts(): array
    {
        return [
            'source' => SalesOrderSource::class,
            'status' => SalesOrderStatus::class,
            'fulfillment_status' => SalesOrderFulfillmentStatus::class,
            'payment_status' => SalesOrderPaymentStatus::class,
            // W4.5: business-local payment due date, stamped at confirmation.
            'due_date' => 'date',
            'ordered_at' => 'datetime',
            'sale_date' => 'date',
            'subtotal_excl_tax' => 'decimal:4',
            'discount_total' => 'decimal:4',
            'tax_total' => 'decimal:4',
            'total_incl_tax' => 'decimal:4',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'pos_global_discount_value' => 'decimal:4',
            'cart_promotion_amount' => 'decimal:4',
            'cart_promotion_snapshot' => 'array',
            'pos_shipping_fee' => 'decimal:4',
            'pos_held_at' => 'datetime',
            'pos_last_activity_at' => 'datetime',
            'pos_converted_at' => 'datetime',
            'pos_fulfillment_origin' => PosFulfillmentOrigin::class,
        ];
    }

    /** Open POS carts: source=pos, still a draft, never handed over to a Sales Order. */
    public function scopePosOpenDrafts(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('source'), SalesOrderSource::Pos->value)
            ->where($this->qualifyColumn('status'), SalesOrderStatus::Draft->value)
            ->whereNull($this->qualifyColumn('pos_converted_at'));
    }

    /** Hides empty POS carts (no line) from business lists; they are transient working state. */
    public function scopeWithoutEmptyPosDrafts(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where($this->qualifyColumn('source'), '!=', SalesOrderSource::Pos->value)
            ->orWhere($this->qualifyColumn('status'), '!=', SalesOrderStatus::Draft->value)
            ->orWhereNotNull($this->qualifyColumn('pos_converted_at'))
            ->orWhereHas('lines'));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function posWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'pos_warehouse_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class)->orderBy('position');
    }

    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function paymentRefunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function expectedCollections(): HasMany
    {
        return $this->hasMany(FinanceExpectedCollection::class);
    }

    public function commissionEntries(): HasMany
    {
        return $this->hasMany(CommissionEntry::class);
    }

    public function customerReturns(): HasMany
    {
        return $this->hasMany(CustomerReturn::class);
    }

    public function customerExchanges(): HasMany
    {
        return $this->hasMany(CustomerExchange::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SalesOrderRevision::class)->orderBy('revision_number');
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(SalesOrderAddendum::class)->orderBy('sequence');
    }

    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(SalesOrderRevision::class, 'current_revision_id');
    }

    /**
     * A normal Draft is editable. Once revision history exists, a Draft remains
     * editable only while its current controlled correction is in progress.
     */
    public function isCommerciallyEditable(): bool
    {
        return $this->status === SalesOrderStatus::Draft
            && ($this->current_revision_id === null || $this->currentRevision?->status === 'in_progress');
    }

    public function hasActiveCorrection(): bool
    {
        return $this->current_revision_id !== null
            && $this->status === SalesOrderStatus::Draft
            && $this->currentRevision?->status === 'in_progress';
    }

    public function deliveryNotes(): HasMany
    {
        return $this->hasMany(DeliveryNote::class);
    }

    public function transferRequests(): HasMany
    {
        return $this->hasMany(TransferRequest::class);
    }

    public function procurements(): HasMany
    {
        return $this->hasMany(SalesOrderProcurement::class);
    }

    /** Pre-sale supplier availability evidence gathered from the POS cart. */
    public function supplierAvailabilityRequests(): HasMany
    {
        return $this->hasMany(QuotationSupplierAvailabilityRequest::class);
    }

    /**
     * True while a linked internal Transfer Request still has to bring remote
     * stock to the operational warehouse before final Showroom fulfilment.
     */
    public function fulfillments(): HasMany
    {
        return $this->hasMany(Fulfillment::class);
    }

    /**
     * An issued Bon de livraison is an immutable document snapshot of this order:
     * cancelling or correcting the order afterwards would make them diverge.
     */
    public function hasIssuedDeliveryNote(): bool
    {
        return $this->deliveryNotes()->where('status', DeliveryNoteStatus::Issued->value)->exists();
    }

    /** A shipment being prepared (not handed over, not cancelled) still claims this order's quantities. */
    public function hasOpenFulfillments(): bool
    {
        return $this->fulfillments()->whereIn('status', [FulfillmentStatus::Preparing->value, FulfillmentStatus::Ready->value])->exists();
    }

    /**
     * Where this POS order's goods physically leave inventory. The stored
     * choice is authoritative; legacy orders (NULL) keep their historical
     * behaviour: pickup → Showroom, delivery → direct from the allocated
     * warehouse. Non-POS orders have no Showroom routing (null).
     */
    public function fulfillmentOrigin(): ?PosFulfillmentOrigin
    {
        if ($this->source !== SalesOrderSource::Pos || (int) $this->pos_warehouse_id === 0) {
            return null;
        }

        return $this->pos_fulfillment_origin ?? PosFulfillmentOrigin::defaultFor($this->pos_fulfillment_mode);
    }

    /**
     * Goods may not leave yet: a customer transfer is still on its way, or —
     * for a Showroom-origin order — customer stock is still reserved outside
     * the Showroom (it must be transferred and received first).
     */
    public function awaitingReplenishment(): bool
    {
        return $this->transferRequests()
            ->whereIn('status', ['requested', 'preparing', 'shipped'])
            ->whereHas('lines', fn ($query) => $query->where('reason', 'order_fulfillment'))
            ->exists()
            || $this->reservedOutsideShowroom();
    }

    /** Showroom origin only: an active customer reservation still sits in another warehouse. */
    public function reservedOutsideShowroom(): bool
    {
        if ($this->fulfillmentOrigin() !== PosFulfillmentOrigin::Showroom) {
            return false;
        }

        // Phase 4: routed tables (Test inventory ledger in Test Mode).
        $a = SalesOrderInventoryAllocation::environmentTable();

        return SalesOrderInventoryAllocation::query()
            ->join('sales_order_lines as l', 'l.id', '=', $a.'.sales_order_line_id')
            ->join(InventoryReservation::environmentTable().' as r', 'r.id', '=', $a.'.inventory_reservation_id')
            ->where($a.'.organization_id', $this->organization_id)
            ->where('l.sales_order_id', $this->getKey())
            ->where($a.'.warehouse_id', '!=', (int) $this->pos_warehouse_id)
            ->where('r.status', InventoryReservationStatus::Active->value)
            ->exists();
    }

    /**
     * True while a valid supplier special-order this Order depends on has not
     * yet physically arrived (still awaiting confirmation, or confirmed/ordered
     * but not received). The Order is not ready for customer fulfilment.
     */
    public function awaitingSupplierProcurement(): bool
    {
        return $this->procurements()
            ->whereIn('status', ['pending_supplier', 'supplier_confirmed', 'ordered', 'partially_received'])
            ->exists();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }

    public function fulfilledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fulfilled_by_user_id');
    }
}
