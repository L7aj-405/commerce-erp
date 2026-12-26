<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Settings\UpdateCommercialPoliciesAction;
use App\Actions\Settings\UpdateOrganizationPoliciesAction;
use App\Enums\CustomerInvoicingPolicy;
use App\Enums\InvoiceTiming;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\ActiveTenantContext;
use App\Services\Policies\CommercialPolicyResolver;
use App\Services\Policies\PolicyAudit;
use App\Services\Policies\PolicyResolver;
use App\Services\ReturnPolicyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CP-01 « Paramètres commerciaux »: one page showing every commercial policy with its effective value and source.
 * Invoicing defaults and payment-term days are edited here; credit and return policies keep their existing, audited
 * editors (linked from the page) so there is still exactly one writer per setting.
 */
class CommercialPolicyController extends Controller
{
    /** Audit events shown in « Historique des modifications ». */
    public const HISTORY_EVENTS = [
        UpdateCommercialPoliciesAction::EVENT, PolicyAudit::EVENT, 'customer_credit.policy_changed', 'return_policy.updated', 'customer_financial_terms.saved',
    ];

    public function show(Request $request, ActiveTenantContext $context, CommercialPolicyResolver $policies, ReturnPolicyService $returns): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewSettings', $organization);
        $user = $request->user();
        $store = $context->store();

        $overrides = DB::table('customer_financial_terms as t')->join('customers as c', fn ($j) => $j->on('c.id', '=', 't.customer_id')->on('c.organization_id', '=', 't.organization_id'))
            ->where('t.organization_id', $organization->getKey())
            ->where(fn ($q) => $q->whereNotNull('t.invoicing_policy')->orWhereNotNull('t.invoice_timing')->orWhereNotNull('t.payment_term_days')->orWhere('t.credit_enabled', true))
            ->orderBy('c.display_name')->limit(200)
            ->get(['c.id', 'c.display_name', 'c.type', 't.invoicing_policy', 't.invoice_timing', 't.min_deposit_percent', 't.payment_term_days', 't.credit_enabled', 't.credit_limit']);

        $history = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.organization_id', $organization->getKey())->whereIn('a.event', self::HISTORY_EVENTS)
            ->orderByDesc('a.id')->limit(50)
            ->get(['a.id', 'a.event', 'a.created_at', 'a.old_values', 'a.new_values', 'u.name as actor'])
            ->map(fn ($row) => ['id' => $row->id, 'event' => $row->event, 'at' => (string) $row->created_at, 'actor' => $row->actor,
                'old' => json_decode((string) $row->old_values, true), 'new' => json_decode((string) $row->new_values, true)]);

        return Inertia::render('Settings/CommercialPolicies', [
            'organization' => $organization->only(['id', 'name']),
            'policies' => $policies->describe($organization),
            'stored' => $policies->storedDefaults($organization),
            'options' => [
                'requirements' => array_map(fn (CustomerInvoicingPolicy $p) => ['value' => $p->value, 'label' => $p->label()], CustomerInvoicingPolicy::cases()),
                'timings' => array_map(fn (InvoiceTiming $t) => ['value' => $t->value, 'label' => $t->label()], InvoiceTiming::cases()),
            ],
            'returns' => ['organization' => data_get($organization->settings, 'return_policy', []), 'store' => $store?->only(['id', 'name']), 'resolved' => $store ? $returns->resolve($organization, $store) : null],
            // PUR-03 (D-A4, D-A7): purchasing policies, only for those who may change them.
            'purchasing' => $user->can('updateSettings', $organization) ? $this->purchasing($organization) : null,
            'overrides' => $overrides,
            'history' => $history,
            'can' => [
                'updateInvoicing' => $user->hasPermission($organization, UpdateCommercialPoliciesAction::PERMISSION),
                'updateTerms' => $user->hasPermission($organization, UpdateOrganizationPoliciesAction::PERMISSIONS['invoice_payment_term_days']),
            ],
        ]);
    }

    /** @return array{supplier_invoices: bool|null, supplier_invoices_effective: bool, approval_threshold: string|null, count_quantity_threshold: string|null, count_value_threshold: string|null, currency: string} */
    private function purchasing(Organization $organization): array
    {
        $resolver = app(PolicyResolver::class);
        $stored = $organization->getAttribute('supplier_invoices_enabled');

        return [
            'supplier_invoices' => $stored === null ? null : (bool) $stored,
            'supplier_invoices_effective' => $resolver->supplierInvoicesEnabled($organization),
            'approval_threshold' => $resolver->purchaseApprovalThreshold($organization),
            'count_quantity_threshold' => $resolver->inventoryCountQuantityThreshold($organization),
            'count_value_threshold' => $resolver->inventoryCountValueThreshold($organization),
            'currency' => (string) config('platform.currency_code', 'MAD'),
        ];
    }

    /** One policy per submission (each form has its own reason); the action validates, authorizes and audits. */
    public function updatePurchasing(Request $request, ActiveTenantContext $context, UpdateOrganizationPoliciesAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('updateSettings', $organization);
        $data = $request->validate(['reason' => ['required', 'string']]);
        $changes = $request->only(['supplier_invoices_enabled', 'purchase_approval_threshold', 'inventory_count_quantity_threshold', 'inventory_count_value_threshold']);
        if ($changes === [] || ! $action->execute($request->user(), $organization, $changes, $data['reason'])->wasChanged()) {
            return back()->withErrors(['reason' => 'Aucune modification à enregistrer.']);
        }

        return back()->with('success', 'Paramètres d’achat enregistrés.');
    }

    public function updateInvoicing(Request $request, ActiveTenantContext $context, UpdateCommercialPoliciesAction $action): RedirectResponse
    {
        $action->execute($request->user(), $context->organizationOrFail(), $request->only(['individual', 'company', 'deposit_percent', 'timing', 'reason']));

        return back()->with('success', 'Conditions de facturation enregistrées. Elles s’appliquent aux prochaines factures ; les factures émises ne changent pas.');
    }

    public function updateSection(Request $request, string $section, ActiveTenantContext $context, UpdateCommercialPoliciesAction $action): RedirectResponse
    {
        $action->executeSection($request->user(), $context->organizationOrFail(), $section, $request->except(['_token', '_method']));

        return back()->with('success', 'Paramètres enregistrés. Ils s’appliquent aux prochains documents ; les documents émis ne changent pas.');
    }

    public function updateTerms(Request $request, ActiveTenantContext $context, UpdateOrganizationPoliciesAction $action): RedirectResponse
    {
        $data = $request->validate(['sales_order_payment_term_days' => ['present', 'nullable'], 'invoice_payment_term_days' => ['present', 'nullable'], 'reason' => ['required', 'string']]);
        $organization = $context->organizationOrFail();
        $changes = [];
        foreach (['sales_order_payment_term_days', 'invoice_payment_term_days'] as $key) {
            $value = $data[$key] === '' ? null : $data[$key];
            if ((string) $organization->getAttribute($key) !== (string) $value) {
                $changes[$key] = $value;
            }
        }
        if ($changes === []) {
            return back()->withErrors(['reason' => 'Aucune modification à enregistrer.']);
        }
        $action->execute($request->user(), $organization, $changes, (string) $data['reason']);

        return back()->with('success', 'Échéances enregistrées. Les échéances déjà fixées ne changent pas.');
    }
}
