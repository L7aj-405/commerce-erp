<?php

/**
 * PUR-02 T14 (spec §9, A-02 / P-09): supplier-invoice approvals on one purchase-order line, and its cancellation.
 *
 *   php tests/Concurrency/supplier_invoice_po_line_approval_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round:
 *   A - a fully received line of 10 units, two drafts (6 and 7 units) each approved by sessions/2 approvers, one
 *       canceller. Both approve; exactly one sees only itself (po_matched) and the other sees the first (variance);
 *       the cancellation is always refused.
 *   B - a line with no invoice yet: the canceller races N "save a draft then approve it" sessions. Never an approved
 *       invoice on a cancelled purchase order.
 *
 * Invariants: InnoDB deadlock counter unchanged. Safety: local *_test / *_dev MySQL databases only; every round creates
 * its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\ReceiveProcurementAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'user::', 'target::', 'extra::', 'start::']);
$database = $options['database'] ?? 'commerce_erp_dev_test';

foreach ([
    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_DATABASE' => $database, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null',
    'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
    'SUPPLIER_INVOICES_ENABLED' => 'true',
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

$refusal = fn (Throwable $e): array => ['ok' => false, 'class' => class_basename($e), 'message' => Str::limit($e->getMessage().' '.json_encode(method_exists($e, 'errors') ? $e->errors() : ''), 300)];

/** @param array{store: int, supplier: int, po: int, line: int, tax: int, variant: int} $ids */
$saveDraft = fn (User $user, Organization $org, array $ids, int $quantity, string $number): SupplierInvoice => app(SaveSupplierInvoiceDraftAction::class)->execute($user, $org, [
    'store_id' => $ids['store'], 'supplier_id' => $ids['supplier'], 'purchase_order_id' => $ids['po'], 'invoice_number' => $number,
    'invoice_date' => now()->toDateString(), 'currency_code' => 'MAD', 'control_total_ttc' => bcmul((string) ($quantity * 10), '1.2', 2),
    'lines' => [['cost_nature' => 'inventory', 'product_variant_id' => $ids['variant'], 'purchase_order_line_id' => $ids['line'], 'description' => 'XLR',
        'quantity' => (string) $quantity, 'unit_price_ht' => '10.00', 'tax_rate_id' => $ids['tax']]],
    'installments' => [['due_date' => now()->addDays(30)->toDateString(), 'amount' => bcmul((string) ($quantity * 10), '1.2', 2)]],
])['invoice'];

$approve = function (User $user, SupplierInvoice $invoice): void {
    $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));
    app(ApproveSupplierInvoiceAction::class)->execute($user, $invoice->fresh(), [
        'control_total_ttc' => (string) $invoice->total_ttc, 'acknowledge_unmatched' => true, 'match_note' => 'race', 'acknowledged_warnings' => $codes,
    ]);
};

// ---------------------------------------------------------------- child
if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        if ($options['child'] === 'approve') {
            $invoice = SupplierInvoice::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            $work = fn () => $approve($user, $invoice);
        } elseif ($options['child'] === 'cancel') {
            $po = PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            $work = fn () => app(CancelPurchaseOrderAction::class)->execute($user, $po, 'race');
        } else {
            $ids = json_decode(base64_decode($options['extra']), true);
            $org = Organization::query()->findOrFail((int) $options['target']);
            $work = fn () => $approve($user, $saveDraft($user, $org, $ids, $ids['quantity'], $ids['number']));
        }
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        $work();
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$sessions = max(2, (int) ($options['sessions'] ?? 4));
$rounds = max(1, (int) ($options['rounds'] ?? 3));

