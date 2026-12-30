<?php

/**
 * ARCH-FIX-01: a POS checkout against the confirmation of another order of the SAME customer sharing the same articles.
 *
 *   php tests/Concurrency/pos_checkout_vs_order_confirmation_race.php [--rounds=4] [--database=commerce_erp_dev_test] [--credit-probe]
 *
 * A third process (the gate) holds the customer's credit row while both queue on it, so the interleaving is not left to
 * chance. CONCURRENCY-FIX-01: no wall-clock barrier. Line protocol on the children's stdin/stdout: the gate prints READY
 * once it holds the row; each child prints READY once booted and starts only on GO; the coordinator releases the first
 * child, waits until InnoDB shows it waiting on a customer_financial_terms lock (performance_schema.data_lock_waits),
 * releases the second, waits until both wait there, and only then tells the gate to RELEASE. Every wait has a timeout
 * (below innodb_lock_wait_timeout) that fails the scenario with the observed state. Odd rounds the confirmation queues first (with the former balance-first POS guard this is a certain deadlock:
 * POS held the balances while waiting for the customer), even rounds the checkout queues first. Rounds 1-2 of each group of
 * four have enough stock (both succeed, reserved = sum of both); rounds 3-4 have stock for one only (one business refusal).
 * Always: InnoDB deadlock counter unchanged (POS checkout retries deadlocks, so only the counter can see them).
 *
 * --credit-probe (in CI since the ARCH-FIX-01 snapshot fix in CreatePosSaleAction) adds `credit_limit_bug_probe`: limit for one order only, enforcement block -> exactly one may be
 * confirmed, also when the checkout queued on the customer lock behind the confirmation.
 */

use App\Actions\Finance\Customers\SaveCustomerFinancialTermsAction;
use App\Actions\Inventory\OpeningStockAction;
use App\Actions\Pos\CreatePosSaleAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Enums\SalesOrderSource;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$options = getopt('', ['rounds::', 'database::', 'credit-probe', 'child::', 'user::', 'target::', 'extra::', 'start::']);
$script = __FILE__;
require __DIR__.'/support/inventory_count_race.php';

/** Line protocol with the coordinator (CONCURRENCY-FIX-01). */
$say = function (string $line): void {
    fwrite(STDOUT, $line."\n");
    fflush(STDOUT);
};
$await = function (string $expected): void {
    $line = fgets(STDIN);
    if ($line === false || trim($line) !== $expected) {
        throw new RuntimeException("Expected [{$expected}] from the coordinator, got ".json_encode($line).'.');
    }
};

if (isset($options['child'])) {
    try {
        $connectionId = (int) DB::selectOne('select connection_id() as id')->id;
        if ($options['child'] === 'gate') {
            DB::transaction(function () use ($options, $say, $await, $connectionId): void {
                DB::table('customer_financial_terms')->where('organization_id', (int) $options['extra'])
                    ->where('customer_id', (int) $options['target'])->lockForUpdate()->first()
                    ?? throw new RuntimeException('The customer has no financial terms row to hold.');
                $say("READY {$connectionId}");
                $await('RELEASE');
            });
        } else {
            $user = User::query()->findOrFail((int) $options['user']);
            $order = SalesOrder::query()->findOrFail((int) $options['target']);
            $organization = Organization::query()->findOrFail($order->organization_id);
            $store = Store::query()->findOrFail($order->store_id);
            $say("READY {$connectionId}");
            $await('GO');
            if ($options['child'] === 'pos') {
                app(CreatePosSaleAction::class)->execute($user, $organization, $store, [
                    'client_operation_id' => (string) Str::uuid(), 'order_id' => $order->id, 'fulfillment_mode' => 'delivery', 'payments' => [],
                ]);
            } else {
                app(ConfirmSalesOrderAction::class)->execute($user, $order);
            }
        }
        $say(json_encode(['ok' => true]));
    } catch (Throwable $e) {
        $say(json_encode($refusal($e)));
    }
    exit(0);
}

