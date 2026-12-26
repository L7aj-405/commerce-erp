<?php

namespace Tests\Support;

use App\Models\InventoryCountSession;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;

/** INV-01 / INV-02 export helpers: workbook reading and cheap bulk rows (raw inserts, no domain actions). */
abstract class InventoryExportTestCase extends InventoryHistoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Downloads are limited to 10 a minute; these tests are about content, not the rate limit.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function actAs(User $user): User
    {
        $this->activate($user, $this->organization, $this->store);
        $this->actingAs($user);

        return $user;
    }

    /** @param list<string> $permissions */
    protected function actAsMember(array $permissions): User
    {
        $user = $this->member($permissions);
        $this->addStoreMember($this->store, $user);

        return $this->actAs($user);
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    protected function exportConfig(array $columns, string $format = 'xlsx', string $mode = 'raw'): array
    {
        return ['format' => $format, 'mode' => $mode, 'columns' => array_map(fn (string $key) => ['key' => $key, 'visible' => true], $columns)];
    }

    /**
     * The raw workbook as records keyed by column key (the header row is dropped).
     *
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    protected function exportRecords(string $report, array $columns, array $filters = []): array
    {
        $rows = $this->workbook($this->postJson("/exports/{$report}/download", ['config' => $this->exportConfig($columns), 'filters' => $filters])->assertOk());
        array_shift($rows);

        return array_map(fn (array $row) => array_combine($columns, array_pad(array_slice($row, 0, count($columns)), count($columns), '')), $rows);
    }

    /** @return list<list<mixed>> */
    protected function workbook(TestResponse $response): array
    {
        return $this->workbookRows($response->baseResponse->getFile()->getPathname());
    }

    /** @return list<list<mixed>> */
    protected function workbookRows(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        return $rows;
    }

    protected function assertNumberCell(float|int|string $expected, mixed $cell, string $message = ''): void
    {
        $this->assertTrue(is_int($cell) || is_float($cell), trim($message.' is not a numeric cell: '.var_export($cell, true)));
        $this->assertEqualsWithDelta((float) $expected, $cell, 0.00001, $message);
    }

    protected function assertEmptyCell(mixed $cell, string $message = ''): void
    {
        $this->assertSame('', $cell ?? '', $message);
    }

    /**
     * Extra articles "Article massif NNNNN" / BULK-NNNNN, copied from the plug rows.
     *
     * @return list<int> variant ids in SKU order
     */
    protected function bulkVariants(int $count): array
    {
        $product = (array) DB::table('products')->where('id', $this->plug->product_id)->first();
        $variant = (array) DB::table('product_variants')->where('id', $this->plug->id)->first();
        unset($product['id'], $variant['id']);

        $products = [];
        for ($i = 1; $i <= $count; $i++) {
            $products[] = array_merge($product, ['name' => sprintf('Article massif %05d', $i)]);
        }
        foreach (array_chunk($products, 200) as $chunk) {
            DB::table('products')->insert($chunk);
        }
        $productIds = DB::table('products')->where('organization_id', $this->organization->id)->where('name', 'like', 'Article massif %')->orderBy('name')->pluck('id')->all();

        $variants = [];
        foreach ($productIds as $index => $productId) {
            $variants[] = array_merge($variant, ['product_id' => $productId, 'sku' => sprintf('BULK-%05d', $index + 1), 'reference' => null, 'barcode' => null]);
        }
        foreach (array_chunk($variants, 200) as $chunk) {
            DB::table('product_variants')->insert($chunk);
        }

        return DB::table('product_variants')->where('organization_id', $this->organization->id)->where('sku', 'like', 'BULK-%')->orderBy('sku')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** One unit of history per variant in warehouse A (copied from the plug opening movement). */
    protected function bulkMovements(array $variantIds): void
    {
        $movement = (array) DB::table('inventory_movements')->where('organization_id', $this->organization->id)
            ->where('product_variant_id', $this->plug->id)->orderBy('id')->first();
        unset($movement['id']);
        foreach (array_chunk($variantIds, 200) as $chunk) {
            DB::table('inventory_movements')->insert(array_map(fn (int $id) => array_merge($movement, [
                'product_variant_id' => $id, 'quantity' => '1', 'quantity_before' => '0', 'quantity_after' => '1',
                'reference_type' => null, 'reference_id' => null, 'reference' => null,
            ]), $chunk));
        }
    }

    /**
     * Extra lines of a session, copied from its plug line.
     *
     * @param  list<int>  $variantIds
     * @param  array<string, mixed>  $attributes
     */
    protected function bulkCountLines(InventoryCountSession $session, array $variantIds, array $attributes = []): void
    {
        $line = (array) DB::table('inventory_count_lines')->where('inventory_count_session_id', $session->id)
            ->where('product_variant_id', $this->plug->id)->first();
        unset($line['id']);
        foreach (array_chunk($variantIds, 200) as $chunk) {
            DB::table('inventory_count_lines')->insert(array_map(
                fn (int $id) => array_merge($line, $attributes, ['product_variant_id' => $id, 'posted_movement_id' => null]), $chunk));
        }
    }
}
