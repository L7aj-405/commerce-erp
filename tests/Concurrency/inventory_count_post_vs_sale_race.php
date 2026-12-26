<?php

/**
 * INV-01 (C1-4, C1-8): posting a cut-off count against a concurrent stock-out on the variance article.
 *
 *   php tests/Concurrency/inventory_count_post_vs_sale_race.php [--rounds=4] [--database=commerce_erp_dev_test]
 *
 * Stock 10, counted 8 (variance -2), concurrent out of 3 (manual adjustment standing for a sale). Invariants: both succeed;
 * on_hand = 10 - 2 - 3 = 5 (no lost update); Σ movements = on_hand; InnoDB deadlock counter unchanged. Odd rounds delay the
 * second child, even rounds the first.
 */

use App\Actions\Inventory\AdjustInventoryAction;
use App\Actions\Inventory\Counts\PostInventoryCountAction;
use App\Actions\Inventory\Counts\RecordInventoryCountEntryAction;
use App\Actions\Inventory\Counts\ReviewInventoryCountAction;
use App\Actions\Inventory\Counts\SaveInventoryCountDraftAction;
use App\Actions\Inventory\Counts\StartInventoryCountAction;
use App\Actions\Inventory\Counts\SubmitInventoryCountAction;
use App\Enums\InventoryMovementType;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

$options = getopt('', ['rounds::', 'database::', 'child::', 'user::', 'target::', 'extra::', 'start::']);
$script = __FILE__;
require __DIR__.'/support/inventory_count_race.php';

if (isset($options['child'])) {
    try {
        $user = User::query()->findOrFail((int) $options['user']);
        if ($options['child'] === 'post') {
            $session = InventoryCountSession::query()->withoutGlobalScopes()->findOrFail((int) $options['target']);
            while (microtime(true) < (float) $options['start']) {
                usleep(100);
            }
            app(PostInventoryCountAction::class)->execute($user, $session);
        } else {
            [$warehouseId, $variantId] = explode(':', $options['extra']);
            $organization = Organization::query()->findOrFail((int) $options['target']);
            $warehouse = Warehouse::query()->withoutGlobalScopes()->findOrFail((int) $warehouseId);
            $variant = ProductVariant::query()->withoutGlobalScopes()->findOrFail((int) $variantId);
            while (microtime(true) < (float) $options['start']) {
                usleep(100);
            }
            app(AdjustInventoryAction::class)->execute($user, $organization, $warehouse, $variant, InventoryMovementType::AdjustmentOut, '3', 'race sale');
        }
        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        echo json_encode($refusal($e));
    }
    exit(0);
}

$rounds = max(1, (int) ($options['rounds'] ?? 4));
echo "Inventory count posting vs stock-out on mysql://{$host}/{$actualDb} - {$rounds} round(s)\n";

for ($round = 1; $round <= $rounds; $round++) {
    $w = $world("R{$round}");
    $approver = $member($w['org'], $w['store'], ['inventory.counts.view', 'inventory.counts.approve']);
    $draft = app(SaveInventoryCountDraftAction::class)->execute($w['owner'], $w['org'], ['warehouse_id' => $w['warehouse']->id]);
    $session = app(StartInventoryCountAction::class)->execute($w['owner'], $draft->fresh());
    $line = InventoryCountLine::query()->withoutGlobalScopes()->where('inventory_count_session_id', $session->id)->firstOrFail();
    app(RecordInventoryCountEntryAction::class)->record($w['owner'], $line, '8');
    app(SubmitInventoryCountAction::class)->execute($w['owner'], $session->fresh());
    app(ReviewInventoryCountAction::class)->approve($approver, $session->fresh());

    $results = $launch([
        ['child' => 'post', 'user' => $w['owner']->id, 'target' => $session->id, 'delay' => $round % 2 === 0 ? 0.05 : 0.0],
        ['child' => 'sale', 'user' => $w['owner']->id, 'target' => $w['org']->id, 'delay' => $round % 2 === 1 ? 0.05 : 0.0,
            'extra' => $w['warehouse']->id.':'.$w['variant']->id],
    ]);
    $errors = $unexpected($results);
    $winners = count(array_filter($results, fn (array $x) => $x['r']['ok']));
    $winners === 2 || $errors[] = "expected both to succeed, got {$winners}: ".json_encode(array_column($results, 'r'));
    $onHand = (string) DB::table('inventory_balances')->where('organization_id', $w['org']->id)->value('on_hand');
    bccomp($onHand, '5', 4) === 0 || $errors[] = "LOST UPDATE: on_hand {$onHand}, expected 5";
    $sum = (string) DB::table('inventory_movements')->where('organization_id', $w['org']->id)->sum('quantity');
    bccomp($sum, $onHand, 4) === 0 || $errors[] = "movements sum {$sum} differs from on_hand {$onHand}";
    $report("#{$round} posting vs stock-out", $errors);
}

$finish();
