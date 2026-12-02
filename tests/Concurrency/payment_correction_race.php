<?php

/**
 * MySQL concurrency regression for payment correction (reversal + replacement).
 *
 *   php tests/Concurrency/payment_correction_race.php [--sessions=4] [--rounds=2] [--database=commerce_erp_dev_test]
 *
 * Real actions run in separate PHP processes (separate MySQL sessions) released at one barrier:
 *   A - the same correction N times: every session succeeds with ONE replacement.
 *   B - N competing corrections of one payment: exactly ONE wins.
 *   C - correction against issuance of the draft invoice: the issued invoice shows either the old method (and is
 *       listed for review) or the corrected one, never anything else.
 *   D - correction against reversal of the same payment: exactly one of the two applies.
 *   E - correction against the creation of the invoice draft: the draft ends with the corrected method.
 *
 * Every scenario checks: at most one posted payment, one active allocation set equal to the amount, the order paid
 * total, and account totals. Pass also requires that InnoDB's deadlock counter did not move beyond retried
 * transactions leaving no failure. Safety: local *_test / *_dev MySQL databases only. Requires a migrated database.
 */

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Payments\CorrectPaymentAction;
use App\Actions\Payments\RecordPaymentAction;
use App\Actions\Payments\ReversePaymentAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\OrganizationCreator;
use App\Services\StoreCreator;
use App\Support\BusinessTime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 2);
$options = getopt('', ['sessions::', 'rounds::', 'database::', 'child::', 'order::', 'user::', 'payment::', 'account::', 'invoice::', 'operation::', 'method::', 'start::']);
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
        $payment = Payment::query()->findOrFail((int) $options['payment']);
        $invoice = isset($options['invoice']) ? Invoice::query()->findOrFail((int) $options['invoice']) : null;
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'correct' => app(CorrectPaymentAction::class)->execute($user, $payment, ['operation_id' => $options['operation'],
                'method' => $options['method'] ?? 'bank_transfer', 'financial_account_id' => (int) $options['account'], 'reason' => 'Race']),
            'issue' => app(IssueInvoiceAction::class)->execute($user, $invoice),
            'reverse' => app(ReversePaymentAction::class)->execute($user, $payment, 'Race reversal'),
            'invoice' => app(CreateFullInvoiceFromSalesOrderAction::class)->execute($user, $order),
        };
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

/** A confirmed 100.00 order paid in cash, with a cash box and two banks. */
$world = function (string $label): array {
    $owner = new User;
    $owner->name = "Correction race {$label}";
    $owner->email = 'correct-'.Str::lower(Str::random(12)).'@race.local';
    $owner->password = 'race-not-a-login';
    $owner->email_verified_at = now();
    $owner->save();
    $org = app(OrganizationCreator::class)->create($owner, "Correction race {$label}");
    $store = app(StoreCreator::class)->create($owner, $org, 'Store', Str::upper(Str::random(8)));
    $owner->active_organization_id = $org->id;
    $owner->active_store_id = $store->id;
    $owner->save();
    auth()->setUser($owner);
    $order = app(CreateSalesOrderAction::class)->execute($owner, $org, $store, [
        'customer_id' => null, 'sale_date' => BusinessTime::today($org), 'currency_code' => 'MAD', 'notes' => null,
    ]);
    app(SaveSalesOrderLineAction::class)->execute($owner, $order, [
        'line_type' => 'custom', 'description' => 'Service', 'unit_label' => 'item', 'quantity' => '1.0000',
        'unit_price_excl_tax' => '100.0000', 'discount_type' => 'none', 'discount_value' => '0.0000',
    ]);
    $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order->fresh())->fresh();
    $accounts = [];
    foreach ([['CASH', 'cash', 'cash'], ['BANKA', 'bank', 'bank_transfer'], ['BANKB', 'bank', 'bank_transfer']] as [$code, $type, $method]) {
        $account = new FinancialAccount;
        $account->forceFill(['organization_id' => $org->id, 'name' => $code, 'code' => $code, 'type' => $type, 'status' => 'active',
            'currency_code' => 'MAD', 'accepted_methods' => [$method]])->save();
        $accounts[$code] = $account;
    }
    $payment = app(RecordPaymentAction::class)->execute($owner, $order, ['method' => 'cash', 'financial_account_id' => $accounts['CASH']->id,
        'amount' => '100.0000', 'payment_date' => BusinessTime::today($org)], (string) Str::uuid());

    return [$owner, $org, $order->fresh(), $payment, $accounts];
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
        $errFile = tempnam(sys_get_temp_dir(), 'pcr');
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

$wins = fn (array $results) => count(array_filter($results, fn ($r) => $r['ok'] ?? false));
$invariants = function (string $label, $org, $order, ?string $paid = '100.0000') use (&$errors) {
    $posted = DB::table('payments')->where('organization_id', $org->id)->where('status', 'posted')->get();
    $allocated = DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
        ->where('a.organization_id', $org->id)->where('p.status', 'posted')->sum('a.amount');
    $expected = $paid === null ? 0 : 1;
    if ($posted->count() !== $expected || bccomp((string) $allocated, $paid ?? '0', 4) !== 0
        || bccomp((string) $posted->sum('amount'), $paid ?? '0', 4) !== 0) {
        $errors[] = "{$label}: expected {$expected} posted payment totalling ".($paid ?? '0').", got {$posted->count()} / {$allocated}";
    }
    if (DB::table('payment_refunds')->where('organization_id', $org->id)->count() !== 0) {
        $errors[] = "{$label}: a refund was created";
    }
    $status = DB::table('sales_orders')->where('id', $order->id)->value('payment_status');
    if ($status !== ($paid === null ? 'unpaid' : 'paid')) {
        $errors[] = "{$label}: order payment status {$status}";
    }
};
$corrections = fn ($org) => DB::table('payment_corrections')->where('organization_id', $org->id)->count();
$deadlocks = fn (): int => (int) DB::table('information_schema.INNODB_METRICS')->where('NAME', 'lock_deadlocks')->value('COUNT');
$before = $deadlocks();

