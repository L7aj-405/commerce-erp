<?php

namespace App\Console\Commands;

use App\Enums\FinancePaymentMethod;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\SalesOrderProcurement;
use App\Services\Inventory\Integrity\CommitmentCoverage;
use App\Services\Procurement\SalesOrderProcurementPlanner;
use App\Support\Decimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * PUR-02 D-B7: read-only diagnostics for the owner (staging/production data is not reachable by the agent).
 *
 * Reports: R-11 payments whose supplier differs from their obligations'; R-12 installment plans whose live installments
 * do not add up to the agreed total; R-13 payments whose method their account does not accept today; R-14 approved
 * supplier invoices without a stored control total and purchase-order lines without a price. Record lookups: one
 * requirement (e.g. APV-000001) and one sales order (e.g. SO-000007) with their plan and coverage.
 *
 * It writes nothing, repairs nothing and changes no historical record. Remediation is record-specific and needs the
 * owner's separate approval.
 */
class DiagnoseProcurementFinanceCommand extends Command
{
    protected $signature = 'pur:diagnose
        {--organization= : Organization id (required)}
        {--report=all : all | r11 | r12 | r13 | r14}
        {--requirement= : A requirement number to explain (e.g. APV-000001)}
        {--sales-order= : A sales order number to explain (e.g. SO-000007)}';

    protected $description = 'PUR-02 read-only diagnostics: R-11..R-14 and record lookups (writes nothing)';

    public function handle(SalesOrderProcurementPlanner $planner, CommitmentCoverage $coverage): int
    {
        $organization = Organization::query()->find((int) $this->option('organization'));
        if (! $organization) {
            $this->error('--organization=<id> is required and must exist.');

            return self::INVALID;
        }
        $orgId = (int) $organization->getKey();
        $this->comment("Organization {$orgId} — {$organization->name}. Read-only: nothing is written.");

        $report = strtolower((string) $this->option('report'));
        $lookups = $this->option('requirement') !== null || $this->option('sales-order') !== null;
        if (! $lookups || $report !== 'all') {
            foreach (['r11', 'r12', 'r13', 'r14'] as $name) {
                if ($report === 'all' || $report === $name) {
                    $this->{$name}($orgId);
                }
            }
        }
        if ($this->option('requirement') !== null) {
            $this->requirement($orgId, (string) $this->option('requirement'), $planner);
        }
        if ($this->option('sales-order') !== null) {
            $this->salesOrder($orgId, (string) $this->option('sales-order'), $planner, $coverage);
        }

        return self::SUCCESS;
    }

    /** R-11: a payment whose supplier is not the supplier of an obligation it settles. */
    private function r11(int $orgId): void
    {
        $rows = DB::table('finance_outgoing_payments as p')
            ->join('finance_outgoing_payment_allocations as a', fn ($j) => $j->on('a.outgoing_payment_id', '=', 'p.id')->on('a.organization_id', '=', 'p.organization_id'))
            ->join('finance_obligations as o', fn ($j) => $j->on('o.id', '=', 'a.obligation_id')->on('o.organization_id', '=', 'a.organization_id'))
            ->where('p.organization_id', $orgId)->whereNotNull('o.supplier_id')
            ->where(fn ($q) => $q->whereNull('p.supplier_id')->orWhereColumn('p.supplier_id', '!=', 'o.supplier_id'))
            ->orderBy('p.id')
            ->get(['p.payment_number', 'p.status', 'p.payment_date', 'p.supplier_id as payment_supplier', 'o.obligation_number', 'o.supplier_id as obligation_supplier', 'a.amount']);
        $this->section('R-11 payments with a supplier mismatch', $rows->count());
        $this->tableOf(['Payment', 'Status', 'Date', 'Payment supplier', 'Obligation', 'Obligation supplier', 'Allocated'], $rows);
    }

