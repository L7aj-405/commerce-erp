<?php

namespace Tests\Unit\Architecture;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Architecture\Support\SourceAnalyzer;

/**
 * PUR-02 P-04. `inventory_balances` rows must be locked in the canonical order (warehouse_id, product_variant_id),
 * which only InventoryBalanceLocker (lock / lockMany) guarantees. This static (AST) ratchet forbids new direct row
 * locks on balances anywhere else in app/. It never touches a database.
 */
final class InventoryBalanceLockOrderTest extends TestCase
{
    private const LOCKER = 'app/Services/InventoryBalanceLocker.php';

    private const MODEL = 'App\\Models\\InventoryBalance';

    private const DB_FACADE = 'Illuminate\\Support\\Facades\\DB';

    /** Relations that return InventoryBalance rows (Organization, ProductVariant, Warehouse). */
    private const RELATIONS = ['inventoryBalances', 'balances'];

    /** file => [number of direct lock calls, reason]. Counts may only go DOWN. */
    private const ALLOWED = [
        'app/Actions/Inventory/ReconcileReservedBalanceAction.php' => [1, 'Recovery of one balance by id; a single row, locked first in its transaction.'],
        'app/Services/Inventory/Integrity/InventoryReconciliationService.php' => [1, 'Orphan release: one balance, locked first, before its reservation.'],
        'app/Actions/WooCommerce/SyncWooCommerceProductsAction.php' => [1, 'One variant across warehouses, ordered by warehouse_id (canonical); must not create missing rows.'],
        'app/Services/OrganizationDataReset/OrganizationDataResetOperationQuery.php' => [1, 'Administrative data reset releasing sales reservations per balance.'],
        'app/Services/OrganizationDataReset/Selective/SelectiveResetExecutor.php' => [2, 'Administrative selective reset: per-balance update lock and shared-lock consistency re-read.'],
    ];

    public function test_balances_are_only_locked_through_the_locker(): void
    {
        $found = [];
        foreach (SourceAnalyzer::phpFiles('app') as $file) {
            if ($file === self::LOCKER) {
                continue;
            }
            foreach (SourceAnalyzer::units($file) as $unit) {
                $count = $this->directLocks($unit['node']);
                if ($count > 0) {
                    $found[$file] = ($found[$file] ?? 0) + $count;
                }
            }
        }

        $expected = array_map(fn (array $entry) => $entry[0], self::ALLOWED);
        ksort($found);
        ksort($expected);

        $this->assertSame($expected, $found,
            'Direct inventory_balances locks changed. Use InventoryBalanceLocker::lock()/lockMany(); if a lock was removed, lower the allow-list.');
    }

    public function test_the_detector_recognises_the_direct_lock_shapes(): void
    {
        $code = <<<'PHP'
<?php
use App\Models\InventoryBalance;
use Illuminate\Support\Facades\DB;

class Fixture
{
    public function model() { InventoryBalance::query()->where('id', 1)->lockForUpdate()->first(); }
    public function table() { DB::table('inventory_balances as b')->sharedLock()->get(); }
    public function environment() { $table = InventoryBalance::environmentTable(); DB::table($table)->lockForUpdate()->get(); }
    public function builder() { $query = InventoryBalance::query(); $query->where('id', 1)->lockForUpdate()->get(); }
    public function relation($warehouse) { $warehouse->balances()->lockForUpdate()->get(); }
    public function unlocked() { InventoryBalance::query()->get(); }
    public function otherTable() { DB::table('inventory_reservations')->lockForUpdate()->get(); }
}
PHP;
        $traverser = new NodeTraverser(new NameResolver);
        $ast = $traverser->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse($code));

        $counts = [];
        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
            $counts[$method->name->toString()] = $this->directLocks($method);
        }

        $this->assertSame(
            ['model' => 1, 'table' => 1, 'environment' => 1, 'builder' => 1, 'relation' => 1, 'unlocked' => 0, 'otherTable' => 0],
            $counts,
        );
    }

    /** Number of lockForUpdate / sharedLock / lock calls on a balance query inside one method or function. */
    private function directLocks(Node $unit): int
    {
        $finder = new NodeFinder;

        // Variables holding a balance builder or the balance table name.
        $tainted = [];
        foreach ($finder->findInstanceOf($unit, Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && is_string($assign->var->name) && $this->isBalanceExpression($assign->expr, $tainted)) {
                $tainted[$assign->var->name] = true;
            }
        }

        return count($finder->find($unit, fn (Node $node) => $node instanceof Expr\MethodCall
            && $node->name instanceof Node\Identifier
            && in_array($node->name->toString(), ['lockForUpdate', 'sharedLock', 'lock'], true)
            && $this->isBalanceExpression($node->var, $tainted)));
    }

    /**
     * Walks a call chain down to its root.
     *
     * @param  array<string, bool>  $tainted
     */
    private function isBalanceExpression(Expr $expr, array $tainted): bool
    {
        while ($expr instanceof Expr\MethodCall) {
            if ($expr->name instanceof Node\Identifier && in_array($expr->name->toString(), self::RELATIONS, true)) {
                return true;
            }
            $expr = $expr->var;
        }

        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name) && isset($tainted[$expr->name]);
        }

        if (! $expr instanceof Expr\StaticCall || ! $expr->class instanceof Node\Name) {
            return false;
        }

        if ($expr->class->toString() === self::MODEL) {
            return true;
        }

        if ($expr->class->toString() !== self::DB_FACADE || ! isset($expr->args[0])) {
            return false;
        }

        $table = $expr->args[0]->value;

        return $table instanceof Node\Scalar\String_
            ? preg_match('/^inventory_balances\b/', $table->value) === 1
            : $this->isBalanceExpression($table, $tainted);
    }
}
