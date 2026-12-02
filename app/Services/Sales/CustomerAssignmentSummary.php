<?php

namespace App\Services\Sales;

use App\Enums\InvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\User;

/** What the order and invoice pages show about an anonymous order. Read-only. */
class CustomerAssignmentSummary
{
    public function __construct(private readonly CustomerAssignmentEligibility $eligibility) {}

    /**
     * Null when there is nothing to identify (identified, not confirmed, or Test order).
     *
     * @return array{order_id: int, order_number: string, current_name: ?string, permitted: bool, can_select: bool, can_create: bool, blockers: list<string>, search_url: string, submit_url: string}|null
     */
    public function for(User $user, SalesOrder $order): ?array
    {
        if ($order->customer_id !== null || $order->status !== SalesOrderStatus::Confirmed || $order->sandbox_id !== null) {
            return null;
        }
        $has = fn (string $permission) => $user->hasPermission($order->organization_id, $permission);
        $canSelect = $has('customers.view');
        $canCreate = $has('customers.create');
        $hasDraft = Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())
            ->where('status', InvoiceStatus::Draft->value)->exists();
        $permitted = $has('sales_orders.assign_customer') && ($canSelect || $canCreate) && (! $hasDraft || $has('invoices.update_draft'));

        return [
            'order_id' => (int) $order->getKey(),
            'order_number' => $order->order_number,
            'current_name' => $order->customer_name,
            'permitted' => $permitted,
            'can_select' => $permitted && $canSelect,
            'can_create' => $permitted && $canCreate,
            'blockers' => array_values($this->eligibility->blockers($order)),
            'search_url' => route('sales.orders.customer-assignment.search', $order, false),
            'submit_url' => route('sales.orders.customer-assignment.store', $order, false),
        ];
    }
}
