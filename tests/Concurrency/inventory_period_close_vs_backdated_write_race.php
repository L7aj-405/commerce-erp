<?php

/**
 * INV-02 (INV-H5): an inventory period closing of day D runs against a goods receipt dated D.
 *
 *   php tests/Concurrency/inventory_period_close_vs_backdated_write_race.php [--rounds=4] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: 4 units received on D-1,
 * then at once the closing of D (yesterday), a receipt of 3 dated D and a control adjustment dated today.
 *
 * Invariants: the closing and today's adjustment succeed; the backdated receipt either commits first and is in the
 * snapshot (7) or is refused and leaves nothing (4) — never a write dated <= D that is missing from the snapshot; the
 * snapshot (quantity and value) equals the as-of recomputation afterwards; no exception other than ValidationException;
 * InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\Receipts\PostGoodsReceiptAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Enums\InventoryMovementType;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\History\InventoryHistoryService;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['rounds::', 'database::', 'child::', 'user::', 'target::', 'extra::', 'start::']);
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
        $parts = explode(':', $options['extra']);
        $wait = function () use ($options): void {
            while (microtime(true) < (float) $options['start']) {
                usleep(100);
            }
        };
        if ($options['child'] === 'close') {
            $org = Organization::query()->findOrFail((int) $options['target']);
            $wait();
            app(ManageInventoryPeriodAction::class)->close($user, $org, $parts[0]);
        } elseif ($options['child'] === 'receive') {
            $po = PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $parts[1]);
            $wait();
            app(PostGoodsReceiptAction::class)->execute($user, $po, $warehouse, [
                'client_operation_id' => (string) Str::uuid(), 'received_on' => $parts[0],
                'lines' => [['purchase_order_line_id' => (int) $parts[2], 'accepted_quantity' => '3']],
            ]);
        } else {
            $org = Organization::query()->findOrFail((int) $options['target']);
            $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $parts[1]);
            $variant = ProductVariant::query()->withoutGlobalScopes()->findOrFail((int) $parts[2]);
            $wait();
            app(AdjustInventoryAction::class)->execute($user, $org, $warehouse, $variant, InventoryMovementType::AdjustmentIn, '1', 'race');
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$rounds = max(1, (int) ($options['rounds'] ?? 4));

/** A fresh organisation, warehouse, article and ordered purchase-order line of 10 at 10.00, 4 of them received on D-1. */
$world = function (string $label, string $before): array {
    $owner = new User;
    $owner->name = "INV period race {$label}";
    $owner->email = 'inv-period-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, "INV period race {$label}");
    $store = app(StoreCreator::class)->create($owner, $org, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $org->id;
    $owner->active_store_id = $store->id;
    $owner->save();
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
    $variant->sku = 'PER-'.Str::upper(Str::random(8));
    $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
    $variant->status = 'active';
    $variant->save();
    $supplier = new Supplier;
    $supplier->organization_id = $org->id;
    $supplier->name = 'MIFA';
    $supplier->active = true;
    $supplier->save();
    $po = app(CreatePurchaseOrderAction::class)->execute($owner, $org, ['store_id' => $store->id, 'supplier_id' => $supplier->id,
        'lines' => [['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '10', 'unit_price' => '10', 'tax_rate' => '0']]]);
    app(SubmitPurchaseOrderAction::class)->execute($owner, PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id));
    $poLine = PurchaseOrderLine::query()->withoutGlobalScopes()->where('purchase_order_id', $po->id)->sole();
    app(PostGoodsReceiptAction::class)->execute($owner, PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id), $warehouse, [
        'received_on' => $before, 'lines' => [['purchase_order_line_id' => $poLine->id, 'accepted_quantity' => '4']],
    ]);

    return compact('owner', 'org', 'store', 'warehouse', 'variant', 'po', 'poLine');
};

/** Jobs are {child, user, target, extra, delay?}; every child waits for the same barrier (plus its own delay). */
$launch = function (array $jobs) use ($database): array {
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $start = microtime(true) + 4.0;
    $procs = [];
    foreach ($jobs as $job) {
        $cmd = [PHP_BINARY, __FILE__, '--child='.$job['child'], '--user='.$job['user'], '--target='.$job['target'],
            '--extra='.$job['extra'], '--start='.($start + ($job['delay'] ?? 0.0)), '--database='.$database];
        $errFile = tempnam(sys_get_temp_dir(), 'inv');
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
        $results[$job['child']] = json_decode(trim($out), true) ?? ['ok' => false, 'class' => 'ChildCrash', 'message' => Str::limit(trim($out.' '.$err), 300)];
    }

    return $results;
};
$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');

echo "Period closing vs backdated receipt on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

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
    $day = now()->subDay()->toDateString();
    $w = $world("R{$round}", now()->subDays(2)->toDateString());
    // Alternate the head start so both serialisation orders are exercised.
    [$closeDelay, $receiveDelay] = [[0.0, 0.0], [0.05, 0.0], [0.0, 0.05], [0.0, 0.01]][($round - 1) % 4];
    $extra = $day.':'.$w['warehouse']->id.':';
    $results = $launch([
        ['child' => 'close', 'user' => $w['owner']->id, 'target' => $w['org']->id, 'extra' => $extra.$w['variant']->id, 'delay' => $closeDelay],
        ['child' => 'receive', 'user' => $w['owner']->id, 'target' => $w['po']->id, 'extra' => $extra.$w['poLine']->id, 'delay' => $receiveDelay],
        ['child' => 'adjust', 'user' => $w['owner']->id, 'target' => $w['org']->id, 'extra' => $extra.$w['variant']->id, 'delay' => 0.02],
    ]);

    $errors = [];
    foreach ($results as $child => $r) {
        if (! $r['ok'] && ($child !== 'receive' || $r['class'] !== 'ValidationException')) {
            $errors[] = "{$child}: unexpected outcome (deadlock / timeout / other): ".json_encode($r);
        }
    }
    $expected = $results['receive']['ok'] ? '7' : '4';
    $orgId = (int) $w['org']->id;
    $history = app(InventoryHistoryService::class);
    $closure = DB::table('inventory_period_closures')->where('organization_id', $orgId)->first();
    if ($closure === null) {
        $errors[] = 'no closing was recorded';
    } else {
        $rows = DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->get();
        $quantity = (string) ($rows->whereNotNull('warehouse_id')->first()->quantity ?? '0');
        $value = (string) ($rows->whereNull('warehouse_id')->first()->value ?? '0');
        $asOf = (string) ($history->quantitiesAsOf($orgId, $day)[$w['warehouse']->id.':'.$w['variant']->id] ?? '0');
        $asOfValue = (string) ($history->valuationAsOf($orgId, $day, [(int) $w['variant']->id])[$w['variant']->id]['value'] ?? '0');
        bccomp($quantity, $asOf, 4) === 0 || $errors[] = "snapshot quantity {$quantity} differs from as-of {$asOf}: a write dated <= D is missing";
        bccomp($quantity, $expected, 4) === 0 || $errors[] = "snapshot quantity {$quantity}, expected {$expected}";
        bccomp($value, $asOfValue, 4) === 0 || $errors[] = "snapshot value {$value} differs from as-of {$asOfValue}";
        bccomp($value, bcmul($expected, '10', 4), 4) === 0 || $errors[] = "snapshot value {$value}, expected ".bcmul($expected, '10', 4);
    }
    $lock = (string) DB::table('inventory_period_locks')->where('organization_id', $orgId)->value('closed_through');
    str_starts_with($lock, $day) || $errors[] = "closed_through {$lock}, expected {$day}";
    $onHand = (string) DB::table('inventory_balances')->where('organization_id', $orgId)->sum('on_hand');
    bccomp($onHand, bcadd($expected, '1', 4), 4) === 0 || $errors[] = "on_hand {$onHand}, expected ".bcadd($expected, '1', 4);
    $report("#{$round} closing vs receipt dated D (".($results['receive']['ok'] ? 'receipt first' : 'receipt refused').')', $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
