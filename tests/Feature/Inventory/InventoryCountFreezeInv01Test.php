<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\Counts\CancelInventoryCountAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\CreateManualTransferRequestAction;
use App\Actions\Inventory\PrepareTransferRequestAction;
use App\Actions\Inventory\ReleaseReservationAction;
use App\Actions\Inventory\ShipTransferRequestAction;
use App\Actions\Inventory\TransferInventoryAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Enums\InventoryMovementType;
use App\Models\InventoryCountSession;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventoryCountTestCase;

/** INV-01 C1-2..C1-4: frozen mode refuses every write in scope; cut-off mode captures the expected quantity per entry. */
class InventoryCountFreezeInv01Test extends InventoryCountTestCase
{
    public function test_frozen_mode_refuses_adjustments_transfers_reservations_and_receipts_in_scope(): void
    {
        $this->opening($this->cable, '7', '10', $this->annex);
        $order = $this->purchaseOrder($this->cable, '5');
        $session = $this->frozen([$this->cable]);
        $movements = DB::table('inventory_movements')->count();

        foreach ([
            'adjustment in' => fn () => $this->adjust($this->cable, InventoryMovementType::AdjustmentIn, '1'),
            'adjustment out' => fn () => $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1'),
            'transfer out' => fn () => $this->transfer($this->warehouse, $this->annex, '1'),
            'transfer in' => fn () => $this->transfer($this->annex, $this->warehouse, '1'),
            'reservation' => fn () => $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '1'),
            'supplier receipt' => fn () => $this->receive($order, '5'),
        ] as $operation => $attempt) {
            $messages = collect($this->assertRefused($attempt)->errors())->flatten()->implode(' ');
            $this->assertStringContainsString('Stock gelé', $messages, $operation);
            $this->assertStringContainsString($session->session_number, $messages, $operation);
        }

        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertDatabaseCount('inventory_reservations', 0);
        $this->assertSame('10.0000', $this->onHand($this->cable));
        $this->assertSame('7.0000', $this->onHand($this->cable, $this->annex));
    }

    public function test_frozen_mode_leaves_other_variants_and_warehouses_writable(): void
    {
        $this->opening($this->cable, '7', '10', $this->annex);
        $this->frozen([$this->cable]);

        $this->adjust($this->stand, InventoryMovementType::AdjustmentIn, '1');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '2', $this->annex);

        $this->assertSame('6.0000', $this->onHand($this->stand));
        $this->assertSame('5.0000', $this->onHand($this->cable, $this->annex));
    }

    public function test_the_session_itself_counts_and_posts_then_releases_the_balances(): void
    {
        $session = $this->frozen([$this->cable]);
        $this->record($session, $this->cable, '9');
        $session = $this->submit($session);
        $this->approve($session, $this->approver());

        $this->postCount($session);

        $this->assertSame('9.0000', $this->onHand($this->cable));
        $this->assertSame(0, DB::table('inventory_balances')->whereNotNull('count_freeze_session_id')->count());
        $this->adjust($this->cable, InventoryMovementType::AdjustmentIn, '1');
        $this->assertSame('10.0000', $this->onHand($this->cable));
    }

    public function test_cancelling_a_frozen_session_releases_the_balances(): void
    {
        $session = $this->frozen([$this->cable]);

        app(CancelInventoryCountAction::class)->execute($this->owner, $session->fresh(), 'Reporté');

        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1');
        $this->assertSame('9.0000', $this->onHand($this->cable));
    }

    public function test_two_frozen_sessions_cannot_overlap(): void
    {
        $this->frozen([$this->cable]);
        $second = $this->draft([$this->cable], ['mode' => InventoryCountMode::Frozen->value]);

        $this->assertRefused(fn () => app(StartInventoryCountAction::class)->execute($this->owner, $second->fresh()));

        $this->assertSame(InventoryCountStatus::Draft, $second->fresh()->status);
    }

    public function test_cut_off_mode_captures_the_expected_quantity_at_entry(): void
    {
        $session = $this->started([$this->cable]);
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '2'); // before the count: part of the expected quantity
        $this->record($session, $this->cable, '7');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '3'); // after the count: not part of it

        $this->assertSame('8.0000', $this->line($session, $this->cable)->expected_quantity);
        $session = $this->submit($session);
        $this->assertSame('-1.0000', $this->line($session, $this->cable)->variance_quantity);
        $this->approve($session, $this->approver());
        $this->postCount($session);

        $this->assertSame('4.0000', $this->onHand($this->cable), 'INV-C2: counted 7 + later movements (-3).');
    }

    public function test_goods_shipped_on_a_transfer_are_not_expected_on_the_shelf(): void
    {
        $request = app(CreateManualTransferRequestAction::class)->execute($this->owner, $this->organization, $this->warehouse->id, $this->annex->id, [
            ['product_variant_id' => $this->cable->id, 'quantity' => '4'],
        ]);
        app(PrepareTransferRequestAction::class)->execute($this->owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($this->owner, $request->fresh());

        $session = $this->started([$this->cable]);
        $this->assertSame('4.0000', $this->line($session, $this->cable)->snapshot_in_transit);
        $this->record($session, $this->cable, '5');
        $this->assertSame('6.0000', $this->line($session, $this->cable)->expected_quantity);
        $session = $this->submit($session);
        $this->assertSame('-1.0000', $this->line($session, $this->cable)->variance_quantity);
        $this->approve($session, $this->approver());
        $this->postCount($session);

        $this->assertSame('9.0000', $this->onHand($this->cable), 'Counted 5 + 4 still in transit.');
    }

    public function test_a_variance_that_would_remove_reserved_stock_blocks_the_whole_posting(): void
    {
        $reservation = $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '8');
        $session = $this->started([$this->cable, $this->stand]);
        $this->record($session, $this->stand, '7');
        $this->record($session, $this->cable, '5');
        $session = $this->submit($session);
        $this->approve($session, $this->approver());

        $exception = $this->assertRefused(fn () => $this->postCount($session), 'lines');

        $this->assertStringContainsString('CAB-HP', $exception->errors()['lines'][0]);
        $this->assertCount(0, $this->countMovements(), 'No partial posting.');
        $this->assertSame('10.0000', $this->onHand($this->cable));
        $this->assertSame('5.0000', $this->onHand($this->stand));
        $this->assertSame(InventoryCountStatus::Approved, $session->fresh()->status);

        app(ReleaseReservationAction::class)->execute($this->owner, $this->organization, $reservation->fresh());
        $this->postCount($session);
        $this->assertSame('5.0000', $this->onHand($this->cable));
        $this->assertSame('7.0000', $this->onHand($this->stand));
    }

    /** @param list<ProductVariant> $variants */
    private function frozen(array $variants): InventoryCountSession
    {
        return $this->started($variants, ['mode' => InventoryCountMode::Frozen->value]);
    }

    private function adjust(ProductVariant $variant, InventoryMovementType $type, string $quantity, ?Warehouse $warehouse = null): void
    {
        app(AdjustInventoryAction::class)->execute($this->owner, $this->organization, $warehouse ?? $this->warehouse, $variant, $type, $quantity, 'Ajustement de test');
    }

    private function transfer(Warehouse $from, Warehouse $to, string $quantity): void
    {
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $from, $to, $this->cable, $quantity, 'Réassort');
    }

    private function purchaseOrder(ProductVariant $variant, string $quantity): PurchaseOrder
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true, 'default_currency_code' => 'MAD', 'default_payment_term_days' => 30])->save();
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id,
            'lines' => [['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => '10', 'tax_rate' => '20']],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    private function receive(PurchaseOrder $order, string $quantity): void
    {
        app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $order->fresh(), (int) $order->lines->sole()->id, $this->warehouse, ['quantity' => $quantity]);
    }
}
