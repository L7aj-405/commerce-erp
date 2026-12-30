<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\Receipts\ManagePurchaseSubstitutionAction;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseSubstitution;
use App\Services\ActiveTenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** PUR-05 T04: substitution of a purchase-order article (request, approval, rejection). Live-only. */
class PurchaseSubstitutionController extends Controller
{
    public function store(Request $request, PurchaseOrder $purchaseOrder, int $line, ManagePurchaseSubstitutionAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $data = $request->validate([
            'substitute_variant_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999999'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $action->request($request->user(), $purchaseOrder, $line, (int) $data['substitute_variant_id'], $data['quantity'], $data['reason']);

        return back()->with('success', 'Substitution demandée.');
    }

    public function approve(Request $request, ActiveTenantContext $context, int $substitution, ManagePurchaseSubstitutionAction $action): RedirectResponse
    {
        $record = $this->substitutionOrFail($context, $substitution);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $action->decide($request->user(), $record, true, $data['note'] ?? null);

        return back()->with('success', 'Substitution validée.');
    }

    public function reject(Request $request, ActiveTenantContext $context, int $substitution, ManagePurchaseSubstitutionAction $action): RedirectResponse
    {
        $record = $this->substitutionOrFail($context, $substitution);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:1000']]);
        $action->decide($request->user(), $record, false, $data['note']);

        return back()->with('success', 'Substitution refusée.');
    }

    private function substitutionOrFail(ActiveTenantContext $context, int $substitution): PurchaseSubstitution
    {
        $record = PurchaseSubstitution::query()->where('organization_id', $context->organizationOrFail()->getKey())->whereKey($substitution)->with('purchaseOrder')->firstOrFail();
        $this->authorize('view', $record->purchaseOrder);

        return $record;
    }
}