    /** R-12: plan Σ(live installments) ≠ agreed_total. */
    private function r12(int $orgId): void
    {
        $rows = DB::table('finance_supplier_installment_plans as pl')
            ->leftJoin('finance_obligations as o', fn ($j) => $j->on('o.supplier_installment_plan_id', '=', 'pl.id')->on('o.organization_id', '=', 'pl.organization_id')->whereNull('o.cancelled_at'))
            ->where('pl.organization_id', $orgId)
            ->groupBy('pl.id', 'pl.plan_number', 'pl.agreed_total', 'pl.currency_code')
            ->orderBy('pl.id')
            ->get(['pl.plan_number', 'pl.agreed_total', 'pl.currency_code', DB::raw('COALESCE(SUM(o.planned_amount), 0) as installments_total'), DB::raw('COUNT(o.id) as installments')])
            ->filter(fn ($row) => Decimal::compare((string) $row->agreed_total, (string) $row->installments_total) !== 0)
            ->map(fn ($row) => [$row->plan_number, Decimal::normalize((string) $row->agreed_total), Decimal::normalize((string) $row->installments_total), $row->currency_code, $row->installments,
                Decimal::subtract((string) $row->agreed_total, (string) $row->installments_total)]);
        $this->section('R-12 installment plans whose installments differ from the agreed total', $rows->count());
        $this->table(['Plan', 'Agreed total', 'Σ live installments', 'Currency', 'Installments', 'Difference'], $rows->values()->all());
    }

    /** R-13: method not accepted by the account today (traite → bank transfer), with the account's change history. */
    private function r13(int $orgId): void
    {
        $accounts = DB::table('financial_accounts')->where('organization_id', $orgId)->get(['id', 'code', 'accepted_methods'])->keyBy('id');
        // Instrument-backed = a payment instrument points at the payment (finance_payment_instruments.outgoing_payment_id,
        // unique per organisation): an EXISTS subquery, tenant-scoped, one row per payment.
        $rows = DB::table('finance_outgoing_payments as p')->where('p.organization_id', $orgId)->orderBy('p.id')
            ->select(['p.id', 'p.payment_number', 'p.status', 'p.payment_method', 'p.financial_account_id'])
            ->selectRaw('CASE WHEN EXISTS (SELECT 1 FROM finance_payment_instruments i WHERE i.organization_id = p.organization_id AND i.outgoing_payment_id = p.id) THEN 1 ELSE 0 END as has_instrument')
            ->get()
            ->filter(function ($payment) use ($accounts) {
                $method = FinancePaymentMethod::tryFrom((string) $payment->payment_method);
                $accepted = json_decode((string) ($accounts->get($payment->financial_account_id)?->accepted_methods ?? '[]'), true) ?: [];

                return $method === null || ! in_array($method->accountMethod()->value, $accepted, true);
            })
            ->map(function ($payment) use ($accounts, $orgId) {
                $account = $accounts->get($payment->financial_account_id);
                $history = DB::table('audit_logs')->where('organization_id', $orgId)
                    ->where('auditable_type', FinancialAccount::class)->where('auditable_id', $payment->financial_account_id)
                    ->count();

                return [$payment->payment_number, $payment->status, $payment->payment_method, (int) $payment->has_instrument === 1 ? 'instrument' : 'direct',
                    $account?->code ?? '?', $account?->accepted_methods ?? '[]', $history];
            });
        $this->section('R-13 payments whose method the account does not accept today', $rows->count());
        $this->table(['Payment', 'Status', 'Method', 'Origin', 'Account', 'Accepted today', 'Account audit entries'], $rows->values()->all());
    }

    /** R-14: approved invoices without a stored control total; priced-less purchase-order lines. */
    private function r14(int $orgId): void
    {
        $invoices = DB::table('supplier_invoices')->where('organization_id', $orgId)->where('status', SupplierInvoiceStatus::Approved->value)
            ->whereNull('control_total_ttc')->orderBy('id')->get(['internal_number', 'invoice_number', 'approved_at', 'total_ttc', 'currency_code']);
        $this->section('R-14a approved supplier invoices without a stored control total ("non conservé")', $invoices->count());
        $this->tableOf(['Internal', 'Supplier number', 'Approved at', 'Total TTC', 'Currency'], $invoices);

        $lines = DB::table('purchase_order_lines as l')
            ->join('purchase_orders as po', fn ($j) => $j->on('po.id', '=', 'l.purchase_order_id')->on('po.organization_id', '=', 'l.organization_id'))
            ->where('l.organization_id', $orgId)->whereNull('l.unit_price')->where('po.status', '!=', PurchaseOrderStatus::Cancelled->value)
            ->orderBy('l.id')->get(['po.purchase_order_number', 'po.status', 'l.position', 'l.quantity', 'l.received_quantity']);
        $this->section('R-14b purchase-order lines without a price ("prix non renseigné")', $lines->count());
        $this->tableOf(['PO', 'PO status', 'Line', 'Ordered', 'Received'], $lines);
    }

