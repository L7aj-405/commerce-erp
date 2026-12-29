<?php

/**
 * PUR-07: the last available units are returned to the supplier while a reservation takes them.
 *
 *   php tests/Concurrency/supplier_return_vs_reservation_race.php [--rounds=4] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: a posted goods receipt of 5
 * (on_hand 5) and a draft supplier return of those 5; one session ships the return, one reserves 5. Odd rounds delay the
 * reservation so that both orderings are exercised.
 *
 * Invariants: on_hand >= reserved >= 0; exactly one session succeeds (return: on_hand 0 / reserved 0; reservation: on_hand
 * 5 / reserved 5, return still a draft); movements reconcile with the balance; no exception other than ValidationException;
 * InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Inventory\CreateReservationAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\Returns\SaveSupplierReturnDraftAction;
use App\Actions\Procurement\Returns\ShipSupplierReturnAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use App\Support\BusinessTime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        if ($options['child'] === 'ship') {
            $return = SupplierReturn::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        } else {
            $organization = Organization::query()->findOrFail((int) $options['target']);
            [$warehouseId, $variantId] = explode(':', $options['extra']);
            $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $warehouseId);
            $variant = ProductVariant::query()->withoutGlobalScopes()->findOrFail((int) $variantId);
        }
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        if ($options['child'] === 'ship') {
            app(ShipSupplierReturnAction::class)->execute($user, $return);
        } else {
            app(CreateReservationAction::class)->execute($user, $organization, $warehouse, $variant, '5');
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$rounds = max(1, (int) ($options['rounds'] ?? 4));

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
    $supplier->save();

    return compact('owner', 'org', 'store', 'warehouse', 'variant', 'supplier');
};
/** An ORDERED (no approval threshold) stock purchase-order line of 10 units. */
$orderedLine = function (string $label) use ($world): array {
    $w = $world($label);
    $po = app(CreatePurchaseOrderAction::class)->execute($w['owner'], $w['org'], ['store_id' => $w['store']->id, 'supplier_id' => $w['supplier']->id,
        'lines' => [['product_variant_id' => $w['variant']->id, 'demand_type' => 'stock', 'quantity' => '10', 'unit_price' => '10', 'tax_rate' => '0']]]);
    app(SubmitPurchaseOrderAction::class)->execute($w['owner'], PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id));
    $status = DB::table('purchase_orders')->where('id', $po->id)->value('status');
    if ($status !== 'ordered') {
        throw new RuntimeException("Setup: expected an ordered purchase order, got {$status}.");
    }
    $poLine = PurchaseOrderLine::query()->withoutGlobalScopes()->where('purchase_order_id', $po->id)->sole();

    return [...$w, 'po' => $po, 'poLine' => $poLine];
};

echo "Supplier return vs stock reservation on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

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
    app(PostGoodsReceiptAction::class)->execute($w['owner'], PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($w['po']->id), $w['warehouse'], [
        'client_operation_id' => (string) Str::uuid(),
        'lines' => [['purchase_order_line_id' => (int) $w['poLine']->id, 'accepted_quantity' => '5']],
    ]);
    $return = app(SaveSupplierReturnDraftAction::class)->execute($w['owner'], $w['org'], [
        'purchase_order_id' => $w['po']->id, 'warehouse_id' => $w['warehouse']->id, 'return_date' => BusinessTime::today($w['org']), 'reason' => 'race',
        'lines' => [['purchase_order_line_id' => (int) $w['poLine']->id, 'source' => 'stock', 'quantity' => '5', 'resolution' => 'credit']],
    ]);
    $results = $launch([
        ['child' => 'ship', 'user' => $w['owner']->id, 'target' => $return->id],
        ['child' => 'reserve', 'user' => $w['owner']->id, 'target' => $w['org']->id, 'extra' => $w['warehouse']->id.':'.$w['variant']->id,
            'delay' => $round % 2 === 1 ? 0.5 : 0.0],
    ]);
    $errors = $unexpected($results);
    $shipped = $results[0]['r']['ok'];
    $reserved = $results[1]['r']['ok'];
    $shipped !== $reserved || $errors[] = 'expected exactly one winner, got '.json_encode(array_column($results, 'r'));

    $balance = DB::table('inventory_balances')->where('organization_id', $w['org']->id)->where('warehouse_id', $w['warehouse']->id)
        ->where('product_variant_id', $w['variant']->id)->first();
    $onHand = (float) $balance->on_hand;
    $held = (float) $balance->reserved;
    $movements = DB::table('inventory_movements')->where('organization_id', $w['org']->id)->get();
    $status = DB::table('supplier_returns')->where('id', $return->id)->value('status');
    [$expectedOnHand, $expectedReserved, $expectedStatus] = $shipped ? [0.0, 0.0, 'shipped'] : [5.0, 5.0, 'draft'];

    ($onHand >= 0 && $held >= 0 && $onHand >= $held) || $errors[] = "on_hand {$onHand} / reserved {$held} broke on_hand >= reserved >= 0";
    ($onHand === $expectedOnHand && $held === $expectedReserved) || $errors[] = "on_hand {$onHand} / reserved {$held}, expected {$expectedOnHand} / {$expectedReserved}";
    (float) $movements->sum('quantity') === $onHand || $errors[] = "movements sum {$movements->sum('quantity')} differs from on_hand {$onHand}";
    $status === $expectedStatus || $errors[] = "supplier return status {$status}, expected {$expectedStatus}";
    $report("#{$round} return vs reservation (".($shipped ? 'return won' : 'reservation won').')', $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
