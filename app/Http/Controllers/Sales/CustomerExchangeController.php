<?php

namespace App\Http\Controllers\Sales;

use App\Actions\Exchanges\CancelCustomerExchangeAction;
use App\Actions\Exchanges\CloseCustomerExchangeAction;
use App\Actions\Exchanges\CreateCustomerExchangeAction;
use App\Actions\Exchanges\FulfillCustomerExchangeReplacementAction;
use App\Actions\Exchanges\ReceiveCustomerExchangeReturnAction;
use App\Actions\Exchanges\SettleCustomerExchangePaymentAction;
use App\Actions\Exchanges\SettleCustomerExchangeRefundAction;
use App\Enums\CatalogStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WarehouseStatus;
use App\Http\Controllers\Controller;
use App\Models\CustomerExchange;
use App\Models\CustomerReturnLine;
use App\Models\FinancialAccount;
use App\Models\InventoryBalance;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Policies\CustomerReturnPolicy;
use App\Services\ActiveTenantContext;
use App\Services\ProductPriceResolver;
use App\Services\ReturnPolicyService;
use App\Services\Returns\ExchangeSettlement;
use App\Services\Returns\ExchangeSimulator;
use App\Support\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerExchangeController extends Controller
{
    /** Register of customer exchanges of the active store, with search and filters. Amounts only for authorized viewers. */
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        abort_unless($request->user()->hasPermission($organization, 'sales_exchanges.view'), 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:awaiting_return_receipt,awaiting_replacement,awaiting_settlement,completed,cancelled'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
        ]);
        $sees = $request->user()->hasPermission($organization->id, 'payments.view');
        $search = trim((string) ($filters['search'] ?? ''));
        $settlement = app(ExchangeSettlement::class);

        $exchanges = CustomerExchange::query()->where('organization_id', $organization->id)->where('store_id', $store->id)
            ->with(['salesOrder:id,order_number,customer_name,currency_code', 'customerReturn:id,return_number', 'customerReturn.lines:id,customer_return_id,product_name,variant_name,quantity', 'salesOrderAddendum.lines:id,sales_order_addendum_id,product_name,variant_name,quantity'])
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('exchange_number', 'like', "%{$search}%")
                ->orWhereHas('salesOrder', fn ($order) => $order->where('order_number', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%"))
                ->orWhereHas('customerReturn', fn ($return) => $return->where('return_number', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->latest('id')->paginate(25)->withQueryString()
            ->through(function (CustomerExchange $exchange) use ($sees, $settlement) {
                $replacement = $exchange->salesOrderAddendum
                    ? $exchange->salesOrderAddendum->lines->map(fn ($line) => ['article' => trim($line->product_name.($line->variant_name ? ' — '.$line->variant_name : '')), 'quantity' => Decimal::normalize((string) $line->quantity)])->values()->all()
                    : $this->plannedReplacement($exchange);

                return [
                    'id' => $exchange->id,
                    'exchange_number' => $exchange->exchange_number,
                    'status' => $exchange->status,
                    'settlement_status' => $exchange->settlement_status,
                    'created_at' => $exchange->created_at?->toIso8601String(),
                    'order' => ['id' => $exchange->salesOrder?->id, 'order_number' => $exchange->salesOrder?->order_number, 'customer_name' => $exchange->salesOrder?->customer_name],
                    'return_number' => $exchange->customerReturn?->return_number,
                    'returned_items' => $exchange->customerReturn?->lines->map(fn ($line) => ['article' => trim($line->product_name.($line->variant_name ? ' — '.$line->variant_name : '')), 'quantity' => Decimal::normalize((string) $line->quantity)])->values()->all() ?? [],
                    'replacement_items' => $replacement,
                    'currency_code' => $exchange->salesOrder?->currency_code,
                    ...($sees ? [
                        'difference_amount' => $exchange->difference_amount,
                        'remaining_settlement' => $exchange->status === 'awaiting_settlement' ? $settlement->requirement($exchange) : null,
                    ] : []),
                ];
            });

        return Inertia::render('Sales/Exchanges/Index', [
            'exchanges' => $exchanges,
            'filters' => ['search' => $search, 'status' => $filters['status'] ?? null, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null],
            'storeName' => $store->name,
            'seesAmounts' => $sees,
        ]);
    }

    public function create(Request $request, SalesOrder $order, ReturnPolicyService $policies): Response
    {
        $this->authorize('create', [CustomerExchange::class, $order]);
        $order->load(['organization', 'store', 'lines']);
        $accepted = CustomerReturnLine::query()->where('organization_id', $order->organization_id)->whereIn('sales_order_line_id', $order->lines->pluck('id'))
            ->whereHas('customerReturn', fn ($query) => $query->whereIn('status', ['draft', 'received']))
            ->selectRaw('sales_order_line_id, SUM(quantity) as quantity')->groupBy('sales_order_line_id')->pluck('quantity', 'sales_order_line_id');

        return Inertia::render('Sales/Exchanges/Create', [
            'order' => $order->only(['id', 'order_number', 'customer_name', 'fulfilled_at', 'currency_code']),
            'policy' => $policies->evaluate($order),
            'lines' => $order->lines->whereNotNull('product_variant_id')->map(fn ($line) => [
                ...$line->only(['id', 'product_variant_id', 'product_name', 'variant_name', 'sku', 'reference', 'unit_label', 'quantity', 'unit_price_incl_tax', 'total_incl_tax']),
                'already_returned' => (string) ($accepted[$line->id] ?? '0.0000'),
                'returnable' => Decimal::subtract($line->quantity, (string) ($accepted[$line->id] ?? '0.0000')),
            ])->values(),
            'canOverride' => $request->user()->hasPermission($order->organization_id, 'sales_returns.override_policy'),
            // Financial position and simulation are payment-sensitive: only for users who may see amounts.
            'position' => $this->canSeeMoney($request, $order) ? app(ExchangeSimulator::class)->position($order) : null,
            'simulateUrl' => $this->canSeeMoney($request, $order) ? route('sales.orders.exchanges.simulate', $order) : null,
            'searchUrl' => route('sales.orders.exchanges.search', $order),
            'submitUrl' => route('sales.orders.exchanges.store', $order),
        ]);
    }

    /** Read-only: the exact figures the server would record for this selection. Creates nothing. */
    public function simulate(Request $request, SalesOrder $order, ExchangeSimulator $simulator): JsonResponse
    {
        $this->authorize('create', [CustomerExchange::class, $order]);
        abort_unless($this->canSeeMoney($request, $order), 403);
        $data = $request->validate([
            'returned_items' => ['present', 'array', 'max:50'],
            'returned_items.*.sales_order_line_id' => ['required', 'integer', 'distinct'],
            'returned_items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'replacement_items' => ['present', 'array', 'max:50'],
            'replacement_items.*.product_variant_id' => ['required', 'integer', 'distinct'],
            'replacement_items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
        ]);

        return response()->json(['data' => $simulator->simulate($order, $data['returned_items'], $data['replacement_items'])]);
    }

    /** @return list<array{article: string, quantity: string}> Replacement planned but not yet handed over. */
    private function plannedReplacement(CustomerExchange $exchange): array
    {
        $variants = ProductVariant::query()->where('organization_id', $exchange->organization_id)
            ->whereIn('id', collect($exchange->replacement_items)->pluck('product_variant_id'))->with('product:id,name')->get()->keyBy('id');

        return collect($exchange->replacement_items)->map(fn ($item) => [
            'article' => ($variant = $variants->get((int) $item['product_variant_id'])) ? trim($variant->product->name.' — '.$variant->label, ' —') : '—',
            'quantity' => Decimal::normalize((string) $item['quantity']),
        ])->values()->all();
    }

    private function canSeeMoney(Request $request, SalesOrder $order): bool
    {
        // Same rule as the order page's financial recap.
        return $request->user()->hasPermission($order->organization_id, 'payments.view');
    }

    public function store(Request $request, SalesOrder $order, CreateCustomerExchangeAction $action, ExchangeSimulator $simulator): RedirectResponse
    {
        $this->authorize('create', [CustomerExchange::class, $order]);
        $data = $request->validate([
            'client_operation_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'max:2000'],
            'disposition' => ['required', 'in:restock,damaged'], 'override_policy' => ['sometimes', 'boolean'],
            'override_reason' => ['nullable', 'string', 'max:2000'],
            'returned_items' => ['required', 'array', 'min:1', 'max:50'],
            'returned_items.*.sales_order_line_id' => ['required', 'integer', 'distinct'],
            'returned_items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'replacement_items' => ['required', 'array', 'min:1', 'max:50'],
            'replacement_items.*.product_variant_id' => ['required', 'integer', 'distinct'],
            'replacement_items.*.quantity' => ['required', 'decimal:0,4', 'gt:0'],
            'expected_difference' => ['nullable', 'decimal:0,4'],
        ]);
        // The amounts shown to the salesperson are re-derived here; a stale screen cannot confirm other figures.
        if (isset($data['expected_difference'])) {
            $simulated = $simulator->simulate($order, $data['returned_items'], $data['replacement_items']);
            if (Decimal::compare($simulated['difference'], $data['expected_difference']) !== 0) {
                throw ValidationException::withMessages(['expected_difference' => __('returns.exchange_amounts_changed')]);
            }
        }
        $exchange = $action->execute($request->user(), $order, $data['client_operation_id'], $data['returned_items'], $data['replacement_items'], $data['reason'], $data['disposition'], (bool) ($data['override_policy'] ?? false), $data['override_reason'] ?? null);

        return redirect()->route('sales.exchanges.show', $exchange)->with('success', 'Échange créé. Réceptionnez les articles retournés avant de remettre les nouveaux articles.');
    }

    public function show(CustomerExchange $exchange): Response
    {
        $this->authorize('view', $exchange);
        $exchange->load(['salesOrder:id,order_number,currency_code', 'customerReturn.lines', 'customerReturn.creditNotes', 'customerReturn.refunds', 'salesOrderAddendum.lines', 'payments']);
        $plannedVariants = ProductVariant::query()->where('organization_id', $exchange->organization_id)
            ->whereIn('id', collect($exchange->replacement_items)->pluck('product_variant_id'))->with('product:id,name')->get()->keyBy('id');
        $payments = Payment::query()->where('organization_id', $exchange->organization_id)->where('store_id', $exchange->store_id)
            ->where('status', PaymentStatus::Posted->value)->whereHas('allocations', fn ($query) => $query->where('sales_order_id', $exchange->sales_order_id))
            ->with('financialAccount:id,name,code,type')->get(['id', 'payment_number', 'method', 'amount', 'financial_account_id']);
        // R03: what is still required comes from the position of the whole exchanged order.
        $requirement = app(ExchangeSettlement::class)->requirement($exchange);
        $direction = Decimal::compare($exchange->difference_amount, '0.0000');
        $settledAmount = $direction > 0
            ? $exchange->payments->where('status', PaymentStatus::Posted)->reduce(fn (string $sum, $payment) => Decimal::add($sum, $payment->amount), '0.0000')
            : $exchange->customerReturn->refunds->where('status', 'posted')->reduce(fn (string $sum, $refund) => Decimal::add($sum, $refund->amount), '0.0000');
        $target = $direction < 0 ? Decimal::subtract('0.0000', $exchange->difference_amount) : $exchange->difference_amount;
        // A cancelled exchange owes nothing in either direction; `settled` keeps any real history.
        if ($exchange->status === 'cancelled') {
            $target = '0.0000';
        }
        // Awaiting settlement: what is required now. Before the hand-over: the planned difference. Closed: nothing.
        $planned = Decimal::subtract($target, $settledAmount);
        $remaining = match (true) {
            $exchange->status === 'awaiting_settlement' => $requirement['amount'],
            in_array($exchange->status, ['completed', 'cancelled'], true) || Decimal::compare($planned, '0') < 0 => '0.0000',
            default => $planned,
        };
        $visible = CustomerReturnPolicy::seesAmounts(request()->user(), $exchange->organization_id);
        if (! $visible) {
            $exchange->makeHidden(['returned_total', 'new_items_total', 'difference_amount']);
            $exchange->customerReturn->makeHidden(['subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax']);
            $exchange->customerReturn->lines->each->makeHidden(['unit_price_excl_tax', 'unit_price_incl_tax', 'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax']);
            $exchange->salesOrderAddendum?->lines->each->makeHidden(['unit_price_excl_tax', 'unit_price_incl_tax', 'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax',
                'cost_total_snapshot', 'margin_amount_snapshot', 'unit_cost_snapshot', 'margin_rate_snapshot', 'discount_value']);
            $exchange->salesOrderAddendum?->makeHidden(['before_total', 'added_total', 'after_total']);
            $exchange->customerReturn->unsetRelation('creditNotes')->unsetRelation('refunds');
            $exchange->unsetRelation('payments');
        }

        return Inertia::render('Sales/Exchanges/Show', [
            'exchange' => $exchange,
            'replacementItems' => collect($exchange->replacement_items)->map(function (array $item) use ($plannedVariants) {
                $variant = $plannedVariants->get((int) $item['product_variant_id']);

                return [...$item, 'product_name' => $variant?->product?->name ?? 'Article', 'variant_name' => $variant?->label,
                    'reference' => $variant?->reference ?? $variant?->sku];
            })->values(),
            'settlementSummary' => $visible ? ['target' => $target, 'settled' => $settledAmount, 'remaining' => $remaining,
                'direction' => $direction > 0 ? 'payment' : ($direction < 0 ? 'refund' : 'zero'),
                'balance_due' => $requirement['balance_due'], 'owed_back' => $requirement['owed_back'],
                // UAT-FIX-03: a residue below the minor unit is stated, never offered as a refund.
                'rounding_difference' => $exchange->status === 'awaiting_settlement' ? $requirement['rounding_difference'] : '0.0000'] : null,
            'canClose' => $exchange->status === 'awaiting_settlement' && $requirement['direction'] === ExchangeSettlement::NONE
                && request()->user()->can('process', $exchange),
            'payments' => $visible ? $payments : [],
            'financialAccounts' => $visible ? FinancialAccount::query()->where('organization_id', $exchange->organization_id)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code', 'type', 'accepted_methods']) : [],
            'can' => ['process' => request()->user()->can('process', $exchange), 'refund' => request()->user()->hasPermission($exchange->organization_id, 'payments.refund')],
        ]);
    }

    public function search(Request $request, SalesOrder $order, ProductPriceResolver $prices): JsonResponse
    {
        $this->authorize('create', [CustomerExchange::class, $order]);
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:255']])['search'] ?? ''));
        if ($search === '') {
            return response()->json(['data' => []]);
        }
        $variants = ProductVariant::query()->where('organization_id', $order->organization_id)->where('status', CatalogStatus::Active->value)
            ->whereHas('product', fn ($query) => $query->where('status', CatalogStatus::Active->value))
            ->where(fn ($query) => $query->where('sku', 'like', "%{$search}%")->orWhere('reference', 'like', "%{$search}%")
                ->orWhere('barcode', 'like', "%{$search}%")->orWhereHas('product', fn ($product) => $product->where('name', 'like', "%{$search}%")))
            ->with(['product:id,name,default_unit_id', 'product.defaultUnit:id,name,symbol', 'taxRate:id,name,rate'])->limit(15)->get();
        $balances = InventoryBalance::query()->where('organization_id', $order->organization_id)->where('warehouse_id', $order->pos_warehouse_id)
            ->whereIn('product_variant_id', $variants->pluck('id'))->whereHas('warehouse', fn ($query) => $query->where('status', WarehouseStatus::Active->value))->get()->keyBy('product_variant_id');
        $defaultTax = $prices->defaultTaxRate($order->store, (int) $order->organization_id);

        return response()->json(['data' => $variants->map(function ($variant) use ($prices, $defaultTax, $balances) {
            $price = $prices->resolveWith($variant, $defaultTax);

            return ['id' => $variant->id, 'product_name' => $variant->product->name, 'variant_name' => $variant->label,
                'sku' => $variant->sku, 'reference' => $variant->reference, 'unit_price_incl_tax' => $price['unit_price_ttc'],
                'config_missing' => $price['config_missing'], 'local_stock_available' => $balances->get($variant->id)?->available ?? '0.0000'];
        })->values()]);
    }

    public function receive(Request $request, CustomerExchange $exchange, ReceiveCustomerExchangeReturnAction $action): RedirectResponse
    {
        $this->authorize('process', $exchange);
        $action->execute($request->user(), $exchange);

        return back()->with('success', 'Retour physique réceptionné.');
    }

    public function fulfill(Request $request, CustomerExchange $exchange, FulfillCustomerExchangeReplacementAction $action): RedirectResponse
    {
        $this->authorize('process', $exchange);
        $action->execute($request->user(), $exchange);

        return back()->with('success', 'Nouveaux articles remis depuis le stock local.');
    }

    public function pay(Request $request, CustomerExchange $exchange, SettleCustomerExchangePaymentAction $action): RedirectResponse
    {
        $this->authorize('process', $exchange);
        $data = $request->validate(['client_operation_id' => ['required', 'uuid'], 'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', 'in:cash,card,bank_transfer,cheque'], 'payments.*.financial_account_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', 'decimal:0,4', 'gt:0'], 'payments.*.payment_date' => ['required', 'date'],
            'payments.*.reference' => ['nullable', 'string', 'max:255']], [
                'payments.*.method.required' => 'Veuillez sélectionner une modalité de paiement.',
                'payments.*.method.in' => 'Veuillez sélectionner une modalité de paiement.']);
        $action->execute($request->user(), $exchange, $data['payments'], $data['client_operation_id']);

        return back()->with('success', 'Paiement complémentaire enregistré.');
    }

    public function refund(Request $request, CustomerExchange $exchange, SettleCustomerExchangeRefundAction $action): RedirectResponse
    {
        $this->authorize('process', $exchange);
        $data = $request->validate(['client_operation_id' => ['required', 'uuid'], 'payment_id' => ['required', 'integer'], 'amount' => ['required', 'decimal:0,4', 'gt:0'], 'reason' => ['required', 'string', 'max:2000'], 'financial_account_id' => ['nullable', 'integer'], 'method' => ['nullable', Rule::enum(PaymentMethod::class)]]);
        $payment = Payment::query()->where('organization_id', $exchange->organization_id)->where('store_id', $exchange->store_id)->whereKey($data['payment_id'])->firstOrFail();
        $action->execute($request->user(), $exchange, $payment, $data['amount'], $data['reason'], $data['client_operation_id'], isset($data['financial_account_id']) ? (int) $data['financial_account_id'] : null, $data['method'] ?? null);

        return back()->with('success', 'Remboursement enregistré.');
    }

    public function close(Request $request, CustomerExchange $exchange, CloseCustomerExchangeAction $action): RedirectResponse
    {
        $this->authorize('process', $exchange);
        $action->execute($request->user(), $exchange);

        return back()->with('success', 'Échange clôturé. Le solde éventuel reste visible sur la commande.');
    }

    public function cancel(Request $request, CustomerExchange $exchange, CancelCustomerExchangeAction $action): RedirectResponse
    {
        $this->authorize('process', $exchange);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $action->execute($request->user(), $exchange, $data['reason']);

        return back()->with('success', 'Échange annulé sans effacer son historique.');
    }
}
