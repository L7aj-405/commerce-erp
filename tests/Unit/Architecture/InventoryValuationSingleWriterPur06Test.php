<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * PUR-06 T09: InventoryCostEngine is the only writer of the cost states and the valuation ledger, and every writer of a
 * stock movement calls it. Backup, data reset and Test Mode guard only name the tables; the read side only reads them.
 */
class InventoryValuationSingleWriterPur06Test extends TestCase
{
    private const ENGINE = 'Services/Inventory/Valuation/InventoryCostEngine.php';

    private const TABLES = '(?:inventory_cost_states|inventory_valuation_entries)';

    public function test_only_the_cost_engine_writes_the_valuation_tables(): void
    {
        $write = '(?:insert|insertOrIgnore|insertGetId|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement|create|forceCreate|updateOrCreate|firstOrCreate|save|forceFill)';
        $patterns = [
            'model instantiation' => '/new\s+\\\\?(?:App\\\\Models\\\\)?(?:InventoryValuationEntry|InventoryCostState)\b/',
            'query-builder write' => "/table\(\s*['\"]".self::TABLES."(?:\s+as\s+\w+)?['\"]\s*\)[^;]*?->{$write}\(/s",
            'model write' => "/\b(?:InventoryValuationEntry|InventoryCostState)::[^;]*?(?:->|::){$write}\(/s",
            'raw SQL write' => '/(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM)\s+`?'.self::TABLES.'\b/i',
        ];

        $offenders = [];
        foreach ($this->sources() as $file => $source) {
            if ($file === self::ENGINE) {
                continue;
            }
            foreach ($patterns as $label => $pattern) {
                if (preg_match($pattern, $source) === 1) {
                    $offenders[] = "{$file}: {$label}";
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_every_stock_movement_writer_values_its_movement(): void
    {
        $writers = [];
        $silent = [];
        foreach ($this->sources() as $file => $source) {
            if (preg_match('/new\s+InventoryMovement\b|InventoryMovement::(?:create|forceCreate|insert)\(|table\(\s*[\'"]inventory_movements[\'"]\s*\)\s*->insert/', $source) !== 1) {
                continue;
            }
            $writers[] = $file;
            if (preg_match('/->(?:recordMovement|recordPurchaseReceipt|recordTransfer)\(/', $source) !== 1) {
                $silent[] = $file;
            }
        }

        $this->assertGreaterThanOrEqual(10, count($writers), 'The scan no longer finds the movement writers.');
        $this->assertSame([], $silent);
    }

    /** @return iterable<string, string> path relative to app/ => source */
    private function sources(): iterable
    {
        $root = dirname(__DIR__, 3).'/app';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                yield str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
