<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Enums\CatalogStatus;
use App\Enums\PurchaseSubstitutionStatus;
use App\Models\GoodsReceipt;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseSubstitution;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\QuotationTestCase;

/** PUR-05 T04 (RT-05-02): another article is received only through an approved substitution of the purchase-order line. */
class PurchaseSubstitutionPur05Test extends QuotationTestCase
{
    private User $owner;

    private User $approver;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private ProductVariant $cable;

    private ProductVariant $stand;

    private ProductVariant $substitute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $product = fn (string $name, string $sku) => $this->createProduct($this->organization, $name, $sku, ['default_sale_price' => '500.0000', 'tax_rate_id' => $tax->id])->variants->firstOrFail();
        $this->cable = $product('Câble HP', 'CAB-HP');
        $this->stand = $product('Pied de micro', 'PDM-01');
        $this->substitute = $product('Câble HP v2', 'CAB-HP2');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'MIFA', 'active' => true])->save();
        $this->approver = User::factory()->create();
        $this->addOrganizationMember($this->organization, $this->approver, ['procurement.view', 'procurement.substitutions.approve'], roleName: 'Responsable achats');
        $this->addStoreMember($this->store, $this->approver);
        $this->activate($this->approver, $this->organization, $this->store);
    }

    public function test_another_article_cannot_be_received_without_a_substitution(): void
    {
        $po = $this->order();
        $line = $this->lineOf($po, $this->cable);

        // The payload has no article field: an extra one is ignored and the ordered article is received.
        $this->postReceipt($po, ['purchase_order_line_id' => $line->id, 'accepted_quantity' => '1', 'product_variant_id' => $this->substitute->id,
            'received_variant_id' => $this->substitute->id])->assertSessionHasNoErrors();

        $this->assertSame('1.0000', $this->onHand($this->cable));
        $this->assertSame('0.0000', $this->onHand($this->substitute));
        $this->assertSame($this->cable->id, (int) DB::table('goods_receipt_lines')->value('received_variant_id'));
    }

    public function test_a_substitution_that_is_not_approved_or_of_another_line_is_refused(): void
    {
        $po = $this->order();
        $line = $this->lineOf($po, $this->cable);
        $requested = $this->requestSubstitution($po, $line, '1');
        $rejected = $this->requestSubstitution($po, $line, '1');
        $this->reject($rejected, 'Modèle différent')->assertSessionHasNoErrors();
        $otherLine = $this->requestSubstitution($po, $this->lineOf($po, $this->stand), '1');
        $this->approve($otherLine)->assertSessionHasNoErrors();

        foreach ([$requested, $rejected, $otherLine] as $substitution) {
            $this->postReceipt($po, ['purchase_order_line_id' => $line->id, 'accepted_quantity' => '1', 'purchase_substitution_id' => $substitution->id])
                ->assertSessionHasErrors('lines.0.purchase_substitution_id');
        }

        $this->assertDatabaseCount('goods_receipts', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_an_approved_substitution_receives_the_substitute_article_on_the_ordered_line(): void
    {
        $po = $this->order();
        $line = $this->lineOf($po, $this->cable);
        $substitution = $this->requestSubstitution($po, $line, '2');
        $this->assertSame(PurchaseSubstitutionStatus::Requested, $substitution->status);
        $this->approve($substitution)->assertSessionHasNoErrors();
        $this->assertSame(PurchaseSubstitutionStatus::Approved, $substitution->refresh()->status);
        $this->assertSame($this->approver->id, (int) $substitution->decided_by_user_id);

        $this->postReceipt($po, ['purchase_order_line_id' => $line->id, 'accepted_quantity' => '2', 'purchase_substitution_id' => $substitution->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('2.0000', $this->onHand($this->substitute));
        $this->assertSame('0.0000', $this->onHand($this->cable));
        $grnLine = DB::table('goods_receipt_lines')->first();
        $this->assertSame($this->cable->id, (int) $grnLine->ordered_variant_id);
        $this->assertSame($this->substitute->id, (int) $grnLine->received_variant_id);
        $this->assertSame($substitution->id, (int) $grnLine->purchase_substitution_id);
        $line->refresh();
        $this->assertSame('2.0000', InventoryQuantity::normalize((string) $line->received_quantity));
        $this->assertSame($this->cable->id, (int) $line->product_variant_id);
    }

    public function test_quantities_above_what_remains_are_refused(): void
    {
        $po = $this->order();
        $line = $this->lineOf($po, $this->cable);

        $this->postSubstitution($po, $line, '4')->assertSessionHasErrors('quantity');
        $this->assertDatabaseCount('purchase_substitutions', 0);

        $substitution = $this->requestSubstitution($po, $line, '2');
        $this->approve($substitution)->assertSessionHasNoErrors();
        $this->postReceipt($po, ['purchase_order_line_id' => $line->id, 'accepted_quantity' => '3', 'purchase_substitution_id' => $substitution->id])
            ->assertSessionHasErrors('lines.0.accepted_quantity');

        $this->assertDatabaseCount('goods_receipts', 0);
    }

    public function test_the_requester_cannot_approve_and_a_rejection_needs_a_note(): void
    {
        $po = $this->order();
        $substitution = $this->requestSubstitution($po, $this->lineOf($po, $this->cable), '1');

        $this->approve($substitution, $this->owner)->assertSessionHasErrors('substitution');
        $this->reject($substitution, '')->assertSessionHasErrors('note');

        $this->assertSame(PurchaseSubstitutionStatus::Requested, $substitution->refresh()->status);
    }

    public function test_a_sales_order_line_cannot_be_substituted(): void
    {
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store);
        $orderLine = $this->addCatalogLine($this->owner, $order, $this->cable, $this->warehouse, ['quantity' => '2']);
        app(CreateProcurementAction::class)->execute($this->owner, $order, $orderLine, $this->supplier, ['quantity' => '2']);
        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->forSalesOrder($this->owner, $order->fresh(), $this->supplier)->fresh()->load('lines');

        $this->postSubstitution($po, $po->lines->sole(), '1')->assertSessionHasErrors('purchase_order_line_id');

        $this->assertDatabaseCount('purchase_substitutions', 0);
    }

    public function test_an_inactive_substitute_is_refused(): void
    {
        $po = $this->order();
        DB::table('product_variants')->where('id', $this->substitute->id)->update(['status' => CatalogStatus::Inactive->value]);

        $this->postSubstitution($po, $this->lineOf($po, $this->cable), '1')->assertSessionHasErrors('substitute_variant_id');

        $this->assertDatabaseCount('purchase_substitutions', 0);
    }

    public function test_reversing_the_receipt_makes_the_substitution_available_again(): void
    {
        $po = $this->order();
        $line = $this->lineOf($po, $this->cable);
        $substitution = $this->requestSubstitution($po, $line, '2');
        $this->approve($substitution)->assertSessionHasNoErrors();
        $receive = ['purchase_order_line_id' => $line->id, 'accepted_quantity' => '2', 'purchase_substitution_id' => $substitution->id];
        $this->postReceipt($po, $receive)->assertSessionHasNoErrors();
        $this->postReceipt($po, ['accepted_quantity' => '1'] + $receive)->assertSessionHasErrors('lines.0.accepted_quantity');

        $this->flushSession();
        $this->actingAs($this->owner)->post(route('procurement.goods-receipts.reverse', GoodsReceipt::query()->sole()->id), ['reason' => 'Erreur de saisie'])
            ->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $this->onHand($this->substitute));

        $this->postReceipt($po, $receive)->assertSessionHasNoErrors();

        $this->assertSame('2.0000', $this->onHand($this->substitute));
        $this->assertDatabaseCount('goods_receipts', 2);
    }

    /** Stock order: 3 cables, 3 stands. */
    private function order(): PurchaseOrder
    {
        $line = fn (ProductVariant $variant) => ['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '3', 'unit_price' => '10', 'tax_rate' => '0'];
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'lines' => [$line($this->cable), $line($this->stand)],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    private function postSubstitution(PurchaseOrder $po, PurchaseOrderLine $line, string $quantity): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->owner)->post(route('procurement.purchase-orders.lines.substitutions.store', [$po->id, $line->id]), [
            'substitute_variant_id' => $this->substitute->id, 'quantity' => $quantity, 'reason' => 'Rupture chez le fournisseur',
        ]);
    }

    private function requestSubstitution(PurchaseOrder $po, PurchaseOrderLine $line, string $quantity): PurchaseSubstitution
    {
        $this->postSubstitution($po, $line, $quantity)->assertSessionHasNoErrors();

        return PurchaseSubstitution::query()->latest('id')->firstOrFail();
    }

    private function approve(PurchaseSubstitution $substitution, ?User $actor = null): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($actor ?? $this->approver)->post(route('procurement.purchase-substitutions.approve', $substitution->id));
    }

    private function reject(PurchaseSubstitution $substitution, string $note): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->approver)->post(route('procurement.purchase-substitutions.reject', $substitution->id), ['note' => $note]);
    }

    /** @param  array<string, mixed>  $line */
    private function postReceipt(PurchaseOrder $po, array $line): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($this->owner)->post(route('procurement.purchase-orders.goods-receipts.store', $po),
            ['warehouse_id' => $this->warehouse->id, 'lines' => [$line]]);
    }

    private function lineOf(PurchaseOrder $po, ProductVariant $variant): PurchaseOrderLine
    {
        return $po->lines->firstWhere('product_variant_id', $variant->id);
    }

    private function onHand(ProductVariant $variant): string
    {
        return InventoryQuantity::normalize((string) (DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $variant->id)->value('on_hand') ?? '0'));
    }
}