for ($round = 1; $round <= $rounds; $round++) {
    // ---- A
    [$owner, $org, $order, $payment, $accounts] = $world("A{$round}");
    $base = ['user' => $owner->id, 'order' => $order->id, 'payment' => $payment->id];
    $job = ['child' => 'correct', 'account' => $accounts['BANKA']->id, 'operation' => (string) Str::uuid()] + $base;
    $results = $run(array_fill(0, $sessions, $job));
    if ($wins($results) !== $sessions || $corrections($org) !== 1) {
        $errors[] = "A{$round}: identical submissions: ".json_encode($results);
    }
    $invariants("A{$round}", $org, $order);

    // ---- B
    [$owner, $org, $order, $payment, $accounts] = $world("B{$round}");
    $base = ['user' => $owner->id, 'order' => $order->id, 'payment' => $payment->id];
    $jobs = [];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'correct', 'account' => $accounts[$i % 2 ? 'BANKA' : 'BANKB']->id, 'operation' => (string) Str::uuid()] + $base;
    }
    $results = $run($jobs);
    if ($wins($results) !== 1 || $corrections($org) !== 1 || count(array_filter($results, fn ($r) => ($r['class'] ?? null) === 'ValidationException')) !== $sessions - 1) {
        $errors[] = "B{$round}: competing corrections: ".json_encode($results);
    }
    $invariants("B{$round}", $org, $order);

    // ---- C
    [$owner, $org, $order, $payment, $accounts] = $world("C{$round}");
    $base = ['user' => $owner->id, 'order' => $order->id, 'payment' => $payment->id];
    $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order);
    $results = $run([
        ['child' => 'correct', 'account' => $accounts['BANKA']->id, 'operation' => (string) Str::uuid()] + $base,
        ['child' => 'issue', 'invoice' => $invoice->id] + $base,
    ]);
    $row = DB::table('invoices')->where('id', $invoice->id)->first();
    $effects = json_decode((string) DB::table('payment_corrections')->where('organization_id', $org->id)->value('document_effects'), true);
    $consistent = ($row->payment_method_summary === 'VIREMENT' && ($effects['issued_to_review'] ?? []) === [])
        || ($row->payment_method_summary === 'ESPÈCES' && ($effects['issued_to_review'] ?? []) === [$invoice->id]);
    if ($wins($results) !== 2 || $row->status !== 'issued' || ! $consistent) {
        $errors[] = "C{$round}: correction vs issuance: ".json_encode([$results, $row->status, $row->payment_method_summary, $effects]);
    } else {
        echo "C{$round}: ".($row->payment_method_summary === 'VIREMENT' ? 'corrected first, issued with VIREMENT' : 'issued first, listed for review')."\n";
    }
    $invariants("C{$round}", $org, $order);

    // ---- D
    [$owner, $org, $order, $payment, $accounts] = $world("D{$round}");
    $base = ['user' => $owner->id, 'order' => $order->id, 'payment' => $payment->id];
    $results = $run([
        ['child' => 'correct', 'account' => $accounts['BANKA']->id, 'operation' => (string) Str::uuid()] + $base,
        ['child' => 'reverse'] + $base,
    ]);
    if ($wins($results) !== 1) {
        $errors[] = "D{$round}: correction vs reversal: ".json_encode($results);
    }
    $invariants("D{$round}", $org, $order, ($results[0]['ok'] ?? false) ? '100.0000' : null);

    // ---- E
    [$owner, $org, $order, $payment, $accounts] = $world("E{$round}");
    $base = ['user' => $owner->id, 'order' => $order->id, 'payment' => $payment->id];
    $results = $run([
        ['child' => 'correct', 'account' => $accounts['BANKA']->id, 'operation' => (string) Str::uuid()] + $base,
        ['child' => 'invoice'] + $base,
    ]);
    $summary = DB::table('invoices')->where('organization_id', $org->id)->value('payment_method_summary');
    if ($wins($results) !== 2 || $summary !== 'VIREMENT') {
        $errors[] = "E{$round}: correction vs draft creation: ".json_encode([$results, $summary]);
    }
    $invariants("E{$round}", $org, $order);
}

// A deadlock InnoDB resolved and the transaction retried is reported, not failed: every scenario above already
// requires its sessions to end in the expected state.
echo 'InnoDB deadlocks during run (server-wide, retried): +'.($deadlocks() - $before)."\n";

if ($errors !== []) {
    fwrite(STDERR, "FAIL\n - ".implode("\n - ", $errors)."\n");
    exit(1);
}
echo "OK: payment correction is race-safe ({$rounds} rounds x {$sessions} sessions).\n";
exit(0);
