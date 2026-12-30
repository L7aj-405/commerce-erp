<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\Valuation\DecideOpeningValuationAction;
use App\Actions\Inventory\Valuation\SaveOpeningValuationDraftAction;
use App\Models\User;
use App\Services\Inventory\Valuation\ValuationMath;
use Illuminate\Support\Facades\DB;
use Tests\Support\ReturnFlowTestCase;

/** PUR-06 (P6-2): a customer return comes back at the weighted average; the sale left at that average. */
class InventoryCostEngineCustomerReturnPur06Test extends ReturnFlowTestCase
{
    public function test_a_sale_and_its_customer_return_are_valued_at_the_average(): void
    {
        $approver = User::factory()->create();
        $this->addOrganizationMember($this->org, $approver, ['inventory.valuation.approve', 'product_cost.view'], roleName: 'Contrôleur');
        $this->activate($approver, $this->org, $this->store);
        $draft = app(SaveOpeningValuationDraftAction::class)->execute($this->owner, $this->org, [
            'cut_off_date' => '2026-11-29', 'reason' => 'Inventaire physique',
            'lines' => [['product_variant_id' => $this->variant->id, 'quantity' => (string) self::OPENING_STOCK, 'unit_cost' => '600']],
        ]);
        app(DecideOpeningValuationAction::class)->approve($approver, $draft);

        $order = $this->deliveredOrder();
        $this->assertState('5.0000', '3000.0000');
        $this->received($order, '2');

        $this->assertState('7.0000', '4200.0000');
        $entry = DB::table('inventory_valuation_entries')->where('organization_id', $this->org->id)->orderByDesc('id')->first();
        $this->assertSame('average', $entry->cost_source);
        $this->assertSame('1200.0000', ValuationMath::round4((string) $entry->value_delta));
    }

    private function assertState(string $valued, string $value): void
    {
        $state = DB::table('inventory_cost_states')->where('organization_id', $this->org->id)->where('product_variant_id', $this->variant->id)->first();
        $this->assertSame([$valued, $value], [ValuationMath::round4((string) $state->valued_quantity), ValuationMath::round4((string) $state->total_value)]);
    }
}
