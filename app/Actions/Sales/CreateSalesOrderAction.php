<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\AuthorizesSalesAction;
use App\Enums\CustomerStatus;
use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderPaymentStatus;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SalesOrderNumberGenerator;
use App\Services\SalespersonEligibilityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateSalesOrderAction
{
    use AuthorizesSalesAction;

    public function __construct(
        private readonly SalesOrderNumberGenerator $numbers,
        private readonly SalespersonEligibilityService $salespersons,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, ?string>|null  $customerSnapshot  typed identity of a buyer with no customer record
     *                                                         (quotation conversion only, never request input);
     *                                                         ignored when `customer_id` resolves to a record
     */
    public function execute(
        User $actor,
        Organization $organization,
        Store $store,
        array $data,
        SalesOrderSource $source = SalesOrderSource::Manual,
        ?string $clientOperationId = null,
        ?array $customerSnapshot = null,
    ): SalesOrder {
        $this->authorizeSales($actor, $organization, $store, 'sales_orders.create');

        return DB::transaction(function () use ($actor, $organization, $store, $data, $source, $clientOperationId, $customerSnapshot) {
            $customer = $this->customer($organization, $data['customer_id'] ?? null);
            $requestedSalespersonId = $data['salesperson_id'] ?? $actor->getKey();
            if ((int) $requestedSalespersonId !== (int) $actor->getKey()
                && ! $actor->hasPermission($organization->getKey(), 'sales_orders.assign_salesperson')) {
                abort(403);
            }
            $salesperson = $this->salespersons->resolve($organization, $requestedSalespersonId);
            $order = new SalesOrder;
            $order->organization_id = $organization->getKey();
            $order->store_id = $store->getKey();
            $order->customer_id = $customer?->getKey();
            $order->salesperson_id = $salesperson?->getKey();
            $order->salesperson_name_snapshot = $salesperson?->name;
            $order->order_number = $this->numbers->next($organization);
            $order->source = $source;
            $order->client_operation_id = $clientOperationId;
            $order->status = SalesOrderStatus::Draft;
            $order->fulfillment_status = SalesOrderFulfillmentStatus::Unfulfilled;
            $order->payment_status = SalesOrderPaymentStatus::Unpaid;
            $order->currency_code = strtoupper($data['currency_code'] ?? config('platform.currency_code', 'MAD'));
            $order->ordered_at = now();
            $order->sale_date = $data['sale_date'];
            $order->notes = $data['notes'] ?? null;
            $order->subtotal_excl_tax = '0.0000';
            $order->discount_total = '0.0000';
            $order->tax_total = '0.0000';
            $order->total_incl_tax = '0.0000';
            $order->created_by_user_id = $actor->getKey();
            $this->snapshotCustomer($order, $customer, $customerSnapshot);
            $order->save();
            $this->audit->record('sales_order.created', $actor, $organization, $store, $order, newValues: [
                'order_number' => $order->order_number, 'store_id' => $store->getKey(),
                'customer_id' => $customer?->getKey(), 'sale_date' => $order->sale_date->toDateString(),
                'currency_code' => $order->currency_code, 'source' => $source->value,
                'status' => SalesOrderStatus::Draft->value,
                'salesperson_id' => $salesperson?->getKey(),
            ]);
            if ($salesperson && (int) $salesperson->getKey() !== (int) $actor->getKey()) {
                $this->audit->record('sales.salesperson_assigned', $actor, $organization, $store, $order, newValues: [
                    'order_number' => $order->order_number,
                    'salesperson_id' => $salesperson->getKey(),
                    'salesperson_name' => $salesperson->name,
                ]);
            }

            return $order;
        });
    }

    private function customer(Organization $organization, mixed $customerId): ?Customer
    {
        if (! $customerId) {
            return null;
        }
        $customer = Customer::query()->where('organization_id', $organization->getKey())->whereKey($customerId)->firstOrFail();
        if ($customer->status !== CustomerStatus::Active) {
            throw ValidationException::withMessages(['customer_id' => 'Only an active customer can be assigned to a new order.']);
        }

        return $customer;
    }

    /** @param array<string, ?string>|null $typed */
    private function snapshotCustomer(SalesOrder $order, ?Customer $customer, ?array $typed): void
    {
        $order->customer_name = $customer ? $customer->display_name : ($typed['customer_name'] ?? null);
        $order->customer_company = $customer ? $customer->company_name : ($typed['customer_company'] ?? null);
        $order->customer_email = $customer ? $customer->email : ($typed['customer_email'] ?? null);
        $order->customer_phone = $customer ? $customer->phone : ($typed['customer_phone'] ?? null);
        $order->customer_whatsapp_username = $customer ? $customer->whatsapp_username : ($typed['customer_whatsapp_username'] ?? null);
    }
}
