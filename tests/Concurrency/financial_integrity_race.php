<?php

/**
 * MySQL concurrency regression for FC-03.3-R: financial mutations of ONE sales order from parallel sessions.
 *
 *   php tests/Concurrency/financial_integrity_race.php [--sessions=6] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round:
 *
 *   A. Return reception against invoice issuance: never an issued invoice over a received, uncredited return.
 *   B. Return reception against invoice draft creation: whatever draft survives bills the retained quantity only.
 *   F. Financial processing of one received return from parallel sessions: exactly one issued credit note.
 *   C. Direct hand-over against carrier hand-overs with distinct operation ids: stock leaves exactly once.
 *   D. Refunds of two returns with distinct operation ids: never more than what is owed back.
 *   E. POS complements against payments under a blocking credit limit: the limit holds, nothing is overpaid.
 *
 * Pass also requires that InnoDB's deadlock counter did not move and that every loser got a ValidationException.
 * Safety: local *_test / *_dev MySQL databases only; every scenario creates its own organization. Requires a migrated
 * database.
 */

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Fulfillment\HandFulfillmentToCarrierAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Payments\RecordPaymentAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ProcessCustomerReturnFinancialsAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Returns\RefundCustomerReturnAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Enums\SalesOrderSource;
use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\Finance\CustomerCreditGuard;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'user::', 'payload::', 'start::']);
$database = $options['database'] ?? 'commerce_erp_dev_test';