/** @return array{User, Organization, Store} a fresh organization per scenario */
$tenant = function (string $label): array {
    $owner = new User;
    $owner->name = "PUR race {$label}";
    $owner->email = 'pur-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, "PUR race {$label}");
    $store = app(StoreCreator::class)->create($owner, $org, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $org->id;
    $owner->active_store_id = $store->id;
    $owner->save();

    return [$owner, $org, $store];
};

/** Jobs are {child, user, target, extra?, delay?}; every child waits for the same barrier (plus its own delay). */
$launch = function (array $jobs) use ($database): array {
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $start = microtime(true) + 4.0;
    $procs = [];
    foreach ($jobs as $job) {
        $cmd = [PHP_BINARY, __FILE__, '--child='.$job['child'], '--user='.$job['user'], '--target='.$job['target'],
            '--start='.($start + ($job['delay'] ?? 0.0)), '--database='.$database];
        if (isset($job['extra'])) {
            $cmd[] = '--extra='.$job['extra'];
        }
        $errFile = tempnam(sys_get_temp_dir(), 'pur');
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Could not start child process.');
        }
        $procs[] = [$job, $proc, $pipes, $errFile];
    }
    $results = [];
    foreach ($procs as [$job, $proc, $pipes, $errFile]) {
        $out = stream_get_contents($pipes[1]);
        proc_close($proc);
        $err = (string) @file_get_contents($errFile);
        @unlink($errFile);
        $results[] = ['job' => $job, 'r' => json_decode(trim($out), true) ?? ['ok' => false, 'class' => 'ChildCrash', 'message' => Str::limit(trim($out.' '.$err), 300)]];
    }

    return $results;
};
$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
$unexpected = fn (array $results): array => array_values(array_map(
    fn (array $x) => 'unexpected outcome (deadlock / timeout / other): '.json_encode($x),
    array_filter($results, fn (array $x) => ! $x['r']['ok'] && $x['r']['class'] !== 'ValidationException'),
));
/** A draft order line for $quantity units with no stock, its requirement and (optionally priced) purchase-order line. */
$purchase = function (string $label, string $quantity, ?string $unitPrice = null) use ($tenant): array {
    [$owner, $org, $store] = $tenant($label);
    $warehouse = new Warehouse;
    $warehouse->organization_id = $org->id;
    $warehouse->name = 'Showroom';
    $warehouse->code = 'MAIN';
    $warehouse->status = 'active';
    $warehouse->save();
    $product = new Product;
    $product->organization_id = $org->id;
    $product->name = 'XLR';
    $product->status = 'active';
    $product->save();
    $variant = new ProductVariant;
    $variant->organization_id = $org->id;
    $variant->product_id = $product->id;
    $variant->sku = 'PUR-'.Str::upper(Str::random(8));
    $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
    $variant->status = 'active';
    $variant->save();
    $supplier = new Supplier;
    $supplier->organization_id = $org->id;
    $supplier->name = 'MIFA';
    $supplier->active = true;
    $supplier->save();

    $order = app(CreateSalesOrderAction::class)->execute($owner, $org, $store,
        ['customer_id' => null, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null]);
    $line = app(SaveSalesOrderLineAction::class)->execute($owner, $order->fresh(), ['line_type' => 'catalog', 'product_variant_id' => $variant->id,
        'warehouse_id' => $warehouse->id, 'quantity' => $quantity, 'discount_type' => 'none', 'discount_value' => '0.0000']);
    $requirement = app(CreateProcurementAction::class)->execute($owner, $order->fresh(), $line->fresh(), $supplier, ['quantity' => $quantity]);
    $po = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)->execute($owner, $org, $supplier, [$requirement->id],
        $unitPrice === null ? [] : ['unit_prices' => [$requirement->id => $unitPrice]]);
    $poLine = PurchaseOrderLine::query()->withoutGlobalScopes()->where('purchase_order_id', $po->id)->sole();

    return compact('owner', 'org', 'store', 'warehouse', 'variant', 'supplier', 'order', 'requirement', 'po', 'poLine');
};

echo "Supplier invoice vs purchase-order line race on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} sessions\n";

