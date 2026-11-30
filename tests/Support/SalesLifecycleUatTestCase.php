<?php

namespace Tests\Support;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Enums\InventoryMovementType;
use App\Enums\InventoryReservationStatus;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\FinanceUnbilledOrderRegister;
use App\Services\Finance\UnbilledOrderFilters;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * FC-03.3-UAT fixture: one fictional organization (two stores, two warehouses, cash and bank accounts, one stocked
 * product, one non-stock service, four customers). Operations go through the real HTTP routes; `snapshot()` reads the
 * authoritative financial and stock figures and `expected()` states what they must be.
 *
 * Standard sale: 10 units x 1 000 HT, VAT 20 % = 12 000 TTC, unit cost 600 HT.
 */
abstract class SalesLifecycleUatTestCase extends PaymentTestCase
{
    protected const NOW = '2026-11-30 12:00:00';

    protected const OPENING_STOCK = 15;

    protected User $owner;

    protected Organization $org;

    protected Store $store;

    protected Store $secondStore;

    protected Warehouse $warehouse;

    protected Warehouse $secondWarehouse;

    protected FinancialAccount $cash;

    protected FinancialAccount $bank;

    protected ProductVariant $variant;

    protected int $vatRateId;

    protected Customer $individual;

    protected Customer $company;

    protected Customer $individualAllowed;

    protected Customer $companyStrict;

