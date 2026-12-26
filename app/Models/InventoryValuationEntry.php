<?php

namespace App\Models;

use App\Enums\InventoryCostSource;
use App\Enums\InventoryValuationEntryType;
use App\Models\Concerns\ScopesToActiveOrganization;
use App\Services\Inventory\History\InventoryClosedPeriodGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * PUR-06: immutable valuation-ledger entry (I-7). state = Σ entries where affects_state. Corrections are new entries
 * (reverses_entry_id), never edits. Written only by InventoryCostEngine.
 */
class InventoryValuationEntry extends Model
{
    use ScopesToActiveOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        // INV-02: no valuation entry may be dated inside a closed inventory period.
        static::creating(function (self $entry) {
            $date = $entry->effective_date?->toDateString() ?? now()->toDateString();
            app(InventoryClosedPeriodGuard::class)->assertOpen((int) $entry->organization_id, $date, 'effective_date');
        });
        static::updating(fn () => throw new LogicException('Inventory valuation entries are immutable.'));
        static::deleting(fn () => throw new LogicException('Inventory valuation entries are immutable.'));
    }

    protected function casts(): array
    {
        return [
            'entry_type' => InventoryValuationEntryType::class,
            'cost_source' => InventoryCostSource::class,
            'effective_date' => 'date',
            'exchange_rate_date' => 'date',
            'affects_state' => 'boolean',
            'quantity' => 'decimal:4',
            'valued_quantity_delta' => 'decimal:4',
            'unvalued_quantity_delta' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'value_delta' => 'decimal:4',
            'expense_amount' => 'decimal:4',
            'original_unit_cost' => 'decimal:4',
            'exchange_rate' => 'decimal:8',
            'matched_quantity' => 'decimal:4',
            'received_unit_cost' => 'decimal:4',
            'valued_quantity_after' => 'decimal:4',
            'unvalued_quantity_after' => 'decimal:4',
            'value_after' => 'decimal:4',
            'average_after' => 'decimal:4',
        ];
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id');
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function supplierInvoiceLine(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoiceLine::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
