<?php

namespace App\Console\Commands;

use App\Enums\PaymentMethod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY diagnosis of payment data and invoice payment summaries. Nothing is repaired, no cash
 * payment is presumed wrong, and only identifiers are printed. Each finding says how sure it is:
 *
 *   violation   data that the application's own rules cannot produce
 *   potential   likely stale or mis-keyed: confirm with the payment evidence
 *   historical  can be a legitimate snapshot of what was true at the time
 */
class PaymentConsistencyReportCommand extends Command
{
    protected $signature = 'finance:payment-consistency-report {--organization= : Limit to one organization id}';

    protected $description = 'List payment / invoice payment-method inconsistencies (read-only)';

    private const CATEGORIES = [
        'currency_mismatch' => ['violation', 'Payment currency differs from its financial account'],
        'allocation_mismatch' => ['violation', 'Posted payment of an order whose allocations do not equal its amount'],
        'method_not_accepted' => ['historical', 'Account no longer (or never) accepts the payment method: the account settings may have changed'],
        'draft_summary_differs' => ['potential', 'Draft invoice payment method differs from the posted payments'],
        'issued_after_correction' => ['potential', 'Issued invoice shows the payment method from before a recorded correction: document review required'],
        'issued_summary_differs' => ['historical', 'Issued invoice payment method differs from the posted payments (manual wording or later movements are possible)'],
    ];

    public function handle(): int
    {
        $organization = $this->option('organization') !== null ? (int) $this->option('organization') : null;
        $findings = [];
        $add = function (string $category, int $org, string $kind, int $id, string $reference) use (&$findings) {
            $findings[] = [self::CATEGORIES[$category][0], $category, $org, $kind, $id, $reference];
        };

        $this->payments($organization, $add);
        $this->invoices($organization, $add);

        if ($findings === []) {
            $this->info('No payment inconsistency found.');

            return self::SUCCESS;
        }
        $this->table(['Level', 'Category', 'Org', 'Record', 'Id', 'Reference'], $findings);
        foreach (collect($findings)->countBy(fn (array $row) => $row[1]) as $category => $count) {
            $this->line("{$category}: {$count} — ".self::CATEGORIES[$category][1]);
        }
        $this->warn('Nothing was modified. Every correction needs the payment evidence and an authorized user.');

        return self::SUCCESS;
    }

    private function payments(?int $organization, callable $add): void
    {
        DB::table('payments as p')
            ->join('financial_accounts as a', fn ($join) => $join->on('a.id', '=', 'p.financial_account_id')->on('a.organization_id', '=', 'p.organization_id'))
            ->where('p.status', 'posted')
            ->when($organization, fn ($query) => $query->where('p.organization_id', $organization))
            ->select(['p.id', 'p.organization_id', 'p.payment_number', 'p.method', 'p.currency_code', 'p.customer_id', 'p.amount', 'a.currency_code as account_currency', 'a.accepted_methods'])
            ->selectRaw('(SELECT COALESCE(SUM(x.amount), 0) FROM payment_allocations x WHERE x.organization_id = p.organization_id AND x.payment_id = p.id) as allocated')
            ->orderBy('p.id')
            ->chunk(500, function ($rows) use ($add) {
                foreach ($rows as $row) {
                    $report = fn (string $category) => $add($category, (int) $row->organization_id, 'payment', (int) $row->id, $row->payment_number);
                    if ($row->currency_code !== $row->account_currency) {
                        $report('currency_mismatch');
                    }
                    // A customer-account payment may be partly unallocated (an advance); an order payment may not.
                    if ($row->customer_id === null && bccomp((string) $row->allocated, (string) $row->amount, 4) !== 0) {
                        $report('allocation_mismatch');
                    }
                    if (! in_array($row->method, json_decode((string) $row->accepted_methods, true) ?: [], true)) {
                        $report('method_not_accepted');
                    }
                }
            });
    }

    private function invoices(?int $organization, callable $add): void
    {
        DB::table('invoices')
            ->whereNull('sandbox_id')->whereIn('status', ['draft', 'issued'])
            ->when($organization, fn ($query) => $query->where('organization_id', $organization))
            ->orderBy('id')
            ->select(['id', 'organization_id', 'sales_order_id', 'status', 'invoice_number', 'payment_method_summary', 'issued_at'])
            ->chunk(500, function ($rows) use ($add) {
                $organizations = $rows->pluck('organization_id')->unique()->values();
                $methods = DB::table('payment_allocations as x')
                    ->join('payments as p', fn ($join) => $join->on('p.id', '=', 'x.payment_id')->on('p.organization_id', '=', 'x.organization_id'))
                    ->whereIn('x.organization_id', $organizations)->whereIn('x.sales_order_id', $rows->pluck('sales_order_id'))->where('p.status', 'posted')
                    ->get(['x.sales_order_id', 'p.method'])->groupBy('sales_order_id');
                // Orders with a correction, and when it happened.
                $corrected = DB::table('payment_corrections as c')
                    ->join('payment_allocations as x', fn ($join) => $join->on('x.payment_id', '=', 'c.replacement_payment_id')->on('x.organization_id', '=', 'c.organization_id'))
                    ->whereIn('c.organization_id', $organizations)->whereIn('x.sales_order_id', $rows->pluck('sales_order_id'))->get(['x.sales_order_id', 'c.created_at'])->groupBy('sales_order_id');
                foreach ($rows as $row) {
                    $canonical = PaymentMethod::summary(($methods[$row->sales_order_id] ?? collect())->pluck('method')->all());
                    if ((string) $row->payment_method_summary === $canonical) {
                        continue;
                    }
                    $category = match (true) {
                        $row->status === 'draft' => 'draft_summary_differs',
                        ($corrected[$row->sales_order_id] ?? collect())->contains(fn ($c) => $c->created_at >= $row->issued_at) => 'issued_after_correction',
                        default => 'issued_summary_differs',
                    };
                    $add($category, (int) $row->organization_id, 'invoice', (int) $row->id, $row->invoice_number ?? 'draft');
                }
            });
    }
}
