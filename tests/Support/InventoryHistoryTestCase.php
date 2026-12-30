<?php

namespace Tests\Support;

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Enums\InventoryMovementType;
use App\Models\GoodsReceipt;
use App\Models\InventoryMovement;
use App\Models\InventoryPeriodClosure;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\History\InventoryHistoryService;
use App\Services\Inventory\History\InventoryPeriodReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * INV-02 fixtures over the INV-01 ones. Day 0 is 2026-12-27 (opening: cable 10 at 10.00, stand 5 without cost, plug 3 at
 * 2.00, all in warehouse A). Later operations travel to their own day and go through the real actions.
 */
abstract class InventoryHistoryTestCase extends InventoryCountTestCase
{
    protected const DAY0 = '2026-12-27';

    private ?Supplier $supplierRecord = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true]);
    }

    protected function at(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00:00'));
    }

    protected function supplier(): Supplier
    {
        if ($this->supplierRecord === null) {
            $supplier = new Supplier;
            $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'Fournisseur '.Str::random(4), 'active' => true,
                'default_currency_code' => 'MAD', 'default_payment_term_days' => 30])->save();
            $this->supplierRecord = $supplier;
        }

        return $this->supplierRecord;
    }

    protected function order(string $quantity, string $price, ?ProductVariant $variant = null): PurchaseOrder
    {
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization->fresh(), [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier()->id,
            'lines' => [['product_variant_id' => ($variant ?? $this->cable)->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => $price, 'tax_rate' => '20']],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    protected function receive(PurchaseOrder $po, string $accepted, ?string $receivedOn = null, string $quarantine = '0', ?Warehouse $warehouse = null): GoodsReceipt
    {
        return app(PostGoodsReceiptAction::class)->execute($this->owner, $po->fresh(), $warehouse ?? $this->warehouse, array_filter([
            'received_on' => $receivedOn,
        ]) + ['lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => $accepted, 'quarantine_quantity' => $quarantine]]]);
    }

    protected function adjust(ProductVariant $variant, InventoryMovementType $type, string $quantity, ?Warehouse $warehouse = null): InventoryMovement
    {
        return app(AdjustInventoryAction::class)->execute($this->owner, $this->organization, $warehouse ?? $this->warehouse, $variant, $type, $quantity, 'Ajustement de test');
    }

    /** A movement written straight through the model (guard hook included), without any valuation entry. */
    protected function rawMovement(Organization $organization, Warehouse $warehouse, ProductVariant $variant, string $quantity, ?string $occurredOn = null, ?User $by = null): InventoryMovement
    {
        $movement = new InventoryMovement;
        $movement->organization_id = $organization->id;
        $movement->warehouse_id = $warehouse->id;
        $movement->product_variant_id = $variant->id;
        $movement->movement_type = InventoryMovementType::AdjustmentIn;
        $movement->quantity = $quantity;
        $movement->quantity_before = '0';
        $movement->quantity_after = $quantity;
        $movement->reason = 'Mouvement antérieur au moteur de coût';
        $movement->performed_by_user_id = ($by ?? $this->owner)->id;
        if ($occurredOn !== null) {
            $movement->occurred_at = $occurredOn;
        }
        $movement->save();

        return $movement;
    }

    protected function closePeriod(string $end, ?User $by = null): InventoryPeriodClosure
    {
        return app(ManageInventoryPeriodAction::class)->close($by ?? $this->owner, $this->organization->fresh(), $end);
    }

    protected function history(): InventoryHistoryService
    {
        return app(InventoryHistoryService::class);
    }

    protected function quantityAsOf(string $date, ProductVariant $variant, ?Warehouse $warehouse = null): string
    {
        $key = ($warehouse ?? $this->warehouse)->id.':'.$variant->id;

        return $this->quantity($this->history()->quantitiesAsOf($this->organization->id, $date)[$key] ?? '0');
    }

    /** @return array<string, mixed>|null */
    protected function valuationAsOf(string $date, ProductVariant $variant): ?array
    {
        return $this->history()->valuationAsOf($this->organization->id, $date, [$variant->id])[$variant->id] ?? null;
    }

    /** @return array<string, mixed> */
    protected function reconcile(string $from, string $to, string $group = InventoryPeriodReconciliation::GROUP_VARIANT, array $filters = []): array
    {
        return app(InventoryPeriodReconciliation::class)->build($this->organization->id, $from, $to, $group, $filters);
    }

    /** @return array<string, mixed> */
    protected function row(array $report, ProductVariant $variant, ?Warehouse $warehouse = null): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['product_variant_id'] === $variant->id && ($warehouse === null || $row['warehouse_id'] === $warehouse->id)) {
                return $row;
            }
        }
        $this->fail("No reconciliation row for variant {$variant->id}.");
    }

    protected function assertQuantity(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertNotNull($actual, $message);
        $this->assertSame($this->quantity($expected), $this->quantity($actual), $message);
    }
}
