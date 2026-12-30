<?php

/**
 * MySQL concurrency regression for CP-04 / CP-05: partial invoices and invoice-level settlement of ONE order.
 *
 *   php tests/Concurrency/sourced_invoice_race.php [--sessions=6] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round, on a confirmed order of
 * 10 units for an identified company customer with partial invoicing allowed:
 *
 *   A. N sessions each draft a partial invoice of 4 units: exactly 2 drafts exist (8 <= 10), the others are refused,
 *      and the sourced quantity never exceeds the ordered quantity.
 *   B. N sessions issue the first draft: exactly one succeeds and one official number is consumed.
 *   C. N sessions assign 200.00 of one 300.00 advance to that invoice: exactly one succeeds, the invoice is settled
 *      200.00 once and the advance is never over-allocated.
 *
 * Pass also requires that InnoDB's deadlock counter did not move. Safety: local *_test / *_dev MySQL databases
 * only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Documents\CreateSourcedInvoiceAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'user::', 'id::', 'other::', 'start::']);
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
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'draft' => app(CreateSourcedInvoiceAction::class)->execute($user, ['lines' => [['sales_order_line_id' => (int) $options['id'], 'quantity' => '4']]]),
            'issue' => app(IssueInvoiceAction::class)->execute($user, Invoice::query()->withoutGlobalScopes()->findOrFail((int) $options['id'])),
            'assign' => app(InvoiceSettlementLedger::class)->assign($user, Payment::query()->findOrFail((int) $options['other']),
                Invoice::query()->withoutGlobalScopes()->findOrFail((int) $options['id']), '200.0000', 'race'),
        };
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
$race = function (string $child, int $userId, int $id, int $other = 0) use ($sessions, $database): array {
    $start = microtime(true) + 4.0;
    $processes = [];
    for ($i = 0; $i < $sessions; $i++) {
        $command = [PHP_BINARY, __FILE__, "--child={$child}", "--user={$userId}", "--id={$id}", "--other={$other}", "--start={$start}", "--database={$database}"];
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

/** @return array{User, SalesOrder, Customer, FinancialAccount} a confirmed order of 10 x 100.00 for an identified company customer */
$world = function (): array {
    $owner = new User;
    $owner->name = 'Sourced invoice race';
    $owner->email = 'sourced-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->save();
    $organization = app(OrganizationCreator::class)->create($owner, 'Sourced race '.Str::random(6));
    $store = app(StoreCreator::class)->create($owner, $organization, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $organization->id;
    $owner->active_store_id = $store->id;
    $owner->save();
    $account = new FinancialAccount;
    $account->forceFill(['organization_id' => $organization->id, 'name' => 'Bank', 'code' => 'BANK', 'type' => 'bank', 'status' => 'active',
        'currency_code' => 'MAD', 'accepted_methods' => ['cash', 'bank_transfer']])->save();
    $customer = new Customer;
    $customer->forceFill(['organization_id' => $organization->id, 'type' => 'company', 'display_name' => 'Race SARL', 'company_name' => 'Race SARL',
        'tax_identifier' => 'ICE-RACE', 'billing_address' => '1 rue du Test, Casablanca', 'email' => 'race@race.local', 'phone' => '0500000000'])->save();
    DB::table('customer_financial_terms')->insert(['organization_id' => $organization->id, 'customer_id' => $customer->id,
        'partial_invoicing' => true, 'created_at' => now(), 'updated_at' => now()]);
    $order = app(CreateSalesOrderAction::class)->execute($owner, $organization, $store, ['customer_id' => $customer->id, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => null]);
    app(SaveSalesOrderLineAction::class)->execute($owner, $order, ['line_type' => 'custom', 'description' => 'Service', 'reference' => null, 'unit_label' => 'item',
        'quantity' => '10.0000', 'unit_price_excl_tax' => '100.0000', 'tax_rate_id' => null, 'discount_type' => 'none', 'discount_value' => '0.0000']);

    return [$owner, app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh(['lines']), $customer, $account];
};

$before = $deadlocks();
$failures = 0;
for ($round = 1; $round <= $rounds; $round++) {
    [$owner, $order, $customer, $account] = $world();
    $errors = [];
    $line = $order->lines->first();

    $drafts = $race('draft', $owner->id, (int) $line->id);
    $invoices = DB::table('invoices')->where('organization_id', $order->organization_id)->where('scope', 'partial')->orderBy('id')->get();
    count(array_filter($drafts, fn ($r) => $r['ok'])) === 2 || $errors[] = 'draft winners != 2: '.json_encode($drafts);
    $sourced = (float) DB::table('invoice_line_sources')->where('sales_order_line_id', $line->id)->sum('quantity');
    $sourced <= 10.0 || $errors[] = "sourced quantity {$sourced} exceeds the 10 ordered";

    $issues = $assigns = [];
    if ($invoices->count() >= 1) {
        $invoiceId = (int) $invoices->first()->id;
        $issues = $race('issue', $owner->id, $invoiceId);
        count(array_filter($issues, fn ($r) => $r['ok'])) === 1 || $errors[] = 'issue winners != 1: '.json_encode($issues);
        DB::table('invoices')->where('id', $invoiceId)->value('status') === 'issued' || $errors[] = 'invoice not issued';
        DB::table('audit_logs')->where('organization_id', $order->organization_id)->where('event', 'invoice.issued')->count() === 1 || $errors[] = 'issue audited more than once';

        $owner->forceFill(['active_organization_id' => $order->organization_id, 'active_store_id' => $order->store_id])->save();
        $advance = app(RecordCustomerSettlementAction::class)->execute($owner, $customer, ['financial_account_id' => $account->id, 'method' => 'bank_transfer',
            'amount' => '300.0000', 'payment_date' => now()->toDateString(), 'allocations' => []], (string) Str::uuid());
        $assigns = $race('assign', $owner->id, $invoiceId, (int) $advance->id);
        count(array_filter($assigns, fn ($r) => $r['ok'])) === 1 || $errors[] = 'assign winners != 1: '.json_encode($assigns);
        $settled = (float) DB::table('invoice_settlements')->where('invoice_id', $invoiceId)->where('payment_id', $advance->id)->sum('amount');
        abs($settled - 200.0) < 0.00005 || $errors[] = "invoice settled {$settled} from the advance instead of 200";
        $allocated = (float) DB::table('payment_allocations')->where('payment_id', $advance->id)->sum('amount');
        $allocated <= 300.00005 || $errors[] = "advance over-allocated: {$allocated}";
    }
    foreach (array_merge($drafts, $issues, $assigns) as $result) {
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
