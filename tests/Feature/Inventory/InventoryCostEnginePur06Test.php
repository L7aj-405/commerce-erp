<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\ConsumeReservationAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\TransferInventoryAction;
use App\Actions\Inventory\Valuation\DecideOpeningValuationAction;
use App\Actions\Inventory\Valuation\SaveOpeningValuationDraftAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\Receipts\ReverseGoodsReceiptAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Actions\SupplierInvoices\VoidSupplierInvoiceAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryOpeningValuation;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\InventoryBalanceLocker;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\QuotationTestCase;

/** PUR-06 T02-T06: the weighted-average cost engine exercised through the real stock, purchasing and invoice actions. */
class InventoryCostEnginePur06Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Warehouse $annex;

    private Supplier $supplier;

    private TaxRate $tax;

    private ProductVariant $cable;

    private int $invoiceNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true, 'platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization, 'Dépôt A');
        $this->annex = $this->createWarehouse($this->organization, 'Dépôt B');
        $this->tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP', ['tax_rate_id' => $this->tax->id])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->supplier = $this->supplier('MAD');
    }

    /* ---------------------------------------------------------------- legacy and unvalued stock */

    public function test_legacy_stock_is_initialised_as_unvalued_and_never_valued_at_zero(): void
    {
        $this->legacyStock($this->warehouse, '10');

        $this->adjust(InventoryMovementType::AdjustmentOut, '2');

        $entries = $this->entries();
        $this->assertSame(['initialisation', 'movement'], $entries->pluck('entry_type')->all());
        $this->assertSame('legacy', $entries[0]->unvalued_reason);
        $this->assertDecimal('10.0000', $entries[0]->unvalued_quantity_delta);
        $this->assertDecimal('-2.0000', $entries[1]->unvalued_quantity_delta);
        $this->assertNull($entries[1]->unit_cost, 'An unknown cost is never zero.');
        $this->assertState('0.0000', '8.0000', '0.0000');
        $this->assertNull($this->state()->average_cost);
        $this->assertValuationInvariants();
    }

    public function test_the_initialisation_covers_the_stock_of_every_warehouse(): void
    {
        $this->legacyStock($this->warehouse, '4');
        $this->legacyStock($this->annex, '6');

        $this->receive($this->order('10', '100'), '10');

        $this->assertState('10.0000', '10.0000', '1000.0000');
        $this->assertValuationInvariants();
    }

    public function test_opening_stock_without_a_cost_is_unvalued_and_a_zero_cost_needs_the_explicit_flag(): void
    {
        $this->openingStock('5');
        $entry = $this->entries()->sole();
        $this->assertSame('unvalued', $entry->cost_source);
        $this->assertNull($entry->unit_cost);
        $this->assertState('0.0000', '5.0000', '0.0000');

        try {
            app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->annex, $this->cable, '5', 'Ouverture', null, '0');
            $this->fail('A zero cost without the flag must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('unit_cost', $e->errors());
        }

        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->annex, $this->cable, '5', 'Ouverture', null, '0', true);
        $this->assertSame('zero_declared', $this->entries()->last()->cost_source);
        $this->assertState('5.0000', '5.0000', '0.0000');
        $this->assertValuationInvariants();
    }

    /* ---------------------------------------------------------------- weighted average */

    public function test_two_receipts_give_the_weighted_average(): void
    {
        $this->receive($this->order('10', '100'), '10');
        $this->receive($this->order('10', '120'), '10');

        $this->assertState('20.0000', '0.0000', '2200.0000');
        $this->assertDecimal('110.0000', $this->state()->average_cost);
        $this->assertSame(['po_price', 'po_price'], $this->entries()->pluck('cost_source')->all());
        $this->assertValuationInvariants();
    }

    public function test_the_purchase_cost_is_net_of_the_line_discount_and_excludes_vat(): void
    {
        $this->receive($this->order('10', '100', ['discount_rate' => '10']), '10');

        $this->assertState('10.0000', '0.0000', '900.0000');
        $this->assertDecimal('90.0000', $this->entries()->sole()->unit_cost);
    }

    public function test_outbound_consumes_unvalued_stock_first_then_valued_at_the_average(): void
    {
        $this->legacyStock($this->warehouse, '5');
        $this->receive($this->order('10', '100'), '10');

        $this->adjust(InventoryMovementType::AdjustmentOut, '8');

        $out = $this->entries()->last();
        $this->assertDecimal('-5.0000', $out->unvalued_quantity_delta);
        $this->assertDecimal('-3.0000', $out->valued_quantity_delta);
        $this->assertDecimal('-300.0000', $out->value_delta);
        $this->assertState('7.0000', '0.0000', '700.0000');
        $this->assertValuationInvariants();
    }

    public function test_emptying_the_valued_stock_takes_the_whole_value_without_residue(): void
    {
        $this->openingStock('3', '10.0000');
        $this->receive($this->order('1', '10.0001'), '1');
        $this->assertState('4.0000', '0.0000', '40.0001');

        $this->adjust(InventoryMovementType::AdjustmentOut, '1');
        $this->adjust(InventoryMovementType::AdjustmentOut, '3');

        $this->assertState('0.0000', '0.0000', '0.0000');
        $this->assertValuationInvariants();
    }

    public function test_an_adjustment_in_is_valued_at_the_current_average(): void
    {
        $this->receive($this->order('10', '100'), '10');
        $this->receive($this->order('10', '120'), '10');

        $this->adjust(InventoryMovementType::AdjustmentIn, '2');

        $this->assertSame('average', $this->entries()->last()->cost_source);
        $this->assertDecimal('220.0000', $this->entries()->last()->value_delta);
        $this->assertState('22.0000', '0.0000', '2420.0000');
        $this->assertValuationInvariants();
    }

    public function test_an_adjustment_in_without_any_known_average_stays_unvalued(): void
    {
        $this->adjust(InventoryMovementType::AdjustmentIn, '5');

        $entry = $this->entries()->sole();
        $this->assertSame('no_average', $entry->unvalued_reason);
        $this->assertNull($entry->unit_cost);
        $this->assertState('0.0000', '5.0000', '0.0000');
        $this->assertValuationInvariants();
    }

    public function test_the_last_average_is_kept_when_the_valued_stock_reaches_zero(): void
    {
        $this->receive($this->order('2', '50'), '2');
        $this->adjust(InventoryMovementType::AdjustmentOut, '2');

        $this->adjust(InventoryMovementType::AdjustmentIn, '1');

        $this->assertState('1.0000', '0.0000', '50.0000');
    }

    public function test_a_consumed_reservation_is_valued_at_the_average(): void
    {
        $this->receive($this->order('10', '100'), '10');
        $reservation = $this->reserve($this->owner, $this->organization, $this->warehouse, $this->cable, '4');
        $this->assertCount(1, $this->entries(), 'A reservation moves no stock and is not valued.');

        app(ConsumeReservationAction::class)->execute($this->owner, $this->organization, $reservation);

        $this->assertDecimal('-400.0000', $this->entries()->last()->value_delta);
        $this->assertState('6.0000', '0.0000', '600.0000');
        $this->assertValuationInvariants();
    }

    public function test_a_transfer_keeps_its_cost_and_never_changes_the_state(): void
    {
        $this->openingStock('10', '50');
        $before = $this->state();

        app(TransferInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->annex, $this->cable, '4', 'Réassort');

        $transfer = $this->entries()->slice(1)->values();
        $this->assertCount(2, $transfer);
        $this->assertSame(['transfer', 'transfer'], $transfer->pluck('cost_source')->all());
        $this->assertSame([false, false], $transfer->map(fn ($entry) => (bool) $entry->affects_state)->all());
        $this->assertDecimal('-200.0000', $transfer[0]->value_delta);
        $this->assertDecimal('200.0000', $transfer[1]->value_delta);
        $after = $this->state();
        $this->assertSame((int) $before->row_version, (int) $after->row_version);
        $this->assertState('10.0000', '0.0000', '500.0000');
        $this->assertValuationInvariants();
    }

    public function test_quarantine_is_valued_only_when_released_and_at_the_order_price(): void
    {
        $po = $this->order('5', '80');
        $receipt = app(PostGoodsReceiptAction::class)->execute($this->owner, $po, $this->warehouse, [
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'quarantine_quantity' => '2']],
        ]);
        $this->assertDatabaseCount('inventory_valuation_entries', 0);

        $lineId = (int) DB::table('goods_receipt_lines')->value('id');
        $this->actingAs($this->owner)->post(
            route('procurement.goods-receipts.lines.quarantine', [$receipt->id, $lineId]),
            ['decision' => 'release', 'quantity' => '2', 'operation_key' => (string) Str::uuid()]
        )->assertSessionHasNoErrors();

        $this->assertState('2.0000', '0.0000', '160.0000');
        $this->assertValuationInvariants();
    }

    public function test_reversing_a_receipt_goes_out_at_the_average_and_books_the_variance(): void
    {
        $po = $this->order('10', '100');
        $receipt = app(PostGoodsReceiptAction::class)->execute($this->owner, $po, $this->warehouse, [
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '10']],
        ]);
        $this->receive($this->order('10', '120'), '10'); // price drift: average 110

        app(ReverseGoodsReceiptAction::class)->execute($this->owner, $receipt, 'Erreur de saisie');

        $reversal = $this->entries()->last();
        $this->assertDecimal('-10.0000', $reversal->valued_quantity_delta);
        $this->assertDecimal('-1100.0000', $reversal->value_delta);
        $this->assertDecimal('100.0000', $reversal->received_unit_cost);
        $this->assertDecimal('-100.0000', $reversal->expense_amount, 'q x receipt cost - value at average = 1000 - 1100.');
        $this->assertState('10.0000', '0.0000', '1100.0000');
        $this->assertValuationInvariants();
    }

    /* ---------------------------------------------------------------- foreign currency */

    public function test_a_foreign_currency_receipt_uses_the_rate_snapshot(): void
    {
        $po = $this->order('2', '10', [], $this->supplier('EUR'), ['exchange_rate' => '10.5', 'exchange_rate_date' => '2026-12-26']);

        $this->receive($po, '2');

        $entry = $this->entries()->sole();
        $this->assertSame('EUR', $entry->currency_code);
        $this->assertDecimal('10.0000', $entry->original_unit_cost);
        $this->assertSame(0, ValuationMath::cmp((string) $entry->exchange_rate, '10.5'));
        $this->assertDecimal('105.0000', $entry->unit_cost);
        $this->assertState('2.0000', '0.0000', '210.0000');
    }

    public function test_a_foreign_currency_receipt_without_a_rate_is_unvalued(): void
    {
        $this->receive($this->order('2', '10', [], $this->supplier('EUR')), '2');

        $entry = $this->entries()->sole();
        $this->assertSame('missing_exchange_rate', $entry->unvalued_reason);
        $this->assertNull($entry->unit_cost);
        $this->assertState('0.0000', '2.0000', '0.0000');
        $this->assertValuationInvariants();
    }

    /* ---------------------------------------------------------------- invoice price differences (D-C2) */

    public function test_the_uat_scenario_adds_the_price_difference_to_the_remaining_stock(): void
    {
        [$line, $po] = $this->uatScenario();

        $this->approvedInvoice($po, $line, '10', '125');

        $adjustment = $this->entries()->last();
        $this->assertSame('price_adjustment', $adjustment->entry_type);
        $this->assertDecimal('50.0000', $adjustment->value_delta);
        $this->assertDecimal('0.0000', $adjustment->expense_amount);
        $this->assertDecimal('10.0000', $adjustment->matched_quantity);
        $this->assertState('15.0000', '0.0000', '1550.0000');
        $this->assertDecimal('103.3333', $this->state()->average_cost);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'inventory_cost.revalued')->count());
        $this->assertValuationInvariants();
    }

    public function test_the_consumed_part_of_a_price_difference_is_expensed(): void
    {
        $this->receive($this->order('10', '100'), '10');
        $po = $this->order('10', '120');
        $this->receive($po, '10');
        $this->adjust(InventoryMovementType::AdjustmentOut, '15'); // 5 left, 10 to be matched

        $this->approvedInvoice($po, $po->lines->sole(), '10', '125');

        $adjustment = $this->entries()->last();
        $this->assertDecimal('25.0000', $adjustment->value_delta);
        $this->assertDecimal('25.0000', $adjustment->expense_amount);
        $this->assertState('5.0000', '0.0000', '575.0000');
        $this->assertValuationInvariants();
    }

    public function test_with_no_stock_left_the_whole_difference_is_expensed(): void
    {
        $po = $this->order('10', '120');
        $this->receive($po, '10');
        $this->adjust(InventoryMovementType::AdjustmentOut, '10');

        $this->approvedInvoice($po, $po->lines->sole(), '10', '125');

        $adjustment = $this->entries()->last();
        $this->assertDecimal('0.0000', $adjustment->value_delta);
        $this->assertDecimal('50.0000', $adjustment->expense_amount);
        $this->assertState('0.0000', '0.0000', '0.0000');
    }

    public function test_a_receipt_posted_after_the_invoice_approval_is_matched_on_receipt(): void
    {
        $po = $this->order('10', '120');
        $this->approvedInvoice($po, $po->lines->sole(), '10', '125');
        $this->assertDatabaseCount('inventory_valuation_entries', 0);

        $this->receive($po, '10');

        $this->assertSame(['movement', 'price_adjustment'], $this->entries()->pluck('entry_type')->all());
        $this->assertState('10.0000', '0.0000', '1250.0000');
        $this->assertValuationInvariants();
    }

    public function test_an_invoiced_quantity_is_matched_only_once(): void
    {
        $po = $this->order('20', '100');
        $this->approvedInvoice($po, $po->lines->sole(), '10', '110');

        $this->receive($po, '10');
        $this->receive($po, '10');

        $this->assertSame(1, $this->entries()->where('entry_type', 'price_adjustment')->count());
        $this->assertDecimal('10.0000', $this->matched($po->lines->sole()));
        $this->assertState('20.0000', '0.0000', '2100.0000');
    }

    public function test_voiding_the_invoice_reverses_the_adjustment_and_frees_the_quantity(): void
    {
        [$line, $po] = $this->uatScenario();
        $invoice = $this->approvedInvoice($po, $line, '10', '125');
        $adjustment = $this->entries()->last();

        app(VoidSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), ['reason_code' => 'wrong_data_entry', 'reason' => 'Prix erroné']);

        $reversal = $this->entries()->last();
        $this->assertSame('price_adjustment_reversal', $reversal->entry_type);
        $this->assertSame((int) $adjustment->id, (int) $reversal->reverses_entry_id);
        $this->assertDecimal('-50.0000', ValuationMath::add($this->decimal($reversal->value_delta), $this->decimal($reversal->expense_amount)));
        $this->assertDecimal('0.0000', $this->matched($line));
        $this->assertState('15.0000', '0.0000', '1500.0000');
        $this->assertValuationInvariants();

        $this->approvedInvoice($po, $line, '10', '130');
        $this->assertDecimal('10.0000', $this->matched($line));
        $this->assertState('15.0000', '0.0000', '1600.0000');
        $this->assertValuationInvariants();
    }

    /* ---------------------------------------------------------------- opening valuations (D-C4, P6-3) */

    public function test_the_preparer_cannot_approve_their_own_opening_valuation(): void
    {
        $this->legacyStock($this->warehouse, '10');
        $valuation = $this->draftOpening('10', '80');

        $this->assertRefused(fn () => app(DecideOpeningValuationAction::class)->approve($this->owner, $valuation), 'valuation');
        $this->assertDatabaseCount('inventory_valuation_entries', 0);

        app(DecideOpeningValuationAction::class)->approve($this->approver(), $valuation->fresh());

        $this->assertState('10.0000', '0.0000', '800.0000');
        $this->assertDecimal('80.0000', $this->state()->average_cost);
        $this->assertSame(['initialisation', 'opening_declaration'], $this->entries()->pluck('entry_type')->all());
        $this->assertValuationInvariants();
    }

    public function test_a_quantity_above_the_unvalued_stock_is_refused_at_approval(): void
    {
        $this->legacyStock($this->warehouse, '10');
        $valuation = $this->draftOpening('15', '80');
        $approver = $this->approver();

        $this->assertRefused(fn () => app(DecideOpeningValuationAction::class)->approve($approver, $valuation), 'lines');

        $this->assertSame('draft', $valuation->fresh()->status->value);
        $this->assertDatabaseCount('inventory_valuation_entries', 0);
    }

    public function test_a_zero_opening_cost_requires_the_explicit_declaration(): void
    {
        $this->legacyStock($this->warehouse, '10');
        $this->assertRefused(fn () => $this->draftOpening('10', '0'), 'lines.0.unit_cost');

        app(DecideOpeningValuationAction::class)->approve($this->approver(), $this->draftOpening('10', '0', true));

        $this->assertState('10.0000', '0.0000', '0.0000');
        $this->assertSame('zero_declared', $this->entries()->last()->cost_source);
    }

    public function test_an_opening_valuation_can_be_reversed_right_after_approval(): void
    {
        $this->legacyStock($this->warehouse, '10');
        $valuation = $this->approvedOpening('10', '80');

        app(DecideOpeningValuationAction::class)->reverse($this->owner, $valuation, 'Coût erroné');

        $this->assertSame('reversed', $valuation->fresh()->status->value);
        $this->assertSame('opening_reversal', $this->entries()->last()->entry_type);
        $this->assertState('0.0000', '10.0000', '0.0000');
        $this->assertValuationInvariants();
    }

    /**
     * A reversed declaration must not survive as the "last known average" (D-C4: unknown is never guessed). Written from a
     * code reading: the engine keeps `average_cost` when valued quantity returns to zero, including on a reversal.
     */
    public function test_a_reversed_declaration_leaves_no_average_behind(): void
    {
        $this->legacyStock($this->warehouse, '10');
        $valuation = $this->approvedOpening('10', '80');
        app(DecideOpeningValuationAction::class)->reverse($this->owner, $valuation, 'Coût erroné');

        $this->adjust(InventoryMovementType::AdjustmentIn, '1');

        $this->assertSame('no_average', $this->entries()->last()->unvalued_reason);
        $this->assertState('0.0000', '11.0000', '0.0000');
    }

    public function test_an_opening_valuation_cannot_be_reversed_once_stock_has_moved(): void
    {
        $this->legacyStock($this->warehouse, '10');
        $valuation = $this->approvedOpening('10', '80');
        $this->adjust(InventoryMovementType::AdjustmentOut, '1');

        $this->assertRefused(fn () => app(DecideOpeningValuationAction::class)->reverse($this->owner, $valuation->fresh(), 'Trop tard'), 'valuation');

        $this->assertSame('approved', $valuation->fresh()->status->value);
        $this->assertState('9.0000', '0.0000', '720.0000');
    }

    /* ---------------------------------------------------------------- Test Mode (P6-5) */

    public function test_test_mode_movements_are_never_valued(): void
    {
        $this->actingAs($this->owner);
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();

        $this->post(route('inventory.adjustments.store'), [
            'warehouse_id' => $this->warehouse->id,
            'product_variant_id' => $this->cable->id,
            'operation' => 'increase',
            'quantity' => '2',
            'reason' => 'Essai',
            'expected_on_hand' => '0',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('sandbox_inventory_movements')->count());

        $this->post('/test-mode/leave')->assertRedirect();
        $this->get('/test-mode')->assertOk();

        $this->assertDatabaseCount('inventory_valuation_entries', 0);
        $this->assertDatabaseCount('inventory_cost_states', 0);
    }

    /* ---------------------------------------------------------------- helpers */

    /** Stock that exists before valuation: a balance with no movement and no entry. */
    private function legacyStock(Warehouse $warehouse, string $quantity): void
    {
        DB::transaction(function () use ($warehouse, $quantity) {
            $balance = app(InventoryBalanceLocker::class)->lock($this->organization, $warehouse, $this->cable);
            $balance->on_hand = $quantity;
            $balance->save();
        });
    }

    private function openingStock(string $quantity, ?string $unitCost = null): void
    {
        app(OpeningStockAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->cable, $quantity, 'Ouverture', null, $unitCost);
    }

    private function adjust(InventoryMovementType $type, string $quantity): void
    {
        app(AdjustInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->cable, $type, $quantity, 'Ajustement de test');
    }

    private function supplier(string $currency): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'Fournisseur '.$currency.' '.Str::random(4), 'active' => true, 'default_currency_code' => $currency, 'default_payment_term_days' => 30])->save();

        return $supplier;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $header
     */
    private function order(string $quantity, string $price, array $line = [], ?Supplier $supplier = null, array $header = []): PurchaseOrder
    {
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, $header + [
            'store_id' => $this->store->id,
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'lines' => [$line + ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => $price, 'tax_rate' => '20']],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    private function receive(PurchaseOrder $po, string $quantity): void
    {
        app(ReceivePurchaseOrderStockLineAction::class)->execute($this->owner, $po->fresh(), (int) $po->lines->sole()->id, $this->warehouse, ['quantity' => $quantity]);
    }

    private function approvedInvoice(PurchaseOrder $po, PurchaseOrderLine $line, string $quantity, string $price): SupplierInvoice
    {
        $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id,
            'supplier_id' => $po->supplier_id,
            'purchase_order_id' => $po->id,
            'invoice_number' => 'F-'.++$this->invoiceNumber,
            'invoice_date' => '2026-12-27',
            'currency_code' => $po->currency_code,
            'lines' => [[
                'cost_nature' => 'inventory',
                'description' => 'Câble',
                'quantity' => $quantity,
                'unit_price_ht' => $price,
                'tax_rate_id' => $this->tax->id,
                'purchase_order_line_id' => $line->id,
            ]],
        ])['invoice'];
        $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));
        app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => (string) $invoice->total_ttc,
            'acknowledge_unmatched' => true,
            'match_note' => 'Test',
            'acknowledged_warnings' => $codes,
        ]);

        return $invoice->fresh();
    }

    /** Spec §8 steps 1-4: 10 legacy declared at 80, +10 at 100, +10 at 120, 15 sold. @return array{PurchaseOrderLine, PurchaseOrder} */
    private function uatScenario(): array
    {
        $this->legacyStock($this->warehouse, '10');
        $this->approvedOpening('10', '80');
        $this->receive($this->order('10', '100'), '10');
        $po = $this->order('10', '120');
        $this->receive($po, '10');
        $this->assertState('30.0000', '0.0000', '3000.0000');
        $this->adjust(InventoryMovementType::AdjustmentOut, '15');
        $this->assertState('15.0000', '0.0000', '1500.0000');

        return [$po->lines->sole(), $po];
    }

    private function draftOpening(string $quantity, string $unitCost, bool $zero = false): InventoryOpeningValuation
    {
        return app(SaveOpeningValuationDraftAction::class)->execute($this->owner, $this->organization, [
            'cut_off_date' => '2026-12-26',
            'reason' => 'Inventaire physique',
            'lines' => [['product_variant_id' => $this->cable->id, 'quantity' => $quantity, 'unit_cost' => $unitCost, 'zero_declared' => $zero]],
        ]);
    }

    private function approvedOpening(string $quantity, string $unitCost): InventoryOpeningValuation
    {
        return app(DecideOpeningValuationAction::class)->approve($this->approver(), $this->draftOpening($quantity, $unitCost));
    }

    private function approver(): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, ['inventory.valuation.view', 'inventory.valuation.approve', 'product_cost.view'], roleName: 'Contrôleur '.Str::random(5));
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }

    private function assertRefused(callable $attempt, string $key): void
    {
        try {
            $attempt();
            $this->fail("Expected a validation error on {$key}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function state(): ?object
    {
        return DB::table('inventory_cost_states')->where('organization_id', $this->organization->id)->where('product_variant_id', $this->cable->id)->first();
    }

    private function entries(): Collection
    {
        return DB::table('inventory_valuation_entries')->where('organization_id', $this->organization->id)->orderBy('id')->get();
    }

    private function matched(PurchaseOrderLine $line): string
    {
        return $this->sum($this->entries()->where('purchase_order_line_id', $line->id)
            ->whereIn('entry_type', ['price_adjustment', 'price_adjustment_reversal'])->pluck('matched_quantity'));
    }

    private function decimal(mixed $value): string
    {
        return ValuationMath::round4((string) ($value ?? '0'));
    }

    private function sum(iterable $values): string
    {
        $total = ValuationMath::ZERO;
        foreach ($values as $value) {
            $total = ValuationMath::add($total, $this->decimal($value));
        }

        return $total;
    }

    private function assertDecimal(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame($expected, $this->decimal($actual), $message);
    }

    private function assertState(string $valued, string $unvalued, string $value): void
    {
        $state = $this->state();
        $this->assertNotNull($state, 'No cost state.');
        $this->assertSame(
            [$valued, $unvalued, $value],
            [$this->decimal($state->valued_quantity), $this->decimal($state->unvalued_quantity), $this->decimal($state->total_value)],
            'valued quantity, unvalued quantity, value'
        );
    }

    /** Spec §6 V-1..V-6. */
    private function assertValuationInvariants(): void
    {
        $orgId = $this->organization->id;
        $entries = $this->entries();
        foreach (DB::table('inventory_cost_states')->where('organization_id', $orgId)->get() as $state) {
            $own = $entries->where('product_variant_id', $state->product_variant_id);
            $affecting = $own->filter(fn ($entry) => (bool) $entry->affects_state);
            $this->assertSame($this->sum($affecting->pluck('valued_quantity_delta')), $this->decimal($state->valued_quantity), 'V-2 valued');
            $this->assertSame($this->sum($affecting->pluck('unvalued_quantity_delta')), $this->decimal($state->unvalued_quantity), 'V-2 unvalued');
            $this->assertSame($this->sum($affecting->pluck('value_delta')), $this->decimal($state->total_value), 'V-2 value');
            $onHand = $this->sum(DB::table('inventory_balances')->where('organization_id', $orgId)->where('product_variant_id', $state->product_variant_id)->pluck('on_hand'));
            $this->assertSame($onHand, ValuationMath::add($this->decimal($state->valued_quantity), $this->decimal($state->unvalued_quantity)), 'V-1');
            foreach (['valued_quantity', 'unvalued_quantity', 'total_value'] as $column) {
                $this->assertGreaterThanOrEqual(0, ValuationMath::cmp($this->decimal($state->{$column}), '0'), "V-3 {$column}");
            }
            if (ValuationMath::isZero($this->decimal($state->valued_quantity))) {
                $this->assertDecimal('0.0000', $state->total_value, 'V-3 value without valued stock');
            }
        }
        $valuedMovements = $entries->pluck('inventory_movement_id')->filter()->map(fn ($id) => (int) $id)->unique();
        foreach (DB::table('inventory_movements')->where('organization_id', $orgId)->pluck('id') as $movementId) {
            $this->assertContains((int) $movementId, $valuedMovements->all(), 'V-4');
        }
        $this->assertSame('0.0000', $this->sum($entries->where('cost_source', 'transfer')->pluck('value_delta')), 'V-5');
        foreach ($entries->pluck('purchase_order_line_id')->filter()->unique() as $lineId) {
            $received = $this->sum($entries->where('purchase_order_line_id', $lineId)->where('entry_type', 'movement')->whereNotNull('received_unit_cost')->pluck('quantity'));
            $matched = $this->sum($entries->where('purchase_order_line_id', $lineId)->whereIn('entry_type', ['price_adjustment', 'price_adjustment_reversal'])->pluck('matched_quantity'));
            $this->assertLessThanOrEqual(0, ValuationMath::cmp($matched, $received), 'V-6');
        }
    }
}
