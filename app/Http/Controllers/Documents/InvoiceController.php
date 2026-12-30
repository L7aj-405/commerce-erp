<?php

namespace App\Http\Controllers\Documents;

use App\Actions\Documents\CancelInvoiceDraftAction;
use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Documents\StartInvoiceCorrectionAction;
use App\Actions\Documents\UpdateInvoiceDraftAction;
use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Documents\CreateInvoiceRequest;
use App\Http\Requests\Documents\UpdateInvoiceDraftRequest;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\ActiveTenantContext;
use App\Services\Documents\InvoiceCoverage;
use App\Services\Documents\InvoiceEligibility;
use App\Services\DocumentSellerProfile;
use App\Services\DocumentStampRenderer;
use App\Services\DocumentValueFormatter;
use App\Services\Finance\FinanceReceivablesService;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Services\OrganizationOutboundMailService;
use App\Services\Payments\IssuedInvoicePaymentReview;
use App\Services\Policies\CommercialPolicyResolver;
use App\Services\Sales\AnonymousInvoiceIdentityRule;
use App\Services\Sales\CustomerAssignmentSummary;
use App\Services\SalesOrderPaymentCalculator;
use App\Services\WhatsAppContactLinkResolver;
use App\Support\Decimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $context->organizationOrFail();
        $store = $context->storeOrFail();
        $this->authorize('viewAny', [Invoice::class, $organization, $store]);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
            'invoice_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $invoices = Invoice::query()->where('organization_id', $organization->getKey())->where('store_id', $store->getKey())
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('invoice_number', 'like', "%{$search}%")
                ->orWhere('customer_name', 'like', "%{$search}%")
                ->orWhere('customer_company', 'like', "%{$search}%")
                ->orWhereHas('salesOrder', fn ($query) => $query->where('order_number', 'like', "%{$search}%"))))
            ->when(
                $filters['status'] ?? null,
                fn ($query, string $status) => $query->where('status', $status),
                fn ($query) => $query->where('status', '!=', InvoiceStatus::Superseded->value),
            )
            ->when($filters['invoice_date'] ?? null, fn ($query, string $date) => $query->whereDate('invoice_date', $date))
            ->with(['store:id,name,code', 'salesOrder:id,order_number'])
            ->addSelect(['credited_amount' => CreditNote::query()->selectRaw('COALESCE(SUM(total_incl_tax), 0)')
                ->whereColumn('credit_notes.sales_order_id', 'invoices.sales_order_id')->where('status', 'issued')])
            ->latest('invoice_date')->latest('id')->paginate(20)->withQueryString()
            ->through(function (Invoice $invoice) {
                $credited = Decimal::normalize((string) ($invoice->credited_amount ?? '0.0000'));
                $net = Decimal::subtract($invoice->total_incl_tax, $credited);
                if (Decimal::compare($net, '0.0000') < 0) {
                    $net = '0.0000';
                }
                $invoice->setAttribute('credited_amount', $credited);
                $invoice->setAttribute('net_total_incl_tax', $net);
                $invoice->setAttribute('credit_state', Decimal::compare($credited, '0.0000') === 0
                    ? 'none'
                    : (Decimal::compare($credited, $invoice->total_incl_tax) >= 0 ? 'full' : 'partial'));

                return $invoice;
            });

        return Inertia::render('Documents/Invoices/Index', ['invoices' => $invoices, 'filters' => $filters]);
    }

    public function store(CreateInvoiceRequest $request, SalesOrder $order, CreateFullInvoiceFromSalesOrderAction $action): RedirectResponse
    {
        $this->authorize('create', [Invoice::class, $order]);
        $invoice = $action->execute($request->user(), $order, $request->validated());

        return redirect()->route('invoices.show', $invoice);
    }

    public function show(
        Request $request,
        Invoice $invoice,
        SalesOrderPaymentCalculator $payments,
        DocumentValueFormatter $formatter,
        OrganizationOutboundMailService $mail,
        DocumentStampRenderer $stampRenderer,
        WhatsAppContactLinkResolver $whatsapp,
    ): Response {
        $this->authorize('view', $invoice);
        $invoice->load([
            'store:id,name,code',

            // UAT-FIX-01 T05-T07: customer_id / status / currency_code are what the commercial policy resolves from.
            'salesOrder:id,organization_id,store_id,customer_id,status,currency_code,order_number,payment_status,total_incl_tax',

            'lines',

            'stampApposition',

            'issuedBy:id,name',

            'cancelledBy:id,name',

            'correctedInvoice' => function ($query) {
                $query->select([
                    'invoices.id',
                    'invoices.invoice_number',
                    'invoices.version',
                    'invoices.status',
                    'invoices.issued_at',
                    'invoices.correction_reason',
                    'invoices.currency_code',
                    'invoices.subtotal_excl_tax',
                    'invoices.discount_total',
                    'invoices.tax_total',
                    'invoices.total_incl_tax',
                ]);
            },

        ]);

        // The seller snapshot carries the logo as a large base64 data URI for the
        // PDF; the on-screen preview only needs a lightweight display copy.
        $seller = $invoice->seller_snapshot ?? [];
        $hasLogo = ! empty($seller['logo']);
        unset($seller['logo']);
        $invoice->setAttribute('seller_snapshot', $seller);

        $hasDiscount = Decimal::compare($invoice->discount_total, '0') !== 0
            || $invoice->lines->contains(fn ($line) => Decimal::compare($line->discount_amount, '0') !== 0);

        $isIssued = $invoice->status === InvoiceStatus::Issued;
        $isReplacement = $invoice->corrected_invoice_id !== null;
        $isCorrection = $isReplacement && $invoice->sales_order_addendum_id === null;

        // Original vs corrected financial comparison for the correction UI's
        // delta block. Totals are the server-authoritative stored aggregates.
        $correctionComparison = $isCorrection && $invoice->correctedInvoice ? [
            'original' => [
                'subtotal_excl_tax' => $invoice->correctedInvoice->subtotal_excl_tax,
                'discount_total' => $invoice->correctedInvoice->discount_total,
                'tax_total' => $invoice->correctedInvoice->tax_total,
                'total_incl_tax' => $invoice->correctedInvoice->total_incl_tax,
            ],
            'correction' => [
                'subtotal_excl_tax' => $invoice->subtotal_excl_tax,
                'discount_total' => $invoice->discount_total,
                'tax_total' => $invoice->tax_total,
                'total_incl_tax' => $invoice->total_incl_tax,
            ],
            'delta_incl_tax' => Decimal::subtract($invoice->total_incl_tax, $invoice->correctedInvoice->total_incl_tax),
        ] : null;

        // A temporary signed PDF link + a prefilled WhatsApp message are only
        // meaningful for the currently-live official Invoice — never for a draft
        // and never for a superseded original (sharing must follow the
        // correction).
        // Never for a Test invoice: a signed link would leave the session's
        // environment (and the shared route is Production-only).
        $sharePdfUrl = $isIssued && ! $invoice->isTest()
            ? URL::temporarySignedRoute(
                'invoices.shared-pdf',
                now()->addDays((int) config('documents.share_link_ttl_days', 14)),
                $invoice,
            )
            : null;
        $history = $this->correctionHistory($invoice);
        $currentVersion = collect($history)->firstWhere('is_current', true);
        // A partial / consolidated invoice never represents the whole order: the "order changed after this invoice" notice is for full invoices.
        $orderExpandedAfterInvoice = $invoice->status === InvoiceStatus::Issued && ! $invoice->isSourced()
            && ! app(InvoiceCoverage::class)->representsCurrentOrder($invoice, $invoice->salesOrder->loadMissing('lines'));
        $creditNotes = CreditNote::query()->where('organization_id', $invoice->organization_id)
            ->where('sales_order_id', $invoice->sales_order_id)->where('status', 'issued')->orderBy('issued_at')
            ->get(['id', 'invoice_id', 'credit_note_number', 'credit_note_date', 'status', 'total_incl_tax']);
        $credited = $creditNotes->reduce(fn (string $sum, $note) => Decimal::add($sum, $note->total_incl_tax), '0.0000');
        $netAfterCredits = Decimal::subtract($invoice->total_incl_tax, $credited);
        if (Decimal::compare($netAfterCredits, '0.0000') < 0) {
            $netAfterCredits = '0.0000';
        }
        $paymentSummary = $payments->summary($invoice->salesOrder);
        // R04: received returns awaiting their credit note already reduce what is owed (provisional, shown apart).
        $pendingCredit = $isIssued && ! $invoice->isTest() ? app(FinanceReceivablesService::class)->pendingCreditFor($invoice->salesOrder) : '0.0000';
        $netAfterPending = Decimal::subtract($netAfterCredits, $pendingCredit);
        $receivable = Decimal::subtract($netAfterPending, $paymentSummary['net']);
        // FC033-D02: money paying a complement this invoice does not cover is not owed back to the customer.
        $refundObligation = Decimal::subtract(Decimal::subtract($paymentSummary['net'], $netAfterPending),
            $isIssued && ! $invoice->isTest() ? app(FinanceReceivablesService::class)->absorbedByUncoveredPart($invoice->salesOrder) : '0.0000');
        $policyRefusals = [];
        $sourceOrderCount = 1;
        if ($invoice->status === InvoiceStatus::Draft && $invoice->sandbox_id === null && $invoice->salesOrder) {
            $policyOrders = $invoice->isSourced()
                ? SalesOrder::query()->where('organization_id', $invoice->organization_id)->whereIn('id', DB::table('invoice_line_sources')
                    ->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->getKey())->distinct()->pluck('sales_order_id'))->orderBy('id')->get()
                : collect([$invoice->salesOrder]);
            $sourceOrderCount = $policyOrders->count();
            $policyRefusals = app(CommercialPolicyResolver::class)->invoiceRefusalsForOrders($policyOrders, issuing: true);
        }
        $sourced = null;
        if ($invoice->isSourced()) {
            // CP-04/05: a partial / consolidated invoice is reduced by ITS credit notes and paid by the settlements attributed to IT.
            $creditNotes = CreditNote::query()->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->getKey())->where('status', 'issued')
                ->orderBy('issued_at')->get(['id', 'invoice_id', 'credit_note_number', 'credit_note_date', 'status', 'total_incl_tax']);
            $position = app(InvoiceSettlementLedger::class)->invoicePosition($invoice);
            $credited = $position['credited'];
            $netAfterCredits = Decimal::subtract($invoice->total_incl_tax, $credited);
            $pendingCredit = '0.0000';
            $receivable = $position['outstanding'];
            $refundObligation = '0.0000';
            // The financial position block shows THIS invoice's settlement, not the primary order's collections.
            $paymentSummary = [...$paymentSummary, 'paid' => $position['settled'], 'collected' => $position['settled'], 'refunded' => '0.0000',
                'net' => $position['settled'], 'remaining' => $position['outstanding']];
            $sourced = [
                'scope' => $invoice->scope,
                'position' => $position,
                'orders' => DB::table('invoice_line_sources as s')->join('sales_orders as so', 'so.id', '=', 's.sales_order_id')
                    ->leftJoin('delivery_note_lines as dl', 'dl.id', '=', 's.delivery_note_line_id')->leftJoin('delivery_notes as dn', 'dn.id', '=', 'dl.delivery_note_id')
                    ->where('s.organization_id', $invoice->organization_id)->where('s.invoice_id', $invoice->getKey())
                    ->groupBy('so.id', 'so.order_number')->select('so.id', 'so.order_number')
                    ->selectRaw('SUM(s.quantity) as quantity, SUM(s.total_incl_tax) as amount')
                    ->selectRaw('GROUP_CONCAT(DISTINCT dn.delivery_note_number) as delivery_notes')->get(),
                'settlements' => DB::table('invoice_settlements as st')->join('payments as p', 'p.id', '=', 'st.payment_id')
                    ->where('st.organization_id', $invoice->organization_id)->where('st.invoice_id', $invoice->getKey())->orderBy('st.id')
                    ->get(['st.id', 'p.payment_number', 'p.status as payment_status', 'st.amount', 'st.effective_date', 'st.kind', 'st.reason']),
                'payments' => $invoice->customer_id === null || $invoice->status !== InvoiceStatus::Issued ? [] : Payment::query()
                    ->where('organization_id', $invoice->organization_id)->where('status', 'posted')
                    // Customer advances, and payments already allocated to one of the orders this invoice bills.
                    ->where(fn ($q) => $q->where('customer_id', $invoice->customer_id)->orWhereIn('id', DB::table('payment_allocations')
                        ->where('organization_id', $invoice->organization_id)->whereIn('sales_order_id', DB::table('invoice_line_sources')
                        ->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->getKey())->select('sales_order_id'))->select('payment_id')))
                    ->where('currency_code', $invoice->currency_code)->latest('payment_date')->limit(50)->get(['id', 'payment_number', 'payment_date', 'amount', 'method']),
                'canSettle' => $invoice->status === InvoiceStatus::Issued && $request->user()->hasPermission($invoice->organization_id, 'finance.customers.settlements.manage'),
            ];
        }
        if (Decimal::compare($receivable, '0.0000') < 0) {
            $receivable = '0.0000';
        }
        if (Decimal::compare($refundObligation, '0.0000') < 0) {
            $refundObligation = '0.0000';
        }
        $stampRenderable = $stampRenderer->isRenderable($invoice->stampApposition);
        $whatsappMessage = $this->whatsappMessage($invoice, $formatter, $sharePdfUrl);
        $whatsappDestination = $whatsapp->resolve(
            $invoice->customer_whatsapp_username,
            $invoice->customer_phone,
            $whatsappMessage,
        );

        return Inertia::render('Documents/Invoices/Show', [
            'invoice' => $invoice,
            // Anonymous order: identification is offered on a draft, and explained on an official invoice.
            'customerAssignment' => app(CustomerAssignmentSummary::class)->for($request->user(), $invoice->salesOrder()->firstOrFail()),
            'invoiceIdentified' => $invoice->customer_id !== null,
            'paymentReview' => app(IssuedInvoicePaymentReview::class)->for($invoice),
            'identityLocked' => $invoice->status === InvoiceStatus::Draft
                && app(AnonymousInvoiceIdentityRule::class)->applies($invoice, $invoice->salesOrder()->firstOrFail()),
            'hasDiscount' => $hasDiscount,
            'sellerHasLogo' => $hasLogo,
            'isCorrection' => $isCorrection,
            'isReplacement' => $isReplacement,
            'correctionComparison' => $correctionComparison,
            'previewUrl' => route('invoices.print', $invoice),
            'accentColor' => $seller['accent_color'] ?? DocumentSellerProfile::DEFAULT_ACCENT_COLOR,
            'relatedOrderPaymentSummary' => $paymentSummary,
            'sourced' => $sourced,
            'isTest' => $invoice->isTest(),
            'sharing' => $isIssued && ! $invoice->isTest() ? [
                'pdfUrl' => $sharePdfUrl,
                'email' => $invoice->customer_email,
                'phone' => $invoice->customer_phone,
                'whatsappPhone' => $whatsappDestination['type'] === 'phone' ? $whatsappDestination['destination'] : null,
                'whatsappMessage' => $whatsappMessage,
                'whatsappDestination' => $whatsappDestination,
                'defaultSubject' => "Facture {$invoice->invoice_number} — ".($seller['trade_name'] ?: $seller['legal_name'] ?? $invoice->organization->name),
                'attachmentName' => "Facture-{$invoice->invoice_number}-V{$invoice->version}.pdf",
            ] : null,
            'history' => $history,
            'isCurrentVersion' => $invoice->status === InvoiceStatus::Issued,
            'currentVersion' => $currentVersion,
            'orderExpandedAfterInvoice' => $orderExpandedAfterInvoice,
            'creditNotes' => $creditNotes,
            'creditSummary' => ['credited' => $credited, 'pending' => $pendingCredit, 'net' => $netAfterCredits, 'receivable' => $receivable, 'refund_obligation' => $refundObligation, 'state' => Decimal::compare($credited, '0') === 0 ? 'none' : (Decimal::compare($credited, $invoice->total_incl_tax) >= 0 ? 'full' : 'partial')],
            // FC033-D01: the same server rule IssueInvoiceAction enforces, so the button states why it would be refused.
            'issueBlockedReason' => $invoice->status === InvoiceStatus::Draft ? app(InvoiceEligibility::class)->refusalReason($invoice->salesOrder) : null,
            // CP-02: payment requirement and timing from the commercial policy resolver - the page never re-derives them.
            // UAT-FIX-01: a partial / consolidated draft is judged on EVERY source order, as IssueInvoiceAction does; each
            // failing order is named. The first refusal keeps the existing single-refusal props (button, translated text).
            'issuePolicyRefusals' => $policyRefusals,
            'issuePolicyRefusal' => $policyRefusals[0]['refusal'] ?? null,
            'issuePolicyBlock' => $policyRefusals === [] ? null : implode(' ', array_map(
                fn (array $r) => $sourceOrderCount > 1 ? "Commande {$r['order_number']} : {$r['message']}" : $r['message'], $policyRefusals)),
            'mailConfigured' => $mail->isConfigured($invoice->organization),
            'stamp' => [
                'applied' => $stampRenderable,
                'appliedAt' => $invoice->stampApposition?->applied_at?->toIso8601String(),
                'unavailable' => $invoice->stampApposition !== null && ! $stampRenderable,
            ],
            'can' => [
                'updateDraft' => $request->user()->can('updateDraft', $invoice),
                'issue' => $request->user()->can('issue', $invoice),
                'backdate' => $request->user()->hasPermission($invoice->organization_id, 'invoices.backdate'),
                'email' => $request->user()->can('email', $invoice),
                'configureMail' => $request->user()->hasPermission($invoice->organization_id, 'settings.update'),
                'stamp' => $request->user()->can('stamp', $invoice) && ! $invoice->stampApposition,
                'viewOrder' => $request->user()->can('view', $invoice->salesOrder),
                'recordPayment' => $request->user()->can('create', [Payment::class, $invoice->salesOrder]),
            ],
        ]);
    }

    /**
     * A compact newest-first view of every immutable row in this Invoice's
     * tenant-scoped canonical-number family.
     *
     * @return list<array<string, mixed>>
     */
    private function correctionHistory(Invoice $invoice): array
    {
        return Invoice::query()
            ->where('organization_id', $invoice->organization_id)
            ->where('invoice_family_id', $invoice->invoice_family_id)
            ->orderByDesc('version')
            ->get(['id', 'invoice_family_id', 'invoice_number', 'version', 'status', 'issued_at', 'correction_reason'])
            ->map(fn (Invoice $version) => [
                'id' => $version->id,
                'invoice_number' => $version->invoice_number,
                'version' => $version->version,
                'status' => $version->status->value,
                'issued_at' => $version->issued_at?->toIso8601String(),
                'reason' => $version->correction_reason,
                'is_current' => $version->status === InvoiceStatus::Issued,
            ])->all();
    }

    private function whatsappMessage(Invoice $invoice, DocumentValueFormatter $formatter, ?string $pdfUrl): string
    {
        $name = trim((string) ($invoice->customer_name ?: $invoice->customer_company));
        $greeting = $name !== '' ? "Bonjour {$name}," : 'Bonjour,';
        $currency = $invoice->currency_code === 'MAD' ? 'DH' : $invoice->currency_code;

        return implode("\n", array_filter([
            $greeting,
            "Voici votre facture {$invoice->invoice_number}.",
            'Montant : '.$formatter->money($invoice->total_incl_tax).' '.$currency.'.',
            $pdfUrl ? "PDF : {$pdfUrl}" : null,
        ]));
    }

    public function update(UpdateInvoiceDraftRequest $request, Invoice $invoice, UpdateInvoiceDraftAction $action): RedirectResponse
    {
        $this->authorize('updateDraft', $invoice);
        $action->execute($request->user(), $invoice, $request->validated());

        return back();
    }

    public function issue(Request $request, Invoice $invoice, IssueInvoiceAction $action): RedirectResponse
    {
        $this->authorize('issue', $invoice);
        $action->execute($request->user(), $invoice);

        return back();
    }

    public function cancel(Request $request, Invoice $invoice, CancelInvoiceDraftAction $action): RedirectResponse
    {
        $this->authorize('updateDraft', $invoice);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        $action->execute($request->user(), $invoice, $data['reason'] ?? null);

        return back();
    }

    public function correct(Request $request, Invoice $invoice, StartInvoiceCorrectionAction $action): RedirectResponse
    {
        $this->authorize('correct', $invoice);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $correction = $action->execute($request->user(), $invoice, $data['reason']);

        return redirect()->route('invoices.show', $correction);
    }
}
