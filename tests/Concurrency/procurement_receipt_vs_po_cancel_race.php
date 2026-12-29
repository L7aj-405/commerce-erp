<?php

/**
 * PUR-02 T14 (spec §9): N receipts of one purchase-order line against its cancellation.
 *
 *   php tests/Concurrency/procurement_receipt_vs_po_cancel_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: a purchase-order line of
 * 3 units (fewer than the receivers when sessions > 3), N receivers of 1 unit each, one canceller. Even rounds delay the
 * receivers slightly so the cancellation can also win.
 *
 * Invariants: no receipt on a cancelled purchase order; a cancellation and a receipt never both succeed;
 * received <= ordered - closed; receipts = line = requirement = stock; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CancelPurchaseOrderAction;
use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Actions\Procurement\ReceiveProcurementAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrderProcurement;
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
        $target = $options['child'] === 'receive'
            ? SalesOrderProcurement::query()->withoutGlobalScopes()->findOrFail((int) $options['target'])
            : PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        [$warehouseId, $poLineId] = $options['child'] === 'receive' ? explode(':', $options['extra']) : [null, null];
        $warehouse = $warehouseId === null ? null : Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $warehouseId);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'receive' => app(ReceiveProcurementAction::class)->execute($user, $target, $warehouse,
                ['quantity' => '1', 'purchase_order_line_id' => (int) $poLineId, 'client_operation_id' => (string) Str::uuid()]),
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

echo "Receipt vs purchase-order cancellation on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} receivers\n";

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
    $w = $purchase("R{$round}", '3');
    $jobs = [['child' => 'cancel', 'user' => $w['owner']->id, 'target' => $w['po']->id]];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'receive', 'user' => $w['owner']->id, 'target' => $w['requirement']->id,
            'extra' => $w['warehouse']->id.':'.$w['poLine']->id, 'delay' => $round % 2 === 0 ? 0.05 : 0.0];
    }
    $results = $launch($jobs);
    $errors = [...$unexpected($results), ...$stockErrors($w['org'])];
    $cancelled = $results[0]['r']['ok'];
    $wins = count(array_filter(array_slice($results, 1), fn (array $x) => $x['r']['ok']));
    $status = DB::table('purchase_orders')->where('id', $w['po']->id)->value('status');
    $line = DB::table('purchase_order_lines')->where('id', $w['poLine']->id)->first();
    $receipts = (float) DB::table('procurement_receipts')->where('purchase_order_line_id', $line->id)->sum('quantity');
    $onHand = (float) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->sum('on_hand');
    $required = (float) DB::table('sales_order_procurements')->where('id', $w['requirement']->id)->value('received_quantity');

    ($status === 'cancelled') === $cancelled || $errors[] = "status {$status} does not match the canceller outcome";
    ! ($cancelled && $wins > 0) || $errors[] = "both the cancellation and {$wins} receipt(s) succeeded";
    $cancelled || $wins === min($sessions, 3) || $errors[] = 'expected '.min($sessions, 3)." receipts to succeed, got {$wins}";
    ($status !== 'cancelled' || $receipts === 0.0) || $errors[] = 'receipt recorded on a cancelled purchase order';
    (float) $line->received_quantity <= (float) $line->quantity - (float) $line->closed_quantity + 0.00005 || $errors[] = 'received exceeds ordered - closed';
    $expected = (float) $wins;
    ($receipts === $expected && (float) $line->received_quantity === $expected && $required === $expected && $onHand === $expected)
        || $errors[] = "quantities diverge: wins {$wins}, receipts {$receipts}, line {$line->received_quantity}, requirement {$required}, on_hand {$onHand}";
    $report("#{$round} {$sessions} receivers vs 1 canceller (".($cancelled ? 'cancel won' : 'receipt won').')', $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
