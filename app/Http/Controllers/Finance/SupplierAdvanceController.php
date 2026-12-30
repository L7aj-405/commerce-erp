<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Finance\Suppliers\ManageSupplierAdvanceAction;
use App\Http\Controllers\Controller;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinanceOutgoingPaymentAllocation;
use App\Models\Organization;
use App\Models\Supplier;
use App\Services\ActiveTenantContext;
use App\Services\Finance\FinanceAccessGuard;
use App\Services\Finance\SupplierFiche;
use App\Services\Sandbox\SandboxContext;
use App\Services\Security\FreshAuthentication;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * PUR-08 T04: supplier advances. Same authorization as the other outgoing payments (finance.outgoing_payments.manage and a
 * fresh authentication), narrowed to the stores the actor is a member of. Live only.
 */
class SupplierAdvanceController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            abort_if(app(SandboxContext::class)->isSandbox(), 404);

            return $next($request);
        }];
    }

    public function __construct(
        private readonly ActiveTenantContext $context,
        private readonly FinanceAccessGuard $guard,
        private readonly FreshAuthentication $fresh,
        private readonly SupplierFiche $fiche,
    ) {}

    public function store(Request $request, RecordFinanceOutgoingPaymentAction $action): RedirectResponse
    {
        $organization = $this->authorized($request);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'store_id' => ['required', 'integer'],
            'financial_account_id' => ['required', 'integer'],
            'payment_method' => ['required', Rule::in(array_map(fn ($method) => $method->value, SupplierFiche::DIRECT_METHODS))],
            'amount' => ['required', 'decimal:0,4', 'gt:0'],
            'currency_code' => ['required', 'string', 'size:3'],
            'payment_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'uuid'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.obligation_id' => ['required', 'integer'],
            'allocations.*.amount' => ['required', 'decimal:0,4', 'gt:0'],
        ]);
        $supplier = Supplier::query()->where('organization_id', $organization->getKey())->whereKey($data['supplier_id'])->firstOrFail();
        $this->assertStore($request, $organization, (int) $data['store_id']);
        $data['allocations'] = array_values($data['allocations'] ?? []);

        // P8-4: an immediate allocation settles a debt of this supplier only (as a later allocation of the advance does).
        $ids = array_column($data['allocations'], 'obligation_id');
        $own = FinanceObligation::query()->where('organization_id', $organization->getKey())->where('supplier_id', $supplier->getKey())->whereIn('id', $ids)->count();
        if ($own !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['allocations' => 'Une échéance sélectionnée ne concerne pas ce fournisseur.']);
        }

        $action->execute($request->user(), $organization, ['is_advance' => true, 'beneficiary_name' => null] + $data);

        return back()->with('success', 'Avance fournisseur enregistrée.');
    }

    public function allocate(Request $request, int $payment, ManageSupplierAdvanceAction $action): RedirectResponse
    {
        $advance = $this->advance($request, $payment);
        $data = $request->validate([
            'effective_date' => ['nullable', 'date_format:Y-m-d'],
            'allocations' => ['required', 'array', 'min:1', 'max:100'],
            'allocations.*.obligation_id' => ['required', 'integer'],
            'allocations.*.amount' => ['required', 'decimal:0,4', 'gt:0'],
        ]);
        $action->allocate($request->user(), $advance, array_values($data['allocations']), $data['effective_date'] ?? null);

        return back()->with('success', 'Avance imputée.');
    }

    public function deallocate(Request $request, int $payment, int $allocation, ManageSupplierAdvanceAction $action): RedirectResponse
    {
        $advance = $this->advance($request, $payment);
        $row = FinanceOutgoingPaymentAllocation::query()->where('organization_id', $advance->organization_id)
            ->where('outgoing_payment_id', $advance->getKey())->whereKey($allocation)->firstOrFail();
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $action->deallocate($request->user(), $row, $data['reason']);

        return back()->with('success', 'Imputation retirée : le montant revient à l’avance.');
    }

    private function authorized(Request $request): Organization
    {
        $organization = $this->context->organizationOrFail();
        $this->guard->authorizeOutgoingPaymentManage($request->user(), $organization);
        $this->fresh->ensure($request, FreshAuthentication::LEVEL_ACCOUNT);

        return $organization;
    }

    private function advance(Request $request, int $id): FinanceOutgoingPayment
    {
        $organization = $this->authorized($request);
        $payment = FinanceOutgoingPayment::query()->where('organization_id', $organization->getKey())->where('is_advance', true)->whereKey($id)->firstOrFail();
        $this->assertStore($request, $organization, $payment->store_id === null ? null : (int) $payment->store_id);

        return $payment;
    }

    /** A record without a store belongs to the whole organization: only a member of every store may act on it. */
    private function assertStore(Request $request, Organization $organization, ?int $storeId): void
    {
        $scope = $this->fiche->storeScope($request->user(), $organization);
        abort_unless($scope === null || ($storeId !== null && in_array($storeId, $scope, true)), 403);
    }
}
