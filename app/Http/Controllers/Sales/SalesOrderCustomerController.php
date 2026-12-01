<?php

namespace App\Http\Controllers\Sales;

use App\Actions\Sales\AssignSalesOrderCustomerAction;
use App\Enums\CustomerStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\AssignSalesOrderCustomerRequest;
use App\Models\Customer;
use App\Models\SalesOrder;
use App\Services\CustomerManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Identification of the customer of an anonymous sales order (order page and invoice draft). */
class SalesOrderCustomerController extends Controller
{
    /** Read-only search used by the identification dialog. */
    public function search(Request $request, SalesOrder $order): JsonResponse
    {
        $this->authorize('view', $order);
        abort_unless($request->user()->hasPermission($order->organization_id, 'sales_orders.assign_customer')
            && $request->user()->hasPermission($order->organization_id, 'customers.view'), 403);
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:255']])['search'] ?? ''));

        $customers = Customer::query()
            ->where('organization_id', $order->organization_id)
            ->where('status', CustomerStatus::Active->value)
            ->when($search !== '', fn ($query) => $query
                ->where(fn ($inner) => $inner
                    ->where('display_name', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('tax_identifier', 'like', "%{$search}%")))
            ->when($search !== '', fn ($query) => $query->orderBy('display_name'), fn ($query) => $query->latest('updated_at'))
            ->limit(20)
            ->get(['id', 'type', 'display_name', 'company_name', 'phone', 'email', 'tax_identifier', 'billing_address']);

        return response()->json(['data' => $customers]);
    }

    public function store(AssignSalesOrderCustomerRequest $request, SalesOrder $order, AssignSalesOrderCustomerAction $action, CustomerManager $customers): JsonResponse
    {
        $data = $request->validated();
        if (isset($data['customer'])) {
            $data['customer'] = $customers->quickAttributes($data['customer']);
        }
        $assigned = $action->execute($request->user(), $order, $data);

        return response()->json(['data' => $assigned->only(['id', 'order_number', 'customer_id', 'customer_name', 'customer_company'])]);
    }
}
