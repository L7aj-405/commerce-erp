<?php

/**
 * MySQL concurrency regression for reserved-balance reconciliation.
 *
 *   php tests/Concurrency/reserved_balance_reconciliation_race.php [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round:
 *
 *   A. Two reconciliations of one stranded balance race reservation creation, release and consumption on it.
 *      Afterwards: reserved = sum of active reservations, on hand moved only by the consumption, one correction.
 *   B. Two Integrity Center applies of the same reviewed selection: each record is applied exactly once.
 *
 * Pass also requires that InnoDB's deadlock counter did not move. Safety: local *_test / *_dev MySQL databases
 * only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesOrderProcurement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\Integrity\InventoryIntegrityScanner;
use App\Services\Inventory\Integrity\InventoryReconciliationService;
use App\Services\InventoryReservationManager;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['rounds::', 'database::', 'child::', 'payload::', 'user::', 'org::', 'start::']);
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
        $organization = Organization::query()->findOrFail((int) $options['org']);
        $payload = json_decode(base64_decode((string) $options['payload']), true);
        $manager = app(InventoryReservationManager::class);
        $reservation = isset($payload['reservation']) ? InventoryReservation::query()->withoutGlobalScopes()->findOrFail($payload['reservation']) : null;
        $warehouse = isset($payload['warehouse']) ? Warehouse::query()->withoutGlobalScopes()->findOrFail($payload['warehouse']) : null;
        $variant = isset($payload['variant']) ? ProductVariant::query()->withoutGlobalScopes()->findOrFail($payload['variant']) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        $result = match ($options['child']) {
            'reconcile' => app(ReconcileReservedBalanceAction::class)->execute($user, $organization, $payload['balance'], 'race'),
            'reserve' => $manager->reserve($user, $organization, $warehouse, $variant, '1.0000')->getKey(),
            'release' => $manager->release($user, $organization, $reservation)->getKey(),
            'consume' => $manager->consume($user, $organization, $reservation)->getKey(),
            'apply' => array_column(app(InventoryReconciliationService::class)->apply($user, $organization, $payload['selection'], 'race'), 'status'),
        };
        echo json_encode(['ok' => true, 'result' => $result]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'class' => class_basename($e), 'message' => Str::limit($e->getMessage().' '.json_encode(method_exists($e, 'errors') ? $e->errors() : ''), 300)]);
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$rounds = max(1, (int) ($options['rounds'] ?? 3));

/** @return array{User, Organization, Warehouse, ProductVariant} */
$world = function (string $label): array {
    $owner = new User;
    $owner->name = "Reconciliation race {$label}";
    $owner->email = 'recon-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, "Reconciliation race {$label}");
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
    $variant->sku = 'RECON-RACE';
    $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
    $variant->status = 'active';
    $variant->save();
    app(OpeningStockAction::class)->execute($owner, $org, $w, $variant, '10.0000', 'race');

    return [$owner, $org, $w, $variant];
};

/** @param list<array{0:string,1:array<string,mixed>}> $children */
$launch = function (array $children, User $owner, Organization $org) use ($database): array {
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $start = microtime(true) + 4.0;
    $procs = [];
    foreach ($children as [$child, $payload]) {
        $cmd = [PHP_BINARY, __FILE__, '--child='.$child, '--payload='.base64_encode(json_encode($payload)), '--user='.$owner->id, '--org='.$org->id, '--start='.$start, '--database='.$database];
        $errFile = tempnam(sys_get_temp_dir(), 'rr');
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Could not start child process.');
        }
        $procs[] = [$child, $proc, $pipes, $errFile];
    }
    $results = [];
    foreach ($procs as [$child, $proc, $pipes, $errFile]) {
        $out = stream_get_contents($pipes[1]);
        proc_close($proc);
        $err = (string) @file_get_contents($errFile);
        @unlink($errFile);
        $results[] = ['child' => $child] + (json_decode(trim($out), true) ?? ['ok' => false, 'class' => 'ChildCrash', 'message' => Str::limit(trim($out.' '.$err), 300)]);
    }

    return $results;
};
$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
$stock = fn (Organization $org): array => (array) DB::table('inventory_balances')->where('organization_id', $org->id)
    ->selectRaw('CAST(on_hand AS CHAR) as on_hand, CAST(reserved AS CHAR) as reserved')->first();
