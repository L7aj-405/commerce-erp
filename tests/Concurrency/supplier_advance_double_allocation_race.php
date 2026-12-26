<?php

/**
 * PUR-08: one supplier advance allocated concurrently (T06 race "one advance allocated to two invoices").
 *
 *   php tests/Concurrency/supplier_advance_double_allocation_race.php [--rounds=4] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes, one start barrier. Each round runs three scenarios on an advance of 100 (posted,
 * nothing allocated) and supplier obligations of 80:
 *   a) allocate 80 to obligation A vs 80 to obligation B (together 160 > 100): exactly one succeeds;
 *   b) allocate 50 to A vs 50 to B (together exactly 100): both succeed;
 *   c) allocate 80 of the advance to A vs a cash payment of 80 on A (A is 80): exactly one succeeds.
 * Odd rounds delay the second child, even rounds the first.
 *
 * Invariants: Σ allocations of the advance <= its amount; per obligation posted cash + active credit <= planned; refusals are
 * clean ValidationException business messages; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every scenario creates its own organization. Requires a database migrated
 * through the PUR-08 migration.
 */

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Finance\Suppliers\ManageSupplierAdvanceAction;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use App\Support\BusinessTime;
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
        [$obligationId, $sourceId, $amount, $storeId, $supplierId] = explode(':', $options['extra']);
        $organization = Organization::query()->findOrFail((int) $options['target']);
        $advance = $options['child'] === 'allocate' ? FinanceOutgoingPayment::query()->withoutGlobalScopes()->findOrFail((int) $sourceId) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        if ($options['child'] === 'allocate') {
            app(ManageSupplierAdvanceAction::class)->allocate($user, $advance, [['obligation_id' => (int) $obligationId, 'amount' => $amount]]);
        } else {
            app(RecordFinanceOutgoingPaymentAction::class)->execute($user, $organization, [
                'store_id' => (int) $storeId, 'financial_account_id' => (int) $sourceId, 'supplier_id' => (int) $supplierId, 'beneficiary_name' => null,
                'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => 'MAD', 'payment_date' => BusinessTime::today($organization),
                'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(),
                'allocations' => [['obligation_id' => (int) $obligationId, 'amount' => $amount]],
            ]);
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

// ---------------------------------------------------------------- parent
$rounds = max(1, (int) ($options['rounds'] ?? 4));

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
echo "Supplier advance concurrent allocation on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

$before = $deadlocks();
$failures = 0;
$report = function (string $label, array $errors) use (&$failures): void {
    printf("  %-56s %s\n", $label, $errors === [] ? 'PASS' : 'FAIL');
    foreach ($errors as $error) {
        echo "      x {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
};

$scenarios = [
    'a advance 80->A vs 80->B' => ['first' => ['allocate', 'A', '80.0000'], 'second' => ['allocate', 'B', '80.0000'], 'winners' => 1],
    'b advance 50->A vs 50->B' => ['first' => ['allocate', 'A', '50.0000'], 'second' => ['allocate', 'B', '50.0000'], 'winners' => 2],
    'c advance 80->A vs cash 80->A' => ['first' => ['allocate', 'A', '80.0000'], 'second' => ['pay', 'A', '80.0000'], 'winners' => 1],
];

for ($round = 1; $round <= $rounds; $round++) {
    foreach ($scenarios as $label => $scenario) {
        $w = $world("R{$round}");
        $today = BusinessTime::today($w['org']);
        $account = new FinancialAccount;
        $account->forceFill(['organization_id' => $w['org']->id, 'name' => 'Banque', 'code' => 'BANK', 'type' => 'bank', 'status' => 'active',
            'currency_code' => 'MAD', 'accepted_methods' => ['bank_transfer']])->save();
        $obligations = [];
        foreach (['A', 'B'] as $name) {
            $obligations[$name] = app(ManageFinanceObligationAction::class)->create($w['owner'], $w['org'], [
                'store_id' => $w['store']->id, 'category' => 'supplier', 'label' => "Facture {$name}", 'supplier_id' => $w['supplier']->id,
                'beneficiary_name' => null, 'reference' => "RACE-{$name}-".Str::upper(Str::random(6)), 'due_date' => $today, 'planned_amount' => '80.0000',
                'currency_code' => 'MAD', 'planned_payment_method' => null, 'preferred_financial_account_id' => null, 'notes' => null, 'confirm_duplicate' => true,
            ]);
        }
        $advance = app(RecordFinanceOutgoingPaymentAction::class)->execute($w['owner'], $w['org'], [
            'store_id' => $w['store']->id, 'financial_account_id' => $account->id, 'supplier_id' => $w['supplier']->id, 'beneficiary_name' => null,
            'payment_method' => 'bank_transfer', 'amount' => '100.0000', 'currency_code' => 'MAD', 'payment_date' => $today,
            'reference' => 'AVANCE', 'notes' => null, 'idempotency_key' => (string) Str::uuid(), 'is_advance' => true, 'allocations' => [],
        ]);

        $job = function (array $spec, bool $delayed) use ($w, $obligations, $advance, $account): array {
            [$child, $target, $amount] = $spec;
            $source = $child === 'allocate' ? $advance->id : $account->id;

            return ['child' => $child, 'user' => $w['owner']->id, 'target' => $w['org']->id, 'delay' => $delayed ? 0.3 : 0.0,
                'extra' => implode(':', [$obligations[$target]->id, $source, $amount, $w['store']->id, $w['supplier']->id])];
        };
        $results = $launch([$job($scenario['first'], $round % 2 === 0), $job($scenario['second'], $round % 2 === 1)]);
        $errors = $unexpected($results);
        $winners = count(array_filter($results, fn (array $x) => $x['r']['ok']));
        $winners === $scenario['winners'] || $errors[] = "expected {$scenario['winners']} success(es), got {$winners}: ".json_encode(array_column($results, 'r'));

        $allocated = (string) (DB::table('finance_outgoing_payment_allocations')->where('outgoing_payment_id', $advance->id)->sum('amount') ?: '0');
        bccomp($allocated, '100', 4) <= 0 || $errors[] = "OVER-ALLOCATION: advance allocations {$allocated} exceed 100";
        foreach ($obligations as $name => $obligation) {
            $cash = (string) (DB::table('finance_outgoing_payment_allocations as a')->join('finance_outgoing_payments as p', 'p.id', '=', 'a.outgoing_payment_id')
                ->where('a.obligation_id', $obligation->id)->where('p.status', 'posted')->sum('a.amount') ?: '0');
            $credit = (string) (DB::table('supplier_credit_allocations')->where('obligation_id', $obligation->id)->whereNull('reversed_at')->sum('amount') ?: '0');
            bccomp(bcadd($cash, $credit, 4), '80', 4) <= 0 || $errors[] = "OVER-SETTLEMENT on {$name}: cash {$cash} + credit {$credit} exceed 80";
        }
        $report("#{$round} {$label} (advance allocated {$allocated})", $errors);
    }
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
