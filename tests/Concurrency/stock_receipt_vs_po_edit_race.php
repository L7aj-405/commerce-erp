<?php

/**
 * PUR-03: N receipts of one stock purchase-order line against a draft edit and (even rounds) a cancellation.
 *
 *   php tests/Concurrency/stock_receipt_vs_po_edit_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: an ORDERED stock line of
 * 3 units, N receivers of 1 unit each and one buyer editing the order (must be refused: not a draft). Even rounds add one
 * canceller and delay the receivers slightly so the cancellation can also win.
 *
 * Invariants: received <= ordered - closed; receipts = line received = movements = on_hand; no reservation; a successful
 * cancellation means no receipt; the edit never succeeds; the order status matches the quantities; no exception other than
 * ValidationException; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Procurement\UpdatePurchaseOrderDraftAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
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

// ---------------------------------------------------------------- child
if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        $target = PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        $extra = explode(':', $options['extra'] ?? '');
        $warehouse = $options['child'] === 'receive' ? Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $extra[0]) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'receive' => app(ReceivePurchaseOrderStockLineAction::class)->execute($user, $target, (int) $extra[1], $warehouse,
                ['quantity' => '1', 'client_operation_id' => (string) Str::uuid()]),
            'edit' => app(UpdatePurchaseOrderDraftAction::class)->execute($user, $target, ['supplier_id' => (int) $extra[2],
                'lines' => [['id' => (int) $extra[0], 'product_variant_id' => (int) $extra[1], 'demand_type' => 'stock',
                    'quantity' => '10', 'unit_price' => '100', 'tax_rate' => '0']]]),
            'cancel' => app(CancelPurchaseOrderAction::class)->execute($user, $target, 'race'),
        };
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
/** I-1 and I-2: on_hand = sum of movements, reserved = sum of active reservations, 0 <= reserved <= on_hand. */
$stockErrors = function (Organization $org): array {
    $errors = [];
    foreach (DB::table('inventory_balances')->where('organization_id', $org->id)->get() as $b) {
        $key = ['organization_id' => $org->id, 'warehouse_id' => $b->warehouse_id, 'product_variant_id' => $b->product_variant_id];
        $moved = (float) DB::table('inventory_movements')->where($key)->sum('quantity');
        $active = (float) DB::table('inventory_reservations')->where($key)->where('status', 'active')->sum('quantity');
        $label = "balance {$b->warehouse_id}/{$b->product_variant_id}";
        abs((float) $b->on_hand - $moved) < 0.00005 || $errors[] = "{$label}: on_hand {$b->on_hand} != movements {$moved}";
        abs((float) $b->reserved - $active) < 0.00005 || $errors[] = "{$label}: reserved {$b->reserved} != active reservations {$active}";
        ((float) $b->reserved >= 0 && (float) $b->reserved <= (float) $b->on_hand + 0.00005) || $errors[] = "{$label}: reserved {$b->reserved} outside [0, on_hand {$b->on_hand}]";
    }

    return $errors;
};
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
    $supplier->save();

    return compact('owner', 'org', 'store', 'warehouse', 'variant', 'supplier');
};
/** An ORDERED (no approval threshold) stock purchase-order line of 3 units. */
$orderedLine = function (string $label) use ($world): array {
    $w = $world($label);
    $po = app(CreatePurchaseOrderAction::class)->execute($w['owner'], $w['org'], ['store_id' => $w['store']->id, 'supplier_id' => $w['supplier']->id,
        'lines' => [['product_variant_id' => $w['variant']->id, 'demand_type' => 'stock', 'quantity' => '3', 'unit_price' => '100', 'tax_rate' => '0']]]);
    app(SubmitPurchaseOrderAction::class)->execute($w['owner'], PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id));
    $status = DB::table('purchase_orders')->where('id', $po->id)->value('status');
    if ($status !== 'ordered') {
        throw new RuntimeException("Setup: expected an ordered purchase order, got {$status}.");
    }
    $poLine = PurchaseOrderLine::query()->withoutGlobalScopes()->where('purchase_order_id', $po->id)->sole();

    return [...$w, 'po' => $po, 'poLine' => $poLine];
};

echo "Stock receipts vs purchase-order edit / cancellation on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} receivers\n";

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
    $w = $orderedLine("R{$round}");
    $withCancel = $round % 2 === 0;
    $jobs = [['child' => 'edit', 'user' => $w['owner']->id, 'target' => $w['po']->id,
        'extra' => $w['poLine']->id.':'.$w['variant']->id.':'.$w['supplier']->id]];
    if ($withCancel) {
        $jobs[] = ['child' => 'cancel', 'user' => $w['owner']->id, 'target' => $w['po']->id];
    }
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'receive', 'user' => $w['owner']->id, 'target' => $w['po']->id,
            'extra' => $w['warehouse']->id.':'.$w['poLine']->id, 'delay' => $withCancel ? 0.05 : 0.0];
    }
    $results = $launch($jobs);
    $errors = [...$unexpected($results), ...$stockErrors($w['org'])];
    $edited = $results[0]['r']['ok'];
    $cancelled = $withCancel && $results[1]['r']['ok'];
    $wins = count(array_filter($results, fn (array $x) => $x['job']['child'] === 'receive' && $x['r']['ok']));
    $status = DB::table('purchase_orders')->where('id', $w['po']->id)->value('status');
    $line = DB::table('purchase_order_lines')->where('id', $w['poLine']->id)->first();
    $receipts = (float) DB::table('procurement_receipts')->where('purchase_order_line_id', $w['poLine']->id)->sum('quantity');
    $moved = (float) DB::table('inventory_movements')->where('organization_id', $w['org']->id)->sum('quantity');
    $onHand = (float) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->sum('on_hand');
    $reservations = DB::table('inventory_reservations')->where('organization_id', $w['org']->id)->count();

    ! $edited || $errors[] = 'the edit of an ordered purchase order succeeded';
    ($line !== null && (float) $line->quantity === 3.0) || $errors[] = 'the ordered line was changed or removed';
    ! ($cancelled && $wins > 0) || $errors[] = "both the cancellation and {$wins} receipt(s) succeeded";
    $cancelled || $wins === min($sessions, 3) || $errors[] = 'expected '.min($sessions, 3)." receipts to succeed, got {$wins}";
    (! $cancelled || $receipts === 0.0) || $errors[] = 'receipt recorded on a cancelled purchase order';
    (float) ($line->received_quantity ?? 0) <= (float) ($line->quantity ?? 0) - (float) ($line->closed_quantity ?? 0) + 0.00005
        || $errors[] = 'received exceeds ordered - closed';
    $expected = (float) $wins;
    ($receipts === $expected && (float) ($line->received_quantity ?? -1) === $expected && $moved === $expected && $onHand === $expected)
        || $errors[] = "quantities diverge: wins {$wins}, receipts {$receipts}, line {$line?->received_quantity}, movements {$moved}, on_hand {$onHand}";
    $reservations === 0 || $errors[] = "expected no reservation, found {$reservations}";
    $expectedStatus = $cancelled ? 'cancelled' : ($wins >= 3 ? 'received' : ($wins > 0 ? 'partially_received' : 'ordered'));
    $status === $expectedStatus || $errors[] = "status {$status}, expected {$expectedStatus}";
    $report("#{$round} {$sessions} receivers vs edit".($withCancel ? ' and cancel' : '').' ('.($cancelled ? 'cancel won' : "{$wins} received").')', $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