    private function requirement(int $orgId, string $number, SalesOrderProcurementPlanner $planner): void
    {
        $requirement = SalesOrderProcurement::query()->where('organization_id', $orgId)->where('procurement_number', $number)->first();
        $this->section("Requirement {$number}", $requirement ? 1 : 0);
        if (! $requirement) {
            return;
        }
        $this->table(['Status', 'Supplier', 'Quantity', 'Received', 'Sales order', 'Line', 'Store'], [[
            $requirement->status->value, $requirement->supplier_id ?? '-', (string) $requirement->quantity, (string) $requirement->received_quantity,
            $requirement->sales_order_id, $requirement->sales_order_line_id ?? '-', $requirement->store_id,
        ]]);
        $poLines = DB::table('purchase_order_lines as l')->join('purchase_orders as po', 'po.id', '=', 'l.purchase_order_id')
            ->where('l.organization_id', $orgId)->where('l.sales_order_procurement_id', $requirement->getKey())->orderBy('l.id')
            ->get(['po.purchase_order_number', 'po.status', 'l.quantity', 'l.received_quantity', 'l.closed_quantity', 'l.unit_price']);
        $this->tableOf(['PO', 'Status', 'Ordered', 'Received', 'Closed', 'Unit price'], $poLines);
        $order = SalesOrder::query()->where('organization_id', $orgId)->find($requirement->sales_order_id);
        if ($order) {
            $line = collect($planner->plan($order)['lines'])->firstWhere('line_id', (int) $requirement->sales_order_line_id);
            $this->line('Plan line: '.json_encode(array_intersect_key($line ?? [], array_flip([
                'state', 'quantity', 'shortage', 'uncovered_quantity', 'complementary_quantity', 'order_unavailable_reason', 'remaining_to_order',
            ])), JSON_UNESCAPED_UNICODE));
        }
        $managers = DB::table('audit_logs')->where('organization_id', $orgId)->where('auditable_type', SalesOrderProcurement::class)->where('auditable_id', $requirement->getKey())
            ->orderBy('id')->get(['event', 'actor_id', 'created_at']);
        $this->tableOf(['Audit event', 'Actor', 'At'], $managers);
    }

    private function salesOrder(int $orgId, string $number, SalesOrderProcurementPlanner $planner, CommitmentCoverage $coverage): void
    {
        $order = SalesOrder::query()->where('organization_id', $orgId)->where('order_number', $number)->first();
        $this->section("Sales order {$number}", $order ? 1 : 0);
        if (! $order) {
            return;
        }
        $plan = $planner->plan($order);
        $this->line("Status {$order->status->value}; plan state ".($plan['summary']['state'] ?? '?'));
        $this->table(['Line', 'Variant', 'State', 'Qty', 'Uncovered'], collect($plan['lines'])->map(fn (array $l) => [
            $l['line_id'] ?? '-', $l['product_variant_id'] ?? '-', $l['state'] ?? '-', $l['quantity'] ?? '-', $l['uncovered_quantity'] ?? '-',
        ])->all());
        $variantIds = $order->lines()->whereNotNull('product_variant_id')->pluck('product_variant_id')->map(fn ($id) => (int) $id)->all();
        $shortfalls = $coverage->shortfalls($orgId, $variantIds)->filter(fn ($row) => (int) (data_get($row, 'sales_order_id') ?? data_get($row, 'order_id') ?? 0) === (int) $order->getKey());
        $this->line('CommitmentCoverage shortfalls for this order: '.json_encode($shortfalls->values()->all(), JSON_UNESCAPED_UNICODE));
    }

    private function section(string $title, int $count): void
    {
        $this->newLine();
        $this->info("{$title}: {$count}");
    }

    /** @param  iterable<object>  $rows */
    private function tableOf(array $headers, iterable $rows): void
    {
        $this->table($headers, collect($rows)->map(fn ($row) => array_values((array) $row))->all());
    }
}
