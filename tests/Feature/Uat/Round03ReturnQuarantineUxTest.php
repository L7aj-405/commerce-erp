<?php

namespace Tests\Feature\Uat;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\CustomerReturn;
use App\Models\User;
use App\Services\Returns\ReturnConditionStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-03 FIX-09: what the return screen is told about held units, who sees amounts, and that every refused inspection
 * names an error key and changes nothing.
 */
class Round03ReturnQuarantineUxTest extends CommercialFlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
    }

    private function received(string $disposition): CustomerReturn
    {
        $order = $this->order('10');
        $this->ship($order, '10');
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
            'sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '2', 'disposition' => $disposition,
        ]], 'Contrôle', 'restock', (string) Str::uuid());

        return app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return)->fresh(['lines']);
    }

    private function inspect(CustomerReturn $return, array $data)
    {
        return $this->actingAs($this->owner)->post("/sales/returns/{$return->id}/lines/{$return->lines->sole()->id}/inspect",
            $data + ['release' => '0', 'write_off' => '0', 'reason' => 'Contrôle qualité', 'operation_key' => (string) Str::uuid()]);
    }

    public function test_quarantined_units_are_exposed_per_line_and_updated_after_an_inspection(): void
    {
        $return = $this->received('quarantine');
        $line = $return->lines->sole();

        $this->actingAs($this->owner)->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where("conditions.{$line->id}.disposition", 'quarantine')->where("conditions.{$line->id}.condition", 'quarantine')
            ->where("conditions.{$line->id}.held", '2.0000')->where('canInspect', true));

        $this->inspect($return, ['release' => '1.5'])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->get("/sales/returns/{$return->id}")->assertInertia(fn ($page) => $page
            ->where("conditions.{$line->id}.held", '0.5000')->where("conditions.{$line->id}.released", '1.5000'));
    }

    public function test_every_refused_inspection_names_an_error_key_and_changes_nothing(): void
    {
        $return = $this->received('damaged');
        $line = $return->lines->sole();

        $this->inspect($return, ['release' => '1'])->assertSessionHasErrors('release');
        $this->inspect($return, ['write_off' => '1'])->assertSessionHasErrors('confirm_write_off');
        $this->inspect($return, ['write_off' => '1', 'operation_key' => 'reception'])->assertSessionHasErrors('operation_key');
        $this->inspect($return, ['write_off' => '1', 'reason' => 'x'])->assertSessionHasErrors('reason');

        $this->assertSame('2.0000', app(ReturnConditionStock::class)->held($line));
    }

    public function test_inspecting_a_line_that_holds_nothing_reports_the_line_key(): void
    {
        $return = $this->received('resalable');

        $this->inspect($return, ['release' => '1'])->assertSessionHasErrors('line');
    }

    public function test_a_replayed_inspection_key_records_one_movement(): void
    {
        $return = $this->received('quarantine');

        $this->inspect($return, ['release' => '1', 'operation_key' => 'fix09-once'])->assertSessionHasNoErrors();
        $this->inspect($return, ['release' => '1', 'operation_key' => 'fix09-once'])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('inventory_condition_movements')->where('operation_key', 'fix09-once')->count());
        $this->assertSame('1.0000', app(ReturnConditionStock::class)->held($return->lines->sole()));
    }

    public function test_warehouse_staff_get_no_amounts_and_no_inspection_without_inventory_adjust(): void
    {
        $return = $this->received('quarantine');
        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['sales_returns.view', 'sales_returns.receive']);
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);

        $this->actingAs($clerk)->get("/sales/returns/{$return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('refundSummary', null)->where('creditSummary', null)->where('payments', [])
            ->missing('customerReturn.total_incl_tax')->missing('customerReturn.lines.0.total_incl_tax')
            ->where('can.refund', false)->where('canInspect', false));
        $this->get('/sales/returns')->assertOk()->assertInertia(fn ($page) => $page->missing('returns.data.0.total_incl_tax'));
        $this->post("/sales/returns/{$return->id}/lines/{$return->lines->sole()->id}/inspect",
            ['release' => '1', 'write_off' => '0', 'reason' => 'Contrôle', 'operation_key' => (string) Str::uuid()])->assertForbidden();
    }
}