/** One customer, one POS cart and one draft order for the same two articles (10 on hand each), `$quantity` of each. */
$scenario = function (string $label, string $quantity, ?string $creditLimit = null) use ($world): array {
    $w = $world($label);
    ['owner' => $owner, 'org' => $org, 'store' => $store, 'warehouse' => $warehouse] = $w;
    $second = new ProductVariant;
    $second->organization_id = $org->id;
    $second->product_id = $w['variant']->product_id;
    $second->sku = 'POS-'.Str::upper(Str::random(8));
    $second->default_sale_price = $second->regular_sale_price = $second->unit_price_ht = '100.0000';
    $second->status = 'active';
    $second->save();
    app(OpeningStockAction::class)->execute($owner, $org, $warehouse, $second, '10.0000', 'race', null, '10');
    $customer = new Customer;
    $customer->forceFill(['organization_id' => $org->id, 'type' => 'individual', 'display_name' => 'Client course', 'status' => 'active'])->save();
    // The terms row must exist: locking a missing row would not serialize anything.
    app(SaveCustomerFinancialTermsAction::class)->execute($owner, $customer, [
        'credit_enabled' => true, 'credit_limit' => $creditLimit ?? '1000000.0000', 'policy' => 'block', 'financial_status' => 'normal',
    ]);
    if ($creditLimit !== null) {
        $org->settings = array_replace($org->settings ?? [], ['customer_credit' => ['enforcement' => 'block']]);
        $org->save();
    }

    $order = function (SalesOrderSource $source) use ($owner, $org, $store, $warehouse, $customer, $w, $second, $quantity): SalesOrder {
        $order = app(CreateSalesOrderAction::class)->execute($owner, $org, $store, [
            'customer_id' => $customer->id, 'sale_date' => now()->toDateString(), 'currency_code' => 'MAD', 'notes' => 'race',
        ], $source);
        if ($source === SalesOrderSource::Pos) {
            $order->pos_warehouse_id = $warehouse->id;
            $order->pos_global_discount_type = 'none';
            $order->pos_global_discount_value = '0.0000';
            $order->pos_fulfillment_mode = 'delivery'; // reserved, not handed over
            $order->pos_shipping_fee = '0.0000';
            $order->save();
        }
        foreach ([$w['variant'], $second] as $variant) {
            app(SaveSalesOrderLineAction::class)->execute($owner, $order->fresh(), [
                'line_type' => 'catalog', 'product_variant_id' => $variant->id, 'warehouse_id' => $warehouse->id,
                'quantity' => $quantity, 'discount_type' => 'none', 'discount_value' => '0.0000',
            ]);
        }

        return $order->fresh();
    };

    return $w + ['customer' => $customer, 'cart' => $order(SalesOrderSource::Pos), 'sale' => $order(SalesOrderSource::Manual)];
};

/** Connections among `$ids` whose transaction waits behind a customer_financial_terms row lock. */
$waitingOnCredit = function (array $ids): int {
    return (int) DB::selectOne(
        'select count(distinct t.PROCESSLIST_ID) as n
         from performance_schema.data_lock_waits w
         join performance_schema.threads t
             on t.THREAD_ID = w.REQUESTING_THREAD_ID
         join performance_schema.data_locks l
             on l.ENGINE = w.ENGINE
             and l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
         where t.PROCESSLIST_ID in ('.implode(',', array_map('intval', $ids)).')
             and l.OBJECT_SCHEMA = database()
             and l.OBJECT_NAME = ?
             and l.LOCK_TYPE = ?
             and l.LOCK_STATUS = ?',
        ['customer_financial_terms', 'RECORD', 'WAITING'],
    )->n;
};

