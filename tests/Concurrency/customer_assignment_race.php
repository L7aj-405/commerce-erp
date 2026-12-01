<?php

/**
 * MySQL concurrency regression for the customer identification of "Client comptoir" orders.
 *
 *   php tests/Concurrency/customer_assignment_race.php [--sessions=4] [--rounds=2] [--database=commerce_erp_dev_test]
 *
 * Real actions run in separate PHP processes (separate MySQL sessions) released at one barrier:
 *   A - the same submission N times: every session succeeds, ONE customer, ONE audit row.
 *   B - N different new customers for one order: ONE session wins, the others are refused, ONE customer.
 *   C - identification against invoice issuance: whichever commits first, order and invoice carry the same customer
 *       (either both identified, or the invoice was issued anonymous and the identification was refused).
 *   D - two unpaid orders for one customer whose credit limit covers only one: exactly ONE is accepted.
 *
 * Pass also requires that InnoDB's deadlock counter did not move. Safety: local *_test / *_dev MySQL databases only;
 * every scenario creates its own organization. Requires a migrated database.
 */

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Payments\RecordPaymentAction;
use App\Actions\Sales\AssignSalesOrderCustomerAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\CustomerManager;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'order::', 'user::', 'customer::', 'invoice::', 'operation::', 'name::', 'start::']);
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
if ($connection->getDriverName() !== 'mysql' || ! in_array($host, ['127.0.0.1', 'localhost'], true) || ! preg_match('/_(test|dev)$/', $actualDb)) {
    fwrite(STDERR, "Refusing to run against [{$connection->getDriverName()}://{$host}/{$actualDb}]: local *_test / *_dev MySQL databases only.\n");
    exit(2);
}

// ───────────────────────────────────────────────────────────── child
if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        auth()->setUser($user);
        $order = SalesOrder::query()->findOrFail((int) $options['order']);
        $invoice = isset($options['invoice']) ? Invoice::query()->findOrFail((int) $options['invoice']) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        if ($options['child'] === 'issue') {
            app(IssueInvoiceAction::class)->execute($user, $invoice);
        } else {
            app(AssignSalesOrderCustomerAction::class)->execute($user, $order, [
                'operation_id' => $options['operation'], 'reason' => 'Race', 'source' => 'sales_order',
            ] + (isset($options['customer'])
                ? ['customer_id' => (int) $options['customer']]
                : ['customer' => app(CustomerManager::class)->quickAttributes(['type' => 'individual', 'display_name' => $options['name']])]));
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'class' => class_basename($e), 'message' => Str::limit($e->getMessage(), 300)]);
    }
    exit(0);
}

// ───────────────────────────────────────────────────────────── parent
$sessions = max(2, (int) ($options['sessions'] ?? 4));
$rounds = max(1, (int) ($options['rounds'] ?? 2));
$errors = [];

