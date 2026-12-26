<?php

/**
 * PUR-04: one awarded supplier consultation converted into purchase orders N times at once.
 *
 *   php tests/Concurrency/supplier_consultation_double_conversion_race.php [--sessions=4] [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Real actions, separate PHP processes (separate MySQL sessions), one start barrier. Each round: a sent consultation of 2
 * lines answered by 2 suppliers, line 1 awarded to the first and line 2 to the second; N sessions call convert.
 *
 * Invariants: exactly 2 purchase orders in total (one per supplier), created by exactly one session; each awarded quotation
 * line is linked by exactly one purchase-order line, priced from it with price_source quotation; consultation closed;
 * exactly one supplier_consultation.converted audit row; the other sessions create nothing or get a ValidationException;
 * no other exception; InnoDB deadlock counter unchanged.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Procurement\Consultations\AwardSupplierConsultationAction;
use App\Actions\Procurement\Consultations\RecordSupplierQuotationAction;
use App\Actions\Procurement\Consultations\SaveSupplierConsultationAction;
use App\Actions\Procurement\Consultations\TransitionSupplierConsultationAction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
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
        $target = SupplierConsultation::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        $created = app(AwardSupplierConsultationAction::class)->convert($user, $target)->count();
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
/** A sent consultation of 2 lines, answered by 2 suppliers, each awarded one line. */
$awarded = function (string $label) use ($tenant): array {
    [$owner, $org, $store] = $tenant($label);
    $variants = [];
    foreach (['XLR', 'Jack'] as $name) {
        $product = new Product;
        $product->organization_id = $org->id;
        $product->name = $name;
        $product->status = 'active';
        $product->save();
        $variant = new ProductVariant;
        $variant->organization_id = $org->id;
        $variant->product_id = $product->id;
        $variant->sku = 'PUR-'.Str::upper(Str::random(8));
        $variant->default_sale_price = $variant->regular_sale_price = $variant->unit_price_ht = '100.0000';
        $variant->status = 'active';
        $variant->save();
        $variants[] = $variant;
    }
    $suppliers = [];
    foreach (['MIFA', 'Sonorex'] as $name) {
        $supplier = new Supplier;
        $supplier->organization_id = $org->id;
        $supplier->name = $name;
        $supplier->default_currency_code = 'MAD';
        $supplier->active = true;
        $supplier->save();
        $suppliers[] = $supplier;
    }

    $consultation = app(SaveSupplierConsultationAction::class)->execute($owner, $org, null, [
        'store_id' => $store->id, 'currency_code' => 'MAD',
        'lines' => array_map(fn (ProductVariant $v) => ['product_variant_id' => $v->id, 'quantity' => '2'], $variants),
        'supplier_ids' => [$suppliers[0]->id, $suppliers[1]->id],
    ]);
    app(TransitionSupplierConsultationAction::class)->send($owner, $consultation);
    $lineIds = DB::table('supplier_consultation_lines')->where('supplier_consultation_id', $consultation->id)->orderBy('position')->pluck('id')->all();

    $awards = [];
    $expected = []; // awarded quotation line id => [supplier id, unit price]
    foreach ($suppliers as $index => $supplier) {
        $price = (string) (10 + $index);
        $quotation = app(RecordSupplierQuotationAction::class)->execute($owner, $consultation, ['supplier_id' => $supplier->id,
            'lines' => array_map(fn ($lineId) => ['supplier_consultation_line_id' => (int) $lineId, 'unit_price' => $price, 'tax_rate' => '0'], $lineIds)]);
        $quotationLine = $quotation->lines->firstWhere('supplier_consultation_line_id', $lineIds[$index]);
        $awards[] = ['supplier_consultation_line_id' => (int) $lineIds[$index], 'supplier_quotation_line_id' => (int) $quotationLine->id];
        $expected[(int) $quotationLine->id] = [(int) $supplier->id, (float) $price];
    }
    app(AwardSupplierConsultationAction::class)->award($owner, $consultation, $awards);

    return compact('owner', 'org', 'store', 'consultation', 'expected');
};

echo "Concurrent conversion of a supplier consultation on mysql://{$host}/{$actualDb} - {$rounds} round(s), {$sessions} buyers\n";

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
    $w = $awarded("R{$round}");
    $results = $launch(array_fill(0, $sessions, ['child' => 'convert', 'user' => $w['owner']->id, 'target' => $w['consultation']->id]));
    $errors = $unexpected($results);
    $creators = array_values(array_filter($results, fn (array $x) => $x['r']['ok'] && $x['r']['created'] > 0));
    (count($creators) === 1 && $creators[0]['r']['created'] === 2)
        || $errors[] = 'expected exactly one session to create 2 purchase orders, got '.json_encode(array_column(array_column($creators, 'r'), 'created'));

    $orders = DB::table('purchase_orders')->where('organization_id', $w['org']->id)->get()->keyBy('id');
    $poLines = DB::table('purchase_order_lines')->where('organization_id', $w['org']->id)->get();
    $status = DB::table('supplier_consultations')->where('id', $w['consultation']->id)->value('status');
    $audits = DB::table('audit_logs')->where('organization_id', $w['org']->id)->where('event', 'supplier_consultation.converted')->count();

    ($orders->count() === 2 && $orders->pluck('supplier_id')->unique()->count() === 2)
        || $errors[] = "expected 2 purchase orders, one per supplier, got {$orders->count()}";
    $poLines->count() === 2 || $errors[] = "expected 2 purchase-order lines, got {$poLines->count()}";
    foreach ($w['expected'] as $quotationLineId => [$supplierId, $price]) {
        $linked = $poLines->where('supplier_quotation_line_id', $quotationLineId);
        if ($linked->count() !== 1) {
            $errors[] = "quotation line {$quotationLineId} linked by {$linked->count()} purchase-order line(s)";

            continue;
        }
        $line = $linked->first();
        ((int) ($orders->get($line->purchase_order_id)?->supplier_id) === $supplierId && (float) $line->unit_price === $price)
            || $errors[] = "quotation line {$quotationLineId}: wrong supplier or price {$line->unit_price}";
    }
    $poLines->every(fn ($line) => $line->price_source === 'quotation') || $errors[] = 'a line is not priced from its quotation';
    $status === 'closed' || $errors[] = "consultation status {$status}, expected closed";
    $audits === 1 || $errors[] = "expected one conversion audit row, got {$audits}";
    $report("#{$round} {$sessions} conversions of one consultation", $errors);
}

$delta = $deadlocks() - $before;
echo "InnoDB deadlocks during run (server-wide): +{$delta}\n";
if ($delta > 0) {
    $failures++;
}
echo ($failures === 0 ? 'PASSED' : 'FAILED')." - {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
