<?php

namespace Tests\Feature\Uat;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\AuditLog;
use App\Models\CustomerReturn;
use App\Models\User;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use App\Services\Returns\ReturnConditionStock;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommercialFlowTestCase;

/**
 * UAT-FIX-01 T24: inspecting two quarantined units and restocking one must NOT write off the other. Every quantity is decided
 * explicitly (restock, write off, stay in quarantine); a loss needs confirmation, inventory.adjust and leaves an audit trail.
 */
class UatQuarantineInspectionTest extends CommercialFlowTestCase
{
    private CustomerReturn $return;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
        $order = $this->order('10');
        $this->ship($order, '10');
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
            'sales_order_line_id' => $order->lines()->first()->id, 'quantity' => '2', 'disposition' => 'quarantine',
        ]], 'Emballage ouvert', 'restock', (string) Str::uuid());
        $this->return = app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return)->fresh(['lines']);
    }

    private function inspect(array $data, ?User $as = null)
    {
        $line = $this->return->lines->sole();

        return $this->actingAs($as ?? $this->owner)->post("/sales/returns/{$this->return->id}/lines/{$line->id}/inspect",
            $data + ['release' => '0', 'write_off' => '0', 'reason' => 'Contrôle qualité', 'operation_key' => (string) Str::uuid()]);
    }

    private function held(): string
    {
        return app(ReturnConditionStock::class)->held($this->return->lines->sole());
    }

    public function test_restocking_one_of_two_keeps_the_other_in_quarantine(): void
    {
        $before = $this->onHand();
        $this->inspect(['release' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(InventoryQuantity::add($before, '1'), $this->onHand(), 'one unit back in sellable stock');
        $this->assertSame('1.0000', $this->held(), 'the other unit stays quarantined');
        $this->assertSame(0, DB::table('inventory_condition_movements')->where('kind', 'written_off')->count(), 'nothing written off silently');
    }

    public function test_a_loss_requires_explicit_confirmation_then_is_audited_and_visible(): void
    {
        $this->inspect(['release' => '1'])->assertSessionHasNoErrors();

        $this->inspect(['write_off' => '1'])->assertSessionHasErrors('confirm_write_off');
        $this->assertSame('1.0000', $this->held(), 'an unconfirmed loss changes nothing');

        $this->inspect(['write_off' => '1', 'confirm_write_off' => '1', 'reason' => 'Écran fissuré'])->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $this->held());
        $loss = AuditLog::query()->where('event', 'customer_return.condition_written_off')->sole();
        $this->assertSame(['1.0000', 'Écran fissuré'], [$loss->new_values['quantity'], $loss->new_values['reason']]);

        $line = $this->return->lines->sole();
        $this->get("/sales/returns/{$this->return->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where("conditions.{$line->id}.written_off", '1.0000')->where("conditions.{$line->id}.released", '1.0000')
            ->where("conditions.{$line->id}.history.0.kind", 'written_off')->where("conditions.{$line->id}.history.0.reason", 'Écran fissuré')
            ->where("conditions.{$line->id}.history.0.by", $this->owner->name));
    }

    public function test_empty_or_excessive_decisions_are_refused(): void
    {
        $this->inspect([])->assertSessionHasErrors('release');
        $this->inspect(['release' => '2', 'write_off' => '1', 'confirm_write_off' => '1'])->assertSessionHasErrors('release');
        $this->assertSame('2.0000', $this->held());
    }

    public function test_replaying_an_inspection_changes_nothing(): void
    {
        $before = $this->onHand();
        $data = ['release' => '1', 'operation_key' => 'same-inspection'];
        $this->inspect($data)->assertSessionHasNoErrors();
        $this->inspect($data)->assertSessionHasNoErrors();

        $this->assertSame(InventoryQuantity::add($before, '1'), $this->onHand());
        $this->assertSame('1.0000', $this->held());
    }

    public function test_writing_off_requires_the_inventory_adjust_permission(): void
    {
        $clerk = User::factory()->create();
        $this->addOrganizationMember($this->organization, $clerk, ['sales_orders.view', 'customer_returns.view']);
        $this->addStoreMember($this->store, $clerk);
        $this->activate($clerk, $this->organization, $this->store);

        $status = $this->inspect(['write_off' => '1', 'confirm_write_off' => '1'], $clerk)->status();
        $this->assertContains($status, [403, 404]);
        $this->assertSame('2.0000', $this->held());
    }

    /** UAT-FIX-01 T25: held units have no reception movement by design; partial releases move exactly what the ledger says. */
    public function test_integrity_scan_reports_no_false_return_anomaly_for_quarantine(): void
    {
        $returnAnomalies = fn () => app(InventoryIntegrityScanner::class)->scan($this->organization->id)
            ->where('type', 'return_without_movement')->where('return_id', $this->return->id)->values()->all();

        $this->assertSame([], $returnAnomalies(), 'quarantined at reception');
        $this->inspect(['release' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([], $returnAnomalies(), 'one of two released');
        $this->inspect(['release' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([], $returnAnomalies(), 'released over two inspections');

        // A real inconsistency is still reported: a release movement without its ledger row.
        DB::table('inventory_condition_movements')->where('kind', 'released')->orderByDesc('id')->limit(1)->delete();
        $this->assertCount(1, $returnAnomalies());
    }
}