$ids = function (array $w): array {
    $tax = new TaxRate;
    $tax->organization_id = $w['org']->id;
    $tax->name = 'TVA 20';
    $tax->rate = '20.0000';
    $tax->status = 'active';
    $tax->save();

    return ['store' => $w['store']->id, 'supplier' => $w['supplier']->id, 'po' => $w['po']->id, 'line' => $w['poLine']->id, 'tax' => $tax->id, 'variant' => $w['variant']->id];
};
$approvedOnCancelled = fn (int $poId): bool => DB::table('purchase_orders')->where('id', $poId)->value('status') === 'cancelled'
    && DB::table('supplier_invoices')->where('purchase_order_id', $poId)->where('status', 'approved')->exists();

$before = $deadlocks();
$failures = 0;
$report = function (string $label, array $errors) use (&$failures): void {
    printf("  %-56s %s\n", $label, $errors === [] ? 'PASS' : 'FAIL');
    foreach ($errors as $error) {
        echo "      x {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
};

for ($round = 1; $round <= $rounds; $round++) {
    // --- A: two invoices on one received line, plus a cancellation ------------------------------------------------
    $w = $purchase("A{$round}", '10', '10');
    app(ReceiveProcurementAction::class)->execute($w['owner'], $w['requirement']->fresh(), $w['warehouse'], ['quantity' => '10', 'purchase_order_line_id' => $w['poLine']->id]);
    $ref = $ids($w);
    $invoices = [$saveDraft($w['owner'], $w['org'], $ref, 6, "A{$round}-6"), $saveDraft($w['owner'], $w['org'], $ref, 7, "A{$round}-7")];
    $jobs = [['child' => 'cancel', 'user' => $w['owner']->id, 'target' => $w['po']->id]];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'approve', 'user' => $w['owner']->id, 'target' => $invoices[$i % 2]->id];
    }
    $results = $launch($jobs);
    $errors = $unexpected($results);
    ! $results[0]['r']['ok'] || $errors[] = 'the invoiced and received purchase order was cancelled';
    foreach (array_slice($results, 1) as $x) {
        $x['r']['ok'] || $errors[] = 'an approval was refused: '.json_encode($x['r']);
    }
    $matches = DB::table('supplier_invoices')->where('purchase_order_id', $w['po']->id)->where('status', 'approved')->pluck('match_status_at_approval')->sort()->values()->all();
    $matches === ['po_matched', 'variance'] || $errors[] = 'the second approval did not see the first: '.json_encode($matches);
    DB::table('finance_obligations')->where('organization_id', $w['org']->id)->count() === 2 || $errors[] = 'expected exactly one obligation per invoice';
    ! $approvedOnCancelled($w['po']->id) || $errors[] = 'approved invoice on a cancelled purchase order';
    $report("A#{$round} two invoices on one line, {$sessions} approvers", $errors);

    // --- B: cancellation vs invoices being entered and approved ---------------------------------------------------
    $w = $purchase("B{$round}", '10', '10');
    $ref = $ids($w);
    $jobs = [['child' => 'cancel', 'user' => $w['owner']->id, 'target' => $w['po']->id, 'delay' => $round % 2 === 0 ? 0.05 : 0.0]];
    for ($i = 0; $i < $sessions; $i++) {
        $payload = base64_encode(json_encode($ref + ['quantity' => 1 + $i, 'number' => "B{$round}-{$i}"]));
        $jobs[] = ['child' => 'enter', 'user' => $w['owner']->id, 'target' => $w['org']->id, 'extra' => $payload];
    }
    $results = $launch($jobs);
    $errors = $unexpected($results);
    ! $approvedOnCancelled($w['po']->id) || $errors[] = 'approved invoice on a cancelled purchase order';
    $status = DB::table('purchase_orders')->where('id', $w['po']->id)->value('status');
    ($status === 'cancelled') === $results[0]['r']['ok'] || $errors[] = "status {$status} does not match the canceller outcome";
    $report("B#{$round} cancellation vs {$sessions} invoice entries ({$status})", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
