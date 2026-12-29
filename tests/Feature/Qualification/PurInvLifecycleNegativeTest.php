<?php

namespace Tests\Feature\Qualification;

use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\PurInvLifecycleTestCase;

/** PUR / INV cross-phase refusals: idempotency, separation of duties, limits, closed periods, tenancy and cost visibility. */
class PurInvLifecycleNegativeTest extends PurInvLifecycleTestCase
{
    public function test_a_retried_or_excess_receipt_never_adds_stock_twice(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $data = ['client_operation_id' => 'e2e-receipt-1', 'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '6']]];

        $first = $this->postReceiptData($po, $data);
        $this->assertSame($first->id, $this->postReceiptData($po, $data)->id);
        $this->assertStock('6.0000', '0.0000', '6.0000', '0.0000', '600.0000');

        $this->assertThrows(fn () => $this->receipt($po, '5'), ValidationException::class);
        $this->receipt($po, '4');
        $this->assertThrows(fn () => $this->receipt($po, '1'), ValidationException::class);

        $this->assertStock('10.0000', '0.0000', '10.0000', '0.0000', '1000.0000');
        $this->assertSame(2, GoodsReceipt::query()->where('organization_id', $this->organization->id)->count());
        $this->assertDecimal('10.0000', $this->receivedQuantity($po));
    }

    public function test_approving_a_supplier_invoice_twice_books_it_once(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '10');
        $invoice = $this->approvedInvoice($po, '10', '110');
        $entries = $this->entries()->count();

        $again = app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), ['control_total_ttc' => (string) $invoice->total_ttc]);

        $this->assertFalse($again['approved_now']);
        $this->assertCount($entries, $this->entries());
        $this->assertSame(1, DB::table('finance_obligations')->where('organization_id', $this->organization->id)->count());
        $this->assertStock('10.0000', '0.0000', '10.0000', '0.0000', '1100.0000');
        $this->assertSupplierBalance('1320.0000');
    }

    public function test_the_counter_cannot_approve_and_a_count_is_posted_only_once(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '10');
        $session = $this->submittedCount('9');
        $line = $this->countLine($session);

        $this->assertRefused(fn () => app(ReviewInventoryCountAction::class)
            ->approve($this->owner, $session->fresh(), [(int) $line->id]), 'lines');
        $this->assertThrows(fn () => $this->postCount($session), ValidationException::class);
        $this->assertStock('10.0000', '0.0000', '10.0000', '0.0000', '1000.0000');

        $this->approveCount($session, $this->independentApprover());
        $this->postCount($session);
        $this->assertRefused(fn () => $this->postCount($session), 'status');

        $this->assertSame(1, DB::table('inventory_movements')->where('reference_type', 'inventory_count_line')->count());
        $this->assertStock('9.0000', '0.0000', '9.0000', '0.0000', '900.0000');
    }

    public function test_a_credit_cannot_be_allocated_beyond_its_total(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '10');
        $obligation = $this->obligationOf($this->approvedInvoice($po, '10', '100'));
        $note = $this->approveNote($this->returnCredit($this->returnToSupplier($po, '2'), '2', '100'));

        $this->assertRefused(fn () => $this->allocateNote($note, $obligation->id, '240.0001'), 'allocations');
        $this->allocateNote($note, $obligation->id, '200');
        $this->assertRefused(fn () => $this->allocateNote($note, $obligation->id, '40.0001'), 'allocations');

        $this->assertDecimal('200.0000', $this->sum(DB::table('supplier_credit_allocations')->whereNull('reversed_at')->pluck('amount')));
        $this->assertDecimal('1000.0000', $this->values($obligation)['remaining']);
    }

    public function test_more_than_was_received_cannot_be_returned(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '6');

        $this->assertThrows(fn () => $this->returnToSupplier($po, '7'), ValidationException::class);
        $this->returnToSupplier($po, '4');
        $this->assertThrows(fn () => $this->returnToSupplier($po, '3'), ValidationException::class);

        $this->assertStock('2.0000', '0.0000', '2.0000', '0.0000', '200.0000');
        $this->assertSame(1, DB::table('inventory_movements')->where('movement_type', 'supplier_return')->count());
    }

    public function test_after_the_chain_a_movement_dated_in_the_closed_period_is_refused(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '6');
        $this->at('2026-12-28');
        $this->closePeriod(self::TODAY);
        $entries = $this->entries()->count();

        $this->assertThrows(fn () => $this->postReceiptData($po, ['received_on' => self::TODAY,
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '4']]]), ValidationException::class);
        $this->assertCount($entries, $this->entries());
        $this->assertDecimal('6.0000', $this->receivedQuantity($po));
        $this->assertStock('6.0000', '0.0000', '6.0000', '0.0000', '600.0000');

        $this->receipt($po, '4'); // dated today: open
        $this->assertStock('10.0000', '0.0000', '10.0000', '0.0000', '1000.0000');
        $this->assertSame('6.0000', $this->quantityAsOf(self::TODAY));
    }

    public function test_reopening_needs_its_permission_and_a_reason(): void
    {
        $po = $this->orderFromConsultation($this->awardedConsultation());
        $this->receipt($po, '6');
        $this->at('2026-12-28');
        $closure = $this->closePeriod(self::TODAY);
        $closer = $this->memberWith(['inventory.periods.view', 'inventory.periods.close']);

        try {
            $this->reopenPeriod($closure, 'Motif valable', $closer);
            $this->fail('Reopening without inventory.periods.reopen must be refused.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertRefused(fn () => $this->reopenPeriod($closure, '  '), 'reason');
        $this->assertSame('closed', $closure->fresh()->status);
    }

    public function test_every_document_of_the_chain_is_invisible_to_another_organisation(): void
    {
        $ids = $this->fullChain();
        $routes = [
            'procurement.consultations.show' => $ids['consultation'], 'procurement.purchase-orders.show' => $ids['order'],
            'procurement.goods-receipts.show' => $ids['receipt'], 'finance.supplier-invoices.show' => $ids['invoice'],
            'procurement.supplier-returns.show' => $ids['return'], 'finance.supplier-credit-notes.show' => $ids['note'],
            'sales.orders.show' => $ids['sale'], 'inventory.counts.show' => $ids['count'],
            'inventory.history.closures.show' => $ids['closure'],
        ];
        foreach ($routes as $name => $id) {
            $this->assertSame(200, $this->actingAs($this->owner)->get(route($name, $id))->getStatusCode(), "owner {$name}");
        }

        $stranger = User::factory()->create();
        $foreign = $this->createOrganization($stranger, 'Autre société');
        $this->activate($stranger, $foreign, $this->createStore($foreign, $stranger));

        foreach ($routes as $name => $id) {
            $this->assertSame(404, $this->actingAs($stranger)->get(route($name, $id))->getStatusCode(), "foreign {$name}");
        }
    }

    public function test_a_role_without_product_cost_view_sees_quantities_but_no_values_in_history(): void
    {
        $ids = $this->fullChain();
        $reader = $this->memberWith(['inventory.periods.view', 'inventory.valuation.view']);

        $this->actingAs($reader)->get(route('inventory.history.as-of'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows.data.0.quantity')->missing('rows.data.0.value')->missing('rows.data.0.average'));
        $this->actingAs($reader)->get(route('inventory.history.reconciliation'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows.data.0.closing_quantity')->missing('rows.data.0.closing_value')->missing('rows.data.0.closing_average')
            ->missing('totals.closing_value'));
        $this->actingAs($reader)->get(route('inventory.history.comparison', ['year' => 2026]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('rows.data.0.current_closing_value')->missing('current_totals.closing_value'));
        $this->actingAs($reader)->get(route('inventory.history.closures.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows.data.0.total_quantity')->missing('rows.data.0.total_value'));
        $this->actingAs($reader)->get(route('inventory.history.closures.show', $ids['closure']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('rows.data.0.quantity')->missing('rows.data.0.value')->missing('closure.total_value'));
    }

    /** @param array<string, mixed> $data */
    private function postReceiptData(PurchaseOrder $po, array $data): GoodsReceipt
    {
        return app(PostGoodsReceiptAction::class)->execute($this->owner, $po->fresh(), $this->warehouse, $data);
    }

    /** @param list<string> $permissions */
    private function memberWith(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Lecteur '.implode('-', array_map(fn (string $p) => substr($p, -5), $permissions)));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }
}
