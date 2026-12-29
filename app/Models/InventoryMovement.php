<?php

namespace App\Models;

use App\Enums\InventoryMovementType;
use App\Models\Concerns\RoutesToSandboxInventory;
use App\Models\Concerns\ScopesToActiveOrganization;
use App\Services\Inventory\History\InventoryClosedPeriodGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class InventoryMovement extends Model
{
    use RoutesToSandboxInventory;
    use ScopesToActiveOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        // INV-02: no live movement may be dated inside a closed inventory period (shared lock on the period row).
        static::creating(function (self $movement) {
            if (str_starts_with($movement->getTable(), 'sandbox_')) {
                return;
            }
            $date = $movement->occurred_at?->toDateString() ?? now()->toDateString();
            app(InventoryClosedPeriodGuard::class)->assertOpen((int) $movement->organization_id, $date, 'occurred_at');
        });
        static::updating(fn () => throw new LogicException('Inventory movements are immutable.'));
        static::deleting(fn () => throw new LogicException('Inventory movements are immutable.'));
    }

    protected function casts(): array
    {
        return [
            'movement_type' => InventoryMovementType::class,
            'quantity' => 'decimal:4',
            'quantity_before' => 'decimal:4',
            'quantity_after' => 'decimal:4',
            'metadata' => 'array',
            'occurred_at' => 'date',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id');
    }
}
