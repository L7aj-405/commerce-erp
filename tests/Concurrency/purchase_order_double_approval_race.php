<?php

/**
 * PUR-03 (D-A4): several approvers decide one purchase order at the same time.
 *
 *   php tests/Concurrency/purchase_order_double_approval_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: a submitted stock purchase
 * order (total 100, threshold 10, pending approval) and N distinct approvers approving it; odd rounds add one more approver
 * who rejects it.
 *
 * Invariants: exactly one decision succeeds (one approval or the rejection); the final status matches the winner (ordered,
 * or draft after a rejection); exactly one purchase_order.approved or purchase_order.rejected audit row; no exception other
 * than ValidationException; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\CreatePurchaseOrderAction;
use App\Actions\Procurement\DecidePurchaseOrderApprovalAction;
use App\Actions\Procurement\SubmitPurchaseOrderAction;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreMembership;
use App\Models\Supplier;
use App\Models\User;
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
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'approve' => app(DecidePurchaseOrderApprovalAction::class)->approve($user, $target),
            'reject' => app(DecidePurchaseOrderApprovalAction::class)->reject($user, $target, 'race'),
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
/** A distinct member of the organisation and the store holding only procurement.view and procurement.approve. */
$approver = function (Organization $org, Store $store): User {
    $user = new User;
    $user->name = 'PUR race approver';
    $user->email = 'pur-'.Str::lower(Str::random(12)).'@race.local';
    $user->password = 'race-not-a-login';
    $user->email_verified_at = now();
    $user->save();

    $role = new Role;
    $role->organization_id = $org->id;
    $role->name = 'Race approver';
    $role->slug = 'race-approver-'.Str::lower(Str::random(8));
    $role->is_system = false;
    $role->save();
    $permissions = Permission::query()->whereIn('key', ['procurement.view', 'procurement.approve'])->get();
    if ($permissions->count() !== 2) {
        throw new RuntimeException('Missing procurement permissions: migrate the database first.');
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
/** A submitted stock purchase order of total 100 above the threshold of 10, created by the owner. */
$pendingOrder = function (string $label) use ($tenant): array {
    [$owner, $org, $store] = $tenant($label);
    DB::table('organizations')->where('id', $org->id)->update(['purchase_approval_threshold' => '10']);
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

    $po = app(CreatePurchaseOrderAction::class)->execute($owner, $org->fresh(), ['store_id' => $store->id, 'supplier_id' => $supplier->id,
        'lines' => [['product_variant_id' => $variant->id, 'demand_type' => 'stock', 'quantity' => '1', 'unit_price' => '100', 'tax_rate' => '0']]]);
    app(SubmitPurchaseOrderAction::class)->execute($owner, PurchaseOrder::query()->withoutGlobalScopes()->findOrFail($po->id));
    $status = DB::table('purchase_orders')->where('id', $po->id)->value('status');
    if ($status !== 'pending_approval') {
        throw new RuntimeException("Setup: expected a pending_approval purchase order, got {$status}.");
    }

    return compact('owner', 'org', 'store', 'po');
};

echo "Concurrent purchase-order decisions on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} approvers\n";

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
    $w = $pendingOrder("R{$round}");
    $withReject = $round % 2 === 1;
    $jobs = [];
    if ($withReject) {
        $jobs[] = ['child' => 'reject', 'user' => $approver($w['org'], $w['store'])->id, 'target' => $w['po']->id];
    }
    for ($i = 0; $i < $sessions; $i++) {
        // Every other rejecting round delays the approvers slightly so the rejection can also win.
        $jobs[] = ['child' => 'approve', 'user' => $approver($w['org'], $w['store'])->id, 'target' => $w['po']->id,
            'delay' => $round % 4 === 3 ? 0.05 : 0.0];
    }
    $results = $launch($jobs);
    $errors = $unexpected($results);
    $winners = array_values(array_filter($results, fn (array $x) => $x['r']['ok']));
    $po = DB::table('purchase_orders')->where('id', $w['po']->id)->first();
    $audits = fn (string $event): int => DB::table('audit_logs')->where('organization_id', $w['org']->id)->where('event', $event)->count();
    $approved = $audits('purchase_order.approved');
    $rejected = $audits('purchase_order.rejected');
    $ordered = $audits('purchase_order.ordered');

    count($winners) === 1 || $errors[] = 'expected exactly one decision to succeed, got '.count($winners);
    $approved + $rejected === 1 || $errors[] = "expected one decision audit row, got {$approved} approved and {$rejected} rejected";
    $winner = $winners[0]['job'] ?? null;
    if ($winner !== null && $winner['child'] === 'approve') {
        ($po->status === 'ordered' && (int) $po->approved_by_user_id === (int) $winner['user'] && $po->rejected_at === null)
            || $errors[] = "approval won but status {$po->status}, approved_by {$po->approved_by_user_id}, rejected_at {$po->rejected_at}";
        ($approved === 1 && $rejected === 0 && $ordered === 1) || $errors[] = "approval won but audit rows approved {$approved}, rejected {$rejected}, ordered {$ordered}";
    } elseif ($winner !== null) {
        ($po->status === 'draft' && (int) $po->rejected_by_user_id === (int) $winner['user'] && $po->approved_at === null)
            || $errors[] = "rejection won but status {$po->status}, rejected_by {$po->rejected_by_user_id}, approved_at {$po->approved_at}";
        ($rejected === 1 && $approved === 0 && $ordered === 0) || $errors[] = "rejection won but audit rows approved {$approved}, rejected {$rejected}, ordered {$ordered}";
    }
    $outcome = $winner === null ? 'no winner' : ($winner['child'] === 'approve' ? 'approval won' : 'rejection won');
    $report("#{$round} {$sessions} approvers".($withReject ? ' vs 1 rejecter' : '')." ({$outcome})", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
