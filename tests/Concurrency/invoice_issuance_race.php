<?php

/**
 * MySQL concurrency regression for FC-03.3-UAT: concurrent and repeated invoicing of ONE order.
 *
 *   php tests/Concurrency/invoice_issuance_race.php [--sessions=6] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round:
 *
 *   A. N sessions create a draft for the same confirmed order: exactly one draft exists, losers get a ValidationException.
 *   B. N sessions issue that draft: exactly one succeeds, one official number is consumed, one audit entry is written.
 *
 * Pass also requires that InnoDB's deadlock counter did not move. Safety: local *_test / *_dev MySQL databases
 * only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Payments\RecordPaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'user::', 'id::', 'start::']);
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

if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        $target = $options['child'] === 'draft'
            ? SalesOrder::query()->findOrFail((int) $options['id'])
            : Invoice::query()->withoutGlobalScopes()->findOrFail((int) $options['id']);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        app($options['child'] === 'draft' ? CreateFullInvoiceFromSalesOrderAction::class : IssueInvoiceAction::class)->execute($user, $target);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'class' => class_basename($e), 'message' => Str::limit($e->getMessage(), 300)]);
    }
    exit(0);
}

$sessions = max(2, (int) ($options['sessions'] ?? 6));
$rounds = max(1, (int) ($options['rounds'] ?? 3));
$deadlocks = fn (): int => (int) DB::selectOne("SELECT `count` AS c FROM information_schema.innodb_metrics WHERE name = 'lock_deadlocks'")->c;

/** @return list<array<string, mixed>> */
$race = function (string $child, int $userId, int $id) use ($sessions, $database): array {
    $start = microtime(true) + 4.0;
    $processes = [];
    for ($i = 0; $i < $sessions; $i++) {
        $command = [PHP_BINARY, __FILE__, "--child={$child}", "--user={$userId}", "--id={$id}", "--start={$start}", "--database={$database}"];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    return array_map(function (array $entry): array {
        [$process, $pipes] = $entry;
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        proc_close($process);

        return json_decode((string) $output, true) ?? ['ok' => false, 'class' => 'NoOutput', 'message' => $output.$error];
    }, $processes);
};

/** @return array{User, SalesOrder} a paid, confirmed order of 100.00 in its own organization */
$world = function (): array {
    $owner = new User;
    $owner->name = 'Invoice race';
    $owner->email = 'invoice-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->save();
    $organization = app(OrganizationCreator::class)->create($owner, 'Invoice race '.Str::random(6));
    $store = app(StoreCreator::class)->create($owner, $organization, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $organization->id;
    $owner->active_store_id = $store->id;
    $owner->save();
    $account = new FinancialAccount;
    $account->forceFill(['organization_id' => $organization->id, 'name' => 'Cash', 'code' => 'CASH', 'type' => 'cash', 'status' => 'active',
        'currency_code' => 'MAD', 'accepted_methods' => ['cash']])->save();
    $order = app(CreateSalesOrderAction::class)->execute($owner, $organization, $store, ['customer_id' => null, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null]);
    app(SaveSalesOrderLineAction::class)->execute($owner, $order, ['line_type' => 'custom', 'description' => 'Service', 'reference' => null, 'unit_label' => 'item',
        'quantity' => '1.0000', 'unit_price_excl_tax' => '100.0000', 'tax_rate_id' => null, 'discount_type' => 'none', 'discount_value' => '0.0000']);
    $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();
    app(RecordPaymentAction::class)->execute($owner, $order, ['method' => 'cash', 'financial_account_id' => $account->id, 'amount' => '100.0000',
        'payment_date' => now()->toDateString(), 'reference' => null, 'external_reference' => null, 'notes' => null], (string) Str::uuid());

    return [$owner, $order->fresh()];
};

$before = $deadlocks();
$failures = 0;
for ($round = 1; $round <= $rounds; $round++) {
    [$owner, $order] = $world();
    $errors = [];

    $drafts = $race('draft', $owner->id, $order->id);
    $invoices = DB::table('invoices')->where('sales_order_id', $order->id)->get();
    count(array_filter($drafts, fn ($r) => $r['ok'])) === 1 || $errors[] = 'draft winners != 1: '.json_encode($drafts);
    $invoices->count() === 1 || $errors[] = "{$invoices->count()} invoices exist after concurrent draft creation";

    $issues = [];
    if ($invoices->count() >= 1) {
        $issues = $race('issue', $owner->id, (int) $invoices->first()->id);
        count(array_filter($issues, fn ($r) => $r['ok'])) === 1 || $errors[] = 'issue winners != 1: '.json_encode($issues);
        $row = DB::table('invoices')->where('id', $invoices->first()->id)->first();
        $row->status === 'issued' || $errors[] = "invoice is {$row->status}";
        (int) DB::table('invoice_sequences')->where('organization_id', $order->organization_id)->value('next_number') === 2 || $errors[] = 'more than one number was consumed';
        DB::table('audit_logs')->where('organization_id', $order->organization_id)->where('event', 'invoice.issued')->count() === 1 || $errors[] = 'issue audited more than once';
    }
    foreach (array_merge($drafts, $issues) as $result) {
        if (! $result['ok'] && $result['class'] !== 'ValidationException') {
            $errors[] = 'unexpected outcome (deadlock / timeout / other): '.json_encode($result);
        }
    }

    echo ($errors === [] ? 'ok  ' : 'FAIL')." round {$round}: {$sessions} sessions\n";
    foreach ($errors as $error) {
        echo "      {$error}\n";
    }
    $failures += $errors === [] ? 0 : 1;
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." — {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
