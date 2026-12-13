<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Documents\CancelDeliveryNoteDraftAction;
use App\Actions\Documents\CreateFullDeliveryNoteFromSalesOrderAction;
use App\Actions\Documents\UpdateDeliveryNoteDraftAction;
use App\Enums\InventoryMovementType;
use App\Models\DeliveryNote;
use App\Models\InventoryMovement;
use App\Services\Documents\DeliveryQuantityLedger;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommercialFlowTestCase;

/** CP-03: partial and multiple delivery notes, quantity-based, document-only (stock moves with fulfillments). */
class PartialDeliveryNotesTest extends CommercialFlowTestCase
{
    public function test_ten_units_documented_as_four_then_six_with_stock_moved_once_by_the_handovers(): void
    {
        $this->enablePartialDeliveries();
        $order = $this->order('10');

        $this->ship($order, '4');
        $bl1 = $this->deliveryNote($order, '4');
        $this->ship($order, '6');
        $bl2 = $this->deliveryNote($order, '6');

        $this->assertSame([DeliveryNote::SCOPE_PARTIAL, DeliveryNote::SCOPE_PARTIAL], [$bl1->scope, $bl2->scope]);
        $this->assertSame(['4.0000', '6.0000'], [$bl1->lines->sole()->quantity, $bl2->lines->sole()->quantity]);
        $this->assertNotSame($bl1->delivery_note_number, $bl2->delivery_note_number);
        $this->assertSame('20.0000', $this->onHand(), '30 opened - 10 handed over; issuing the notes moved nothing');
        $consumed = InventoryMovement::query()->where('movement_type', InventoryMovementType::ReservationConsumed)->get()
            ->reduce(fn ($sum, $m) => bcadd($sum, (string) $m->quantity, 4), '0.0000');
        $this->assertSame('-10.0000', $consumed, 'no duplicated consumption');

        $row = app(DeliveryQuantityLedger::class)->rows($order->fresh())[0];
        $this->assertSame(['10.0000', '10.0000', '10.0000', '0.0000'], [$row['ordered'], $row['delivered'], $row['documented'], $row['remaining']]);
        $this->assertValidationFails(fn () => $this->deliveryNote($order, '1'), 'over-delivery refused');
    }

    public function test_full_delivery_note_behaviour_is_unchanged_without_the_policy(): void
    {
        $order = $this->order('10');
        $note = $this->deliveryNote($order);
        $this->assertSame([DeliveryNote::SCOPE_FULL, '10.0000'], [$note->scope, $note->lines->sole()->quantity]);
        $this->assertValidationFails(fn () => $this->deliveryNote($order), 'one active full note');
        // Without the policy a quantity payload is ignored (historical contract, H05): the note stays full.
        $other = $this->order('5');
        $ignored = app(CreateFullDeliveryNoteFromSalesOrderAction::class)->execute($this->owner, $other, ['lines' => [$other->lines()->first()->id => '2']]);
        $this->assertSame([DeliveryNote::SCOPE_FULL, '5.0000'], [$ignored->scope, $ignored->lines->sole()->quantity]);
    }

    public function test_draft_quantities_are_editable_and_cannot_claim_quantities_of_another_note(): void
    {
        $this->enablePartialDeliveries();
        $order = $this->order('10');
        $line = $order->lines()->first();
        $draft1 = app(CreateFullDeliveryNoteFromSalesOrderAction::class)->execute($this->owner, $order, ['lines' => [$line->id => '7']]);
        $draft2 = app(CreateFullDeliveryNoteFromSalesOrderAction::class)->execute($this->owner, $order->fresh(), []);
        $this->assertSame('3.0000', $draft2->lines->sole()->quantity, 'defaults to what is left');

        $this->assertValidationFails(fn () => app(UpdateDeliveryNoteDraftAction::class)->execute($this->owner, $draft2,
            ['delivery_date' => '2026-10-29', 'lines' => [$line->id => '4']]), 'cannot exceed the 3 left');
        app(UpdateDeliveryNoteDraftAction::class)->execute($this->owner, $draft1, ['delivery_date' => '2026-10-29', 'lines' => [$line->id => '5']]);
        $this->assertSame('5.0000', $draft1->fresh('lines')->lines->sole()->quantity);
        app(UpdateDeliveryNoteDraftAction::class)->execute($this->owner, $draft2, ['delivery_date' => '2026-10-29', 'lines' => [$line->id => '5']]);

        app(CancelDeliveryNoteDraftAction::class)->execute($this->owner, $draft2->fresh(), 'Annulation test');
        $this->assertSame('5.0000', app(DeliveryQuantityLedger::class)->rows($order->fresh())[0]['remaining'], 'cancelled notes release their quantities');
    }

    private function assertValidationFails(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail($message);
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
