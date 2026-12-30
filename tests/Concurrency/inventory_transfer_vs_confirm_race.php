<?php

/**
 * PUR-02 T14 (spec §9, P-04): direct transfers and transfer receipts against order confirmations.
 *
 *   php tests/Concurrency/inventory_transfer_vs_confirm_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: 2 variants x 2
 * warehouses (20 units each); N direct transfers alternating direction with lines in opposite variant order, N receipts
 * of shipped transfer requests in both directions, and N confirmations of orders larger than one warehouse (so each
 * locks all four balances). Refusals for lack of stock are expected; deadlocks and timeouts are not.
 *
 * Invariants: no deadlock; on_hand = sum of movements; reserved = sum of active reservations; stock conserved.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Inventory\CreateManualTransferRequestAction;
use App\Actions\Inventory\CreateStockTransferAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\PrepareTransferRequestAction;
use App\Actions\Inventory\ReceiveTransferRequestAction;
use App\Actions\Inventory\ShipTransferRequestAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\TransferRequest;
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
        $work = null;
        if ($options['child'] === 'transfer') {
            // extra = sourceWarehouse:destinationWarehouse:variant,variant (line order as given)
            [$sourceId, $destinationId, $variantIds] = explode(':', $options['extra']);
            $source = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $sourceId);
            $destination = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $destinationId);
            $lines = array_map(fn (string $id) => ['variant' => ProductVariant::query()->withoutGlobalScopes()->findOrFail((int) $id), 'quantity' => '1'], explode(',', $variantIds));
            $organization = Organization::query()->findOrFail((int) $options['target']);
            $work = fn () => app(CreateStockTransferAction::class)->execute($user, $organization, $source, $destination, $lines, 'race');
        } elseif ($options['child'] === 'receive') {
            $request = TransferRequest::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            $work = fn () => app(ReceiveTransferRequestAction::class)->execute($user, $request);
        } else {
            $order = SalesOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            $work = fn () => app(ConfirmSalesOrderAction::class)->execute($user, $order);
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

echo "Transfer vs confirmation race on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} of each kind\n";

/** 2 warehouses x 2 variants with 20 units each, shipped requests both ways and N draft orders. */
$world = function (string $label) use ($tenant, $sessions): array {
    [$owner, $org, $store] = $tenant($label);
    $warehouses = $variants = [];
    foreach (['MAIN' => 'Showroom', 'SP' => 'Depot'] as $code => $name) {
        $w = new Warehouse;
        $w->organization_id = $org->id;
        $w->name = $name;
        $w->code = $code;
        $w->status = 'active';
        $w->save();
        $warehouses[] = $w;
    }
    foreach (['A', 'B'] as $suffix) {
        $product = new Product;
        $product->organization_id = $org->id;
        $product->name = "Item {$suffix}";
        $product->status = 'active';
        $product->save();
        $variant = new ProductVariant;
        $variant->organization_id = $org->id;
        $variant->product_id = $product->id;
        $variant->sku = "TRF-{$suffix}-".Str::upper(Str::random(6));
        $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
        $variant->status = 'active';
        $variant->save();
        $variants[] = $variant;
    }
    foreach ($warehouses as $warehouse) {
        foreach ($variants as $variant) {
            app(OpeningStockAction::class)->execute($owner, $org, $warehouse, $variant, '20.0000', 'race');
        }
    }
    $requests = [];
    for ($i = 0; $i < $sessions; $i++) {
        [$source, $destination] = $i % 2 === 0 ? $warehouses : array_reverse($warehouses);
        $request = app(CreateManualTransferRequestAction::class)->execute($owner, $org, $source->id, $destination->id, [
            ['product_variant_id' => $variants[0]->id, 'quantity' => '1'],
            ['product_variant_id' => $variants[1]->id, 'quantity' => '1'],
        ]);
        app(PrepareTransferRequestAction::class)->execute($owner, $request->fresh());
        app(ShipTransferRequestAction::class)->execute($owner, $request->fresh());
        $requests[] = $request;
    }
    $orders = [];
    for ($i = 0; $i < $sessions; $i++) {
        $order = app(CreateSalesOrderAction::class)->execute($owner, $org, $store,
            ['customer_id' => null, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null]);
        // 22 units: more than one warehouse holds. Line warehouses alternate so orders approach the balances differently.
        $pairs = $i % 2 === 0 ? [[0, 0], [1, 1]] : [[1, 0], [0, 1]];
        foreach ($pairs as [$v, $w]) {
            app(SaveSalesOrderLineAction::class)->execute($owner, $order->fresh(), ['line_type' => 'catalog', 'product_variant_id' => $variants[$v]->id,
                'warehouse_id' => $warehouses[$w]->id, 'quantity' => '22.0000', 'discount_type' => 'none', 'discount_value' => '0.0000']);
        }
        $orders[] = $order;
    }

    return compact('owner', 'org', 'warehouses', 'variants', 'requests', 'orders');
};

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
    $w = $world("T{$round}");
    [$first, $second] = $w['warehouses'];
    [$a, $b] = $w['variants'];
    $jobs = [];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'transfer', 'user' => $w['owner']->id, 'target' => $w['org']->id,
            'extra' => $i % 2 === 0 ? "{$first->id}:{$second->id}:{$a->id},{$b->id}" : "{$second->id}:{$first->id}:{$b->id},{$a->id}"];
        $jobs[] = ['child' => 'receive', 'user' => $w['owner']->id, 'target' => $w['requests'][$i]->id];
        $jobs[] = ['child' => 'confirm', 'user' => $w['owner']->id, 'target' => $w['orders'][$i]->id];
    }
    $results = $launch($jobs);
    $errors = [...$unexpected($results), ...$stockErrors($w['org'])];
    $total = (float) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->sum('on_hand');
    $total === 80.0 || $errors[] = "stock not conserved: {$total} on hand, expected 80";
    $won = array_count_values(array_column(array_column(array_filter($results, fn (array $x) => $x['r']['ok']), 'job'), 'child'));
    $report(sprintf('#%d succeeded: %d transfers, %d receipts, %d confirmations', $round, $won['transfer'] ?? 0, $won['receive'] ?? 0, $won['confirm'] ?? 0), $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
