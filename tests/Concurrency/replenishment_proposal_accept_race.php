<?php

/**
 * PUR-03 T05: one replenishment proposal accepted N times at once, then the resulting request converted N times at once.
 *
 *   php tests/Concurrency/replenishment_proposal_accept_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier per phase. Each round: a min 5 / max 20
 * rule with a preferred supplier. Phase 1: N acceptances of the same rule. Phase 2: N conversions of the created request.
 *
 * Invariants: exactly one acceptance succeeds (one request, one line); exactly one conversion creates a draft purchase order
 * (the others are no-ops); one purchase-order line for the request line, linked once; request converted; one audit row per
 * step; no exception other than ValidationException; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\ConvertPurchaseRequestAction;
use App\Actions\Procurement\CreatePurchaseRequestAction;
use App\Actions\Procurement\SaveReplenishmentRuleAction;
use App\Models\InventoryReplenishmentRule;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseRequest;
use App\Models\Store;
use App\Models\Supplier;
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
        $target = $options['child'] === 'accept'
            ? InventoryReplenishmentRule::query()->withoutGlobalScopes()->findOrFail((int) $options['target'])
            : PurchaseRequest::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        $organization = Organization::query()->findOrFail($target->organization_id);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        $created = match ($options['child']) {
            'accept' => app(CreatePurchaseRequestAction::class)->execute($user, $organization, ['store_id' => $user->active_store_id,
                'source' => 'reorder', 'lines' => [['product_variant_id' => $target->product_variant_id, 'warehouse_id' => $target->warehouse_id,
                    'quantity' => '20', 'suggested_supplier_id' => $target->preferred_supplier_id, 'replenishment_rule_id' => $target->id]]]) ? 1 : 0,
            'convert' => app(ConvertPurchaseRequestAction::class)->execute($user, $target)->count(),
        };
        echo json_encode(['ok' => true, 'created' => $created]);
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

echo "Replenishment proposal accepted and converted concurrently on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} buyers\n";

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
    $w = $world("R{$round}");
    $rule = app(SaveReplenishmentRuleAction::class)->execute($w['owner'], $w['org'], ['warehouse_id' => $w['warehouse']->id,
        'product_variant_id' => $w['variant']->id, 'min_quantity' => '5', 'max_quantity' => '20', 'preferred_supplier_id' => $w['supplier']->id]);
    $count = fn (string $table): int => DB::table($table)->where('organization_id', $w['org']->id)->count();
    $audits = fn (string $event): int => DB::table('audit_logs')->where('organization_id', $w['org']->id)->where('event', $event)->count();

    $results = $launch(array_fill(0, $sessions, ['child' => 'accept', 'user' => $w['owner']->id, 'target' => $rule->id]));
    $errors = $unexpected($results);
    $wins = count(array_filter($results, fn (array $x) => $x['r']['ok']));
    $wins === 1 || $errors[] = "expected exactly one acceptance to succeed, got {$wins}";
    [$requests, $requestLines, $createdAudits] = [$count('purchase_requests'), $count('purchase_request_lines'), $audits('purchase_request.created')];
    ($requests === 1 && $requestLines === 1 && $createdAudits === 1)
        || $errors[] = "expected one request, line and audit row, got {$requests}, {$requestLines}, {$createdAudits}";
    $report("#{$round} {$sessions} acceptances of one proposal", $errors);

    $requestId = (int) DB::table('purchase_requests')->where('organization_id', $w['org']->id)->value('id');
    if ($requestId === 0) {
        $report("#{$round} conversion", ['no purchase request to convert']);

        continue;
    }
    $results = $launch(array_fill(0, $sessions, ['child' => 'convert', 'user' => $w['owner']->id, 'target' => $requestId]));
    $errors = $unexpected($results);
    $creators = count(array_filter($results, fn (array $x) => $x['r']['ok'] && $x['r']['created'] > 0));
    $creators === 1 || $errors[] = "expected exactly one conversion to create a purchase order, got {$creators}";
    $requestLine = DB::table('purchase_request_lines')->where('purchase_request_id', $requestId)->orderBy('id')->first();
    $poLines = DB::table('purchase_order_lines')->where('organization_id', $w['org']->id)->get();
    $orders = DB::table('purchase_orders')->where('organization_id', $w['org']->id)->get();
    $status = DB::table('purchase_requests')->where('id', $requestId)->value('status');
    $convertedAudits = $audits('purchase_request.converted');

    $poLines->count() === 1 || $errors[] = "expected one purchase-order line for the request line, got {$poLines->count()}";
    ($orders->count() === 1 && $orders->first()->status === 'draft') || $errors[] = "expected one draft purchase order, got {$orders->count()}";
    ($poLines->count() === 1 && (int) $requestLine->purchase_order_line_id === (int) $poLines->first()->id)
        || $errors[] = "request line is linked to {$requestLine->purchase_order_line_id}, not to the only purchase-order line";
    $status === 'converted' || $errors[] = "request status {$status}, expected converted";
    $convertedAudits === 1 || $errors[] = "expected one conversion audit row, got {$convertedAudits}";
    $report("#{$round} {$sessions} conversions of one request", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
