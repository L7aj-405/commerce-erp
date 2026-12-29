<?php

/**
 * PUR-05: two goods receipts posted at once on the same purchase-order line.
 *
 *   php tests/Concurrency/goods_receipt_double_posting_race.php [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: a placed stock purchase
 * order (one line of 10), then two sessions each posting a goods receipt with its own client_operation_id.
 *   - over-receipt: 7 + 7: exactly one succeeds, the other gets a ValidationException; received 7;
 *   - both fit: 5 + 5: both succeed; received 10, order received, numbers BR-000001 and BR-000002.
 *
 * Invariants: purchase-order line received = accepted on posted goods-receipt lines = supplier_receipt movements =
 * on_hand; goods-receipt numbers gap-free and distinct, no leftover draft; no exception other than ValidationException;
 * InnoDB deadlock counter unchanged.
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
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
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
        $target = PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        [$warehouseId, $lineId, $quantity] = explode(':', $options['extra']);
        $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $warehouseId);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        $receipt = app(PostGoodsReceiptAction::class)->execute($user, $target, $warehouse, [
            'client_operation_id' => (string) Str::uuid(),
            'lines' => [['purchase_order_line_id' => (int) $lineId, 'accepted_quantity' => $quantity]],
        ]);
        echo json_encode(['ok' => true, 'number' => $receipt->receipt_number]);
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

echo "Concurrent goods-receipt posting on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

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
    foreach (['7 + 7 on 10' => [7, 1, 'partially_received'], '5 + 5 on 10' => [5, 2, 'received']] as $label => [$quantity, $expectedWins, $expectedStatus]) {
        $w = $orderedLine("R{$round}");
        $job = ['child' => 'post', 'user' => $w['owner']->id, 'target' => $w['po']->id, 'extra' => $w['warehouse']->id.':'.$w['poLine']->id.':'.$quantity];
        $results = $launch([$job, $job]);
        $errors = $unexpected($results);
        $wins = count(array_filter($results, fn (array $x) => $x['r']['ok']));
        $wins === $expectedWins || $errors[] = "expected {$expectedWins} receipt(s) to succeed, got {$wins}";

        $expected = (float) ($quantity * $expectedWins);
        $line = DB::table('purchase_order_lines')->where('id', $w['poLine']->id)->first();
        $status = DB::table('purchase_orders')->where('id', $w['po']->id)->value('status');
        $receipts = DB::table('goods_receipts')->where('organization_id', $w['org']->id)->orderBy('receipt_number')->get();
        $accepted = (float) DB::table('goods_receipt_lines')
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_lines.goods_receipt_id')
            ->where('goods_receipts.organization_id', $w['org']->id)->where('goods_receipts.status', 'posted')
            ->sum('goods_receipt_lines.accepted_quantity');
        $moved = (float) DB::table('inventory_movements')->where('organization_id', $w['org']->id)->where('movement_type', 'supplier_receipt')->sum('quantity');
        $onHand = (float) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->sum('on_hand');

        ((float) $line->received_quantity === $expected && $accepted === $expected && $moved === $expected && $onHand === $expected)
            || $errors[] = "quantities diverge: expected {$expected}, line {$line->received_quantity}, receipt lines {$accepted}, movements {$moved}, on_hand {$onHand}";
        $status === $expectedStatus || $errors[] = "purchase order status {$status}, expected {$expectedStatus}";
        $numbers = $receipts->pluck('receipt_number')->all();
        $wanted = array_map(fn (int $n) => 'BR-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), range(1, $expectedWins));
        $numbers === $wanted || $errors[] = 'goods-receipt numbers: '.implode(',', $numbers).', expected '.implode(',', $wanted);
        $receipts->every(fn ($receipt) => $receipt->status === 'posted') || $errors[] = 'a goods receipt is not posted';
        $report("#{$round} two goods receipts {$label}", $errors);
    }
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
