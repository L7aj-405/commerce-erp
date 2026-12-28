<?php

namespace Tests\Feature\Procurement;

use App\Actions\Inventory\PrepareTransferRequestAction;
use App\Actions\Inventory\ReceiveTransferRequestAction;
use App\Actions\Inventory\ShipTransferRequestAction;
use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\ClosePurchaseOrderLineRemainderAction;
use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\ReceiveProcurementAction;
use App\Actions\Sales\CancelSalesOrderAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Enums\SalesOrderSource;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\TransferRequest;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\SalesTestCase;

/**
 * PUR-02 T14 / RT-37: the canonical lock order (master roadmap §2.2), asserted deterministically by recording every
 * `FOR UPDATE` / share-lock statement. Only the FIRST lock of each table is compared (re-locking a held row is free).
 * MySQL only: SQLite drops lock clauses. Real parallel sessions are covered by tests/Concurrency/*.
 *
 * Deliberately not ranked (known, reported deviations or tables outside levels 1-10): the finance documents and
 * payments SO cancellation locks in its preflight, other invoices' lines read FOR SHARE at invoice approval (after the
 * supplier), and number sequences.
 */
class LockOrderPur02Test extends SalesTestCase
{
    /** Table => level of master roadmap §2.2. */
    private const LEVELS = [
        'sales_orders' => 1,
        'sales_order_lines' => 2,
        'sales_order_procurements' => 3,
        'purchase_orders' => 4,
        'purchase_order_lines' => 5,
        'supplier_invoices' => 7,
        'suppliers' => 8,
        'inventory_balances' => 9,
        'inventory_reservations' => 10,
        'sales_order_inventory_allocations' => 10,
    ];

    /** @var list<array{table: string, sql: string, bindings: list<mixed>}> */
    private array $locks = [];

    private bool $recording = false;

    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $showroom;

    private Warehouse $depot;

    private ProductVariant $xlr;

    private ProductVariant $mic;

    private Supplier $supplier;

