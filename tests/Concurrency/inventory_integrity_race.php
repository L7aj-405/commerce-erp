<?php

/**
 * MySQL concurrency regression for the 2026-11-28 inventory integrity incidents.
 *
 *   php tests/Concurrency/inventory_integrity_race.php [--sessions=4] [--rounds=2] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round:
 *
 *   A. N sessions release the same orphan reservation: exactly one wins, reserved drops once, on hand unchanged.
 *   B. N sessions create a return (distinct operation ids) for the same fully sold line: exactly one return.
 *   C. N sessions receive that return: one stock movement, on hand +1 once, nothing reserved.
 *
 * Pass also requires that InnoDB's deadlock counter did not move. Safety: local *_test / *_dev MySQL databases
 * only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\ReleaseOrphanReservationAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\FulfillSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Enums\SalesOrderSource;
use App\Models\CustomerReturn;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryReservationManager;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'target::', 'user::', 'start::']);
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

// ---------------------------------------------------------------- child
if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        $id = (int) $options['target'];
        $target = match ($options['child']) {
            'release' => InventoryReservation::query()->withoutGlobalScopes()->findOrFail($id),
            'create' => SalesOrder::query()->withoutGlobalScopes()->findOrFail($id),
            'receive' => CustomerReturn::query()->withoutGlobalScopes()->findOrFail($id),
        };
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'release' => app(ReleaseOrphanReservationAction::class)->execute($user, $target->organization, $target, 'race'),
            'create' => app(CreateCustomerReturnAction::class)->execute($user, $target, [['sales_order_line_id' => $target->lines()->value('id'), 'quantity' => '1']], 'race', 'restock', (string) Str::uuid()),
            'receive' => app(ReceiveCustomerReturnAction::class)->execute($user, $target),
        };
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'class' => class_basename($e), 'message' => Str::limit($e->getMessage().' '.json_encode(method_exists($e, 'errors') ? $e->errors() : ''), 300)]);
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$sessions = max(2, (int) ($options['sessions'] ?? 4));
$rounds = max(1, (int) ($options['rounds'] ?? 2));

/** @return array{User, Organization, Warehouse, ProductVariant} */
$world = function (string $label): array {
    $owner = new User;
    $owner->name = "Integrity race {$label}";
    $owner->email = 'integ-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, "Integrity race {$label}");
    $org->settings = array_replace($org->settings ?? [], ['return_policy' => [
        'enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true,
        'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock',
    ]]);
    $org->save();
    $store = app(StoreCreator::class)->create($owner, $org, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $org->id;
    $owner->active_store_id = $store->id;
    $owner->save();
    $w = new Warehouse;
    $w->organization_id = $org->id;
    $w->name = 'Showroom';
    $w->code = 'MAIN';
    $w->status = 'active';
    $w->save();
    $product = new Product;
    $product->organization_id = $org->id;
    $product->name = 'USB microphone';
    $product->status = 'active';
    $product->save();
    $variant = new ProductVariant;
    $variant->organization_id = $org->id;
    $variant->product_id = $product->id;
    $variant->sku = 'INTEG-RACE';
    $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
    $variant->status = 'active';
    $variant->save();
    app(OpeningStockAction::class)->execute($owner, $org, $w, $variant, '1.0000', 'race');

    return [$owner, $org, $w, $variant];
};

$launch = function (string $child, int $target, User $owner) use ($database, $sessions): array {
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $start = microtime(true) + 4.0;
    $procs = [];
    for ($i = 0; $i < $sessions; $i++) {
        $cmd = [PHP_BINARY, __FILE__, '--child='.$child, '--target='.$target, '--user='.$owner->id, '--start='.$start, '--database='.$database];
        $errFile = tempnam(sys_get_temp_dir(), 'ii');
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Could not start child process.');
        }
        $procs[] = [$proc, $pipes, $errFile];
    }
    $results = [];
    foreach ($procs as [$proc, $pipes, $errFile]) {
        $out = stream_get_contents($pipes[1]);
        proc_close($proc);
        $err = (string) @file_get_contents($errFile);
        @unlink($errFile);
        $results[] = json_decode(trim($out), true) ?? ['ok' => false, 'class' => 'ChildCrash', 'message' => Str::limit(trim($out.' '.$err), 300)];
    }

    return $results;
};
$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
$unexpected = fn (array $results): array => array_values(array_map(
    fn (array $r) => 'unexpected outcome (deadlock / timeout / other): '.json_encode($r),
    array_filter($results, fn (array $r) => ! $r['ok'] && $r['class'] !== 'ValidationException'),
));
$wins = fn (array $results): int => count(array_filter($results, fn (array $r) => $r['ok']));
$balance = fn (Organization $org): array => (array) DB::table('inventory_balances')->where('organization_id', $org->id)
    ->selectRaw('CAST(on_hand AS CHAR) as on_hand, CAST(reserved AS CHAR) as reserved')->first();

echo "Inventory-integrity race on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} sessions\n";
$before = $deadlocks();
$failures = 0;
$report = function (string $label, array $errors) use (&$failures): void {
    printf("  %-52s %s\n", $label, $errors === [] ? 'PASS' : 'FAIL');
    foreach ($errors as $error) {
        echo "      x {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
};

for ($round = 1; $round <= $rounds; $round++) {
    [$owner, $org, $w, $variant] = $world("A{$round}");
    $orphan = app(InventoryReservationManager::class)->reserve($owner, $org, $w, $variant, '1.0000', SalesOrderProcurement::class, 999999999);
    $results = $launch('release', $orphan->id, $owner);
    $errors = $unexpected($results);
    $wins($results) === 1 || $errors[] = 'expected exactly 1 release, got '.$wins($results);
    $balance($org) === ['on_hand' => '1.0000', 'reserved' => '0.0000'] || $errors[] = 'balance '.json_encode($balance($org));
    $report("A#{$round} {$sessions} releases of one orphan", $errors);

    [$owner, $org, $w, $variant] = $world("B{$round}");
    $order = app(CreateSalesOrderAction::class)->execute($owner, $org, $org->stores()->firstOrFail(),
        ['customer_id' => null, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null], SalesOrderSource::Pos);
    $order->pos_warehouse_id = $w->id;
    $order->pos_fulfillment_mode = 'pickup';
    $order->save();
    app(SaveSalesOrderLineAction::class)->execute($owner, $order->fresh(), ['line_type' => 'catalog', 'product_variant_id' => $variant->id,
        'warehouse_id' => $w->id, 'quantity' => '1.0000', 'discount_type' => 'none', 'discount_value' => '0.0000']);
    app(ConfirmSalesOrderAction::class)->execute($owner, $order->fresh());
    app(FulfillSalesOrderAction::class)->execute($owner, $order->fresh());
    $results = $launch('create', $order->id, $owner);
    $errors = $unexpected($results);
    $returns = DB::table('customer_returns')->where('organization_id', $org->id)->pluck('id');
    $returns->count() === 1 || $errors[] = "expected exactly 1 return, got {$returns->count()}";
    $report("B#{$round} {$sessions} returns of one sold unit", $errors);

    $results = $launch('receive', (int) $returns->first(), $owner);
    $errors = $unexpected($results);
    DB::table('inventory_movements')->where('organization_id', $org->id)->where('movement_type', 'customer_return')->count() === 1 || $errors[] = 'expected exactly one return movement';
    $balance($org) === ['on_hand' => '1.0000', 'reserved' => '0.0000'] || $errors[] = 'balance '.json_encode($balance($org));
    $report("C#{$round} {$sessions} receptions of one return", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
