<?php

namespace Tests\Feature\Pos;

use App\Actions\Finance\Customers\SaveCustomerFinancialTermsAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Pos\CreatePosSaleAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Enums\InventoryCountMode;
use App\Exceptions\Pos\PosStockConflictException;
use App\Http\Controllers\PosController;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryBalanceLocker;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

/**
 * ARCH-FIX-01: POS checkout locks in the canonical order (sales order, customer credit row, lines, balances) and takes its
 * balance locks through InventoryBalanceLocker. Availability, conflict reporting and replanning are unchanged. Real lock
 * contention is covered by tests/Concurrency/pos_checkout_vs_order_confirmation_race.php (SQLite has no row locks).
 */
class PosCheckoutLockOrderArchFix01Test extends PosTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $showroom;

    private Warehouse $depot;

    private ProductVariant $variant;

    private FinancialAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.currency_code' => 'MAD']);
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->showroom = $this->createWarehouse($this->organization, 'Showroom', 'SHW');
        $this->depot = $this->createWarehouse($this->organization, 'Dépôt', 'DEP');
        $this->variant = $this->product('Fauteuil Oslo', 'OSLO');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->cash = $this->createPosAccount($this->organization, 'cash', 'POS-CASH');
    }

    public function test_a_single_warehouse_checkout_reserves_and_consumes_as_before(): void
    {
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '5.0000');
        $cart = $this->cart([[$this->variant, '2.0000']]);
        $movements = DB::table('inventory_movements')->count();

        $completed = $this->checkout($cart, [$this->posPayment($this->cash, '200.0000')]);

        $this->assertSame('confirmed', $completed->status->value);
        $this->assertSame('fulfilled', $completed->fresh()->fulfillment_status->value);
        $balance = $this->balance($this->organization, $this->showroom, $this->variant);
        $this->assertSame(['3.0000', '0.0000'], [$balance->on_hand, $balance->reserved]);
        $this->assertDatabaseHas('inventory_reservations', ['warehouse_id' => $this->showroom->id, 'quantity' => 2, 'status' => 'consumed']);
        $this->assertDatabaseCount('inventory_reservations', 1);
        $this->assertSame($movements + 1, DB::table('inventory_movements')->count());
        $this->assertSame('3.0000', Decimal::normalize((string) DB::table('inventory_movements')->sum('quantity')));
        $this->assertSame(1, DB::table('inventory_balances')->count(), 'No empty balance row is created for the unused warehouse.');
    }

    public function test_a_two_warehouse_checkout_replans_a_stale_allocation_and_reserves_without_moving_stock(): void
    {
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '2.0000');
        $this->openStock($this->owner, $this->organization, $this->depot, $this->variant, '3.0000');
        $cart = $this->cart([[$this->variant, '3.0000']], mode: 'delivery'); // showroom 2 + depot 1 at entry
        $this->sellElsewhere($this->variant, '2.0000');
        $movements = DB::table('inventory_movements')->count();

        $completed = $this->checkout($cart, []);

        $this->assertSame('confirmed', $completed->status->value);
        $this->assertSame(
            [[$this->depot->id, '3.0000']],
            $completed->lines()->sole()->allocations()->get()->map(fn ($a) => [(int) $a->warehouse_id, $a->quantity])->all(),
        );
        $this->assertSame(['2.0000', '2.0000'], $this->stock($this->showroom, $this->variant));
        $this->assertSame(['3.0000', '3.0000'], $this->stock($this->depot, $this->variant));
        $this->assertSame($movements, DB::table('inventory_movements')->count());
        $this->assertSame(2, DB::table('inventory_reservations')->where('status', 'active')->count());
    }

    public function test_short_stock_lists_every_short_line_and_writes_nothing(): void
    {
        $short = $this->product('Table Nara', 'NARA');
        $covered = $this->product('Lampe Iki', 'IKI');
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '2.0000');
        $this->openStock($this->owner, $this->organization, $this->showroom, $short, '1.0000');
        $this->openStock($this->owner, $this->organization, $this->depot, $covered, '5.0000');
        $cart = $this->cart([[$this->variant, '2.0000'], [$short, '1.0000'], [$covered, '1.0000']]);
        $this->sellElsewhere($this->variant, '2.0000');
        $this->sellElsewhere($short, '1.0000');
        $before = $this->ledger();

        try {
            $this->checkout($cart, []);
            $this->fail('The stock conflict must reject the checkout.');
        } catch (PosStockConflictException $conflict) {
            $this->assertSame(
                [[(int) $this->variant->id, '2.0000'], [(int) $short->id, '1.0000']],
                array_map(fn (array $line) => [$line['product_variant_id'], $line['missing']], $conflict->lines),
            );
        }

        $this->assertEquals($before, $this->ledger());
        $this->assertSame('draft', $cart->fresh()->status->value);
    }

    public function test_the_customer_credit_row_is_read_before_any_balance(): void
    {
        $customer = $this->createCustomer($this->organization, 'Client Atlas');
        app(SaveCustomerFinancialTermsAction::class)->execute($this->owner, $customer, ['credit_enabled' => true, 'credit_limit' => '100000.0000', 'policy' => 'block', 'financial_status' => 'normal']);
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '5.0000');
        $cart = $this->cart([[$this->variant, '1.0000']], $customer);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $completed = $this->checkout($cart, [$this->posPayment($this->cash, '100.0000')]);

        $this->assertSame('confirmed', $completed->status->value);
        // The active grammar quotes the table as the driver does ("t" on SQLite, `t` on MySQL).
        $grammar = DB::connection()->getQueryGrammar();
        $first = fn (string $table) => collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from '.$grammar->wrapTable($table)));
        $this->assertNotFalse($first('customer_financial_terms'));
        $this->assertNotFalse($first('inventory_balances'));
        $this->assertLessThan($first('inventory_balances'), $first('customer_financial_terms'));
        if (DB::connection()->getDriverName() === 'mysql') {
            // Row locks exist on MySQL only: both reads must be locking reads, the credit row first.
            $this->assertStringEndsWith('for update', $queries[$first('customer_financial_terms')]);
            $this->assertStringEndsWith('for update', $queries[$first('inventory_balances')]);
        }
    }

    /**
     * CONCURRENCY-FIX-01: the legacy checkout (lines in the request, no saved cart) reads the customer's credit row
     * before it creates the order, so its credit check never works from a snapshot older than that lock.
     */
    public function test_the_legacy_checkout_reads_the_customer_credit_row_before_creating_the_order(): void
    {
        $customer = $this->createCustomer($this->organization, 'Client Legacy');
        app(SaveCustomerFinancialTermsAction::class)->execute($this->owner, $customer, ['credit_enabled' => true, 'credit_limit' => '100000.0000', 'policy' => 'block', 'financial_status' => 'normal']);
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '5.0000');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $completed = app(CreatePosSaleAction::class)->execute($this->owner, $this->organization, $this->store, [
            'client_operation_id' => (string) Str::uuid(), 'customer_id' => $customer->id, 'warehouse_id' => $this->showroom->id,
            'fulfillment_mode' => 'pickup', 'payments' => [$this->posPayment($this->cash, '100.0000')],
            'lines' => [['line_type' => 'catalog', 'product_variant_id' => $this->variant->id, 'quantity' => '1.0000', 'discount_type' => 'none', 'discount_value' => '0']],
        ]);

        $this->assertSame('confirmed', $completed->status->value);
        $grammar = DB::connection()->getQueryGrammar();
        $credit = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from '.$grammar->wrapTable('customer_financial_terms')));
        $orderInsert = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'insert into '.$grammar->wrapTable('sales_orders')));
        $this->assertNotFalse($credit);
        $this->assertNotFalse($orderInsert);
        $this->assertLessThan($orderInsert, $credit);
    }

    public function test_a_cart_without_a_customer_checks_out_without_touching_credit_terms(): void
    {
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '1.0000');
        $cart = $this->cart([[$this->variant, '1.0000']]);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertSame('confirmed', $this->checkout($cart, [])->status->value);
        $this->assertFalse(collect($queries)->contains(fn (string $sql) => str_contains($sql, 'customer_financial_terms')));
    }

    public function test_a_test_mode_cart_checks_out_on_the_test_ledger_only(): void
    {
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '5.0000');
        $this->actingAs($this->owner)->withCredentials()->withCookie(PosController::TERMINAL_COOKIE, (string) Str::uuid());
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $this->get('/test-mode')->assertOk();

        $cart = $this->postJson('/pos/drafts', ['warehouse_id' => $this->showroom->id])->assertOk()->json('active_sale.id');
        $this->postJson("/pos/drafts/{$cart}/lines", [
            'line_type' => 'catalog', 'product_variant_id' => $this->variant->id, 'warehouse_id' => $this->showroom->id,
            'quantity' => '2', 'discount_type' => 'none', 'discount_value' => '0',
        ])->assertOk();
        $this->post('/pos/sales', ['client_operation_id' => (string) Str::uuid(), 'order_id' => $cart, 'payments' => []])
            ->assertRedirect(route('pos.index'))->assertSessionHasNoErrors();

        $this->assertSame('confirmed', DB::table('sales_orders')->where('id', $cart)->value('status'));
        $this->assertSame('3.0000', Decimal::normalize((string) DB::table('sandbox_inventory_balances')->value('on_hand')));
        $this->post('/test-mode/leave')->assertRedirect();
        $this->get('/test-mode')->assertOk();
        $this->assertSame(['5.0000', '0.0000'], $this->stock($this->showroom, $this->variant));
    }

    public function test_lock_existing_returns_only_existing_rows_in_warehouse_then_variant_order(): void
    {
        $second = $this->product('Table Nara', 'NARA');
        $this->openStock($this->owner, $this->organization, $this->depot, $second, '1.0000');
        $this->openStock($this->owner, $this->organization, $this->showroom, $second, '1.0000');
        $this->openStock($this->owner, $this->organization, $this->depot, $this->variant, '1.0000');
        $rows = DB::table('inventory_balances')->count();

        $locked = DB::transaction(fn () => app(InventoryBalanceLocker::class)->lockExisting(
            $this->organization, [(int) $second->id, (int) $this->variant->id], [$this->depot->id, $this->showroom->id, $this->depot->id],
        ));

        $this->assertSame([
            [(int) $this->showroom->id, (int) $second->id],
            [(int) $this->depot->id, (int) $this->variant->id],
            [(int) $this->depot->id, (int) $second->id],
        ], $locked->map(fn (InventoryBalance $b) => [(int) $b->warehouse_id, (int) $b->product_variant_id])->all());
        $this->assertSame($rows, DB::table('inventory_balances')->count(), 'No row is created for (showroom, first variant).');
    }

    public function test_lock_existing_ignores_other_organizations_and_empty_inputs(): void
    {
        $stranger = User::factory()->create();
        $foreign = $this->createOrganization($stranger, 'Foreign');
        $foreignWarehouse = $this->createWarehouse($foreign, 'Foreign Warehouse');
        $foreignVariant = $this->createProduct($foreign, 'Foreign product', 'FOREIGN')->variants->first();
        $this->activate($stranger, $foreign);
        $this->openStock($stranger, $foreign, $foreignWarehouse, $foreignVariant, '9.0000');
        $this->activate($this->owner, $this->organization, $this->store);
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '1.0000');
        $locker = app(InventoryBalanceLocker::class);
        $rows = DB::table('inventory_balances')->count();

        DB::transaction(function () use ($locker, $foreignWarehouse, $foreignVariant): void {
            $locked = $locker->lockExisting($this->organization, [(int) $foreignVariant->id, (int) $this->variant->id], [$foreignWarehouse->id, $this->showroom->id]);
            $this->assertSame([(int) $this->organization->id], $locked->pluck('organization_id')->map(fn ($id) => (int) $id)->all());
            $this->assertCount(0, $locker->lockExisting($this->organization, [(int) $foreignVariant->id], [$foreignWarehouse->id]));
            $this->assertCount(0, $locker->lockExisting($this->organization, [], [$this->showroom->id]));
            $this->assertCount(0, $locker->lockExisting($this->organization, [(int) $this->variant->id], []));
        });

        $this->assertSame($rows, DB::table('inventory_balances')->count());
    }

    public function test_an_article_frozen_in_its_warehouse_is_refused_at_checkout_and_nothing_is_written(): void
    {
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '5.0000');
        $cart = $this->cart([[$this->variant, '1.0000']]);
        $number = $this->freeze($this->showroom, $this->variant);
        $before = $this->ledger();

        try {
            $this->checkout($cart, [$this->posPayment($this->cash, '100.0000')]);
            $this->fail('A frozen article cannot be sold from its frozen warehouse.');
        } catch (ValidationException $exception) {
            $messages = collect($exception->errors())->flatten()->implode(' ');
            $this->assertStringContainsString('Stock gelé', $messages);
            $this->assertStringContainsString($number, $messages);
        }

        $this->assertEquals($before, $this->ledger());
        $this->assertSame('draft', $cart->fresh()->status->value);
    }

    public function test_the_same_article_still_sells_from_a_warehouse_that_is_not_frozen(): void
    {
        $this->openStock($this->owner, $this->organization, $this->showroom, $this->variant, '5.0000');
        $this->openStock($this->owner, $this->organization, $this->depot, $this->variant, '5.0000');
        $cart = $this->cart([[$this->variant, '2.0000']], warehouse: $this->depot);
        $this->freeze($this->showroom, $this->variant);

        $completed = $this->checkout($cart, [$this->posPayment($this->cash, '200.0000')]);

        $this->assertSame('confirmed', $completed->status->value);
        $this->assertSame(['5.0000', '0.0000'], $this->stock($this->showroom, $this->variant));
        $this->assertSame(['3.0000', '0.0000'], $this->stock($this->depot, $this->variant));
    }

    private function product(string $name, string $sku): ProductVariant
    {
        return $this->createProduct($this->organization, $name, $sku, ['default_sale_price' => '100.0000'])->variants->first();
    }

    /** @param list<array{0: ProductVariant, 1: string}> $lines */
    private function cart(array $lines, ?Customer $customer = null, string $mode = 'pickup', ?Warehouse $warehouse = null): SalesOrder
    {
        $warehouse ??= $this->showroom;
        $cart = $this->createPosDraft($this->owner, $this->organization, $this->store, $warehouse, $customer?->id);
        $cart->pos_fulfillment_mode = $mode;
        $cart->save();
        foreach ($lines as [$variant, $quantity]) {
            $this->addCatalogLine($this->owner, $cart, $variant, $warehouse, ['quantity' => $quantity]);
        }

        return $cart->fresh(['lines']);
    }

    /** @param list<array<string, mixed>> $payments */
    private function checkout(SalesOrder $cart, array $payments): SalesOrder
    {
        return app(CreatePosSaleAction::class)->execute($this->owner, $this->organization, $this->store, $this->posDraftCheckoutPayload($cart->fresh(), $payments));
    }

    /** Another, already confirmed sale takes showroom stock. */
    private function sellElsewhere(ProductVariant $variant, string $quantity): void
    {
        $other = $this->createDraftOrder($this->owner, $this->organization, $this->store);
        app(SaveSalesOrderLineAction::class)->execute($this->owner, $other, [
            'line_type' => 'catalog', 'product_variant_id' => $variant->getKey(), 'warehouse_id' => $this->showroom->getKey(),
            'quantity' => $quantity, 'discount_type' => 'none', 'discount_value' => '0.0000',
        ]);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $other->fresh());
    }

    private function freeze(Warehouse $warehouse, ProductVariant $variant): string
    {
        $draft = app(SaveInventoryCountDraftAction::class)->execute($this->owner, $this->organization->fresh(), [
            'warehouse_id' => $warehouse->id,
            'mode' => InventoryCountMode::Frozen->value,
            'scope' => ['product_ids' => [$variant->product_id]],
        ]);

        return app(StartInventoryCountAction::class)->execute($this->owner, $draft->fresh())->fresh()->session_number;
    }

    /** @return array{0: string, 1: string} on hand, reserved */
    private function stock(Warehouse $warehouse, ProductVariant $variant): array
    {
        $balance = $this->balance($this->organization, $warehouse, $variant);

        return [$balance->on_hand, $balance->reserved];
    }

    /** @return array<string, mixed> everything a refused checkout must leave untouched */
    private function ledger(): array
    {
        $rows = fn (string $table, array $columns) => DB::table($table)->orderBy('id')->get($columns)->map(fn ($row) => (array) $row)->all();

        return [
            'balances' => $rows('inventory_balances', ['id', 'on_hand', 'reserved']),
            'reservations' => $rows('inventory_reservations', ['id', 'quantity', 'status']),
            'movements' => DB::table('inventory_movements')->count(),
            'allocations' => $rows('sales_order_inventory_allocations', ['id', 'warehouse_id', 'quantity', 'inventory_reservation_id']),
            'orders' => $rows('sales_orders', ['id', 'status', 'client_operation_id']),
            'payments' => DB::table('payments')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ];
    }
}