    private OrganizationContact $carrier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow(self::NOW);
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner, 'QA Fictive Distribution');
        $settings = $this->org->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200,
            'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->org->settings = $settings;
        $this->org->save();
        $this->store = $this->createStore($this->org, $this->owner, 'Magasin A');
        $this->secondStore = $this->createStore($this->org, $this->owner, 'Magasin B');
        $this->warehouse = $this->createWarehouse($this->org, 'Dépôt A');
        $this->secondWarehouse = $this->createWarehouse($this->org, 'Dépôt B');
        $this->cash = $this->createFinancialAccount($this->org, ['name' => 'Caisse', 'code' => 'CAISSE']);
        $this->bank = $this->createFinancialAccount($this->org, ['name' => 'Banque', 'code' => 'BANQUE', 'type' => 'bank',
            'accepted_methods' => ['bank_transfer', 'card', 'cheque']]);
        $this->vatRateId = $this->createTaxRate($this->org, 'TVA 20 %', '20.0000')->id;
        $this->variant = $this->createProduct($this->org, 'Produit stocké QA', 'QA-STOCK', [
            'default_sale_price' => '1000.0000', 'purchase_price' => '600.0000', 'tax_rate_id' => $this->vatRateId,
        ])->variants->first();
        $this->activate($this->owner, $this->org, $this->store);
        $this->openStock($this->owner, $this->org, $this->warehouse, $this->variant, self::OPENING_STOCK.'.0000');
        $this->actingAs($this->owner);

        $this->individual = $this->qaCustomer('Particulier QA', 'individual');
        $this->company = $this->qaCustomer('Entreprise QA', 'company');
        $this->individualAllowed = $this->qaCustomer('Particulier autorisé QA', 'individual');
        $this->companyStrict = $this->qaCustomer('Entreprise comptant QA', 'company');
        $this->setPolicy($this->individualAllowed, 'before_payment_allowed')->assertSessionHasNoErrors();
        $this->setPolicy($this->companyStrict, 'after_full_payment')->assertSessionHasNoErrors();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function qaCustomer(string $name, string $type): Customer
    {
        return $this->createCustomer($this->org, $name, ['type' => $type, 'company_name' => $type === 'company' ? $name.' SARL' : null,
            'tax_identifier' => 'ICE-QA', 'billing_address' => 'Rue fictive', 'email' => 'qa@example.test', 'phone' => '0600000000']);
    }

    /** '' removes the explicit value (back to the customer-type default). */
    protected function setPolicy(Customer $customer, string $policy): TestResponse
    {
        return $this->web()->post(route('finance.clients.accounts.terms', $customer), ['policy' => 'warn', 'financial_status' => 'normal', 'invoicing_policy' => $policy]);
    }

    /** A request that does not inherit the flashed errors of the previous one. */
    protected function web(): static
    {
        $this->app['session']->flush();

        return $this;
    }

    /* ------------------------------------------------------------------ orders */

    protected function sale(Customer $customer, string $quantity = '10.0000', string $saleDate = '2026-11-30'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => $saleDate]);
        $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => $quantity]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    /** A confirmed order of one non-stock service line. */
    protected function serviceSale(Customer $customer, string $unitPriceHt = '1000.0000'): SalesOrder
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store, $customer, ['sale_date' => '2026-11-30']);
        $this->addCustomLine($this->owner, $order, ['description' => 'Prestation sans stock', 'unit_price_excl_tax' => $unitPriceHt, 'tax_rate_id' => $this->vatRateId]);

        return app(ConfirmSalesOrderAction::class)->execute($this->owner, $order)->fresh();
    }

    /**
     * The standard sale through the real POS checkout: paid in cash and handed over at the counter. Only POS-originated
     * orders carry the warehouse a return needs (see FC033-D03).
     */
    protected function counterSale(Customer $customer): SalesOrder
    {
        $this->web()->post(route('pos.sales.store'), [
            'client_operation_id' => (string) Str::uuid(), 'warehouse_id' => $this->warehouse->id, 'customer_id' => $customer->id,
            'lines' => [['line_type' => 'catalog', 'product_variant_id' => $this->variant->id, 'quantity' => '10.0000', 'discount_type' => 'none', 'discount_value' => '0.0000']],
            'payments' => [['method' => 'cash', 'financial_account_id' => $this->cash->id, 'amount' => '12000.0000', 'cash_received' => '12000.0000', 'reference' => null]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return SalesOrder::query()->where('customer_id', $customer->id)->latest('id')->firstOrFail();
    }

    /* ------------------------------------------------------------------ HTTP operations */

    protected function payHttp(SalesOrder $order, string $amount, ?FinancialAccount $account = null, string $method = 'cash', array $overrides = [], ?string $operation = null): TestResponse
    {
        return $this->web()->post(route('sales.orders.payments.store', $order), [
            'client_operation_id' => $operation ?? (string) Str::uuid(),
            'payments' => [array_replace(['method' => $method, 'financial_account_id' => ($account ?? $this->cash)->id, 'amount' => $amount,
                'payment_date' => '2026-11-30'], $overrides)],
        ]);
    }

    protected function pay(SalesOrder $order, string $amount, ?FinancialAccount $account = null, string $method = 'cash'): Payment
    {
        $this->payHttp($order, $amount, $account, $method)->assertSessionHasNoErrors()->assertRedirect();

        return Payment::query()->latest('id')->firstOrFail();
    }

    protected function fulfillAll(SalesOrder $order): void
    {
        $this->web()->post(route('sales.orders.fulfill', $order))->assertSessionHasNoErrors()->assertRedirect();
    }

    protected function handOverHttp(SalesOrder $order, string $quantity, ?string $operation = null): TestResponse
    {
        if (! isset($this->carrier)) {
            $this->carrier = new OrganizationContact;
            $this->carrier->forceFill(['organization_id' => $this->org->id, 'full_name' => 'Transport Fictif', 'company_name' => 'Transport Fictif',
                'contact_type' => OrganizationContact::TYPE_TRANSPORT, 'active' => true])->save();
        }

        return $this->web()->post(route('sales.orders.fulfillments.hand-to-carrier', $order), [
            'carrier_contact_id' => $this->carrier->id, 'handed_at' => '2026-11-30 10:00:00',
            'items' => [$order->lines()->first()->id => $quantity], 'client_operation_id' => $operation ?? (string) Str::uuid(),
        ]);
    }

    protected function ship(SalesOrder $order, string $quantity): int
    {
        $this->handOverHttp($order, $quantity)->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('fulfillments')->where('sales_order_id', $order->id)->latest('created_at')->orderByDesc('id')->value('id');
    }

    protected function deliverHttp(SalesOrder $order, mixed $fulfillmentId): TestResponse
    {
        return $this->web()->post(route('sales.orders.fulfillments.delivered', [$order, $fulfillmentId]), ['delivered_at' => '2026-11-30 11:00:00']);
    }

    /** `$quantity` units effectively delivered: 10 = direct handover, less = carrier shipment confirmed delivered. */
    protected function deliverUnits(SalesOrder $order, int $quantity): void
    {
        if ($quantity === 0) {
            return;
        }
        if ($quantity === 10) {
            $this->fulfillAll($order);

            return;
        }
        $before = DB::table('fulfillments')->where('sales_order_id', $order->id)->pluck('id');
        $this->handOverHttp($order, (string) $quantity)->assertSessionHasNoErrors();
        $id = DB::table('fulfillments')->where('sales_order_id', $order->id)->whereNotIn('id', $before)->value('id');
        $this->deliverHttp($order, $id)->assertSessionHasNoErrors();
    }

    protected function draftHttp(SalesOrder $order, array $payload = []): TestResponse
    {
        return $this->web()->post(route('sales.orders.invoices.store', $order), $payload);
    }

    protected function draft(SalesOrder $order): Invoice
    {
        $this->draftHttp($order)->assertSessionHasNoErrors()->assertRedirect();

        return Invoice::query()->where('sales_order_id', $order->id)->latest('id')->firstOrFail();
    }

    protected function issueHttp(Invoice $invoice): TestResponse
    {
        return $this->web()->post(route('invoices.issue', $invoice));
    }

    protected function issue(Invoice $invoice): Invoice
    {
        $this->issueHttp($invoice)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('issued', $invoice->fresh()->status->value);

        return $invoice->fresh();
    }

    /** The refusal is the payment rule, and it writes nothing: no number, payment, movement, audit entry or status change. */
    protected function assertIssuanceRefused(Invoice $invoice): void
    {
        $order = $invoice->salesOrder->fresh();
        $before = $this->snapshot($order);
        $writes = $this->writeFootprint();

        $this->issueHttp($invoice)->assertSessionHasErrors('invoice');

        $fresh = $invoice->fresh();
        // A replacement draft already carries its family's number; the refusal must not change it.
        $this->assertSame(['draft', $invoice->invoice_number, null], [$fresh->status->value, $fresh->invoice_number, $fresh->issued_at]);
        $this->assertSame($writes, $this->writeFootprint());
        $this->assertSame($before, $this->snapshot($order->fresh()));
    }

    /** @return array<string, mixed> every counter a refused request must leave untouched */
    protected function writeFootprint(): array
    {
        return [
            'invoice_sequences' => DB::table('invoice_sequences')->orderBy('year')->pluck('next_number', 'year')->all(),
            'numbered_families' => DB::table('invoice_families')->whereNotNull('canonical_invoice_number')->count(),
            'issued' => DB::table('invoices')->where('status', 'issued')->count(),
            'invoices' => DB::table('invoices')->count(),
            'payments' => DB::table('payments')->count(),
            'allocations' => DB::table('payment_allocations')->count(),
            'refunds' => DB::table('payment_refunds')->count(),
            'movements' => DB::table('inventory_movements')->count(),
            'reservations' => DB::table('inventory_reservations')->count(),
            'fulfillments' => DB::table('fulfillments')->count(),
            'delivery_notes' => DB::table('delivery_notes')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ];
    }

    /* ------------------------------------------------------------------ reconciliation */

    /** @return array<string, mixed>|null */
    protected function registerRow(SalesOrder $order, string $period = 'all'): ?array
    {
        [$filters, $errors] = UnbilledOrderFilters::fromInput(FinancePeriod::fromMonth('2026-11'), null, ['u_category' => 'all'] + ($period === 'all' ? ['u_period' => 'all'] : []));
        $this->assertSame([], $errors);

        return app(FinanceUnbilledOrderRegister::class)->selection($this->org->fresh(), $filters)['rows']->firstWhere('order_number', $order->order_number);
    }

    /** Posted receipts minus posted refunds of one financial account. */
    protected function accountNet(FinancialAccount $account): string
    {
        $in = (string) DB::table('payments')->where('financial_account_id', $account->id)->where('status', 'posted')->sum('amount');
        $out = (string) DB::table('payment_refunds')->where('financial_account_id', $account->id)->where('status', 'posted')->sum('amount');

        return Decimal::subtract($this->money($in), $this->money($out));
    }

    protected function money(mixed $value): string
    {
        return bcadd(is_float($value) ? number_format($value, 4, '.', '') : (string) ($value ?? '0'), '0', 4);
    }

    /** @return array<string, mixed> one customer must hold only this order for the customer-level figures to be the order's */
    protected function snapshot(SalesOrder $order): array
    {
        $order = $order->fresh(['lines', 'customer']);
        $position = app(CustomerFinancialPositionService::class)->forCustomers($this->org->fresh(), [$order->customer_id], $this->owner)[$order->customer_id];
        $paid = app(SalesOrderPaymentCalculator::class)->summary($order);
        $balance = $this->balance($this->org, $this->warehouse, $this->variant);
        $row = $this->registerRow($order);

        return [
            'ht' => $this->money($order->subtotal_excl_tax), 'vat' => $this->money($order->tax_total), 'ttc' => $this->money($order->total_incl_tax),
            'cost' => $this->money($order->lines->sum('cost_total_snapshot')), 'margin' => $this->money($order->lines->sum('margin_amount_snapshot')),
            'collected' => $this->money($paid['collected']), 'refunded' => $this->money($paid['refunded']), 'remaining' => $this->money($paid['remaining']),
            'cash' => $this->accountNet($this->cash), 'bank' => $this->accountNet($this->bank),
            'net_sales' => $this->money($position['net_sales']), 'net_collected' => $this->money($position['net_collected']),
            'net_invoiced' => $this->money($position['net_invoiced']), 'receivable' => $this->money($position['receivable']),
            'unbilled' => $this->money($position['unbilled']), 'to_collect' => $this->money($position['total_to_collect']),
            'refund_due' => $this->money($position['refund_obligation']), 'advances' => $this->money($position['advances_available']),
            'pending_instruments' => $this->money($position['pending_instruments']),
            'issued_invoices' => Invoice::query()->where('sales_order_id', $order->id)->where('status', 'issued')->count(),
            'on_hand' => $this->money($balance->on_hand), 'reserved' => $this->money($balance->reserved),
            'consumed' => $this->money(InventoryReservation::query()->where('status', InventoryReservationStatus::Consumed->value)->sum('quantity')),
            'consumption_movements' => InventoryMovement::query()->where('movement_type', InventoryMovementType::ReservationConsumed->value)->count(),
            'register' => $row['category'] ?? 'absent',
        ];
    }

    /**
     * The standard 10-unit sale after `$paid` cash, `$shipped` units out of stock and optionally an issued invoice.
     *
     * @param  int  $delivered  units whose delivery to the customer is confirmed (defaults to every shipped unit)
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function expected(string $paid = '0', int $shipped = 0, bool $issued = false, ?int $delivered = null, array $overrides = []): array
    {
        $paid = $this->money($paid);
        $due = bcsub('12000', $paid, 4);
        $delivered ??= $shipped;
        $zero = '0.0000';
        $register = match (true) {
            $issued => 'absent',
            bccomp($due, '0', 4) > 0 => 'to_collect',
            $delivered < 10 => 'to_finalize',
            default => 'finalized',
        };

        return array_replace([
            'ht' => '10000.0000', 'vat' => '2000.0000', 'ttc' => '12000.0000', 'cost' => '6000.0000', 'margin' => '4000.0000',
            'collected' => $paid, 'refunded' => $zero, 'remaining' => $due, 'cash' => $paid, 'bank' => $zero,
            'net_sales' => '12000.0000', 'net_collected' => $paid,
            'net_invoiced' => $issued ? '12000.0000' : $zero, 'receivable' => $issued ? $due : $zero, 'unbilled' => $issued ? $zero : $due,
            'to_collect' => $due, 'refund_due' => $zero, 'advances' => $zero, 'pending_instruments' => $zero,
            'issued_invoices' => $issued ? 1 : 0,
            'on_hand' => $this->money(self::OPENING_STOCK - $shipped), 'reserved' => $this->money(10 - $shipped),
            'consumed' => $this->money($shipped), 'consumption_movements' => $shipped > 0 ? 1 : 0,
            'register' => $register,
        ], $overrides);
    }

    /** @param  list<string>  $permissions */
    protected function member(array $permissions, ?Store $store = null): User
    {
        $store ??= $this->store;
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions, 'active', 'R'.Str::random(5));
        $this->addStoreMember($store, $user);
        $this->activate($user, $this->org, $store);

        return $user;
    }
}
