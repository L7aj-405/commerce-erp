<?php

/**
 * PUR-06 T09: two goods receipts of one article into two warehouses at two prices, when its cost state does not exist yet.
 *
 *   php tests/Concurrency/inventory_cost_state_concurrent_receipts_race.php [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: 5 units of legacy stock
 * (a balance without any movement) in a third warehouse, then 10 @100 and 10 @120 received at once. Expected: both
 * succeed, one cost state, one initialisation entry of 5, valued 20 worth 2200, unvalued 5 = legacy, valued + unvalued =
 * on_hand, state = sum of its entries, InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryBalanceLocker;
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
        [$warehouseId, $lineId, $quantity] = explode(':', $options['extra']);
        $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $warehouseId);
        $work = fn () => app(PostGoodsReceiptAction::class)->execute($user, $target, $warehouse, [
            'client_operation_id' => (string) Str::uuid(),
            'lines' => [['purchase_order_line_id' => (int) $lineId, 'accepted_quantity' => $quantity]],
        ]);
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

echo "Concurrent first valuation of one article on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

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
    $w = $world("V{$round}");
    $warehouses = [];
    foreach (['SECOND', 'LEGACY'] as $code) {
        $warehouse = new Warehouse;
        $warehouse->organization_id = $w['org']->id;
        $warehouse->name = $code;
        $warehouse->code = $code;
        $warehouse->status = 'active';
        $warehouse->save();
        $warehouses[$code] = $warehouse;
    }
    DB::transaction(function () use ($w, $warehouses) {
        $balance = app(InventoryBalanceLocker::class)->lock($w['org'], $warehouses['LEGACY'], $w['variant']);
        $balance->on_hand = '5';
        $balance->save();
    });
    $results = $launch([
        $receiptJob($w, $order($w, '10', '100'), $w['warehouse']->id, '10'),
        $receiptJob($w, $order($w, '10', '120'), $warehouses['SECOND']->id, '10'),
    ]);
    $errors = $unexpected($results);
    foreach ($results as $x) {
        $x['r']['ok'] || $errors[] = 'a receipt was refused: '.json_encode($x['r']);
    }

    $states = DB::table('inventory_cost_states')->where('organization_id', $w['org']->id)->where('product_variant_id', $w['variant']->id)->get();
    $entries = DB::table('inventory_valuation_entries')->where('organization_id', $w['org']->id)->get();
    $initial = $entries->where('entry_type', 'initialisation');
    $states->count() === 1 || $errors[] = "expected one cost state, got {$states->count()}";
    ($initial->count() === 1 && (float) $initial->first()->unvalued_quantity_delta === 5.0)
        || $errors[] = 'expected one initialisation entry of 5, got '.json_encode($initial->pluck('unvalued_quantity_delta')->values());
    if ($state = $states->first()) {
        $onHand = (float) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->sum('on_hand');
        ((float) $state->valued_quantity === 20.0 && (float) $state->unvalued_quantity === 5.0 && (float) $state->total_value === 2200.0)
            || $errors[] = "state diverges: valued {$state->valued_quantity}, unvalued {$state->unvalued_quantity}, value {$state->total_value}";
        (float) $state->valued_quantity + (float) $state->unvalued_quantity === $onHand || $errors[] = "valued + unvalued differs from on_hand {$onHand}";
        foreach (['valued_quantity' => 'valued_quantity_delta', 'unvalued_quantity' => 'unvalued_quantity_delta', 'total_value' => 'value_delta'] as $column => $delta) {
            round((float) $entries->sum($delta), 4) === (float) $state->{$column} || $errors[] = "{$column} is not the sum of the entries";
        }
    }
    $report("#{$round} two first receipts, two warehouses", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
