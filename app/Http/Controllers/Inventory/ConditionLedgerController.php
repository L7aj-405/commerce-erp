<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\Inventory\ConditionLedgerQuery;
use App\Support\InventoryQuantity;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** PUR-05 T06 (P-29): condition ledger page — quarantine and damaged goods outside sellable stock, with their history. */
class ConditionLedgerController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context, ConditionLedgerQuery $ledger): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewAny', [InventoryMovement::class, $organization]);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'warehouse' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('organization_id', $organization->getKey())],
            'condition' => ['nullable', Rule::in(ConditionLedgerQuery::CONDITIONS)],
            'kind' => ['nullable', Rule::in(ConditionLedgerQuery::KINDS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if (isset($filters['warehouse'])) {
            $filters['warehouse'] = (int) $filters['warehouse'];
        }

        $rows = $ledger->rows($organization, $filters)->paginate(25)->withQueryString()->through(fn ($row) => [
            'id' => (int) $row->id, 'at' => Carbon::parse($row->created_at)->toIso8601String(), 'condition' => $row->condition, 'kind' => $row->kind,
            'quantity' => InventoryQuantity::normalize((string) $row->quantity), 'reason' => $row->reason, 'user' => $row->user,
            'warehouse' => $row->warehouse, 'product' => $row->product, 'product_id' => (int) $row->product_id, 'variant' => $row->variant, 'sku' => $row->sku,
            'source' => $row->goods_receipt_id !== null
                ? ['label' => 'Réception fournisseur', 'number' => $row->receipt_number, 'url' => '/procurement/goods-receipts/'.$row->goods_receipt_id]
                : ($row->customer_return_id !== null ? ['label' => 'Retour client', 'number' => $row->return_number, 'url' => '/sales/returns/'.$row->customer_return_id] : null),
            'movement_id' => $row->inventory_movement_id === null ? null : (int) $row->inventory_movement_id,
        ]);

        return Inertia::render('Inventory/ConditionLedger/Index', [
            'rows' => $rows,
            'filters' => $filters,
            'conditions' => ConditionLedgerQuery::CONDITIONS,
            'kinds' => ConditionLedgerQuery::KINDS,
            'warehouses' => Warehouse::query()->where('organization_id', $organization->getKey())->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }
}
