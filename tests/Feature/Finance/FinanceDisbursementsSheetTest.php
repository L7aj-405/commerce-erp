<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\ManageFinanceObligationAction;
use App\Services\Finance\Export\FinanceAccountantWorkbookExport;
use App\Services\Finance\FinancePeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\PaymentTestCase;

/** GF-07: the accountant workbook names what left the company, once per payment, and only for members who may read it. */
class FinanceDisbursementsSheetTest extends PaymentTestCase
{
    /** @return array<string, list<list<string>>> sheet name => rows (text of each cell) */
    private function read(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'dossier_').'.xlsx';
        file_put_contents($path, $bytes);
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = array_map(fn ($cell) => $cell->getValue() instanceof \DateTimeInterface ? $cell->getValue()->format('Y-m-d') : (string) $cell->getValue(), $row->getCells());
            }
        }
        $reader->close();
        @unlink($path);

        return $sheets;
    }

    public function test_a_payment_settling_two_obligations_is_listed_once_and_only_with_permission(): void
    {
        [$owner, $org, $store, , $account] = $this->paymentFixture('100.0000');
        $make = fn (string $label) => app(ManageFinanceObligationAction::class)->create($owner, $org, [
            'store_id' => null, 'category' => 'supplier', 'label' => $label, 'supplier_id' => null, 'beneficiary_name' => 'Atlas',
            'reference' => null, 'due_date' => '2026-11-10', 'planned_amount' => '100.0000', 'currency_code' => 'MAD',
            'planned_payment_method' => 'bank_transfer', 'preferred_financial_account_id' => null, 'notes' => null,
        ]);
        [$one, $two] = [$make('Facture A'), $make('Facture B')];
        $paymentId = DB::table('finance_outgoing_payments')->insertGetId([
            'organization_id' => $org->id, 'store_id' => $store->id, 'payment_number' => 'OUT-1', 'financial_account_id' => $account->id,
            'payment_method' => 'bank_transfer', 'amount' => '150.0000', 'currency_code' => 'MAD', 'payment_date' => '2026-11-12',
            'status' => 'posted', 'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([[$one, '100.0000'], [$two, '50.0000']] as [$obligation, $amount]) {
            DB::table('finance_outgoing_payment_allocations')->insert(['organization_id' => $org->id, 'outgoing_payment_id' => $paymentId, 'obligation_id' => $obligation->id, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
        }

        $export = app(FinanceAccountantWorkbookExport::class);
        $period = FinancePeriod::fromMonth('2026-11');

        $without = $this->read($export->build($org, $period, null));
        $this->assertArrayNotHasKey('Décaissements et charges', $without, 'the sheet needs the month-end permission');

        $with = $this->read($export->build($org, $period, null, true));
        $rows = $with['Décaissements et charges'];
        $payments = array_values(array_filter($rows, fn (array $r) => ($r[0] ?? '') === 'OUT-1'));
        $this->assertCount(1, $payments, 'one row per payment, however many obligations it settles');
        $this->assertStringContainsString('Facture A', $payments[0][6]);
        $this->assertStringContainsString('Facture B', $payments[0][6]);
        $this->assertEquals(150.0, (float) $payments[0][5]);
    }
}
