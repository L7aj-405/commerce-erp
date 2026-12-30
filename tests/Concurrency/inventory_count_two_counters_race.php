<?php

/**
 * INV-01 (C1-5): two counters record on the same line concurrently.
 *
 *   php tests/Concurrency/inventory_count_two_counters_race.php [--rounds=5] [--database=commerce_erp_dev_test]
 *
 * Invariants: both entries persisted; line counted quantity = their sum (4 + 3 = 7); status counted; InnoDB deadlock
 * counter unchanged. A sum of only one entry means the line was recomputed from a stale REPEATABLE READ snapshot.
 */

use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Models\InventoryCountLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$options = getopt('', ['rounds::', 'database::', 'child::', 'user::', 'target::', 'extra::', 'start::']);
$script = __FILE__;
require __DIR__.'/support/inventory_count_race.php';

if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        $line = InventoryCountLine::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        app(RecordInventoryCountEntryAction::class)->record($user, $line, $options['extra']);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

$rounds = max(1, (int) ($options['rounds'] ?? 5));
echo "Inventory count two counters on one line on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

for ($round = 1; $round <= $rounds; $round++) {
    $w = $world("R{$round}");
    $counter = $member($w['org'], $w['store'], ['inventory.counts.view', 'inventory.counts.count']);
    $draft = app(SaveInventoryCountDraftAction::class)->execute($w['owner'], $w['org'], ['warehouse_id' => $w['warehouse']->id]);
    $session = app(StartInventoryCountAction::class)->execute($w['owner'], $draft->fresh());
    $line = InventoryCountLine::query()->withoutGlobalScopes()->where('inventory_count_session_id', $session->id)->firstOrFail();

    $results = $launch([
        ['child' => 'count', 'user' => $w['owner']->id, 'target' => $line->id, 'extra' => '4'],
        ['child' => 'count', 'user' => $counter->id, 'target' => $line->id, 'extra' => '3'],
    ]);
    $errors = $unexpected($results);
    $winners = count(array_filter($results, fn (array $x) => $x['r']['ok']));
    $winners === 2 || $errors[] = "expected both entries, got {$winners}: ".json_encode(array_column($results, 'r'));
    $entries = DB::table('inventory_count_entries')->where('inventory_count_line_id', $line->id)->count();
    $entries === 2 || $errors[] = "expected 2 entries, got {$entries}";
    $counted = (string) DB::table('inventory_count_lines')->where('id', $line->id)->value('counted_quantity');
    bccomp($counted === '' ? '0' : $counted, '7', 4) === 0 || $errors[] = "LOST UPDATE: counted {$counted}, expected 7";
    $report("#{$round} two concurrent counts", $errors);
}

$finish();
