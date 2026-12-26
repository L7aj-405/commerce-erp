<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\TaxRate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\QuotationTestCase;

/** PUR-06 (D-C5): the exchange-rate snapshot of purchase-order and supplier-invoice drafts. */
class ExchangeRatePur06Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private TaxRate $tax;

    private ProductVariant $cable;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true, 'platform.currency_code' => 'MAD']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $this->cable = $this->createProduct($this->organization, 'Câble HP', 'CAB-HP', ['tax_rate_id' => $this->tax->id])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $this->store);
    }

    public function test_a_foreign_currency_purchase_order_draft_stores_the_rate_and_its_date(): void
    {
        $po = $this->order($this->supplier('EUR'), ['exchange_rate' => '10.12345678', 'exchange_rate_date' => '2026-12-26']);

        $this->assertSame('10.12345678', (string) $po->exchange_rate);
        $this->assertSame('2026-12-26', $po->exchange_rate_date->toDateString());
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Procurement/PurchaseOrders/Show', false)
                ->where('purchaseOrder.exchange_rate', '10.12345678')
                ->where('purchaseOrder.exchange_rate_date', '2026-12-26')
                ->where('purchaseOrder.base_currency', 'MAD')
                ->where('purchaseOrder.valuation_rate_missing', false));
    }

    public function test_a_foreign_currency_order_without_a_rate_is_allowed_and_flagged(): void
    {
        $po = $this->order($this->supplier('EUR'));

        $this->assertNull($po->exchange_rate);
        $this->actingAs($this->owner)->get(route('procurement.purchase-orders.show', $po))
            ->assertInertia(fn (Assert $page) => $page->where('purchaseOrder.valuation_rate_missing', true));
    }

    public function test_the_draft_update_stores_the_rate(): void
    {
        $supplier = $this->supplier('EUR');
        $po = $this->order($supplier);

        $this->actingAs($this->owner)->put(route('procurement.purchase-orders.update', $po), [
            'supplier_id' => $supplier->id, 'exchange_rate' => '10.5', 'exchange_rate_date' => '2026-12-27', 'lines' => [$this->orderLine()],
        ])->assertSessionHasNoErrors();

        $this->assertSame('10.50000000', (string) $po->refresh()->exchange_rate);
        $this->assertSame('2026-12-27', $po->exchange_rate_date->toDateString());
    }

    public function test_the_rate_is_forced_to_null_for_the_base_currency(): void
    {
        $po = $this->order($this->supplier('MAD'), ['exchange_rate' => '10', 'exchange_rate_date' => '2026-12-26']);

        $this->assertNull($po->exchange_rate);
        $this->assertNull($po->exchange_rate_date);
    }

    public function test_an_invalid_rate_or_a_future_date_is_refused(): void
    {
        $supplier = $this->supplier('EUR');

        foreach (['0', '-1', 'abc', '1.123456789'] as $rate) {
            $this->assertRefused(fn () => $this->order($supplier, ['exchange_rate' => $rate]), 'exchange_rate');
        }
        $this->assertRefused(fn () => $this->order($supplier, ['exchange_rate' => '10', 'exchange_rate_date' => '2026-12-31']), 'exchange_rate_date');
        $this->assertDatabaseCount('purchase_orders', 0);

        $this->actingAs($this->owner)->post(route('procurement.purchase-orders.store'), [
            'supplier_id' => $supplier->id, 'exchange_rate' => '0', 'lines' => [$this->orderLine()],
        ])->assertSessionHasErrors('exchange_rate');
        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_a_supplier_invoice_draft_stores_the_rate(): void
    {
        $invoice = $this->invoice($this->supplier('EUR'), 'EUR', ['exchange_rate' => '10.75', 'exchange_rate_date' => '2026-12-20']);

        $this->assertSame('10.75000000', (string) $invoice->exchange_rate);
        $this->assertSame('2026-12-20', $invoice->exchange_rate_date->toDateString());
    }

    public function test_approving_a_foreign_currency_invoice_without_a_rate_is_refused(): void
    {
        $invoice = $this->invoice($this->supplier('EUR'), 'EUR');

        $this->assertRefused(fn () => app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => '24.00', 'acknowledge_unmatched' => true, 'match_note' => 'Sans commande',
        ]), 'exchange_rate');

        $this->assertSame('draft', $invoice->fresh()->status->value);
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

    private function supplier(string $currency): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => 'Fournisseur '.$currency, 'active' => true, 'default_currency_code' => $currency, 'default_payment_term_days' => 30])->save();

        return $supplier;
    }

    /** @return array<string, mixed> */
    private function orderLine(): array
    {
        return ['product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => '2', 'unit_price' => '10', 'tax_rate' => '20'];
    }

    /** @param array<string, mixed> $data */
    private function order(Supplier $supplier, array $data = []): PurchaseOrder
    {
        return app(CreatePurchaseOrderAction::class)->execute($this->owner, $this->organization, $data + [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id, 'lines' => [$this->orderLine()],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function invoice(Supplier $supplier, string $currency, array $data = []): SupplierInvoice
    {
        return app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, $data + [
            'store_id' => $this->store->id, 'supplier_id' => $supplier->id, 'invoice_number' => 'FX-1', 'invoice_date' => '2026-12-20', 'currency_code' => $currency,
            'lines' => [['cost_nature' => 'inventory', 'product_variant_id' => $this->cable->id, 'description' => 'Câble', 'quantity' => '2', 'unit_price_ht' => '10.00', 'tax_rate_id' => $this->tax->id]],
        ])['invoice'];
    }
}
