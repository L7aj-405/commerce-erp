<?php

namespace App\Actions\Exchanges;

use App\Models\CustomerExchange;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Returns\ExchangeSettlement;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R03 - closes an exchange that no longer requires any money movement (the order was settled by other recorded payments
 * or refunds since the hand-over). Moves nothing; refused while a payment or refund is still required.
 */
class CloseCustomerExchangeAction
{
    public function __construct(private readonly ExchangeSettlement $settlement, private readonly AuditLogger $audit) {}

    public function execute(User $actor, CustomerExchange $exchange): CustomerExchange
    {
        app(SandboxContext::class)->assertSameEnvironment($exchange->sandbox_id);
        abort_unless($actor->active_organization_id === $exchange->organization_id && $actor->active_store_id === $exchange->store_id, 404);
        abort_unless($actor->hasPermission($exchange->organization_id, 'sales_exchanges.process'), 403);

        return DB::transaction(function () use ($actor, $exchange) {
            $exchange = CustomerExchange::query()->where('organization_id', $exchange->organization_id)->where('store_id', $exchange->store_id)
                ->whereKey($exchange->id)->lockForUpdate()->firstOrFail();
            // Lock order: exchange -> sales order. Taken before any plain read.
            SalesOrder::query()->where('organization_id', $exchange->organization_id)->whereKey($exchange->sales_order_id)->lockForUpdate()->firstOrFail();
            if ($exchange->status === 'completed') {
                return $exchange;
            }
            $requirement = $this->settlement->requirement($exchange);
            if ($exchange->status !== 'awaiting_settlement' || $requirement['direction'] !== ExchangeSettlement::NONE) {
                throw ValidationException::withMessages(['exchange' => 'Cet échange attend encore un paiement ou un remboursement.']);
            }
            $exchange->status = 'completed';
            $exchange->settlement_status = 'settled';
            $exchange->completed_at = now();
            $exchange->completed_by_user_id = $actor->id;
            $exchange->save();
            $this->audit->record('sales_exchange.completed', $actor, $exchange->organization, $exchange->store, $exchange,
                newValues: ['settlement' => 'nothing_required', 'balance_due' => $requirement['balance_due'], 'owed_back' => $requirement['owed_back']]);

            return $exchange;
        }, 3);
    }
}
