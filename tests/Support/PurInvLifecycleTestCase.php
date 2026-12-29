<?php

namespace Tests\Support;

use App\Actions\Inventory\Counts\CloseInventoryCountAction;
use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Actions\Procurement\Consultations\AwardSupplierConsultationAction;
use App\Actions\Procurement\Consultations\RecordSupplierQuotationAction;
use App\Actions\Procurement\Consultations\SaveSupplierConsultationAction;
use App\Actions\Procurement\Consultations\TransitionSupplierConsultationAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\InventoryPeriodClosure;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierCreditNote;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Services\Finance\SupplierAgingReport;
use App\Services\Finance\SupplierStatementService;
use App\Services\Inventory\History\InventoryHistoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Finance\SupplierMoneyFixturesPur08;
use Tests\Feature\Procurement\Pur07TestCase;

/**
 * PUR / INV cross-phase chain (E-01): every step goes through the real action. Day 0 is 2026-12-27 (Pur07TestCase::TODAY);
 * one article (cable, TVA 20), one supplier, warehouse A.
 */
abstract class PurInvLifecycleTestCase extends Pur07TestCase
{
    use SupplierMoneyFixturesPur08;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(CloseInventoryCountAction::disk());
    }

    protected function at(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00:00'));
    }

    /* ---------------------------------------------------------------- PUR-04 / PUR-03: consultation to order */

    protected function awardedConsultation(string $quantity = '10', string $price = '100'): SupplierConsultation
    {
        $other = new Supplier;
        $other->forceFill(['organization_id' => $this->organization->id, 'name' => 'Concurrent '.Str::random(4), 'active' => true, 'default_currency_code' => 'MAD'])->save();

        $consultation = app(SaveSupplierConsultationAction::class)->execute($this->owner, $this->organization, null, [
            'store_id' => $this->store->id, 'currency_code' => 'MAD', 'reply_by' => '2027-01-05',
            'supplier_ids' => [$this->supplier->id, $other->id],
            'lines' => [['product_variant_id' => $this->cable->id, 'quantity' => $quantity]],
        ]);
        $consultation = app(TransitionSupplierConsultationAction::class)->send($this->owner, $consultation)->load('lines');
        $line = $consultation->lines->sole();
        $answer = app(RecordSupplierQuotationAction::class)->execute($this->owner, $consultation, [
            'supplier_id' => $this->supplier->id,
            'lines' => [['supplier_consultation_line_id' => $line->id, 'unit_price' => $price, 'tax_rate' => '20']],
        ])->load('lines');
        app(AwardSupplierConsultationAction::class)->award($this->owner, $consultation, [
            ['supplier_consultation_line_id' => $line->id, 'supplier_quotation_line_id' => $answer->lines->sole()->id],
        ]);

        return $consultation->refresh();
    }

    protected function orderFromConsultation(SupplierConsultation $consultation): PurchaseOrder
    {
        $draft = app(AwardSupplierConsultationAction::class)->convert($this->owner, $consultation->refresh())->sole();

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    /* ---------------------------------------------------------------- customer sale */

    protected function confirmedSale(string $quantity): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->organization, $this->store,
            $this->createCustomer($this->organization, 'Client '.Str::random(4)), ['sale_date' => now()->toDateString()]);
        $this->addCatalogLine($this->owner, $order, $this->cable, $this->warehouse, ['quantity' => $quantity]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh();
    }

    protected function deliver(SalesOrder $order): SalesOrder
    {
        return app(FulfillSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh();
    }

    /* ---------------------------------------------------------------- supplier return and credit */

    protected function returnToSupplier(PurchaseOrder $po, string $quantity): SupplierReturn
    {
        return $this->ship($this->draftReturn($po, [$this->returnLine($po, $quantity)], ['return_date' => now()->toDateString()]));
    }

    protected function returnCredit(SupplierReturn $return, string $quantity, string $price): SupplierCreditNote
    {
        return $this->draftNote([['kind' => 'return', 'supplier_return_line_id' => $return->lines()->sole()->id,
            'quantity' => $quantity, 'unit_price_ht' => $price, 'tax_rate_percent' => '20']],
            ['supplier_return_id' => $return->id, 'credit_note_date' => now()->toDateString()]);
    }

    protected function allocateNote(SupplierCreditNote $note, int $obligationId, string $amount): void
    {
        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $note->fresh(), [['obligation_id' => $obligationId, 'amount' => $amount]]);
    }

    /* ---------------------------------------------------------------- physical inventory */

    protected function startedCount(): InventoryCountSession
    {
        $draft = app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organization->fresh(), [
            'warehouse_id' => $this->warehouse->id,
        ]);

        return app(StartInventoryCountAction::class)->execute($this->owner, $draft->fresh())->fresh();
    }

    protected function countLine(InventoryCountSession $session): InventoryCountLine
    {
        return InventoryCountLine::query()->withoutGlobalScopes()->where('inventory_count_session_id', $session->id)
            ->where('product_variant_id', $this->cable->id)->sole();
    }

    protected function submittedCount(string $counted): InventoryCountSession
    {
        $session = $this->startedCount();
        app(RecordInventoryCountEntryAction::class)->record($this->owner, $this->countLine($session), $counted);

        return app(SubmitInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();
    }

    /** A member who did not count: views and approves only. */
    protected function independentApprover(): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, ['inventory.counts.view', 'inventory.counts.approve'], roleName: 'Approbateur '.Str::random(6));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }

    protected function approveCount(InventoryCountSession $session, User $by): InventoryCountSession
    {
        return app(ReviewInventoryCountAction::class)->approve($by, $session->fresh())['session']->fresh();
    }

    protected function postCount(InventoryCountSession $session): InventoryCountSession
    {
        return app(PostInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();
    }

    protected function closeCount(InventoryCountSession $session): InventoryCountSession
    {
        return app(CloseInventoryCountAction::class)->execute($this->owner, $session->fresh())->fresh();
    }

    /* ---------------------------------------------------------------- periods */

    protected function closePeriod(string $end, ?User $by = null): InventoryPeriodClosure
    {
        return app(ManageInventoryPeriodAction::class)->close($by ?? $this->owner, $this->organization->fresh(), $end);
    }

    protected function reopenPeriod(InventoryPeriodClosure $closure, string $reason, ?User $by = null): InventoryPeriodClosure
    {
        return app(ManageInventoryPeriodAction::class)->reopen($by ?? $this->owner, $closure->fresh(), $reason);
    }

    /**
     * The whole chain up to a closed period, without intermediate assertions (used by the refusal / isolation tests).
     *
     * @return array<string, int> document ids
     */
    protected function fullChain(): array
    {
        $consultation = $this->awardedConsultation();
        $po = $this->orderFromConsultation($consultation);
        $receipt = $this->receipt($po, '10');
        $invoice = $this->approvedInvoice($po, '10', '110');
        $return = $this->returnToSupplier($po, '2');
        $note = $this->approveNote($this->returnCredit($return, '2', '110'));
        $sale = $this->confirmedSale('3');
        $this->deliver($sale);
        $session = $this->submittedCount('4'); // 10 - 2 - 3 = 5 expected
        $this->approveCount($session, $this->independentApprover());
        $this->postCount($session);
        $this->closeCount($session);
        $this->at('2026-12-28');
        $closure = $this->closePeriod(self::TODAY);

        return [
            'consultation' => (int) $consultation->id, 'order' => (int) $po->id, 'receipt' => (int) $receipt->id,
            'invoice' => (int) $invoice->id, 'return' => (int) $return->id, 'note' => (int) $note->id,
            'sale' => (int) $sale->id, 'count' => (int) $session->id, 'closure' => (int) $closure->id,
        ];
    }

    /* ---------------------------------------------------------------- invariants */

    /** R-A / R-B: balance, reservation, ledger = balance, cost state = Σ entries and valued + unvalued = on hand. */
    protected function assertStock(string $onHand, string $reserved, string $valued, string $unvalued, string $value): void
    {
        $balance = DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $this->cable->id)->first();
        $this->assertNotNull($balance, 'No balance.');
        $this->assertDecimal($onHand, $balance->on_hand, 'on hand');
        $this->assertDecimal($reserved, $balance->reserved, 'reserved');
        $this->assertDecimal($onHand, $this->sum(DB::table('inventory_movements')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', $this->warehouse->id)->where('product_variant_id', $this->cable->id)->pluck('quantity')), 'R-A.2 ledger');
        $this->assertState($valued, $unvalued, $value);
        $this->assertValuationInvariants();
    }

    /** R-C.4 / R-C.5: supplier statement closing = aging net. */
    protected function assertSupplierBalance(string $expected): void
    {
        $statement = app(SupplierStatementService::class)->build($this->organization, $this->supplier, 'MAD', '2026-01-01', now()->toDateString());
        $aging = app(SupplierAgingReport::class)->build($this->organization, now()->toDateString(), $this->supplier->id);
        $this->assertDecimal($expected, $statement['closing'], 'statement closing');
        $this->assertDecimal($expected, $aging['totals']['MAD']['net'] ?? '0', 'aging net');
    }

    protected function quantityAsOf(string $date): string
    {
        return $this->decimal(app(InventoryHistoryService::class)
            ->quantitiesAsOf($this->organization->id, $date)[$this->warehouse->id.':'.$this->cable->id] ?? '0');
    }

    protected function valueAsOf(string $date): ?string
    {
        return app(InventoryHistoryService::class)->valuationAsOf($this->organization->id, $date, [$this->cable->id])[$this->cable->id]['value'] ?? null;
    }
}
