<?php

namespace Tests\Feature\Inventory;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommercialFlowTestCase;

/** PUR-02 P-17 / A-08: stable movement order, chain-break report and line-level return dispositions. */
class InventoryIntegrityPur02Test extends CommercialFlowTestCase
{
    private function scan(string $type): array
    {
        return app(InventoryIntegrityScanner::class)->scan($this->organization->id)->where('type', $type)->values()->all();
    }

    /** Appends a copy of the first movement with the given before/after. */
    private function appendMovement(string $before, string $after): int
    {
        $movement = (array) DB::table('inventory_movements')->where('organization_id', $this->organization->id)->orderBy('id')->first();
        unset($movement['id']);

        return (int) DB::table('inventory_movements')->insertGetId(array_replace($movement, [
            'quantity_before' => $before, 'quantity_after' => $after, 'reference' => 'RT-'.Str::random(8),
        ]));
    }

    /** RT-22 */
    public function test_movements_with_the_same_timestamp_are_listed_newest_id_first(): void
    {
        $this->order('1');
        $this->appendMovement('0.0000', '1.0000');
        $this->appendMovement('1.0000', '2.0000');
        DB::table('inventory_movements')->update(['created_at' => now()->startOfSecond()]);
        $expected = DB::table('inventory_movements')->where('organization_id', $this->organization->id)->orderByDesc('id')->pluck('id')->take(25)->all();

        $this->actingAs($this->owner)->get('/inventory/movements')->assertOk()->assertInertia(fn ($page) => $page
            ->where('movements.data', fn ($rows) => collect($rows)->pluck('id')->all() === $expected));
    }

    /** RT-23 */
    public function test_a_movement_chain_break_is_reported_and_nothing_is_written(): void
    {
        $this->order('1');
        $this->assertSame([], $this->scan('movement_chain_break'));
        $last = DB::table('inventory_movements')->where('organization_id', $this->organization->id)->orderByDesc('id')->first();
        $broken = $this->appendMovement(bcadd((string) $last->quantity_after, '3', 4), (string) $last->quantity_after);
        $tables = ['inventory_balances', 'inventory_movements', 'inventory_reservations', 'audit_logs'];
        $snapshot = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
        $before = $snapshot();

        $anomalies = $this->scan('movement_chain_break');

        $this->assertSame($before, $snapshot());
        $this->assertCount(1, $anomalies);
        $this->assertSame([(int) $last->id, $broken], $anomalies[0]['movement_ids']);
        $this->assertSame('3.0000', $anomalies[0]['quantity']);
        $this->assertNull($anomalies[0]['repair']);
    }

    /** RT-24 */
    public function test_line_dispositions_decide_which_return_movements_are_expected(): void
    {
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
        $order = $this->order('10');
        $this->ship($order, '10');
        $line = $order->lines()->first()->id;
        $returns = [];
        foreach (['resalable', 'quarantine'] as $disposition) {
            $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
                'sales_order_line_id' => $line, 'quantity' => '2', 'disposition' => $disposition,
            ]], 'Contrôle', 'damaged', (string) Str::uuid());
            $returns[$disposition] = app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);
        }
        $this->assertSame([], $this->scan('return_without_movement'));

        // Synthetic corruption, test only: the reception movement is lost. Its valuation entries (immutable in the
        // application, restrict foreign key) are removed first for exactly that movement; the scanner does not read them.
        $lost = DB::table('inventory_movements')->where('organization_id', $this->organization->id)
            ->where('movement_type', 'customer_return')->where('reference_id', $returns['resalable']->id)->pluck('id');
        $this->assertCount(1, $lost);
        DB::table('inventory_valuation_entries')->where('organization_id', $this->organization->id)->whereIn('inventory_movement_id', $lost)->delete();
        DB::table('inventory_movements')->whereIn('id', $lost)->delete();

        $anomalies = $this->scan('return_without_movement');
        $this->assertSame([$returns['resalable']->id], array_column($anomalies, 'return_id'));
    }
}