$held = fn (Organization $org): string => (string) DB::table('inventory_reservations')->where('organization_id', $org->id)->where('status', 'active')
    ->selectRaw('CAST(COALESCE(SUM(quantity), 0) AS DECIMAL(19,4)) as q')->value('q');
$corrections = fn (Organization $org): int => DB::table('audit_logs')->where('organization_id', $org->id)->where('event', 'inventory.balance.reserved_reconciled')->count();

echo "Reserved-balance reconciliation race on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";
$before = $deadlocks();
$failures = 0;
$report = function (string $label, array $errors) use (&$failures): void {
    printf("  %-60s %s\n", $label, $errors === [] ? 'PASS' : 'FAIL');
    foreach ($errors as $error) {
        echo "      x {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
};
$manager = app(InventoryReservationManager::class);

for ($round = 1; $round <= $rounds; $round++) {
    [$owner, $org, $w, $variant] = $world("A{$round}");
    $toRelease = $manager->reserve($owner, $org, $w, $variant, '1.0000');
    $toConsume = $manager->reserve($owner, $org, $w, $variant, '1.0000');
    $lost = $manager->reserve($owner, $org, $w, $variant, '2.0000');
    DB::table('inventory_reservations')->where('id', $lost->id)->delete();
    $balanceId = (int) DB::table('inventory_balances')->where('organization_id', $org->id)->value('id');

    $results = $launch([
        ['reconcile', ['balance' => $balanceId]],
        ['reserve', ['warehouse' => $w->id, 'variant' => $variant->id]],
        ['release', ['reservation' => $toRelease->id]],
        ['reconcile', ['balance' => $balanceId]],
        ['consume', ['reservation' => $toConsume->id]],
        ['reserve', ['warehouse' => $w->id, 'variant' => $variant->id]],
    ], $owner, $org);
    $errors = array_values(array_map(fn (array $r) => 'unexpected outcome: '.json_encode($r), array_filter($results, fn (array $r) => ! $r['ok'])));
    $after = $stock($org);
    $after === ['on_hand' => '9.0000', 'reserved' => '2.0000'] || $errors[] = 'balance '.json_encode($after);
    $held($org) === $after['reserved'] || $errors[] = 'reserved differs from active holds '.$held($org);
    $corrections($org) === 1 || $errors[] = 'expected exactly 1 correction, got '.$corrections($org);
    $report("A#{$round} reconcile x2 vs reserve x2, release, consume", $errors);

    [$owner, $org, $w, $variant] = $world("B{$round}");
    $manager->reserve($owner, $org, $w, $variant, '1.0000', SalesOrderProcurement::class, 999999999);
    $lost = $manager->reserve($owner, $org, $w, $variant, '1.0000');
    DB::table('inventory_reservations')->where('id', $lost->id)->delete();
    $selection = app(InventoryIntegrityScanner::class)->scan($org->id)
        ->map(fn (array $a) => ['key' => $a['key'], 'fingerprint' => $a['fingerprint']])->values()->all();
    $results = $launch([['apply', ['selection' => $selection]], ['apply', ['selection' => $selection]]], $owner, $org);
    $errors = array_values(array_map(fn (array $r) => 'unexpected outcome: '.json_encode($r), array_filter($results, fn (array $r) => ! $r['ok'])));
    count($selection) === 2 || $errors[] = 'expected 2 anomalies, got '.count($selection);
    $statuses = array_merge(...array_map(fn (array $r) => $r['result'] ?? [], $results));
    $applied = count(array_filter($statuses, fn (string $s) => $s === 'applied'));
    $applied === 2 || $errors[] = 'expected each record applied exactly once: '.json_encode($statuses);
    in_array('failed', $statuses, true) && $errors[] = 'a record failed: '.json_encode($statuses);
    $stock($org) === ['on_hand' => '10.0000', 'reserved' => '0.0000'] || $errors[] = 'balance '.json_encode($stock($org));
    $report("B#{$round} two applies of the same reviewed selection", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
