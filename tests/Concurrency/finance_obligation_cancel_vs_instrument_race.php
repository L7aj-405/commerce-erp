<?php

/**
 * PUR-02 T14 (spec §9, P-11/P-24): cancellation of a finance obligation against the issue of cheques on it.
 *
 *   php tests/Concurrency/finance_obligation_cancel_vs_instrument_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: an obligation of 100,
 * N sessions each issue a cheque of 30 on it, one session cancels it (even rounds delay the cheques so it can win).
 *
 * Invariants: never a cancelled obligation with a live (non-cancelled) instrument; live instruments never exceed the
 * planned amount; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Actions\Finance\ManageFinancePaymentInstrumentAction;
use App\Models\FinanceObligation;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\Store;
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
        $obligation = FinanceObligation::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        match ($options['child']) {
            'cheque' => app(ManageFinancePaymentInstrumentAction::class)->create($user, $obligation, [
                'type' => 'cheque', 'amount' => '30.00', 'financial_account_id' => (int) $options['extra'],
                'issue_date' => now()->toDateString(), 'maturity_date' => now()->addDays(30)->toDateString(),
                'external_reference' => 'CHQ-'.Str::upper(Str::random(8)),
            ]),
            'cancel' => app(ManageFinanceObligationAction::class)->cancel($user, $obligation, 'race'),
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

echo "Obligation cancellation vs cheque issue on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} cheques\n";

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
    [$owner, $org] = $tenant("F{$round}");
    $account = new FinancialAccount;
    $account->organization_id = $org->id;
    $account->name = 'Banque';
    $account->code = 'BANK';
    $account->type = 'bank';
    $account->status = 'active';
    $account->currency_code = 'MAD';
    $account->accepted_methods = ['bank_transfer', 'cheque'];
    $account->save();
    $obligation = app(ManageFinanceObligationAction::class)->create($owner, $org, [
        'category' => 'variable_expense', 'label' => 'Race', 'beneficiary_name' => 'MIFA', 'due_date' => now()->addDays(30)->toDateString(),
        'planned_amount' => '100.00', 'currency_code' => 'MAD',
    ]);
    $jobs = [['child' => 'cancel', 'user' => $owner->id, 'target' => $obligation->id]];
    for ($i = 0; $i < $sessions; $i++) {
        $jobs[] = ['child' => 'cheque', 'user' => $owner->id, 'target' => $obligation->id, 'extra' => $account->id, 'delay' => $round % 2 === 0 ? 0.05 : 0.0];
    }
    $results = $launch($jobs);
    $errors = $unexpected($results);
    $cancelled = DB::table('finance_obligations')->where('id', $obligation->id)->value('cancelled_at') !== null;
    $live = DB::table('finance_payment_instruments')->where('obligation_id', $obligation->id)->where('state', '!=', 'cancelled');
    $count = (clone $live)->count();
    $cancelled === $results[0]['r']['ok'] || $errors[] = 'obligation state does not match the canceller outcome';
    ! ($cancelled && $count > 0) || $errors[] = "cancelled obligation with {$count} live instrument(s)";
    (float) $live->sum('amount') <= 100.0 || $errors[] = 'live instruments exceed the planned amount';
    $cancelled || $count === min($sessions, 3) || $errors[] = 'expected '.min($sessions, 3)." cheques, got {$count}";
    $report("#{$round} {$sessions} cheques vs cancellation (".($cancelled ? 'cancelled' : $count.' cheques').')', $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
