<?php

namespace App\Actions\Exchanges;

use App\Actions\Returns\RefundCustomerReturnAction;
use App\Models\CustomerExchange;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Returns\ExchangeSettlement;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SettleCustomerExchangeRefundAction
{
    public function __construct(private readonly RefundCustomerReturnAction $refunds, private readonly AuditLogger $audit, private readonly ExchangeSettlement $settlement) {}

    public function execute(User $actor, CustomerExchange $exchange, Payment $payment, string $amount, string $reason, string $operationId, ?int $financialAccountId = null, ?string $method = null): CustomerExchange
    {
        app(SandboxContext::class)->assertSameEnvironment($exchange->sandbox_id);
        abort_unless($actor->active_organization_id === $exchange->organization_id && $actor->active_store_id === $exchange->store_id, 404);
        abort_unless($actor->hasPermission($exchange->organization_id, 'sales_exchanges.process'), 403);

        $amount = Decimal::positive($amount);

        // Step 5: ONE transaction. Lock order: exchange -> customer return -> payment -> allocation. The exchange
        // refund target (returned - new) is enforced under the exchange lock: RefundCustomerReturnAction only
        // caps at the whole return total, so two concurrent partial refunds could otherwise exceed the target.
        return DB::transaction(function () use ($actor, $exchange, $payment, $amount, $reason, $operationId, $financialAccountId, $method) {
            $exchange = CustomerExchange::query()->where('organization_id', $exchange->organization_id)->where('store_id', $exchange->store_id)
                ->whereKey($exchange->id)->lockForUpdate()->firstOrFail();
            // Lock order: exchange -> sales order -> return -> payment. Taken before any plain read.
            SalesOrder::query()->where('organization_id', $exchange->organization_id)->whereKey($exchange->sales_order_id)->lockForUpdate()->firstOrFail();
            $replay = $exchange->customerReturn->refunds()->where('client_operation_id', $operationId)->exists();
            if (! $replay) {
                $requirement = $this->settlement->requirement($exchange);
                if ($exchange->status !== 'awaiting_settlement' || $requirement['direction'] !== ExchangeSettlement::REFUND) {
                    throw ValidationException::withMessages(['exchange' => 'Cet échange n’attend pas de remboursement.']);
                }
                if (Decimal::compare($amount, $requirement['amount']) > 0) {
                    throw ValidationException::withMessages(['amount' => 'Le remboursement dépasse le montant restant dû au client pour cet échange.']);
                }
            }

            $refund = $this->refunds->execute($actor, $exchange->customerReturn, $payment, $amount, $reason, $operationId, $financialAccountId, $method);
            if ($replay) {
                return $exchange->fresh(['payments', 'customerReturn.refunds']);
            }

            $refunded = $this->postedRefunds($exchange);
            $this->audit->record('sales_exchange.settlement_recorded', $actor, $exchange->organization, $exchange->store, $exchange, newValues: [
                'direction' => 'customer_refund', 'payment_refund_id' => $refund->id, 'refunded' => $refunded,
            ]);
            $after = $this->settlement->requirement($exchange);
            if ($after['direction'] === ExchangeSettlement::NONE) {
                $exchange->settlement_status = 'settled';
                $exchange->status = 'completed';
                $exchange->completed_at = now();
                $exchange->completed_by_user_id = $actor->id;
                $exchange->save();
                // UAT-FIX-03: a sub-minor-unit residue that cannot be paid out is recorded, not hidden (it stays on the order).
                $this->audit->record('sales_exchange.settled', $actor, $exchange->organization, $exchange->store, $exchange, newValues: ['direction' => 'customer_refund',
                    'rounding_difference' => $after['rounding_difference']]);
                $this->audit->record('sales_exchange.completed', $actor, $exchange->organization, $exchange->store, $exchange, newValues: ['settlement' => 'customer_refund']);
            }

            return $exchange->fresh(['payments', 'customerReturn.refunds']);
        }, 3);
    }

    private function postedRefunds(CustomerExchange $exchange): string
    {
        return $exchange->customerReturn()->firstOrFail()->refunds()->where('status', 'posted')->get()->reduce(
            fn (string $sum, $row) => Decimal::add($sum, $row->amount), '0.0000',
        );
    }
}
