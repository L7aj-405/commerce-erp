<?php

/**
 * INV-01 (INV-C4): two processes post the same approved count session.
 *
 *   php tests/Concurrency/inventory_count_double_post_race.php [--rounds=3] [--database=commerce_erp_dev_test]
 *
 * Invariants: exactly one posting succeeds; the variance (-2) is moved exactly once; InnoDB deadlock counter unchanged.
 */

use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$options = getopt('', ['rounds::', 'database::', 'child::', 'user::', 'target::', 'start::']);
$script = __FILE__;
require __DIR__.'/support/inventory_count_race.php';

if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        $session = InventoryCountSession::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
        while (microtime(true) < (float) $options['start']) {
            usleep(100);
        }
        app(PostInventoryCountAction::class)->execute($user, $session);
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

$rounds = max(1, (int) ($options['rounds'] ?? 3));
echo "Inventory count double posting on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

for ($round = 1; $round <= $rounds; $round++) {
    $w = $world("R{$round}");
    $approver = $member($w['org'], $w['store'], ['inventory.counts.view', 'inventory.counts.approve']);
    $draft = app(SaveInventoryCountDraftAction::class)->execute($w['owner'], $w['org'], ['warehouse_id' => $w['warehouse']->id]);
    $session = app(StartInventoryCountAction::class)->execute($w['owner'], $draft->fresh());
    $line = InventoryCountLine::query()->withoutGlobalScopes()->where('inventory_count_session_id', $session->id)->firstOrFail();
    app(RecordInventoryCountEntryAction::class)->record($w['owner'], $line, '8');
    app(SubmitInventoryCountAction::class)->execute($w['owner'], $session->fresh());
    app(ReviewInventoryCountAction::class)->approve($approver, $session->fresh());

    $job = fn (float $delay): array => ['child' => 'post', 'user' => $w['owner']->id, 'target' => $session->id, 'delay' => $delay];
    $results = $launch([$job(0.0), $job($round % 2 === 0 ? 0.05 : 0.0)]);
    $errors = $unexpected($results);
    $winners = count(array_filter($results, fn (array $x) => $x['r']['ok']));
    $winners === 1 || $errors[] = "expected exactly 1 posting, got {$winners}: ".json_encode(array_column($results, 'r'));
    $moved = DB::table('inventory_movements')->where('organization_id', $w['org']->id)->where('reference_type', 'inventory_count_line')->pluck('quantity');
    $moved->count() === 1 || $errors[] = "expected 1 count movement, got {$moved->count()}";
    bccomp((string) ($moved->first() ?? '0'), '-2', 4) === 0 || $errors[] = 'movement quantity '.json_encode($moved->all());
    $onHand = (string) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->value('on_hand');
    bccomp($onHand, '8', 4) === 0 || $errors[] = "on_hand {$onHand}, expected 8";
    $report("#{$round} two postings of one session", $errors);
}

$finish();
