<?php

/**
 * PUR-04: purchase-order revisions issued while goods are received and a price changes.
 *
 *   php tests/Concurrency/purchase_order_revision_vs_receipt_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: a placed stock purchase
 * order (one line of 3 at 10; placement issues revision 1). Sessions: N receivers of 1 unit, one session changing the price
 * to 12 then issuing a revision, one session issuing a revision (either issue may be refused: nothing changed).
 *
 * Invariants: revisions numbered 1..k without gap or duplicate, purchase_orders.current_revision = max; one audit row per
 * revision after placement; the price change succeeds and exactly one revision follows it (k = 2, last snapshot at the
 * stored price, revision 1 still at 10); receipts = received quantity = movements = on_hand; snapshots hold no received
 * quantity; no exception other than ValidationException; InnoDB deadlock counter unchanged.
 *
 * The PDF renderer is faked in the children so the race measures locking, not rendering.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\IssuePurchaseOrderRevisionAction;
use App\Actions\Procurement\ReceivePurchaseOrderStockLineAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Actions\Procurement\UpdatePurchaseOrderLinePriceAction;
use App\Contracts\PdfGenerator;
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
        app()->bind(PdfGenerator::class, fn () => new class implements PdfGenerator
        {
            public function generate(string $html, array $options = []): string
            {
                return '%PDF-race';
            }
        });
        $user = User::query()->findOrFail((int) $options['user']);
        $target = PurchaseOrder::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        $extra = explode(':', $options['extra'] ?? '');
        $warehouse = $options['child'] === 'receive' ? Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $extra[0]) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        if ($options['child'] === 'receive') {
            app(ReceivePurchaseOrderStockLineAction::class)->execute($user, $target, (int) $extra[1], $warehouse,
                ['quantity' => '1', 'client_operation_id' => (string) Str::uuid()]);
        } elseif ($options['child'] === 'issue') {
            app(IssuePurchaseOrderRevisionAction::class)->execute($user, $target, 'race');
        } else {
            app(UpdatePurchaseOrderLinePriceAction::class)->execute($user, $target, (int) $extra[1], ['unit_price' => '12', 'expected_unit_price' => '10']);
            try {
                app(IssuePurchaseOrderRevisionAction::class)->execute($user, $target, 'nouveau prix');
            } catch (ValidationException) {
                // the other session already issued the revision carrying the new price
            }
        }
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
        'lines' => [['product_variant_id' => $w['variant']->id, 'demand_type' => 'stock', 'quantity' => '3', 'unit_price' => '10', 'tax_rate' => '0']]]);
    app(SubmitPurchaseOrderAction::class)->execute($w['owner'], PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id));
    $status = DB::table('purchase_orders')->where('id', $po->id)->value('status');
    if ($status !== 'ordered') {
        throw new RuntimeException("Setup: expected an ordered purchase order, got {$status}.");
    }
    $poLine = PurchaseOrderLine::query()->withoutGlobalScopes()->where('purchase_order_id', $po->id)->sole();

    return [...$w, 'po' => $po, 'poLine' => $poLine];
};

/** Whether any key of the snapshot, at any depth, mentions a received quantity. */
$mentionsReceipts = function (array $snapshot) use (&$mentionsReceipts): bool {
    foreach ($snapshot as $key => $value) {
        if (str_contains((string) $key, 'received') || (is_array($value) && $mentionsReceipts($value))) {
            return true;
        }
    }

    return false;
};

echo "Purchase-order revisions vs receipts and price change on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} receivers\n";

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
    $job = ['user' => $w['owner']->id, 'target' => $w['po']->id, 'extra' => $w['warehouse']->id.':'.$w['poLine']->id];
    $jobs = [['child' => 'reprice', ...$job], ['child' => 'issue', ...$job]];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'receive', ...$job];
    }
    $results = $launch($jobs);
    $errors = $unexpected($results);
    $results[0]['r']['ok'] || $errors[] = 'the price change failed: '.json_encode($results[0]['r']);
    $wins = count(array_filter($results, fn (array $x) => $x['job']['child'] === 'receive' && $x['r']['ok']));
    $wins === min($sessions, 3) || $errors[] = 'expected '.min($sessions, 3)." receipts to succeed, got {$wins}";

    $po = DB::table('purchase_orders')->where('id', $w['po']->id)->first();
    $line = DB::table('purchase_order_lines')->where('id', $w['poLine']->id)->first();
    $revisions = DB::table('purchase_order_revisions')->where('purchase_order_id', $w['po']->id)->orderBy('revision_number')->get();
    $numbers = $revisions->pluck('revision_number')->map(fn ($n) => (int) $n)->all();
    $snapshots = $revisions->map(fn ($revision) => json_decode($revision->snapshot, true))->all();
    $audits = DB::table('audit_logs')->where('organization_id', $w['org']->id)->where('event', 'purchase_order.revision_issued')->count();

    ($numbers !== [] && $numbers === range(1, count($numbers))) || $errors[] = 'revision numbers are not 1..k: '.implode(',', $numbers);
    (int) $po->current_revision === (int) max([0, ...$numbers]) || $errors[] = "current_revision {$po->current_revision} is not the last revision";
    count($numbers) === 2 || $errors[] = 'expected placement and one revision for the new price, got '.count($numbers);
    $audits === count($numbers) || $errors[] = "expected one audit row per revision, got {$audits}";
    (float) $line->unit_price === 12.0 || $errors[] = "stored price {$line->unit_price}, expected 12";
    $last = $snapshots === [] ? null : $snapshots[count($snapshots) - 1];
    (float) ($last['lines'][0]['unit_price'] ?? -1) === (float) $line->unit_price || $errors[] = 'the last revision does not carry the stored price';
    (float) ($snapshots[0]['lines'][0]['unit_price'] ?? -1) === 10.0 || $errors[] = 'revision 1 no longer carries the placement price';
    foreach ($snapshots as $index => $snapshot) {
        ! $mentionsReceipts($snapshot) || $errors[] = 'snapshot of revision '.($index + 1).' holds a received quantity';
    }

    $receipts = (float) DB::table('procurement_receipts')->where('purchase_order_line_id', $w['poLine']->id)->sum('quantity');
    $moved = (float) DB::table('inventory_movements')->where('organization_id', $w['org']->id)->sum('quantity');
    $onHand = (float) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->sum('on_hand');
    $expected = (float) $wins;
    ($receipts === $expected && (float) $line->received_quantity === $expected && $moved === $expected && $onHand === $expected)
        || $errors[] = "quantities diverge: wins {$wins}, receipts {$receipts}, line {$line->received_quantity}, movements {$moved}, on_hand {$onHand}";
    $report("#{$round} {$sessions} receivers vs price change and revisions (".count($numbers).' revisions)', $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
