<?php

/**
 * PUR-06 T09 (D-C2, V-6): supplier-invoice price matching against concurrent goods receipts on one purchase-order line.
 *
 *   php tests/Concurrency/invoice_approval_vs_receipt_race.php [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Line of 20 ordered at 100, invoiced
 * at 110. Each round:
 *   A - 10 received, then the approval of an invoice of 20 races the receipt of the other 10 (both start orders);
 *   B - an invoice of 10 already approved, then two receipts of 10 are posted at once.
 * Invariants, exact: matched quantity = min(received, invoiced) - never above (no double adjustment) and not below (a
 * committed receipt or approval is never missed); value = received x 100 + matched x 10; InnoDB deadlocks unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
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
    'SUPPLIER_INVOICES_ENABLED' => 'true', 'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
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
        } else {
            $target = PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            [$warehouseId, $lineId, $quantity] = explode(':', $options['extra']);
            $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $warehouseId);
            $work = fn () => app(PostGoodsReceiptAction::class)->execute($user, $target, $warehouse, [
                'client_operation_id' => (string) Str::uuid(),
                'lines' => [['purchase_order_line_id' => (int) $lineId, 'accepted_quantity' => $quantity]],
            ]);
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
/** A fresh organisation with a warehouse, an active article and an active supplier. */
$world = function (string $label) use ($tenant): array {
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
    $supplier->default_payment_term_days = 30; // approval builds the default schedule from the supplier term
    $supplier->save();

    return compact('owner', 'org', 'store', 'warehouse', 'variant', 'supplier');
};
/** An ORDERED stock purchase order of one line for the world's article. @return array{po: PurchaseOrder, poLine: PurchaseOrderLine} */
$order = function (array $w, string $quantity, string $price): array {
    $po = app(CreatePurchaseOrderAction::class)->execute($w['owner'], $w['org'], ['store_id' => $w['store']->id, 'supplier_id' => $w['supplier']->id,
        'lines' => [['product_variant_id' => $w['variant']->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => $price, 'tax_rate' => '0']]]);
    app(SubmitPurchaseOrderAction::class)->execute($w['owner'], PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id));
    $status = DB::table('purchase_orders')->where('id', $po->id)->value('status');
    if ($status !== 'ordered') {
        throw new RuntimeException("Setup: expected an ordered purchase order, got {$status}.");
    }

    return ['po' => $po, 'poLine' => PurchaseOrderLine::query()->withoutGlobalScopes()->where('purchase_order_id', $po->id)->sole()];
};
$receiptJob = fn (array $w, array $p, int $warehouseId, string $quantity, float $delay = 0.0): array => ['child' => 'post', 'user' => $w['owner']->id,
    'target' => $p['po']->id, 'extra' => $warehouseId.':'.$p['poLine']->id.':'.$quantity, 'delay' => $delay];
/** A draft invoice of $quantity units at 110 on the purchase-order line. */
$draft = function (array $w, array $p, string $quantity): SupplierInvoice {
    $tax = new TaxRate;
    $tax->organization_id = $w['org']->id;
    $tax->name = 'TVA 20';
    $tax->rate = '20.0000';
    $tax->status = 'active';
    $tax->save();

    return app(SaveSupplierInvoiceDraftAction::class)->execute($w['owner'], $w['org'], [
        'store_id' => $w['store']->id, 'supplier_id' => $w['supplier']->id, 'purchase_order_id' => $p['po']->id,
        'invoice_number' => 'R-'.Str::upper(Str::random(8)), 'invoice_date' => now()->toDateString(), 'currency_code' => 'MAD',
        'lines' => [['cost_nature' => 'inventory', 'product_variant_id' => $w['variant']->id, 'purchase_order_line_id' => $p['poLine']->id,
            'description' => 'XLR', 'quantity' => $quantity, 'unit_price_ht' => '110.00', 'tax_rate_id' => $tax->id]],
    ])['invoice'];
};
$receiveNow = fn (array $w, array $p, string $quantity) => app(PostGoodsReceiptAction::class)->execute($w['owner'],
    PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($p['po']->id), $w['warehouse'], [
        'lines' => [['purchase_order_line_id' => $p['poLine']->id, 'accepted_quantity' => $quantity]],
    ]);
/** @return list<string> the exact matching invariants of the line */
$check = function (array $w, array $p, float $received, float $invoiced): array {
    $errors = [];
    $entries = DB::table('inventory_valuation_entries')->where('organization_id', $w['org']->id)->get();
    $matched = (float) $entries->where('purchase_order_line_id', $p['poLine']->id)->whereIn('entry_type', ['price_adjustment', 'price_adjustment_reversal'])->sum('matched_quantity');
    $expected = min($received, $invoiced);
    $matched === $expected || $errors[] = "matched {$matched}, expected {$expected} (received {$received}, invoiced {$invoiced})";
    $state = DB::table('inventory_cost_states')->where('organization_id', $w['org']->id)->where('product_variant_id', $w['variant']->id)->first();
    $value = $received * 100 + $expected * 10;
    ((float) $state->valued_quantity === $received && (float) $state->total_value === $value)
        || $errors[] = "state diverges: valued {$state->valued_quantity} / value {$state->total_value}, expected {$received} / {$value}";

    return $errors;
};

echo "Invoice approval vs goods receipt on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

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
    // --- A: approval vs receipt -------------------------------------------------------------------------------------
    foreach (['approval first' => [0.0, 0.02], 'receipt first' => [0.02, 0.0]] as $label => [$approvalDelay, $receiptDelay]) {
        $w = $world("A{$round}");
        $p = $order($w, '20', '100');
        $receiveNow($w, $p, '10');
        $invoice = $draft($w, $p, '20');
        $results = $launch([
            ['child' => 'approve', 'user' => $w['owner']->id, 'target' => $invoice->id, 'delay' => $approvalDelay],
            $receiptJob($w, $p, $w['warehouse']->id, '10', $receiptDelay),
        ]);
        $errors = $unexpected($results);
        foreach ($results as $x) {
            $x['r']['ok'] || $errors[] = 'refused: '.json_encode($x['r']);
        }
        $report("A#{$round} approval vs receipt, {$label}", [...$errors, ...$check($w, $p, 20.0, 20.0)]);
    }

    // --- B: two receipts against one approved invoice of half the line -----------------------------------------------
    $w = $world("B{$round}");
    $p = $order($w, '20', '100');
    $approve($w['owner'], $draft($w, $p, '10'));
    $results = $launch([$receiptJob($w, $p, $w['warehouse']->id, '10'), $receiptJob($w, $p, $w['warehouse']->id, '10')]);
    $errors = $unexpected($results);
    foreach ($results as $x) {
        $x['r']['ok'] || $errors[] = 'refused: '.json_encode($x['r']);
    }
    $report("B#{$round} two receipts, one invoice of 10", [...$errors, ...$check($w, $p, 20.0, 10.0)]);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
