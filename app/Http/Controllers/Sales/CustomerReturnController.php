<?php

namespace App\Http\Controllers\Sales;

use App\Actions\Returns\CancelCustomerReturnAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ProcessCustomerReturnFinancialsAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Actions\Returns\RefundCustomerReturnAction;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalesOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\CustomerReturn;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\SalesOrder;
use App\Policies\CustomerReturnPolicy;
use App\Services\ActiveTenantContext;
use App\Services\Finance\ReturnRefundBoundary;
use App\Services\ReturnPolicyService;
use App\Services\Returns\ReturnableQuantities;
use App\Services\Returns\ReturnConditionStock;
use App\Services\Returns\ReturnDestinations;
use App\Services\Returns\ReturnInvoiceAttribution;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CustomerReturnController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        $this->authorize('viewAny', [CustomerReturn::class, $organization, $store]);

        return Inertia::render('Sales/Returns/Index', [
            // R04: finance finds the received returns that await a credit note; warehouse staff get no amounts.
            'returns' => CustomerReturn::query()->where('organization_id', $organization->id)->where('store_id', $store->id)
                ->with('salesOrder:id,order_number,customer_name')
                ->when($request->query('financial') === 'pending', fn ($query) => $query->whereIn('id', $this->awaitingCreditNoteIds($organization->id, $store->id)))
                ->latest('id')->paginate(25)->withQueryString()
                ->through(fn (CustomerReturn $return) => CustomerReturnPolicy::seesAmounts($request->user(), $organization->id) ? $return
                    : $return->makeHidden(['subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax'])),
            'filters' => ['financial' => $request->query('financial') === 'pending' ? 'pending' : null],
            'pendingFinancials' => $request->user()->hasPermission($organization, 'credit_notes.issue')
                ? count($this->awaitingCreditNoteIds($organization->id, $store->id)) : null,
            'searchUrl' => route('sales.returns.search'),
        ]);
    }

    /**
     * Received returns whose units are billed with no issued credit note: the same rule as the detail page
     * (`awaitsCreditNote`). Returns received before the financial status existed carry none (null); netted returns and
     * returns that need no credit note are not pending. Stored `processed` / `not_required` are final.
     *
     * @return list<int>
     */
    private function awaitingCreditNoteIds(int $organizationId, int $storeId): array
    {
        $financials = app(ProcessCustomerReturnFinancialsAction::class);

        return CustomerReturn::query()->where('organization_id', $organizationId)->where('store_id', $storeId)->where('status', 'received')
            ->where(fn ($query) => $query->where('financial_status', ProcessCustomerReturnFinancialsAction::PENDING)->orWhereNull('financial_status'))
            ->with('salesOrder')->get()
            ->filter(fn (CustomerReturn $return) => $return->salesOrder !== null && $financials->awaitsCreditNote($return->salesOrder, $return))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function search(Request $request, ActiveTenantContext $context, ReturnPolicyService $policies, ReturnableQuantities $returnable): JsonResponse
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        $this->authorize('viewAny', [CustomerReturn::class, $organization, $store]);
        $search = trim((string) $request->validate(['search' => ['nullable', 'string', 'max:255']])['search'] ?? '');
        if ($search === '') {
            return response()->json(['data' => []]);
        }
        $orders = SalesOrder::query()->where('organization_id', $organization->id)->where('store_id', $store->id)
            ->whereIn('fulfillment_status', ['fulfilled', 'partially_fulfilled'])
            ->where(fn ($query) => $query->where('order_number', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhereHas('invoices', fn ($invoice) => $invoice->where('invoice_number', 'like', "%{$search}%")))
            ->with(['organization', 'store', 'invoices' => fn ($query) => $query->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::Superseded->value])->select('id', 'sales_order_id', 'invoice_number')])
            ->latest('fulfilled_at')->limit(15)->get();

        return response()->json(['data' => $orders->map(function (SalesOrder $order) use ($policies, $returnable) {
            $policy = $policies->evaluate($order);

            return ['id' => $order->id, 'order_number' => $order->order_number, 'customer_name' => $order->customer_name, 'fulfilled_at' => $policy['fulfilled_at'], 'deadline' => $policy['deadline'], 'eligible' => $policy['within_policy'], 'returns_enabled' => $policy['enabled'], 'status' => $policy['status'], 'return_state' => $returnable->for($order)['state'], 'invoice_numbers' => $order->invoices->pluck('invoice_number')->filter()->values()];
        })->values()]);
    }

    public function create(Request $request, SalesOrder $order, ReturnPolicyService $policies, ReturnableQuantities $returnable, ReturnDestinations $destinations, SalesOrderPaymentCalculator $calculator): Response
    {
        $this->authorize('view', $order);
        abort_unless($request->user()->hasPermission($order->organization_id, 'sales_returns.create'), 403);
        $order->load(['organization', 'store', 'lines']);
        $availability = $returnable->for($order);
        $origins = $destinations->origins($order, $order->lines->map(fn ($line) => (int) $line->id)->all());
        $options = $order->lines->mapWithKeys(fn ($line) => [$line->id => $line->product_variant_id
            ? $destinations->options($order, $origins[(int) $line->id]) : ['default' => null, 'allowed' => []]]);
        $warehouses = $destinations->authorized($order, array_values(array_unique(array_merge(...array_values($origins ?: [[]])))));
        $retention = $calculator->retention($order);
        // CP-06: on an order billed by partial / consolidated invoices, each line may be credited on a chosen invoice.
        $attribution = app(ReturnInvoiceAttribution::class);
        $sourced = $attribution->applies($order);

        return Inertia::render('Sales/Returns/Create', [
            'order' => [...$order->only(['id', 'order_number', 'customer_name', 'fulfilled_at', 'currency_code']), 'invoices' => $order->invoices()->whereIn('status', ['issued', 'superseded'])->get(['id', 'invoice_number', 'status'])],
            'policy' => $policies->evaluate($order),
            'lines' => $order->lines->map(fn ($line) => [...$line->only(['id', 'product_name', 'variant_name', 'sku', 'reference', 'unit_label', 'quantity', 'unit_price_incl_tax', 'total_incl_tax']),
                // What was really paid per unit (every discount of the original sale, promotions included, already taken off):
                // a return refunds THIS, never today's catalogue price. Estimate for the screen; the server recomputes.
                'paid_unit_incl_tax' => Decimal::compare((string) $line->quantity, '0') > 0 ? Decimal::divide((string) $line->total_incl_tax, (string) $line->quantity, 4) : '0.0000',
                'promotion_name' => $line->promotion_name,
                'is_bonus' => (bool) $line->is_bonus,
                'delivered' => $availability['lines'][$line->id]['delivered'], 'already_returned' => $availability['lines'][$line->id]['claimed'], 'returnable' => $availability['lines'][$line->id]['returnable'],
                'stock' => $line->product_variant_id !== null, 'default_warehouse_id' => $options[$line->id]['default'], 'warehouse_ids' => $options[$line->id]['allowed'],
                'requires_destination' => $line->product_variant_id !== null && $options[$line->id]['default'] === null,
                'invoice_candidates' => $sourced ? $attribution->candidates($order, $line)->filter(fn (array $c) => InventoryQuantity::compare($c['creditable'], '0') > 0)
                    ->map(fn (array $c) => ['invoice_id' => $c['invoice_id'], 'invoice_number' => $c['invoice_number'], 'creditable' => $c['creditable']])->values() : []])->values(),
            'warehouses' => $warehouses->map(fn ($warehouse) => $warehouse->only(['id', 'name', 'code']))->values(),
            // Inputs of the on-screen ESTIMATE only; the server recomputes every amount.
            'financial' => $retention,
            'returnState' => $availability['state'],
            'canOverride' => $request->user()->hasPermission($order->organization_id, 'sales_returns.override_policy'),
            'submitUrl' => route('sales.orders.returns.store', $order),
        ]);
    }

    public function store(Request $request, SalesOrder $order, CreateCustomerReturnAction $action): RedirectResponse
    {
        $data = $request->validate([
            'client_operation_id' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:2000'], 'disposition' => ['required', 'in:restock,damaged'],
            'override_policy' => ['sometimes', 'boolean'], 'override_reason' => ['nullable', 'string', 'max:2000'], 'lines' => ['required', 'array', 'min:1'],
            'lines.*.sales_order_line_id' => ['required', 'integer'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.warehouse_id' => ['nullable', 'integer'],
            'lines.*.invoice_id' => ['nullable', 'integer'], 'lines.*.disposition' => ['nullable', 'in:resalable,damaged,quarantine,no_return'],
        ], ['lines.required' => __('returns.select_lines'), 'lines.min' => __('returns.select_lines')]);
        $return = $action->execute($request->user(), $order, $data['lines'], (string) ($data['reason'] ?? ''), $data['disposition'], $data['client_operation_id'], (bool) ($data['override_policy'] ?? false), $data['override_reason'] ?? null);

        return redirect()->route('sales.returns.show', $return)->with('success', 'Retour créé. Le stock ne changera qu’à la réception physique.');
    }

    public function show(Request $request, CustomerReturn $customerReturn): Response
    {
        $this->authorize('view', $customerReturn);
        $customerReturn->load(['salesOrder:id,organization_id,store_id,order_number,customer_name,total_incl_tax,currency_code,status', 'warehouse:id,name,code', 'lines.warehouse:id,name,code', 'creditNotes.invoice:id,invoice_number,version,total_incl_tax', 'refunds.payment:id,payment_number', 'createdBy:id,name', 'receivedBy:id,name']);
        $refunded = $customerReturn->refunds->where('status', 'posted')->reduce(fn ($sum, $refund) => Decimal::add($sum, $refund->amount), '0.0000');
        $currency = (string) $customerReturn->salesOrder->currency_code;
        $rawRemaining = Decimal::subtract($customerReturn->total_incl_tax, $refunded);
        // UAT-FIX-03 FIX-02: what is left on the return at the currency precision (ReturnRefundBoundary, the rule the
        // refund action applies). A cancelled return owes nothing: no credit note was issued and no refund is possible, so
        // the historical total stays on the return itself but no actionable balance is presented.
        $remainingRefund = $customerReturn->status === 'cancelled' ? '0.0000' : ReturnRefundBoundary::returnCap((string) $customerReturn->total_incl_tax, $refunded, $currency);
        if (Decimal::compare($rawRemaining, '0.0000') < 0 || $customerReturn->status === 'cancelled') {
            $rawRemaining = '0.0000';
        }
        $credited = $customerReturn->creditNotes->where('status', 'issued')->reduce(fn (string $sum, $note) => Decimal::add($sum, $note->total_incl_tax), '0.0000');
        $refundsByPayment = $customerReturn->salesOrder->paymentRefunds()
            ->where('organization_id', $customerReturn->organization_id)
            ->where('store_id', $customerReturn->store_id)
            ->where('status', 'posted')
            ->selectRaw('payment_id, SUM(amount) as refunded_amount')
            ->groupBy('payment_id')
            ->pluck('refunded_amount', 'payment_id');
        // What can actually be paid back now (RefundCustomerReturnAction enforces the same bound under lock).
        $calculator = app(SalesOrderPaymentCalculator::class);
        $boundary = app(ReturnRefundBoundary::class);
        $owed = $boundary->owedCap($customerReturn->salesOrder);
        $rawOwed = $calculator->owedBackAmount($customerReturn->salesOrder);
        $awaiting = $customerReturn->status === 'received'
            && app(ProcessCustomerReturnFinancialsAction::class)->awaitsCreditNote($customerReturn->salesOrder, $customerReturn);
        $creditIssued = $customerReturn->creditNotes->contains(fn ($note) => $note->status === 'issued');
        // UAT-FIX-01 T22: a return gives money back only for what was paid ABOVE the order's value after returns. The rest
        // of the returned value reduces what the customer still owes (debt reduction, documented by the credit note), it
        // is never "to refund". 10 000 order, 3 000 paid, 2 000 returned: obligation 0, debt reduction 2 000, 5 000 due.
        $obligation = $customerReturn->status !== 'received' ? '0.0000'
            : (Decimal::compare($owed, $remainingRefund) < 0 ? $owed : $remainingRefund);
        $eligibleRefund = $awaiting ? '0.0000' : $obligation;
        // Returned value that lowered the customer's balance instead of being paid back (raw figures, rounded once): a
        // currency rounding difference is never presented as a debt reduction.
        $debtReduction = $customerReturn->status !== 'received' ? '0.0000'
            : ReturnRefundBoundary::returnCap($rawRemaining, Decimal::compare($rawOwed, $rawRemaining) < 0 ? $rawOwed : $rawRemaining, $currency);
        // Sub-unit difference that cannot be paid out without creating customer debt, stated explicitly (never posted).
        $roundingDifference = $customerReturn->status === 'received' ? $boundary->roundingDifference($customerReturn->salesOrder) : '0.0000';
        $roundingDifference = Money::isZero($roundingDifference, $currency) ? '0.0000' : $roundingDifference;
        $retention = $calculator->retention($customerReturn->salesOrder);
        $orderOutstanding = Decimal::subtract($retention['commercial_total'], $retention['paid']);
        $orderOutstanding = $customerReturn->salesOrder->status === SalesOrderStatus::Cancelled || Decimal::compare($orderOutstanding, '0') < 0 ? '0.0000' : $orderOutstanding;
        $payments = $customerReturn->salesOrder->paymentAllocations()
            ->where('organization_id', $customerReturn->organization_id)
            ->whereHas('payment', fn ($query) => $query
                ->where('organization_id', $customerReturn->organization_id)
                ->where('store_id', $customerReturn->store_id)
                ->where('status', 'posted'))
            ->with('payment:id,organization_id,store_id,payment_number,method,amount,financial_account_id', 'payment.financialAccount:id,name,code,type')
            ->orderBy(PaymentAllocation::environmentTable().'.id')
            ->get()
            ->map(function ($allocation) use ($refundsByPayment, $eligibleRefund, $currency) {
                $payment = $allocation->payment;
                $refundable = ReturnRefundBoundary::paymentCap((string) $allocation->amount, (string) ($refundsByPayment[$payment->id] ?? '0.0000'), $currency);

                return [...$payment->only(['id', 'payment_number', 'method', 'amount']),
                    'allocated_amount' => $allocation->amount,
                    'refundable_amount' => Decimal::compare($refundable, '0.0000') < 0 ? '0.0000' : $refundable,
                    'suggested_amount' => Decimal::compare($refundable, $eligibleRefund) < 0 ? $refundable : $eligibleRefund,
                    'financial_account' => $payment->financialAccount?->only(['id', 'name', 'code', 'type']),
                ];
            })->filter(fn (array $payment) => Decimal::compare($payment['refundable_amount'], '0.0000') > 0)->values();

        // R04: one status for everyone; amounts and money documents only for users allowed to see them.
        $stage = match (true) {
            $customerReturn->status !== 'received' => $customerReturn->status === 'draft' ? 'requested' : 'cancelled',
            $awaiting => 'financial_pending',
            Decimal::compare($eligibleRefund, '0') > 0 => 'refund_pending',
            Decimal::compare($refunded, '0') > 0 => 'refunded',
            default => 'closed',
        };
        $visible = CustomerReturnPolicy::seesAmounts($request->user(), $customerReturn->organization_id);
        if (! $visible) {
            $customerReturn->makeHidden(['subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax']);
            $customerReturn->lines->each->makeHidden(['unit_price_excl_tax', 'unit_price_incl_tax', 'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax']);
            $customerReturn->salesOrder->makeHidden(['total_incl_tax']);
            $customerReturn->setRelation('creditNotes', collect())->setRelation('refunds', collect());
        }

        return Inertia::render('Sales/Returns/Show', [
            'customerReturn' => $customerReturn,
            'stage' => $stage,
            'creditIssued' => $creditIssued,
            'creditSummary' => $visible ? ['issued' => $credited] : null,
            // `remaining` = refund obligation still to pay (never the raw returned value); `debt_reduction` = returned value that
            // lowered the balance instead; `order_outstanding` = what the customer still owes on the order.
            'refundSummary' => $visible ? ['refunded' => $refunded, 'remaining' => $obligation, 'eligible' => $eligibleRefund,
                'debt_reduction' => $debtReduction, 'order_outstanding' => $orderOutstanding, 'rounding_difference' => $roundingDifference] : null,
            'payments' => $visible ? $payments : [],
            // CP-06: units held in quarantine / damaged stock per line, and who may inspect them.
            'conditions' => $customerReturn->lines->mapWithKeys(fn ($line) => [$line->id => [
                'disposition' => $line->disposition, 'held' => app(ReturnConditionStock::class)->held($line),
                'condition' => DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)
                    ->where('customer_return_line_id', $line->id)->where('kind', 'received')->value('condition'),
                'released' => ltrim(InventoryQuantity::normalize((string) DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)
                    ->where('customer_return_line_id', $line->id)->where('kind', 'released')->sum('quantity')), '-'), // signed ledger rows: shown as quantities
                'written_off' => ltrim(InventoryQuantity::normalize((string) DB::table('inventory_condition_movements')->where('organization_id', $line->organization_id)
                    ->where('customer_return_line_id', $line->id)->where('kind', 'written_off')->sum('quantity')), '-'), // signed ledger rows: shown as quantities
                // UAT-FIX-01 T24: every release / loss with who, when, how many and why.
                'history' => app(ReturnConditionStock::class)->history($line),
                'invoice_number' => $line->invoice_line_id ? DB::table('invoice_lines as il')->join('invoices as i', 'i.id', '=', 'il.invoice_id')
                    ->where('il.organization_id', $line->organization_id)->where('il.id', $line->invoice_line_id)->value('i.invoice_number') : null,
            ]]),
            'canInspect' => $request->user()->hasPermission($customerReturn->organization_id, 'inventory.adjust'),
            'can' => ['receive' => $request->user()->can('receive', $customerReturn), 'cancel' => $request->user()->can('cancel', $customerReturn),
                'refund' => $visible && ! $awaiting && $request->user()->can('refund', $customerReturn),
                'processFinancials' => $awaiting && $request->user()->can('processFinancials', $customerReturn),
                'viewOrder' => $request->user()->can('view', $customerReturn->salesOrder)],
        ]);
    }

    public function receive(Request $request, CustomerReturn $customerReturn, ReceiveCustomerReturnAction $action): RedirectResponse
    {
        $this->authorize('receive', $customerReturn);
        $received = $action->execute($request->user(), $customerReturn);

        return back()->with('success', $received->financial_status === ProcessCustomerReturnFinancialsAction::PENDING
            ? 'Retour réceptionné. Le traitement financier est en attente.' : 'Retour réceptionné.');
    }

    public function processFinancials(Request $request, CustomerReturn $customerReturn, ProcessCustomerReturnFinancialsAction $action): RedirectResponse
    {
        $this->authorize('processFinancials', $customerReturn);
        $action->execute($request->user(), $customerReturn);

        return back()->with('success', 'Traitement financier du retour enregistré.');
    }

    /** CP-06: inspection of quarantine / damaged units: release to sellable stock and/or write off (inventory.adjust). */
    public function inspect(Request $request, CustomerReturn $customerReturn, int $line): RedirectResponse
    {
        $this->authorize('view', $customerReturn);
        // UAT-FIX-01 T24: explicit quantities; whatever is neither released nor written off stays in quarantine.
        $data = $request->validate([
            'release' => ['required', 'numeric', 'min:0'], 'write_off' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'min:3', 'max:500'], 'operation_key' => ['required', 'string', 'max:64'],
            'confirm_write_off' => ['nullable', 'boolean'],
        ]);
        $returnLine = $customerReturn->lines()->whereKey($line)->firstOrFail();
        $outcome = app(ReturnConditionStock::class)->inspect($request->user(), $returnLine, (string) $data['release'], (string) $data['write_off'],
            $data['reason'], $data['operation_key'], (bool) ($data['confirm_write_off'] ?? false));

        return back()->with('success', InventoryQuantity::compare($outcome['held'], '0') > 0
            ? 'Inspection enregistrée. '.InventoryQuantity::normalize($outcome['held']).' unité(s) restent en quarantaine.'
            : 'Inspection enregistrée.');
    }

    public function cancel(Request $request, CustomerReturn $customerReturn, CancelCustomerReturnAction $action): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->authorize('cancel', $customerReturn);
        $action->execute($request->user(), $customerReturn, $data['reason']);

        return back()->with('success', 'Retour annulé.');
    }

    public function refund(Request $request, CustomerReturn $customerReturn, RefundCustomerReturnAction $action): RedirectResponse
    {
        $data = $request->validate(['payment_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'gt:0'], 'reason' => ['required', 'string', 'max:2000'], 'client_operation_id' => ['required', 'uuid'], 'financial_account_id' => ['nullable', 'integer'], 'method' => ['nullable', Rule::enum(PaymentMethod::class)]]);
        $this->authorize('refund', $customerReturn);
        $payment = Payment::query()->findOrFail($data['payment_id']);
        $action->execute($request->user(), $customerReturn, $payment, (string) $data['amount'], $data['reason'], $data['client_operation_id'], isset($data['financial_account_id']) ? (int) $data['financial_account_id'] : null, $data['method'] ?? null);

        return back()->with('success', 'Remboursement enregistré.');
    }
}