/** @return array{0: list<string>, 1: int} errors (gate or non-business failures) and number of winners */
$run = function (array $s, int $round, string $businessClasses) use ($script, $database, $waitingOnCredit): array {
    $saleFirst = $round % 2 === 1;
    $env = array_merge(getenv(), ['DB_DATABASE' => $database]);
    $spawn = function (array $job) use ($script, $database, $env): array {
        $cmd = [PHP_BINARY, $script, '--child='.$job['child'], '--user='.$job['user'], '--target='.$job['target'], '--database='.$database];
        if (isset($job['extra'])) {
            $cmd[] = '--extra='.$job['extra'];
        }
        $errFile = tempnam(sys_get_temp_dir(), 'pos');
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException("Could not start the {$job['child']} process.");
        }

        return ['job' => $job, 'proc' => $proc, 'pipes' => $pipes, 'err' => $errFile, 'out' => '', 'connection' => null];
    };
    // Blocking read of the READY line (Windows pipes do not support stream_select); EOF means the child ended.
    $ready = function (array &$child): bool {
        $line = fgets($child['pipes'][1]);
        if ($line !== false && preg_match('/^READY (\d+)$/', trim($line), $match) === 1) {
            $child['connection'] = (int) $match[1];

            return true;
        }
        $child['out'] .= (string) $line;

        return false;
    };
    $send = function (array $child, string $line): void {
        @fwrite($child['pipes'][0], $line."\n");
        @fflush($child['pipes'][0]);
    };
    $waitFor = function (array $ids, int $count, float $timeout) use ($waitingOnCredit): bool {
        $deadline = microtime(true) + $timeout;
        do {
            if ($waitingOnCredit($ids) >= $count) {
                return true;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        return false;
    };

    $errors = [];
    $gate = $spawn(['child' => 'gate', 'user' => $s['owner']->id, 'target' => $s['customer']->id, 'extra' => (string) $s['org']->id]);
    $children = [];
    if (! $ready($gate)) {
        $errors[] = 'gate: did not report holding the customer row';
    } else {
        $first = $spawn(['child' => $saleFirst ? 'sale' : 'pos', 'user' => $s['owner']->id, 'target' => ($saleFirst ? $s['sale'] : $s['cart'])->id]);
        $second = $spawn(['child' => $saleFirst ? 'pos' : 'sale', 'user' => $s['owner']->id, 'target' => ($saleFirst ? $s['cart'] : $s['sale'])->id]);
        $children = [&$first, &$second];
        foreach ($children as &$child) {
            $ready($child) || $errors[] = "{$child['job']['child']}: did not report ready";
        }
        unset($child);
        if ($errors === []) {
            // The intended locked state, observed in InnoDB: the first child queues on the gate's row, then the second.
            $send($first, 'GO');
            $waitFor([$first['connection']], 1, 20.0)
                || $errors[] = "{$first['job']['child']}: never waited on the customer credit row within 20 s";
            $send($second, 'GO');
            $waitFor([$first['connection'], $second['connection']], 2, 20.0)
                || $errors[] = "{$second['job']['child']}: both transactions did not wait on the customer credit row together within 20 s";
        }
    }
    $send($gate, 'RELEASE');

    $winners = 0;
    foreach ([&$gate, ...$children] as &$child) {
        fclose($child['pipes'][0]); // a child still waiting for GO stops with an explicit error
        $child['out'] .= (string) stream_get_contents($child['pipes'][1]);
        proc_close($child['proc']);
        $err = (string) @file_get_contents($child['err']);
        @unlink($child['err']);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $child['out']))));
        $r = json_decode((string) end($lines), true)
            ?? ['ok' => false, 'class' => 'ChildCrash', 'message' => Str::limit(trim($child['out'].' '.$err), 300)];
        $isGate = $child['job']['child'] === 'gate';
        if ($r['ok']) {
            $winners += $isGate ? 0 : 1;
        } elseif ($isGate || preg_match('/^('.$businessClasses.')$/', $r['class']) !== 1) {
            $errors[] = "{$child['job']['child']}: unexpected outcome (deadlock / timeout / other): ".json_encode($r);
        }
    }
    unset($child);

    return [$errors, $winners];
};

$rounds = max(1, (int) ($options['rounds'] ?? 4));
echo "POS checkout vs order confirmation (same customer, same articles) on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

for ($round = 1; $round <= $rounds; $round++) {
    $scarce = ($round - 1) % 4 >= 2;
    $quantity = $scarce ? '6.0000' : '2.0000';
    $s = $scenario("R{$round}", $quantity);
    [$errors, $winners] = $run($s, $round, 'ValidationException|PosStockConflictException');

    $expected = $scarce ? 1 : 2;
    $winners === $expected || $errors[] = "expected {$expected} winner(s), got {$winners}";
    $confirmed = DB::table('sales_orders')->where('organization_id', $s['org']->id)->where('status', 'confirmed')->count();
    $confirmed === $winners || $errors[] = "{$confirmed} confirmed order(s) for {$winners} winner(s)";
    $total = bcmul($quantity, (string) $expected, 4);
    foreach (DB::table('inventory_balances')->where('organization_id', $s['org']->id)->orderBy('product_variant_id')->get() as $balance) {
        $active = (string) DB::table('inventory_reservations')->where('organization_id', $s['org']->id)
            ->where('product_variant_id', $balance->product_variant_id)->where('status', 'active')->sum('quantity');
        bccomp((string) $balance->reserved, $total, 4) === 0 || $errors[] = "variant {$balance->product_variant_id}: reserved {$balance->reserved}, expected {$total}";
        bccomp((string) $balance->reserved, $active, 4) === 0 || $errors[] = "variant {$balance->product_variant_id}: reserved {$balance->reserved} differs from active reservations {$active}";
        bccomp((string) $balance->on_hand, '10', 4) === 0 || $errors[] = "variant {$balance->product_variant_id}: on_hand {$balance->on_hand}, expected 10";
    }
    $report("#{$round} ".($scarce ? 'stock for one' : 'stock for both').', '.($round % 2 === 1 ? 'confirmation first' : 'checkout first'), $errors);
}

if (array_key_exists('credit-probe', $options)) {
    for ($round = 1; $round <= 2; $round++) {
        // Each order is 400 (2 articles x 2 x 100): the limit of 500 allows exactly one.
        $s = $scenario("C{$round}", '2.0000', '500.0000');
        [$errors, $winners] = $run($s, $round, 'ValidationException');
        $confirmed = DB::table('sales_orders')->where('organization_id', $s['org']->id)->where('status', 'confirmed')->count();
        ($winners === 1 && $confirmed === 1) || $errors[] = "CREDIT LIMIT: expected exactly 1 confirmed order, got {$confirmed}";
        $report("credit_limit_bug_probe #{$round} ".($round === 1 ? 'confirmation first' : 'checkout first'), $errors);
    }
}

$finish();