foreach ([
    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_DATABASE' => $database, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null',
    'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $_SERVER[$key] = $value;
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = DB::connection();
$host = (string) $connection->getConfig('host');
$actualDb = $connection->getDatabaseName();
if ($connection->getDriverName() !== 'mysql' || ! in_array($host, ['127.0.0.1', 'localhost'], true)
    || ! preg_match('/_(test|dev)$/', $actualDb)) {
    fwrite(STDERR, "Refusing to run against [{$connection->getDriverName()}://{$host}/{$actualDb}]: local *_test / *_dev MySQL databases only.\n");
    exit(2);
}

// ---------------------------------------------------------------- child
if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        // The POS completion policy reads the active tenant context, which a web request resolves in middleware.
        app(ActiveTenantContext::class)->resolve($user);
        $data = json_decode(base64_decode((string) $options['payload']), true);
        $kind = $options['child'];
        $order = isset($data['order']) ? SalesOrder::query()->withoutGlobalScopes()->findOrFail($data['order']) : null;
        $return = isset($data['return']) ? CustomerReturn::query()->withoutGlobalScopes()->findOrFail($data['return']) : null;
        $invoice = isset($data['invoice']) ? Invoice::query()->withoutGlobalScopes()->findOrFail($data['invoice']) : null;
        $payment = isset($data['payment']) ? Payment::query()->withoutGlobalScopes()->findOrFail($data['payment']) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($kind) {
            'receive' => app(ReceiveCustomerReturnAction::class)->execute($user, $return),
            'process' => app(ProcessCustomerReturnFinancialsAction::class)->execute($user, $return),
            'issue' => app(IssueInvoiceAction::class)->execute($user, $invoice),
            'draft' => app(CreateFullInvoiceFromSalesOrderAction::class)->execute($user, $order),
            'fulfill' => app(FulfillSalesOrderAction::class)->execute($user, $order),
            'carrier' => app(HandFulfillmentToCarrierAction::class)->execute($user, $order, ['carrier_contact_id' => $data['carrier'],
                'handed_at' => now()->toDateTimeString(), 'items' => [$data['line'] => $data['quantity']]], null, null, (string) Str::uuid()),
            'refund' => app(RefundCustomerReturnAction::class)->execute($user, $return, $payment, $data['amount'], 'race', (string) Str::uuid()),
            'complement' => app(AddItemsToCompletedPosOrderAction::class)->execute($user, $order, (string) Str::uuid(),
                [['product_variant_id' => $data['variant'], 'quantity' => '1']]),
            'pay' => app(RecordPaymentAction::class)->execute($user, $order, ['method' => 'cash', 'financial_account_id' => $data['account'],
                'amount' => $data['amount'], 'payment_date' => now()->toDateString(), 'reference' => null, 'external_reference' => null, 'notes' => null], (string) Str::uuid()),
        };
        echo json_encode(['ok' => true, 'kind' => $kind]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'kind' => $options['child'], 'class' => class_basename($e),
            'message' => Str::limit($e->getMessage().' '.json_encode(method_exists($e, 'errors') ? $e->errors() : ''), 300)]);
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$sessions = max(2, (int) ($options['sessions'] ?? 6));
$rounds = max(1, (int) ($options['rounds'] ?? 3));

/** One organization with a stocked article (price 100, 50 units), a cash account, a company customer and a carrier. */
$world = function (string $label): array {
    $owner = new User;
    $owner->name = "Financial race {$label}";
    $owner->email = 'fin-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, 'Financial race '.Str::random(6));
    $org->settings = array_replace($org->settings ?? [], ['return_policy' => [
        'enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true,
        'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock',
    ]]);
    $org->save();
    $store = app(StoreCreator::class)->create($owner, $org, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $org->id;
    $owner->active_store_id = $store->id;
    $owner->save();
    $warehouse = new Warehouse;
    $warehouse->forceFill(['organization_id' => $org->id, 'name' => 'Showroom', 'code' => 'MAIN', 'status' => 'active'])->save();
    $product = new Product;
    $product->forceFill(['organization_id' => $org->id, 'name' => 'Race article', 'status' => 'active'])->save();
    $variant = new ProductVariant;
    $variant->forceFill(['organization_id' => $org->id, 'product_id' => $product->id, 'sku' => 'FIN-RACE', 'default_sale_price' => '100.0000',
        'regular_sale_price' => '100.0000', 'unit_price_ht' => '100.0000', 'status' => 'active'])->save();
    // Products without a tax rate sell at 0 % only when the organization has no default: set an explicit 0 % rate.
    $taxRate = DB::table('tax_rates')->where('organization_id', $org->id)->where('rate', 0)->value('id')
        ?? DB::table('tax_rates')->insertGetId(['organization_id' => $org->id, 'name' => 'TVA 0 %', 'rate' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $variant->forceFill(['tax_rate_id' => $taxRate])->save();
    app(OpeningStockAction::class)->execute($owner, $org, $warehouse, $variant, '50.0000', 'race');
    $account = new FinancialAccount;
    $account->forceFill(['organization_id' => $org->id, 'name' => 'Cash', 'code' => 'CASH', 'type' => 'cash', 'status' => 'active',
        'currency_code' => 'MAD', 'accepted_methods' => ['cash']])->save();
    $customer = new Customer;
    $customer->forceFill(['organization_id' => $org->id, 'display_name' => 'Race company', 'company_name' => 'Race SARL', 'type' => 'company',
        'status' => 'active'])->save();
    $carrier = new OrganizationContact;
    $carrier->forceFill(['organization_id' => $org->id, 'full_name' => 'Carrier', 'company_name' => 'Carrier',
        'contact_type' => OrganizationContact::TYPE_TRANSPORT, 'active' => true])->save();

    return compact('owner', 'org', 'store', 'warehouse', 'variant', 'account', 'customer', 'carrier');
};

/** A confirmed order of `$quantity` units for the world's company customer. */
$order = function (array $w, string $quantity, bool $pos = false): SalesOrder {
    $order = app(CreateSalesOrderAction::class)->execute($w['owner'], $w['org'], $w['store'], ['customer_id' => $w['customer']->id,
        'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null], $pos ? SalesOrderSource::Pos : SalesOrderSource::Manual);
    if ($pos) {
        $order->forceFill(['pos_warehouse_id' => $w['warehouse']->id, 'pos_fulfillment_mode' => 'pickup'])->save();
    }
    app(SaveSalesOrderLineAction::class)->execute($w['owner'], $order->fresh(), ['line_type' => 'catalog', 'product_variant_id' => $w['variant']->id,
        'warehouse_id' => $w['warehouse']->id, 'quantity' => $quantity, 'discount_type' => 'none', 'discount_value' => '0.0000']);

    return app(ConfirmSalesOrderAction::class)->execute($w['owner'], $order->fresh())->fresh();
};
$pay = fn (array $w, SalesOrder $o, string $amount) => app(RecordPaymentAction::class)->execute($w['owner'], $o->fresh(), ['method' => 'cash',
    'financial_account_id' => $w['account']->id, 'amount' => $amount, 'payment_date' => now()->toDateString(), 'reference' => null,
    'external_reference' => null, 'notes' => null], (string) Str::uuid());
$returnOf = fn (array $w, SalesOrder $o, string $quantity) => app(CreateCustomerReturnAction::class)->execute($w['owner'], $o->fresh(),
    [['sales_order_line_id' => $o->lines()->value('id'), 'quantity' => $quantity]], 'race', 'restock', (string) Str::uuid());

/** @param list<array{string, array<string, mixed>}> $jobs one child per job */
$launch = function (User $owner, array $jobs) use ($database): array {
    $start = microtime(true) + 5.0;
    $processes = [];
    foreach ($jobs as [$child, $payload]) {
        $command = [PHP_BINARY, __FILE__, "--child={$child}", "--user={$owner->id}", '--payload='.base64_encode(json_encode($payload)),
            "--start={$start}", "--database={$database}"];
        $errors = tempnam(sys_get_temp_dir(), 'fin');
        $processes[] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']], $pipes), $pipes, $errors];
    }

    return array_map(function (array $entry): array {
        [$process, $pipes, $errors] = $entry;
        $output = stream_get_contents($pipes[1]);
        proc_close($process);
        $error = (string) @file_get_contents($errors);
        @unlink($errors);

        return json_decode(trim((string) $output), true) ?? ['ok' => false, 'kind' => '?', 'class' => 'ChildCrash', 'message' => Str::limit($output.' '.$error, 300)];
    }, $processes);
};
/** `$sessions` jobs alternating between the given ones. */
$mix = fn (array ...$jobs): array => array_map(fn (int $i) => $jobs[$i % count($jobs)], range(0, $sessions - 1));

$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
$unexpected = fn (array $results): array => array_values(array_map(
    fn (array $r) => 'unexpected outcome (deadlock / timeout / other): '.json_encode($r),
    array_filter($results, fn (array $r) => ! $r['ok'] && $r['class'] !== 'ValidationException'),
));
$wins = fn (array $results, string $kind): int => count(array_filter($results, fn (array $r) => $r['ok'] && $r['kind'] === $kind));
$uncredited = fn (SalesOrder $o): int => DB::table('customer_return_lines as l')->join('customer_returns as r', 'r.id', '=', 'l.customer_return_id')
    ->where('r.sales_order_id', $o->id)->where('r.status', 'received')
    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('credit_note_lines as cl')->join('credit_notes as c', 'c.id', '=', 'cl.credit_note_id')
        ->whereColumn('cl.customer_return_line_id', 'l.id')->where('c.status', 'issued'))->count();
$onHand = fn (array $w): string => (string) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->selectRaw('CAST(on_hand AS CHAR) as v')->value('v');
$reserved = fn (array $w): string => (string) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->selectRaw('CAST(reserved AS CHAR) as v')->value('v');

echo "Financial-integrity race on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} sessions\n";
$before = $deadlocks();
$failures = 0;
$report = function (string $label, array $errors) use (&$failures): void {
    printf("  %-62s %s\n", $label, $errors === [] ? 'PASS' : 'FAIL');
    foreach ($errors as $error) {
        echo "      x {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
};

for ($round = 1; $round <= $rounds; $round++) {
    // A. reception against issuance
    $w = $world('A');
    $o = $order($w, '2');
    $pay($w, $o, '200.0000');
    app(FulfillSalesOrderAction::class)->execute($w['owner'], $o->fresh());
    $return = $returnOf($w, $o, '1');
    $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($w['owner'], $o->fresh());
    $results = $launch($w['owner'], $mix(['receive', ['return' => $return->id]], ['issue', ['invoice' => $invoice->id]]));
    $errors = $unexpected($results);
    $status = DB::table('invoices')->where('id', $invoice->id)->value('status');
    DB::table('customer_returns')->where('id', $return->id)->value('status') === 'received' || $errors[] = 'the return was not received';
    $uncreditedCount = $uncredited($o);
    ($status !== 'issued' || $uncreditedCount === 0) || $errors[] = 'issued invoice over an uncredited received return';
    ($status === 'issued') === ($wins($results, 'issue') === 1) || $errors[] = "issue winners inconsistent with status {$status}";
    $numbers = (int) DB::table('invoice_families')->where('organization_id', $w['org']->id)->whereNotNull('canonical_invoice_number')->count();
    $numbers === ($status === 'issued' ? 1 : 0) || $errors[] = "{$numbers} numbers consumed for a {$status} invoice";
    DB::table('credit_notes')->where('sales_order_id', $o->id)->where('status', 'issued')->count() === ($status === 'issued' ? 1 : 0)
        || $errors[] = 'credit note count does not match the outcome';
    DB::table('inventory_movements')->where('organization_id', $w['org']->id)->where('movement_type', 'customer_return')->count() === 1 || $errors[] = 'return movement not exactly once';
    $report("A#{$round} reception vs issuance (invoice {$status})", $errors);

    // B. reception against draft creation
    $w = $world('B');
    $o = $order($w, '2');
    $pay($w, $o, '200.0000');
    app(FulfillSalesOrderAction::class)->execute($w['owner'], $o->fresh());
    $return = $returnOf($w, $o, '1');
    $results = $launch($w['owner'], $mix(['receive', ['return' => $return->id]], ['draft', ['order' => $o->id]]));
    $errors = $unexpected($results);
    $drafts = DB::table('invoices')->where('sales_order_id', $o->id)->where('status', 'draft')->pluck('id');
    $drafts->count() <= 1 || $errors[] = "{$drafts->count()} live drafts";
    if ($drafts->count() === 0) {
        $drafts = collect([app(CreateFullInvoiceFromSalesOrderAction::class)->execute($w['owner'], $o->fresh())->id]);
    }
    $issue = $launch($w['owner'], [['issue', ['invoice' => (int) $drafts->first()]]]);
    $issue[0]['ok'] || $errors[] = 'the surviving draft could not be issued: '.json_encode($issue[0]);
    $billed = (string) DB::table('invoices')->where('sales_order_id', $o->id)->where('status', 'issued')->selectRaw('CAST(SUM(total_incl_tax) AS CHAR) as v')->value('v');
    $billed === '100.0000' || $errors[] = "billed {$billed} for a retained value of 100";
    DB::table('credit_notes')->where('sales_order_id', $o->id)->count() === 0 || $errors[] = 'a netted return was also credited';
    $report("B#{$round} reception vs draft creation, billed {$billed}", $errors);

    // F. one pending return processed by several sessions
    $w = $world('F');
    $o = $order($w, '2');
    $pay($w, $o, '200.0000');
    app(FulfillSalesOrderAction::class)->execute($w['owner'], $o->fresh());
    app(IssueInvoiceAction::class)->execute($w['owner'], app(CreateFullInvoiceFromSalesOrderAction::class)->execute($w['owner'], $o->fresh()));
    $return = $returnOf($w, $o, '1');
    app(ReceiveCustomerReturnAction::class)->execute($w['owner'], $return, processFinancials: false);
    $results = $launch($w['owner'], $mix(['process', ['return' => $return->id]]));
    $errors = $unexpected($results);
    $issued = DB::table('credit_notes')->where('sales_order_id', $o->id)->where('status', 'issued')->count();
    $issued === 1 || $errors[] = "{$issued} issued credit notes";
    DB::table('credit_notes')->where('sales_order_id', $o->id)->count() === 1 || $errors[] = 'duplicate credit note rows';
    DB::table('audit_logs')->where('organization_id', $w['org']->id)->where('event', 'sales_return.financials_processed')->count() === 1 || $errors[] = 'processed more than once';
    $report("F#{$round} {$sessions} financial processings of one return", $errors);

    // C. concurrent fulfilment, distinct operations
    $w = $world('C');
    $o = $order($w, '10');
    $line = (int) $o->lines()->value('id');
    $results = $launch($w['owner'], $mix(['fulfill', ['order' => $o->id]], ['carrier', ['order' => $o->id, 'carrier' => $w['carrier']->id, 'line' => $line, 'quantity' => '6']]));
    $errors = $unexpected($results);
    $shipped = (string) DB::table('fulfillment_items as i')->join('fulfillments as f', 'f.id', '=', 'i.fulfillment_id')->where('f.sales_order_id', $o->id)
        ->where('f.status', '!=', 'cancelled')->selectRaw('CAST(SUM(i.quantity) AS CHAR) as v')->value('v');
    in_array($shipped, ['6.0000', '10.0000'], true) || $errors[] = "shipped {$shipped} of 10";
    $expectedOnHand = bcsub('50', $shipped, 4);
    $onHand($w) === $expectedOnHand || $errors[] = "on hand {$onHand($w)}, expected {$expectedOnHand}";
    $reserved($w) === bcsub('10', $shipped, 4) || $errors[] = "reserved {$reserved($w)}";
    $moved = (string) DB::table('inventory_movements')->where('organization_id', $w['org']->id)->where('movement_type', 'reservation_consumed')
        ->selectRaw('CAST(SUM(quantity) AS CHAR) as v')->value('v');
    $moved === '-'.$shipped || $errors[] = "consumption movements {$moved}";
    $report("C#{$round} fulfilment, {$shipped} of 10 shipped", $errors);

    // D. refunds: 3 units, 200 paid, two returns of 1 unit -> 100 owed back
    $w = $world('D');
    $o = $order($w, '3');
    $payment = $pay($w, $o, '200.0000');
    app(FulfillSalesOrderAction::class)->execute($w['owner'], $o->fresh());
    $returns = [$returnOf($w, $o, '1'), $returnOf($w, $o, '1')];
    foreach ($returns as $return) {
        app(ReceiveCustomerReturnAction::class)->execute($w['owner'], $return);
    }
    $results = $launch($w['owner'], $mix(
        ['refund', ['return' => $returns[0]->id, 'payment' => $payment->id, 'amount' => '100.0000']],
        ['refund', ['return' => $returns[1]->id, 'payment' => $payment->id, 'amount' => '100.0000']],
    ));
    $errors = $unexpected($results);
    $wins($results, 'refund') === 1 || $errors[] = 'expected exactly 1 refund, got '.$wins($results, 'refund');
    $refunded = (string) DB::table('payment_refunds')->where('sales_order_id', $o->id)->selectRaw('CAST(SUM(amount) AS CHAR) as v')->value('v');
    $refunded === '100.0000' || $errors[] = "refunded {$refunded}";
    $report("D#{$round} {$sessions} refunds of one amount owed", $errors);

    // E. POS complements and payments under a blocking credit limit (exposure 100, limit 200: one complement fits)
    $w = $world('E');
    $o = $order($w, '1', pos: true);
    app(FulfillSalesOrderAction::class)->execute($w['owner'], $o->fresh());
    $w['org']->settings = array_replace($w['org']->settings, ['customer_credit' => ['enforcement' => 'block']]);
    $w['org']->save();
    DB::table('customer_financial_terms')->updateOrInsert(['organization_id' => $w['org']->id, 'customer_id' => $w['customer']->id],
        ['credit_enabled' => true, 'credit_limit' => 200, 'policy' => 'block', 'financial_status' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
    $results = $launch($w['owner'], $mix(['complement', ['order' => $o->id, 'variant' => $w['variant']->id]]));
    $errors = $unexpected($results);
    $wins($results, 'complement') === 1 || $errors[] = 'credit limit: expected exactly 1 complement, got '.$wins($results, 'complement').' '.json_encode($results[0]);
    $exposure = app(CustomerCreditGuard::class)->exposureExcluding($w['org']->fresh(), $w['customer']->id);
    $exposure === '200.0000' || $errors[] = "exposure {$exposure}";
    $w['org']->settings = array_replace($w['org']->settings, ['customer_credit' => ['enforcement' => 'off']]);
    $w['org']->save();
    $results = $launch($w['owner'], $mix(['complement', ['order' => $o->id, 'variant' => $w['variant']->id]],
        ['pay', ['order' => $o->id, 'account' => $w['account']->id, 'amount' => '200.0000']]));
    array_push($errors, ...$unexpected($results));
    $total = (string) DB::table('sales_orders')->where('id', $o->id)->selectRaw('CAST(total_incl_tax AS CHAR) as v')->value('v');
    $expectedTotal = bcadd('200', (string) ($wins($results, 'complement') * 100), 4);
    $total === $expectedTotal || $errors[] = "order total {$total}, expected {$expectedTotal}";
    $collected = (string) DB::table('payment_allocations')->where('sales_order_id', $o->id)->selectRaw('CAST(COALESCE(SUM(amount), 0) AS CHAR) as v')->value('v');
    bccomp($collected, $total, 4) <= 0 || $errors[] = "overpaid: {$collected} of {$total}";
    $exposure = app(CustomerCreditGuard::class)->exposureExcluding($w['org']->fresh(), $w['customer']->id);
    $exposure === bcsub($total, $collected, 4) || $errors[] = "exposure {$exposure}, expected ".bcsub($total, $collected, 4);
    $report("E#{$round} complements vs payments (total {$total}, paid {$collected})", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
