<?php

/**
 * INV-01 / INV-02: the posting of an approved count dated D (yesterday) runs against the closing of the period through D.
 *
 *   php tests/Concurrency/inventory_count_post_vs_period_close_race.php [--rounds=4] [--database=commerce_erp_dev_test]
 *
 * Invariants: the posting always succeeds, and exactly one of
 *   (a) the posting committed first: the closing succeeds and its snapshot includes the variance (8, value 80);
 *   (b) the closing ran first: it is refused because the count is still open in the period, and leaves nothing
 *       (no closure, no snapshot, closed_through empty); closing again afterwards includes the variance.
 * A closing that succeeds without the variance, a variance moved twice, any other exception, or an InnoDB deadlock fails.
 * A closing can never win over an approved count (it refuses open counts), so "posting refused: period closed" is a failure.
 *
 * Safety: local *_test / *_dev MySQL databases only; every round creates its own organization. Requires a migrated database.
 */

use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

$options = getopt('', ['rounds::', 'database::', 'child::', 'user::', 'target::', 'extra::', 'start::']);
$script = __FILE__;
require __DIR__.'/support/inventory_count_race.php';

if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        $wait = function () use ($options): void {
            while (microtime(true) < (float) $options['start']) {
                usleep(100);
            }
        };
        if ($options['child'] === 'close') {
            $org = Organization::query()->findOrFail((int) $options['target']);
            $wait();
            app(ManageInventoryPeriodAction::class)->close($user, $org, $options['extra']);
        } else {
            $session = InventoryCountSession::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            $wait();
            app(PostInventoryCountAction::class)->execute($user, $session);
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

$rounds = max(1, (int) ($options['rounds'] ?? 4));
echo "Inventory count posting vs period closing on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

/** Set both clocks: models use Carbon, actions may use CarbonImmutable. */
$clock = function (?string $instant): void {
    Carbon::setTestNow($instant);
    CarbonImmutable::setTestNow($instant);
};

for ($round = 1; $round <= $rounds; $round++) {
    $day = now()->subDay()->toDateString();

    // Opening, start and approval happen on D, so the count is dated D.
    $clock($day.' 10:00:00');
    $w = $world("R{$round}");
    $approver = $member($w['org'], $w['store'], ['inventory.counts.view', 'inventory.counts.approve']);
    $draft = app(SaveInventoryCountDraftAction::class)->execute($w['owner'], $w['org'], ['warehouse_id' => $w['warehouse']->id]);
    $session = app(StartInventoryCountAction::class)->execute($w['owner'], $draft->fresh());
    $line = InventoryCountLine::query()->withoutGlobalScopes()->where('inventory_count_session_id', $session->id)->firstOrFail();
    app(RecordInventoryCountEntryAction::class)->record($w['owner'], $line, '8');
    app(SubmitInventoryCountAction::class)->execute($w['owner'], $session->fresh());
    app(ReviewInventoryCountAction::class)->approve($approver, $session->fresh());
    $clock(null);

    // Alternate the head start so both serialisation orders are exercised.
    [$closeDelay, $postDelay] = [[0.0, 0.0], [0.5, 0.0], [0.0, 0.5], [0.0, 0.02]][($round - 1) % 4];
    $results = $launch([
        ['child' => 'close', 'user' => $w['owner']->id, 'target' => $w['org']->id, 'extra' => $day, 'delay' => $closeDelay],
        ['child' => 'post', 'user' => $w['owner']->id, 'target' => $session->id, 'delay' => $postDelay],
    ]);
    $results = array_column($results, 'r');
    [$close, $post] = [$results[0], $results[1]];

    $errors = [];
    $orgId = (int) $w['org']->id;
    $post['ok'] || $errors[] = 'posting did not succeed: '.json_encode($post);
    $closures = fn (): int => DB::table('inventory_period_closures')->where('organization_id', $orgId)->count();
    if (! $close['ok']) {
        ($close['class'] === 'ValidationException' && str_contains($close['message'], 'INV-'))
            || $errors[] = 'closing: unexpected outcome (deadlock / timeout / other): '.json_encode($close);
        $closures() === 0 || $errors[] = 'a refused closing left a closure';
        $lock = DB::table('inventory_period_locks')->where('organization_id', $orgId)->value('closed_through');
        $lock === null || $errors[] = "a refused closing set closed_through {$lock}";
        if ($post['ok']) {
            app(ManageInventoryPeriodAction::class)->close(User::query()->findOrFail($w['owner']->id), $w['org']->fresh(), $day);
        }
    }
    $moved = DB::table('inventory_movements')->where('organization_id', $orgId)->where('reference_type', 'inventory_count_line')->get();
    $moved->count() === 1 || $errors[] = "expected 1 count movement, got {$moved->count()}";
    str_starts_with((string) ($moved->first()->occurred_at ?? ''), $day) || $errors[] = 'count movement is not dated D';
    $onHand = (string) DB::table('inventory_balances')->where('organization_id', $orgId)->value('on_hand');
    bccomp($onHand, '8', 4) === 0 || $errors[] = "on_hand {$onHand}, expected 8";
    $closure = DB::table('inventory_period_closures')->where('organization_id', $orgId)->first();
    if ($closure === null) {
        $errors[] = 'no closing was recorded';
    } else {
        $rows = DB::table('inventory_period_snapshots')->where('inventory_period_closure_id', $closure->id)->get();
        $quantity = (string) ($rows->whereNotNull('warehouse_id')->first()->quantity ?? '0');
        $value = (string) ($rows->whereNull('warehouse_id')->first()->value ?? '0');
        bccomp($quantity, '8', 4) === 0 || $errors[] = "snapshot quantity {$quantity}, expected 8 (variance missing)";
        bccomp($value, '80', 4) === 0 || $errors[] = "snapshot value {$value}, expected 80";
    }
    $report("#{$round} posting vs closing (".($close['ok'] ? 'posting first' : 'closing refused: open count').')', $errors);
}

$finish();
