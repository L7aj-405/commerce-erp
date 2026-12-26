<?php

namespace Tests\Feature\Procurement;

use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\Returns\DecideSupplierCreditNoteAction;
use App\Actions\Procurement\Returns\SaveSupplierCreditNoteDraftAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Enums\InventoryMovementType;
use App\Models\FinanceObligation;
use App\Models\FinancialAccount;
use App\Models\GoodsReceipt;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierCreditNote;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\FinanceObligationCalculator;
use App\Services\Inventory\Valuation\ValuationMath;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\QuotationTestCase;

/** PUR-07 shared scenario: real purchasing, receiving, invoicing, return and credit-note actions (helpers from PUR-06). */
abstract class Pur07TestCase extends QuotationTestCase
{
    protected const TODAY = '2026-12-27';

    protected User $owner;

    protected Organization $organization;

    protected Store $store;

    protected Warehouse $warehouse;

    protected Warehouse $annex;

    protected Supplier $supplier;

    protected TaxRate $tax;

    protected ProductVariant $cable;

    private int $documentNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true, 'platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 10:00:00'));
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

    /* ---------------------------------------------------------------- purchasing */

    protected function supplier(string $currency): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'Fournisseur '.$currency.' '.Str::random(4), 'active' => true, 'default_currency_code' => $currency, 'default_payment_term_days' => 30])->save();

        return $supplier;
    }

    /** @param array<string, mixed> $header */
    protected function order(string $quantity, string $price, ?Supplier $supplier = null, array $header = []): PurchaseOrder
    {
        $draft = app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, $header + [
            'store_id' => $this->store->id, 'supplier_id' => ($supplier ?? $this->supplier)->id,
            'lines' => [['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => $price, 'tax_rate' => '20']],
        ]);

        return app(SubmitPurchaseOrderAction::class)->execute($this->owner, $draft)->load('lines');
    }

    protected function receipt(PurchaseOrder $po, string $accepted, string $quarantine = '0', ?Warehouse $warehouse = null): GoodsReceipt
    {
        return app(PostGoodsReceiptAction::class)->execute($this->owner, $po->fresh(), $warehouse ?? $this->warehouse, [
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => $accepted, 'quarantine_quantity' => $quarantine]],
        ]);
    }

    protected function receiptLineId(GoodsReceipt $receipt): int
    {
        return (int) DB::table('goods_receipt_lines')->where('goods_receipt_id', $receipt->id)->value('id');
    }

    /** An order of $quantity, fully received into stock. */
    protected function received(string $quantity, string $price = '100'): PurchaseOrder
    {
        $po = $this->order($quantity, $price);
        $this->receipt($po, $quantity);

        return $po;
    }

    protected function adjust(InventoryMovementType $type, string $quantity): void
    {
        app(AdjustInventoryAction::class)->execute($this->owner, $this->organization, $this->warehouse, $this->cable, $type, $quantity, 'Ajustement de test');
    }

    protected function approvedInvoice(PurchaseOrder $po, string $quantity, string $price = '100', ?PurchaseOrderLine $line = null): SupplierInvoice
    {
        $line ??= $po->lines->sole();
        $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id,
            'invoice_number' => 'F-'.++$this->documentNumber, 'invoice_date' => self::TODAY, 'currency_code' => $po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'description' => 'Câble', 'quantity' => $quantity, 'unit_price_ht' => $price,
                'tax_rate_id' => $this->tax->id, 'purchase_order_line_id' => $line->id]],
        ])['invoice'];
        $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));
        app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => (string) $invoice->total_ttc, 'acknowledge_unmatched' => true, 'match_note' => 'Test', 'acknowledged_warnings' => $codes,
        ]);

        return $invoice->fresh();
    }

    /* ---------------------------------------------------------------- returns */

    /** @return array<string, mixed> */
    protected function returnLine(PurchaseOrder $po, string $quantity, string $resolution = 'credit', ?int $receiptLineId = null): array
    {
        return ['purchase_order_line_id' => $po->lines->sole()->id, 'quantity' => $quantity, 'resolution' => $resolution,
            'source' => $receiptLineId === null ? 'stock' : 'quarantine', 'goods_receipt_line_id' => $receiptLineId];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $header
     */
    protected function draftReturn(PurchaseOrder $po, array $lines, array $header = []): SupplierReturn
    {
        return app(SaveSupplierReturnDraftAction::class)->execute($this->owner, $this->organization, $header + [
            'purchase_order_id' => $po->id, 'warehouse_id' => $this->warehouse->id, 'return_date' => self::TODAY,
            'reason' => 'Articles défectueux', 'lines' => $lines,
        ]);
    }

    protected function ship(SupplierReturn $return): SupplierReturn
    {
        return app(ShipSupplierReturnAction::class)->execute($this->owner, $return->fresh());
    }

    protected function shippedReturn(PurchaseOrder $po, string $quantity, string $resolution = 'credit'): SupplierReturn
    {
        return $this->ship($this->draftReturn($po, [$this->returnLine($po, $quantity, $resolution)]));
    }

    /* ---------------------------------------------------------------- credit notes */

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $header
     */
    protected function draftNote(array $lines, array $header = [], ?SupplierCreditNote $existing = null): SupplierCreditNote
    {
        return app(SaveSupplierCreditNoteDraftAction::class)->execute($this->owner, $this->organization, $header + [
            'supplier_id' => $this->supplier->id, 'store_id' => $this->store->id, 'currency_code' => 'MAD',
            'credit_note_date' => self::TODAY, 'credit_note_number' => 'AV-'.++$this->documentNumber, 'lines' => $lines,
        ], $existing);
    }

    protected function approveNote(SupplierCreditNote $note, ?User $by = null): SupplierCreditNote
    {
        return app(DecideSupplierCreditNoteAction::class)->approve($by ?? $this->owner, $note->fresh());
    }

    protected function voidNote(SupplierCreditNote $note): SupplierCreditNote
    {
        return app(DecideSupplierCreditNoteAction::class)->void($this->owner, $note->fresh(), 'Saisie erronée');
    }

    /** An approved 'other' credit of $amount (no VAT), never valued. */
    protected function approvedCredit(string $amount): SupplierCreditNote
    {
        return $this->approveNote($this->draftNote([$this->otherLine($amount)]));
    }

    /** @return array<string, mixed> */
    protected function otherLine(string $amount): array
    {
        return ['kind' => 'other', 'description' => 'Geste commercial', 'quantity' => '1', 'unit_price_ht' => $amount, 'tax_rate_percent' => '0'];
    }

    /* ---------------------------------------------------------------- finance */

    protected function obligationOf(SupplierInvoice $invoice): FinanceObligation
    {
        return FinanceObligation::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)
            ->whereIn('supplier_invoice_installment_id', $invoice->installments()->pluck('id'))->sole();
    }

    protected function pay(FinanceObligation $obligation, string $amount): void
    {
        $account = new FinancialAccount;
        $account->forceFill(['organization_id' => $this->organization->id, 'name' => 'Banque '.Str::random(4), 'code' => 'B'.Str::upper(Str::random(6)),
            'type' => 'bank', 'status' => 'active', 'currency_code' => $obligation->currency_code, 'accepted_methods' => ['bank_transfer']])->save();
        app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->organization, [
            'store_id' => null, 'financial_account_id' => $account->id, 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur',
            'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => $obligation->currency_code, 'payment_date' => self::TODAY,
            'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
            'allocations' => [['obligation_id' => $obligation->id, 'amount' => $amount]],
        ]);
    }

    /** @return array<string, string> */
    protected function values(FinanceObligation $obligation): array
    {
        return app(FinanceObligationCalculator::class)->values($obligation->fresh(), Carbon::parse(self::TODAY));
    }

    /* ---------------------------------------------------------------- assertions */

    protected function assertRefused(callable $attempt, string $key): void
    {
        try {
            $attempt();
            $this->fail("Expected a validation error on {$key}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    protected function onHand(?Warehouse $warehouse = null): string
    {
        return $this->decimal(DB::table('inventory_balances')->where('organization_id', $this->organization->id)
            ->where('warehouse_id', ($warehouse ?? $this->warehouse)->id)->where('product_variant_id', $this->cable->id)->value('on_hand'));
    }

    protected function receivedQuantity(PurchaseOrder $po): string
    {
        return $this->decimal(DB::table('purchase_order_lines')->where('id', $po->lines->sole()->id)->value('received_quantity'));
    }

    protected function entries(): Collection
    {
        return DB::table('inventory_valuation_entries')->where('organization_id', $this->organization->id)->orderBy('id')->get();
    }

    protected function decimal(mixed $value): string
    {
        return ValuationMath::round4((string) ($value ?? '0'));
    }

    protected function sum(iterable $values): string
    {
        $total = ValuationMath::ZERO;
        foreach ($values as $value) {
            $total = ValuationMath::add($total, $this->decimal($value));
        }

        return $total;
    }

    protected function assertDecimal(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame($expected, $this->decimal($actual), $message);
    }

    protected function assertState(string $valued, string $unvalued, string $value): void
    {
        $state = DB::table('inventory_cost_states')->where('organization_id', $this->organization->id)->where('product_variant_id', $this->cable->id)->first();
        $this->assertNotNull($state, 'No cost state.');
        $this->assertSame([$valued, $unvalued, $value], [$this->decimal($state->valued_quantity), $this->decimal($state->unvalued_quantity), $this->decimal($state->total_value)],
            'valued quantity, unvalued quantity, value');
    }

    /** PUR-06 §6 V-1..V-5 (V-6 does not apply once returns reduce what a line has received). */
    protected function assertValuationInvariants(): void
    {
        $orgId = $this->organization->id;
        $entries = $this->entries();
        foreach (DB::table('inventory_cost_states')->where('organization_id', $orgId)->get() as $state) {
            $affecting = $entries->where('product_variant_id', $state->product_variant_id)->filter(fn ($entry) => (bool) $entry->affects_state);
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
    }
}
