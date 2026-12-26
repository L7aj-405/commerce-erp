<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\TransferInventoryAction;
use App\Actions\Procurement\Receipts\ResolveSupplierQuarantineAction;
use App\Enums\InventoryMovementType;
use App\Models\GoodsReceiptLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InventoryHistoryTestCase;

/** INV-02 (P-35): inventory as of a date, rebuilt from the movement, valuation and condition ledgers. */
class InventoryHistoryInv02Test extends InventoryHistoryTestCase
{
    public function test_the_quantity_as_of_a_day_replays_the_movements_per_warehouse(): void
    {
        $this->at('2026-12-28');
        $this->receive($this->order('10', '20'), '10');
        $this->at('2026-12-29');
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '4', 'Réassort');
        $this->at('2026-12-30');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '1');

        $expected = ['2026-12-26' => ['0', '0'], '2026-12-27' => ['10', '0'], '2026-12-28' => ['20', '0'], '2026-12-29' => ['16', '4'], '2026-12-30' => ['15', '4']];
        foreach ($expected as $day => [$a, $b]) {
            $this->assertQuantity($a, $this->quantityAsOf($day, $this->cable), "A on {$day}");
            $this->assertQuantity($b, $this->quantityAsOf($day, $this->cable, $this->annex), "B on {$day}");
        }
    }

    public function test_the_quantity_as_of_today_equals_on_hand(): void
    {
        $this->at('2026-12-28');
        $this->receive($this->order('10', '20'), '10', self::DAY0);
        $this->at('2026-12-29');
        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '7', 'Réassort');
        $this->adjust($this->stand, InventoryMovementType::AdjustmentOut, '5');

        $asOf = $this->history()->quantitiesAsOf($this->organization->id, '2026-12-29');
        $balances = DB::table('inventory_balances')->where('organization_id', $this->organization->id)->get();
        $this->assertNotEmpty($balances);
        foreach ($balances as $balance) {
            $this->assertQuantity((string) $balance->on_hand, $asOf[$balance->warehouse_id.':'.$balance->product_variant_id] ?? '0');
        }
        $this->assertArrayNotHasKey($this->warehouse->id.':'.$this->stand->id, $asOf, 'Zero rows are omitted.');
    }

    public function test_a_backdated_receipt_counts_on_its_received_day(): void
    {
        $this->at('2026-12-30');
        $this->receive($this->order('5', '20'), '5', '2026-12-28');

        $this->assertQuantity('10', $this->quantityAsOf(self::DAY0, $this->cable));
        $this->assertQuantity('15', $this->quantityAsOf('2026-12-28', $this->cable));
        $this->assertQuantity('15', $this->quantityAsOf('2026-12-30', $this->cable));
        $this->assertQuantity('15', $this->valuationAsOf('2026-12-28', $this->cable)['valued']);
    }

    public function test_the_valuation_as_of_a_day_is_the_sum_of_the_entries(): void
    {
        $this->at('2026-12-28');
        $this->receive($this->order('10', '20'), '10');
        $this->at('2026-12-29');
        $this->adjust($this->cable, InventoryMovementType::AdjustmentOut, '5');

        $this->assertNull($this->valuationAsOf('2026-12-26', $this->cable), 'No valuation history before the first entry.');
        foreach ([self::DAY0 => ['10', '100', '10'], '2026-12-28' => ['20', '300', '15'], '2026-12-29' => ['15', '225', '15']] as $day => [$valued, $value, $average]) {
            $valuation = $this->valuationAsOf($day, $this->cable);
            $this->assertQuantity($valued, $valuation['valued'], "valued {$day}");
            $this->assertQuantity('0', $valuation['unvalued'], "unvalued {$day}");
            $this->assertQuantity($value, $valuation['value'], "value {$day}");
            $this->assertQuantity($average, $valuation['average'], "average {$day}");
        }

        $stand = $this->valuationAsOf(self::DAY0, $this->stand);
        $this->assertQuantity('0', $stand['valued']);
        $this->assertQuantity('5', $stand['unvalued']);
        $this->assertNull($stand['average'], 'An unknown cost is never zero.');
    }

    public function test_a_wholly_unvalued_stock_is_not_shown_with_value_zero_bug_probe(): void
    {
        $row = $this->row($this->reconcile(self::DAY0, self::DAY0), $this->stand);

        $this->assertNull($row['closing_average']);
        $this->assertQuantity('5', $row['closing_unvalued_quantity']);
        $this->assertNull($row['closing_value'], 'INV-H6: nothing of this stock is valued, so no 0.0000 value.');
    }

    public function test_quantity_without_any_valuation_entry_is_untracked_not_unvalued(): void
    {
        $legacy = $this->createProduct($this->organization, 'Ancien ampli', 'OLD-AMP')->variants->firstOrFail();
        $this->rawMovement($this->organization, $this->warehouse, $legacy, '4');

        $this->assertQuantity('4', $this->quantityAsOf(self::DAY0, $legacy));
        $this->assertNull($this->valuationAsOf(self::DAY0, $legacy));
        $row = $this->row($this->reconcile(self::DAY0, self::DAY0), $legacy);
        $this->assertFalse($row['closing_valuation_available']);
        $this->assertQuantity('4', $row['closing_untracked_quantity']);
        $this->assertNull($row['closing_unvalued_quantity']);
        $this->assertNull($row['closing_value']);
        $this->assertNull($row['closing_average']);
        $this->assertContains('unvalued', $row['flags']);
    }

    public function test_quarantine_as_of_a_day_comes_from_the_condition_ledger(): void
    {
        $this->at('2026-12-28');
        $receipt = $this->receive($this->order('5', '20'), '3', null, '2');
        $this->at('2026-12-29');
        $line = GoodsReceiptLine::query()->withoutGlobalScopes()->where('goods_receipt_id', $receipt->id)->firstOrFail();
        app(ResolveSupplierQuarantineAction::class)->execute($this->owner, $line, 'release', '1', null, (string) Str::uuid());

        $key = $this->warehouse->id.':'.$this->cable->id;
        $org = $this->organization->id;
        $this->assertArrayNotHasKey($key, $this->history()->quarantineAsOf($org, self::DAY0));
        $this->assertQuantity('2', $this->history()->quarantineAsOf($org, '2026-12-28')[$key]);
        $this->assertQuantity('1', $this->history()->quarantineAsOf($org, '2026-12-29')[$key]);
        $this->assertQuantity('13', $this->quantityAsOf('2026-12-28', $this->cable), 'Quarantine is outside on_hand.');
        $this->assertQuantity('14', $this->quantityAsOf('2026-12-29', $this->cable));
    }

    public function test_a_product_held_only_in_quarantine_still_appears_in_the_reconciliation_bug_probe(): void
    {
        $held = $this->createProduct($this->organization, 'Console', 'CON-01')->variants->firstOrFail();
        $this->at('2026-12-28');
        $this->receive($this->order('2', '50', $held), '0', null, '2');

        $row = $this->row($this->reconcile(self::DAY0, '2026-12-28'), $held);

        $this->assertQuantity('2', $row['quarantine_held']);
    }
}
