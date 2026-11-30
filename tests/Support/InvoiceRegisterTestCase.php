<?php

namespace Tests\Support;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Contracts\PdfGenerator;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Shared fixtures of the FC-03.1 invoice register tests: one organization, November 2026, invoices issued by the real actions. */
abstract class InvoiceRegisterTestCase extends DocumentTestCase
{
    protected User $owner;

    protected Organization $org;

    protected Store $store;

    protected FinancialAccount $cash;

    /** @var object{calls: list<array{html: string, options: array<string, mixed>}>} */
    protected object $renderer;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // The export routes share a 10/minute limit; the limit itself is asserted separately.
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner, 'Atlas Distribution');
        $this->store = $this->createStore($this->org, $this->owner, 'Casablanca');
        $this->cash = $this->createFinancialAccount($this->org, ['name' => 'Caisse', 'code' => 'CAISSE']);
        $this->activate($this->owner, $this->org, $this->store);
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Replaces Dompdf with a recorder, so a test can read what would have been rendered. */
    protected function recordPdfRendering(): void
    {
        $this->renderer = new class implements PdfGenerator
        {
            /** @var list<array{html: string, options: array<string, mixed>}> */
            public array $calls = [];

            public function generate(string $html, array $options = []): string
            {
                $this->calls[] = ['html' => $html, 'options' => $options];

                return '%PDF-1.4 fake '.count($this->calls);
            }
        };
        $this->app->instance(PdfGenerator::class, $this->renderer);
    }

    /**
     * An issued, unpaid invoice of `$total` (no tax). `$attributes` are presentation fixtures written afterwards
     * (number, dates, customer), as the register reads them from the issued document.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function invoice(array $attributes = [], string $total = '100.0000', ?Store $store = null): Invoice
    {
        $store ??= $this->store;
        $order = $this->createDraftOrder($this->owner, $this->org, $store, null, ['sale_date' => '2026-11-01']);
        $this->addCustomLine($this->owner, $order, ['unit_price_excl_tax' => $total]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order));
        $this->sequence++;

        return $this->alter($invoice, $attributes + [
            'invoice_number' => sprintf('FAC-2026-%04d', $this->sequence), 'invoice_date' => '2026-11-10', 'due_date' => '2026-12-10',
            'customer_name' => 'Nadia Client', 'customer_company' => null,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function alter(Invoice $invoice, array $attributes): Invoice
    {
        DB::table('invoices')->where('id', $invoice->id)->update($attributes);

        return Invoice::query()->findOrFail($invoice->id);
    }

    protected function pay(Invoice $invoice, string $amount): void
    {
        $this->recordPayment($this->owner, $invoice->salesOrder->fresh(), $this->cash, $amount, ['payment_date' => '2026-11-20']);
    }

    /** An invoiced, fulfilled order of two units at 100.00 HT, from which returns (credit notes) can be received. */
    protected function returnableInvoice(string $number): Invoice
    {
        $settings = $this->org->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080,
            'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->org->settings = $settings;
        $this->org->save();
        $warehouse = $this->createWarehouse($this->org, 'Dépôt '.Str::random(5));
        $variant = $this->createProduct($this->org, 'Produit '.Str::random(4), 'FC-'.Str::random(6), ['default_sale_price' => '100.0000'])->variants->first();
        $this->openStock($this->owner, $this->org, $warehouse, $variant, '10.0000');
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, null, ['sale_date' => '2026-11-30']);
        $this->addCatalogLine($this->owner, $order, $variant, $warehouse, ['quantity' => '2.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        $order = app(FulfillSalesOrderAction::class)->execute($this->owner, $order)->fresh();
        DB::table('sales_orders')->where('id', $order->getKey())->update(['pos_warehouse_id' => $warehouse->getKey()]);
        $invoice = $this->issueInvoice($this->owner, $this->createInvoice($this->owner, $order->fresh()));

        return $this->alter($invoice, ['invoice_number' => $number, 'invoice_date' => '2026-11-15']);
    }

    protected function creditUnits(Invoice $invoice, string $quantity): void
    {
        $order = $invoice->salesOrder->fresh();
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order,
            [['sales_order_line_id' => $order->lines()->first()->getKey(), 'quantity' => $quantity]], 'Retour client', 'restock', (string) Str::uuid());
        app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return);
    }

    /** @param  list<string>  $permissions */
    protected function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions, 'active', 'R'.Str::random(5));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->org, $this->store);

        return $user;
    }
}
