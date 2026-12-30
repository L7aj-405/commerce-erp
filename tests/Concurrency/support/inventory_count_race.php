<?php

/**
 * INV-01: shared harness of the inventory count race scripts (separate PHP processes, one start barrier).
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a database migrated
 * through the INV-01 migrations.
 *
 * The including script sets $script (its own path) and $options, and receives: $launch, $world, $member, $unexpected,
 * $deadlocks, $report, $finish.
 */

use App\Actions\Inventory\OpeningStockAction;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreMembership;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 3);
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

$newUser = function (string $label): User {
    $user = new User;
    $user->name = "Count race {$label}";
    $user->email = 'count-'.Str::lower(Str::random(12)).'@race.local';
    $user->password = 'race-not-a-login';
    $user->email_verified_at = now();
    $user->save();

    return $user;
};

/** @return array{owner: User, org: Organization, store: Store, warehouse: Warehouse, variant: ProductVariant} 10 on hand at 10.00 */
$world = function (string $label) use ($newUser): array {
    $owner = $newUser($label);
    $org = app(OrganizationCreator::class)->create($owner, "Count race {$label}");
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
    $variant->sku = 'CNT-'.Str::upper(Str::random(8));
    $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
    $variant->status = 'active';
    $variant->save();
    app(OpeningStockAction::class)->execute($owner, $org, $warehouse, $variant, '10.0000', 'race', null, '10');

    return compact('owner', 'org', 'store', 'warehouse', 'variant');
};

/** A distinct member of the organisation and store holding only the given permissions. */
$member = function (Organization $org, Store $store, array $keys) use ($newUser): User {
    $user = $newUser('member');
    $role = new Role;
    $role->organization_id = $org->id;
    $role->name = 'Race counter';
    $role->slug = 'race-count-'.Str::lower(Str::random(8));
    $role->is_system = false;
    $role->save();
    $permissions = Permission::query()->whereIn('key', $keys)->get();
    if ($permissions->count() !== count($keys)) {
        throw new RuntimeException('Missing inventory count permissions: migrate the database first.');
    }
    $role->permissions()->attach($permissions->mapWithKeys(
        fn (Permission $permission) => [$permission->getKey() => ['organization_id' => $org->id]],
    )->all());
    $membership = new OrganizationMembership;
    $membership->organization_id = $org->id;
    $membership->user_id = $user->id;
    $membership->role_id = $role->id;
    $membership->status = 'active';
    $membership->save();
    $storeMembership = new StoreMembership;
    $storeMembership->organization_id = $org->id;
    $storeMembership->store_id = $store->id;
    $storeMembership->user_id = $user->id;
    $storeMembership->save();
    $user->active_organization_id = $org->id;
    $user->active_store_id = $store->id;
    $user->save();

    return $user;
};

/** Jobs are {child, user, target, extra?, delay?}; every child waits for the same barrier (plus its own delay). */
$launch = function (array $jobs) use ($database, $script): array {
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $start = microtime(true) + 4.0;
    $procs = [];
    foreach ($jobs as $job) {
        $cmd = [PHP_BINARY, $script, '--child='.$job['child'], '--user='.$job['user'], '--target='.$job['target'],
            '--start='.($start + ($job['delay'] ?? 0.0)), '--database='.$database];
        if (isset($job['extra'])) {
            $cmd[] = '--extra='.$job['extra'];
        }
        $errFile = tempnam(sys_get_temp_dir(), 'cnt');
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

$failures = 0;
$report = function (string $label, array $errors) use (&$failures): void {
    printf("  %-56s %s\n", $label, $errors === [] ? 'PASS' : 'FAIL');
    foreach ($errors as $error) {
        echo "      x {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
};

$before = isset($options['child']) ? 0 : $deadlocks();
$finish = function () use (&$failures, $before, $deadlocks): never {
    $delta = $deadlocks() - $before;
    echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
    if ($delta > 0) {
        $failures++;
    }
    echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
    exit($failures === 0 ? 0 : 1);
};