$world = function (string $label): array {
    $owner = new User;
    $owner->name = "Assignment race {$label}";
    $owner->email = 'assign-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, "Assignment race {$label}");
    $store = app(StoreCreator::class)->create($owner, $org, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $org->id;
    $owner->active_store_id = $store->id;
    $owner->save();
    auth()->setUser($owner);

    return [$owner, $org, $store];
};

$newOrder = function (User $owner, Organization $org, $store): SalesOrder {
    $order = app(CreateSalesOrderAction::class)->execute($owner, $org, $store, [
        'customer_id' => null, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null,
    ]);
    app(SaveSalesOrderLineAction::class)->execute($owner, $order, [
        'line_type' => 'custom', 'description' => 'Service', 'unit_label' => 'item', 'quantity' => '1.0000',
        'unit_price_excl_tax' => '100.0000', 'discount_type' => 'none', 'discount_value' => '0.0000',
    ]);

    return app(ConfirmSalesOrderAction::class)->execute($owner, $order->fresh())->fresh();
};

$run = function (array $jobs) use ($database): array {
    $start = microtime(true) + 1.5 + count($jobs) * 0.25;
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $procs = [];
    foreach ($jobs as $job) {
        $cmd = [PHP_BINARY, __FILE__, '--start='.$start, '--database='.$database];
        foreach ($job as $key => $value) {
            $cmd[] = "--{$key}={$value}";
        }
        $errFile = tempnam(sys_get_temp_dir(), 'asr');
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

$count = fn (string $table, Organization $org, array $where = []) => DB::table($table)->where('organization_id', $org->id)->where($where)->count();
$wins = fn (array $results) => count(array_filter($results, fn ($r) => $r['ok'] ?? false));
$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
$before = $deadlocks();

for ($round = 1; $round <= $rounds; $round++) {
    // ---- A: one submission delivered N times
    [$owner, $org, $store] = $world("A{$round}");
    $order = $newOrder($owner, $org, $store);
    $job = ['child' => 'assign', 'user' => $owner->id, 'order' => $order->id, 'operation' => (string) Str::uuid(), 'name' => 'Same'];
    $results = $run(array_fill(0, $sessions, $job));
    if ($wins($results) !== $sessions) {
        $errors[] = "A{$round}: a replayed submission failed: ".json_encode($results);
    }
    if ([$count('customers', $org), $count('audit_logs', $org, ['event' => 'sales_order.customer_assigned'])] !== [1, 1]) {
        $errors[] = "A{$round}: expected one customer and one audit row";
    }

    // ---- B: competing new customers
    [$owner, $org, $store] = $world("B{$round}");
    $order = $newOrder($owner, $org, $store);
    $jobs = [];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'assign', 'user' => $owner->id, 'order' => $order->id, 'operation' => (string) Str::uuid(), 'name' => "Rival {$i}"];
    }
    $results = $run($jobs);
    $refused = array_filter($results, fn ($r) => ($r['class'] ?? null) === 'ValidationException');
    if ($wins($results) !== 1 || count($refused) !== $sessions - 1 || $count('customers', $org) !== 1) {
        $errors[] = "B{$round}: expected one winner and one customer: ".json_encode($results);
    }

    // ---- C: identification against issuance
    [$owner, $org, $store] = $world("C{$round}");
    $order = $newOrder($owner, $org, $store);
    $account = new FinancialAccount;
    $account->forceFill(['organization_id' => $org->id, 'name' => 'Cash', 'code' => 'RACE', 'type' => 'cash', 'status' => 'active',
        'currency_code' => 'MAD', 'accepted_methods' => ['cash']])->save();
    app(RecordPaymentAction::class)->execute($owner, $order, ['method' => 'cash', 'financial_account_id' => $account->id, 'amount' => '100.0000',
        'payment_date' => now($org->timezone ?? 'UTC')->toDateString()], (string) Str::uuid());
    $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh());
    $results = $run([
        ['child' => 'issue', 'user' => $owner->id, 'order' => $order->id, 'invoice' => $invoice->id],
        ['child' => 'assign', 'user' => $owner->id, 'order' => $order->id, 'operation' => (string) Str::uuid(), 'name' => 'Late'],
    ]);
    $row = DB::table('invoices')->where('id', $invoice->id)->first();
    $linked = DB::table('sales_orders')->where('id', $order->id)->value('customer_id');
    if (! ($results[0]['ok'] ?? false) || $row->status !== 'issued' || $row->customer_id !== $linked
        || ($results[1]['ok'] ?? false) !== ($linked !== null) || $count('customers', $org) !== ($linked === null ? 0 : 1)) {
        $errors[] = "C{$round}: order and issued invoice disagree: ".json_encode([$results, $row->status, $row->customer_id, $linked]);
    } else {
        echo "C{$round}: ".($linked === null ? 'issued first, identification refused' : 'identified first, invoice issued with the customer')."\n";
    }

    // ---- D: credit limit across two orders
    [$owner, $org, $store] = $world("D{$round}");
    $org->settings = ['customer_credit' => ['enforcement' => 'block']];
    $org->save();
    $orders = [$newOrder($owner, $org, $store), $newOrder($owner, $org, $store)];
    $customer = app(CustomerManager::class)->create($owner, $org, app(CustomerManager::class)->quickAttributes(['type' => 'individual', 'display_name' => 'Limited']));
    DB::table('customer_financial_terms')->insert([
        'organization_id' => $org->id, 'customer_id' => $customer->id, 'credit_enabled' => true, 'credit_limit' => '150.0000',
        'overdue_tolerance_days' => 0, 'policy' => 'block', 'financial_status' => 'normal', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $results = $run(array_map(fn (SalesOrder $o) => ['child' => 'assign', 'user' => $owner->id, 'order' => $o->id,
        'operation' => (string) Str::uuid(), 'customer' => $customer->id], $orders));
    $assigned = $count('sales_orders', $org, ['customer_id' => $customer->id]);
    if ($wins($results) !== 1 || $assigned !== 1) {
        $errors[] = "D{$round}: {$assigned} orders accepted under a limit covering one: ".json_encode($results);
    }
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $errors[] = "InnoDB reported {$delta} deadlock(s)";
}

if ($errors !== []) {
    fwrite(STDERR, "FAIL\n - ".implode("\n - ", $errors)."\n");
    exit(1);
}
echo "OK: customer identification is race-safe ({$rounds} rounds x {$sessions} sessions).\n";
exit(0);