    private TaxRate $tva;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row-lock clauses exist only on MySQL.');
        }
        config(['supplier_invoices.enabled' => true]);
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        // The showroom is created first: its id is lower than the depot's.
        $this->showroom = $this->createWarehouse($this->org, 'Showroom', 'SHW');
        $this->depot = $this->createWarehouse($this->org, 'Depot', 'DEP');
        $this->tva = $this->createTaxRate($this->org, 'TVA 20', '20.0000');
        $product = fn (string $name, string $sku) => $this->createProduct($this->org, $name, $sku, ['default_sale_price' => '100.0000', 'tax_rate_id' => $this->tva->id])->variants->firstOrFail();
        $this->xlr = $product('Cordial XLR', 'COR-XLR');
        $this->mic = $product('Mic', 'MIC-1');
        $this->activate($this->owner, $this->org, $this->store);
        $this->supplier = new Supplier;
        $this->supplier->organization_id = $this->org->id;
        $this->supplier->name = 'MIFA';
        $this->supplier->active = true;
        $this->supplier->save();

        DB::listen(function (QueryExecuted $query): void {
            if ($this->recording && preg_match('/(for update|for share|lock in share mode)/i', $query->sql)
                && preg_match('/\bfrom `(\w+)`/i', $query->sql, $match)) {
                $this->locks[] = ['table' => $match[1], 'sql' => $query->sql, 'bindings' => array_values($query->bindings)];
            }
        });
    }

    public function test_purchase_order_receipt_locks_in_canonical_order(): void
    {
        [, $requirement, $po] = $this->purchase('2');

        $this->record(fn () => $this->receive($requirement, $po, '2'));

        $this->assertCanonical(['sales_orders', 'sales_order_lines', 'sales_order_procurements', 'purchase_orders', 'purchase_order_lines', 'inventory_balances']);
    }

    public function test_purchase_order_cancellation_locks_in_canonical_order(): void
    {
        [, , $po] = $this->purchase('2');

        $this->record(fn () => app(CancelPurchaseOrderAction::class)->execute($this->owner, $po->fresh(), 'Erreur'));

        $this->assertCanonical(['sales_orders', 'sales_order_procurements', 'purchase_orders', 'purchase_order_lines']);
    }

    public function test_sales_order_cancellation_with_an_open_purchase_order_locks_in_canonical_order(): void
    {
        [$order] = $this->purchase('2');

        $this->record(function () use ($order): void {
            try {
                app(CancelSalesOrderAction::class)->execute($this->owner, $order->fresh(), 'Client');
                $this->fail('An order with goods awaited on an active purchase order cannot be cancelled.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('order', $exception->errors());
            }
        });

        $this->assertCanonical(['sales_orders', 'sales_order_procurements', 'purchase_order_lines']);
    }

    public function test_sales_order_cancellation_releasing_received_goods_locks_in_canonical_order(): void
    {
        [$order, $requirement, $po] = $this->purchase('4');
        $this->receive($requirement, $po, '1');
        app(ClosePurchaseOrderLineRemainderAction::class)->execute($this->owner, $po->fresh(), $po->lines->sole()->id, 'Reliquat');

        $this->record(fn () => app(CancelSalesOrderAction::class)->execute($this->owner, $order->fresh(), 'Client'));

        $this->assertCanonical(['sales_orders', 'sales_order_procurements', 'purchase_order_lines', 'inventory_balances', 'inventory_reservations']);
    }

    public function test_supplier_invoice_approval_locks_in_canonical_order(): void
    {
        [, , $po] = $this->purchase('2');
        $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->org, [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id,
            'invoice_number' => 'LOCK-1', 'invoice_date' => now()->toDateString(), 'currency_code' => $po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'product_variant_id' => $this->xlr->id, 'purchase_order_line_id' => $po->lines->sole()->id,
                'description' => 'XLR', 'quantity' => '2', 'unit_price_ht' => '10.00', 'tax_rate_id' => $this->tva->id]],
            'installments' => [['due_date' => now()->addDays(30)->toDateString(), 'amount' => '24.00']],
        ])['invoice'];
        $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));

        $this->record(fn () => app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => '24.00', 'acknowledge_unmatched' => true, 'match_note' => 'Non reçue', 'acknowledged_warnings' => $codes,
        ]));

        $this->assertCanonical(['purchase_orders', 'purchase_order_lines', 'supplier_invoices', 'suppliers']);
    }

    /**
     * CONCURRENCY-FIX-01: order → balances → transfer request. The receipt used to lock the request before the
     * balances, while a confirmation or direct transfer holding those balances read the request FOR SHARE
     * (ShowroomReplenishmentPlanner::committedOutgoing): the deadlock of inventory_transfer_vs_confirm_race.php.
     */
    public function test_transfer_receipt_locks_order_then_balances_then_request_in_canonical_order(): void
    {
        $request = $this->confirmedOrderTransfer();
        app(PrepareTransferRequestAction::class)->execute($this->owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($this->owner, $request->fresh());

        $this->record(fn () => app(ReceiveTransferRequestAction::class)->execute($this->owner, $request->fresh()));

        $first = $this->firstPositions();
        $this->assertArrayHasKey('sales_orders', $first);
        $this->assertArrayHasKey('transfer_requests', $first);
        $this->assertArrayHasKey('inventory_balances', $first);
        $this->assertLessThan($first['inventory_balances'], $first['sales_orders']);
        $this->assertLessThan($first['transfer_requests'], $first['inventory_balances']);

        $pairs = [];
        foreach ($this->locks as $lock) {
            if ($lock['table'] !== 'inventory_balances') {
                continue;
            }
            preg_match_all('/`(\w+)` = \?/', $lock['sql'], $columns);
            $values = [];
            foreach ($columns[1] as $position => $column) {
                $values[$column] = (int) $lock['bindings'][$position];
            }
            $pairs[$values['warehouse_id'].':'.$values['product_variant_id']] ??= [$values['warehouse_id'], $values['product_variant_id']];
        }
        $expected = [];
        foreach ([$this->showroom, $this->depot] as $warehouse) {
            foreach ([$this->xlr, $this->mic] as $variant) {
                $expected[] = [$warehouse->id, $variant->id];
            }
        }
        sort($expected);
        $this->assertSame($expected, array_values($pairs), 'balances are first locked in ascending (warehouse, variant) order');
    }

    /**
     * CONCURRENCY-FIX-01: an invoice draft locks its purchase order and lines (FOR SHARE) before the invoice, on creation
     * and on update. The line insert's implicit foreign-key share lock on purchase_order_lines then finds a row it
     * already holds, instead of waiting on a cancellation that holds the lines (supplier_invoice_po_line_approval_race).
     */
    public function test_supplier_invoice_draft_locks_the_purchase_order_lines_before_the_invoice(): void
    {
        [, , $po] = $this->purchase('2');
        $data = [
            'store_id' => $this->store->id, 'supplier_id' => $this->supplier->id, 'purchase_order_id' => $po->id,
            'invoice_number' => 'LOCK-2', 'invoice_date' => now()->toDateString(), 'currency_code' => $po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'product_variant_id' => $this->xlr->id, 'purchase_order_line_id' => $po->lines->sole()->id,
                'description' => 'XLR', 'quantity' => '2', 'unit_price_ht' => '10.00', 'tax_rate_id' => $this->tva->id]],
            'installments' => [['due_date' => now()->addDays(30)->toDateString(), 'amount' => '24.00']],
        ];

        $this->record(function () use ($data, &$invoice): void {
            $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->org, $data)['invoice'];
        });
        $this->assertCanonical(['purchase_orders', 'purchase_order_lines']);

        $this->record(fn () => app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->org,
            ['row_version' => $invoice->fresh()->row_version] + $data, $invoice->fresh()));
        $this->assertCanonical(['purchase_orders', 'purchase_order_lines', 'supplier_invoices']);
    }

    /**
     * CONCURRENCY-FIX-01: posting a goods receipt never looks its operation id (nor its lines' ones) up with a locking
     * read. A missing key read FOR UPDATE locks the unique index gap; two first submits then blocked each other's insert
     * (inventory_cost_state_concurrent_receipts_race.php). The unique indexes are the guard.
     */
    public function test_goods_receipt_posting_takes_no_gap_lock_on_operation_ids(): void
    {
        [, , $po] = $this->purchase('2');

        $this->record(fn () => app(PostGoodsReceiptAction::class)->execute($this->owner, $po->fresh(), $this->showroom, [
            'client_operation_id' => '5f0c9a1b-2d3e-4f50-8a6b-7c8d9e0f1a2b',
            'lines' => [['purchase_order_line_id' => $po->lines->sole()->id, 'accepted_quantity' => '2']],
        ]));

        $first = $this->firstPositions();
        $this->assertArrayHasKey('purchase_orders', $first, implode(' > ', array_keys($first)));
        $this->assertArrayNotHasKey('goods_receipts', $first);
        $this->assertArrayNotHasKey('procurement_receipts', $first);
        $this->assertDatabaseCount('goods_receipts', 1);
    }

    /** CONCURRENCY-FIX-01: shipping with reviewed lines takes source balances, then the planning lock, then the request. */
    public function test_transfer_shipping_locks_balances_then_planning_then_request(): void
    {
        $request = $this->confirmedOrderTransfer();
        app(PrepareTransferRequestAction::class)->execute($this->owner, $request->fresh());
        $request = $request->fresh(['lines']);
        $confirmed = $request->lines->mapWithKeys(fn ($line) => [$line->id => (string) $line->quantity])->all();

        $this->record(fn () => app(ShipTransferRequestAction::class)->execute($this->owner, $request, [], $confirmed, (int) $request->lock_version));

        $first = $this->firstPositions();
        foreach (['inventory_balances', 'transfer_request_sequences', 'transfer_requests'] as $table) {
            $this->assertArrayHasKey($table, $first, implode(' > ', array_keys($first)));
        }
        $this->assertLessThan($first['transfer_request_sequences'], $first['inventory_balances']);
        $this->assertLessThan($first['transfer_requests'], $first['transfer_request_sequences']);
    }

    /** CONCURRENCY-FIX-01: cancelling an order with a pending transfer locks that request only after the balances. */
    public function test_sales_order_cancellation_with_a_pending_transfer_locks_balances_before_the_request(): void
    {
        $request = $this->confirmedOrderTransfer();

        $this->record(fn () => app(CancelSalesOrderAction::class)->execute($this->owner, SalesOrder::query()->findOrFail($request->sales_order_id), 'Client'));

        $first = $this->firstPositions();
        $this->assertArrayHasKey('inventory_balances', $first, implode(' > ', array_keys($first)));
        $this->assertArrayHasKey('transfer_requests', $first, implode(' > ', array_keys($first)));
        $this->assertLessThan($first['transfer_requests'], $first['inventory_balances']);
        $this->assertSame('cancelled', $request->fresh()->status->value);
    }

    /** A confirmed POS order short at the showroom: its depot → showroom request, lines in descending variant order. */
    private function confirmedOrderTransfer(): TransferRequest
    {
        foreach ([$this->xlr, $this->mic] as $variant) {
            $this->openStock($this->owner, $this->org, $this->showroom, $variant, '2.0000');
            $this->openStock($this->owner, $this->org, $this->depot, $variant, '28.0000');
        }
        $draft = app(CreateSalesOrderAction::class)->execute($this->owner, $this->org, $this->store,
            ['customer_id' => null, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null], SalesOrderSource::Pos);
        $draft->pos_warehouse_id = $this->showroom->id;
        $draft->pos_fulfillment_mode = 'pickup';
        $draft->save();
        // Higher variant first: the lock order must not follow the order lines.
        $this->addCatalogLine($this->owner, $draft->fresh(), $this->mic, $this->showroom, ['quantity' => '3.0000']);
        $this->addCatalogLine($this->owner, $draft->fresh(), $this->xlr, $this->showroom, ['quantity' => '3.0000']);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh());

        return TransferRequest::query()->where('sales_order_id', $order->id)->sole();
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function record(callable $callback): void
    {
        $this->locks = [];
        $this->recording = true;
        try {
            $callback();
        } finally {
            $this->recording = false;
        }
    }

    /** @return array<string, int> table => position of its first lock */
    private function firstPositions(): array
    {
        $first = [];
        foreach ($this->locks as $position => $lock) {
            $first[$lock['table']] ??= $position;
        }

        return $first;
    }

    /** @param list<string> $required tables that must have been locked, so the order assertion cannot pass vacuously */
    private function assertCanonical(array $required): void
    {
        $order = array_keys($this->firstPositions());
        foreach ($required as $table) {
            $this->assertContains($table, $order, "{$table} was never locked: ".implode(' > ', $order));
        }
        $levels = array_values(array_filter(array_map(fn (string $table) => self::LEVELS[$table] ?? null, $order)));
        $sorted = $levels;
        sort($sorted);
        $this->assertSame($sorted, $levels, 'lock order violated: '.implode(' > ', $order));
    }

    /** A draft order line with no stock, its requirement and purchase order. @return array{SalesOrder, SalesOrderProcurement, PurchaseOrder} */
    private function purchase(string $quantity): array
    {
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store);
        $line = $this->addCatalogLine($this->owner, $order, $this->xlr, $this->showroom, ['quantity' => $quantity]);
        $requirement = app(CreateProcurementAction::class)->execute($this->owner, $order->fresh(), $line->fresh(), $this->supplier, ['quantity' => $quantity]);
        $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->execute($this->owner, $this->org, $this->supplier, [$requirement->id]);

        return [$order->fresh(), $requirement->fresh(), $po->load('lines')];
    }

    private function receive(SalesOrderProcurement $requirement, PurchaseOrder $po, string $quantity): void
    {
        app(ReceiveProcurementAction::class)->execute($this->owner, $requirement->fresh(), $this->showroom, [
            'quantity' => $quantity, 'purchase_order_line_id' => $po->lines->sole()->id,
        ]);
    }
}
