<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\SaveSupplierAction;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\ActiveTenantContext;
use App\Services\Finance\SupplierFiche;
use App\Services\Procurement\SupplierCatalogQuery;
use App\Services\Procurement\SupplierFiscalAdvisor;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class SupplierController extends Controller
{
    /** Non-sensitive fiscal identity fields exposed in lists and detail. */
    private const FISCAL_LIST_FIELDS = ['ice', 'tax_identifier', 'rc_number', 'default_payment_term_days', 'default_currency_code'];

    public function index(Request $request, ActiveTenantContext $context): InertiaResponse|RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewAny', [Supplier::class, $organization]);
        // The supplier directory is the Fournisseurs view of the unified Contacts module. Users without contacts access keep this page.
        if ($request->user()->hasPermission($organization, 'contacts.view')) {
            return redirect()->route('contacts.index', array_filter(['role' => 'supplier', 'search' => $request->query('search')]));
        }

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', 'in:1,0'],
        ]);

        $suppliers = Supplier::query()
            ->where('organization_id', $organization->getKey())
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")
                ->orWhere('contact_person', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->when(isset($filters['active']), fn ($query) => $query->where('active', (bool) $filters['active']))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Supplier $supplier) => [
                ...$supplier->only(['id', 'name', 'contact_person', 'phone', 'email', 'address', 'notes', 'active', ...self::FISCAL_LIST_FIELDS]),
                // The IBAN itself is never listed.
                'has_bank_iban' => filled($supplier->bank_iban),
            ]);

        return Inertia::render('Procurement/Suppliers/Index', [
            'suppliers' => $suppliers,
            'filters' => $filters,
            'can' => ['manage' => $request->user()->hasPermission($organization, 'suppliers.manage')],
        ]);
    }

    /** Supplier detail with its supplied products ("Produits fournis"). */
    public function show(Request $request, Supplier $supplier, SupplierCatalogQuery $catalog): InertiaResponse
    {
        $this->authorize('view', $supplier);
        $user = $request->user();
        $organizationId = (int) $supplier->organization_id;
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);
        $financeFilters = $request->validate([
            'tab' => ['nullable', Rule::in(['overview', ...SupplierFiche::TABS])],
            'currency' => ['nullable', 'string', 'size:3'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);
        // PUR-08: the finance tabs are live only, like the finance document screens.
        $fiche = app(SupplierFiche::class);
        $financeAccess = app(SandboxContext::class)->isSandbox() ? null : $fiche->access($user, $supplier->organization);
        $tab = $financeFilters['tab'] ?? 'overview';
        if ($tab !== 'overview') {
            abort_if($financeAccess === null, 404);
            abort_unless($financeAccess[$tab], 403);
        }
        $canViewProducts = $user->hasPermission($organizationId, 'products.view');

        return Inertia::render('Procurement/Suppliers/Show', [
            'supplier' => [
                ...$supplier->only(['id', 'name', 'contact_person', 'phone', 'email', 'address', 'notes', 'active', ...self::FISCAL_LIST_FIELDS]),
                'has_bank_iban' => filled($supplier->bank_iban),
                // Full IBAN only for users who can edit the supplier; read-only users see it masked.
                'bank_iban' => $user->hasPermission($organizationId, 'suppliers.manage') ? $supplier->bank_iban : null,
                'bank_iban_masked' => SupplierFiscalAdvisor::maskIban($supplier->bank_iban),
            ],
            'warnings' => app(SupplierFiscalAdvisor::class)->advise($supplier),
            'relations' => $canViewProducts
                ? $catalog->forSupplier($organizationId, (int) $supplier->getKey(), $filters, SupplierCatalogQuery::canViewPrices($user, $organizationId), 25, (int) $request->integer('page', 1))->withQueryString()
                : null,
            'filters' => $filters,
            'can' => [
                'manage' => $canViewProducts && $user->hasPermission($organizationId, 'supplier_catalog.manage'),
                'editSupplier' => $user->hasPermission($organizationId, 'suppliers.manage'),
                'viewPrices' => SupplierCatalogQuery::canViewPrices($user, $organizationId),
                // PUR-UAT-FIX-01: related records reachable from the supplier (finance documents are live only).
                'viewPurchaseOrders' => $user->hasPermission($organizationId, 'procurement.view'),
                'viewInvoices' => ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organizationId, 'supplier_invoices.view'),
            ],
            'defaultCurrency' => config('platform.currency_code', 'MAD'),
            'finance' => $financeAccess,
            'financeFilters' => ['tab' => $tab] + $financeFilters,
            // Computed for the requested tab only.
            'financeTab' => fn () => $tab === 'overview' ? null : ['key' => $tab, 'data' => $fiche->tab($user, $supplier, $tab, $financeFilters)],
            // Open debts and payment choices, fetched when a payment dialog opens.
            'payables' => Inertia::optional(fn () => ($financeAccess['pay'] ?? false) ? $fiche->payables($user, $supplier) : null),
        ]);
    }

    public function store(Request $request, ActiveTenantContext $context, SaveSupplierAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('create', [Supplier::class, $organization]);
        $supplier = $action->execute($request->user(), $organization, $request->validate($this->rules()));

        return $this->saved($supplier, 'Fournisseur enregistré.');
    }

    public function update(Request $request, Supplier $supplier, SaveSupplierAction $action): RedirectResponse
    {
        $this->authorize('update', $supplier);
        $supplier = $action->execute($request->user(), $supplier->organization, $request->validate($this->rules()), $supplier);

        return $this->saved($supplier, 'Fournisseur mis à jour.');
    }

    /** The supplier is always saved; fiscal-identity hints are advisory and ride along with the confirmation. */
    private function saved(Supplier $supplier, string $message): RedirectResponse
    {
        $warnings = app(SupplierFiscalAdvisor::class)->advise($supplier);
        $flash = $warnings === [] ? $message : $message.' Attention : '.implode(' ', array_column($warnings, 'message'));

        return back()->with('success', $flash)->with('supplier_warnings', $warnings);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return SaveSupplierAction::rules();
    }
}
