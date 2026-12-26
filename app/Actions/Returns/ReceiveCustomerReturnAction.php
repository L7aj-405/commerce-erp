<?php

namespace App\Actions\Returns;

use App\Actions\Commissions\CreateReturnCommissionReversalsAction;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\WarehouseStatus;
use App\Models\CustomerReturn;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\CostBasis;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use App\Services\InventoryBalanceLocker;
use App\Services\Returns\CreditNoteDrafter;
use App\Services\Returns\ReturnConditionStock;
use App\Services\SalesOrderPaymentCalculator;
use App\Services\Sandbox\SandboxContext;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceiveCustomerReturnAction
{
    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly CreateReturnCommissionReversalsAction $commissionReversals,
        private readonly AuditLogger $audit,
        private readonly ProcessCustomerReturnFinancialsAction $financials,
        private readonly CreditNoteDrafter $creditNotes,
        private readonly InventoryCostEngine $costs,
    ) {}

    /** Physical reception (stock). Requires sales_returns.receive only; it grants no financial authority. */
    public function execute(User $actor, CustomerReturn $customerReturn, bool $processFinancials = true): CustomerReturn
    {
        app(SandboxContext::class)->assertSameEnvironment($customerReturn->sandbox_id);
        abort_unless($actor->active_organization_id === $customerReturn->organization_id && $actor->active_store_id === $customerReturn->store_id, 404);
        abort_unless($customerReturn->store()->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))->exists(), 404);
        abort_unless($actor->hasPermission($customerReturn->organization_id, 'sales_returns.receive'), 403);

        return DB::transaction(function () use ($actor, $customerReturn, $processFinancials) {
            // The Sales Order is locked FIRST: reception serializes with invoice drafting and issuance (FC033-D01) and
            // with refunds of the same order. It is the first read of the transaction, so later reads see committed data.
            $order = SalesOrder::query()->where('organization_id', $customerReturn->organization_id)
                ->whereKey($customerReturn->sales_order_id)->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            $customerReturn = CustomerReturn::query()->where('organization_id', $customerReturn->organization_id)->where('store_id', $customerReturn->store_id)
                ->whereKey($customerReturn->id)->lockForUpdate()->with(['organization', 'store', 'warehouse', 'lines.productVariant', 'lines.warehouse'])->firstOrFail();
            if ($customerReturn->status === 'received') {
                return $customerReturn;
            }
            if ($customerReturn->status !== 'draft') {
                throw ValidationException::withMessages(['return' => 'Seul un retour brouillon peut être réceptionné.']);
            }
            // CP-06: each line follows its own disposition (or the historical header rule when it has none).
            $byDisposition = $customerReturn->lines->whereNotNull('product_variant_id')
                ->groupBy(fn ($line) => ReturnConditionStock::effective($customerReturn, $line));
            foreach (['quarantine', 'damaged'] as $condition) {
                foreach ($byDisposition->get($condition, collect()) as $line) {
                    $warehouse = $line->warehouse_id !== null ? $line->warehouse : $customerReturn->warehouse;
                    if (! $warehouse || (int) $warehouse->organization_id !== (int) $customerReturn->organization_id) {
                        throw ValidationException::withMessages(['return' => __('returns.destination_inactive', ['product' => $line->product_name])]);
                    }
                    app(ReturnConditionStock::class)->hold($actor, $customerReturn, $line, $warehouse, $condition);
                }
            }
            $restockLines = $byDisposition->get('resalable', collect());
            if ($restockLines->isNotEmpty()) {
                // Non-stock items never move inventory. Lines recorded before per-line destinations use the header.
                // Balances are locked in (warehouse, variant) order so two receptions cannot deadlock each other.
                $stockLines = $restockLines
                    ->sortBy(fn ($line) => sprintf('%020d-%020d', $line->warehouse_id ?? $customerReturn->warehouse_id, $line->product_variant_id));
                // PUR-06: every balance first (canonical order), then the cost states ascending, before any change.
                $this->balances->lockMany($customerReturn->organization, $stockLines
                    ->map(fn ($line) => [$line->warehouse_id !== null ? $line->warehouse : $customerReturn->warehouse, $line->productVariant])
                    ->filter(fn (array $pair) => $pair[0] !== null && (int) $pair[0]->organization_id === (int) $customerReturn->organization_id)->values()->all());
                $this->costs->lockStates($customerReturn->organization, $stockLines->pluck('product_variant_id'));
                foreach ($stockLines as $line) {
                    $warehouse = $line->warehouse_id !== null ? $line->warehouse : $customerReturn->warehouse;
                    if (! $warehouse || (int) $warehouse->organization_id !== (int) $customerReturn->organization_id || $warehouse->status !== WarehouseStatus::Active) {
                        throw ValidationException::withMessages(['return' => __('returns.destination_inactive', ['product' => $line->product_name])]);
                    }
                    $balance = $this->balances->lock($customerReturn->organization, $warehouse, $line->productVariant);
                    $before = $balance->on_hand;
                    $after = Decimal::add($before, $line->quantity);
                    $movement = new InventoryMovement;
                    $movement->organization_id = $customerReturn->organization_id;
                    $movement->warehouse_id = $warehouse->getKey();
                    $movement->product_variant_id = $line->product_variant_id;
                    $movement->movement_type = InventoryMovementType::CustomerReturn;
                    $movement->quantity = $line->quantity;
                    $movement->quantity_before = $before;
                    $movement->quantity_after = $after;
                    $movement->reference_type = CustomerReturn::class;
                    $movement->reference_id = $customerReturn->id;
                    $movement->reference = $customerReturn->return_number;
                    $movement->reason = $customerReturn->reason;
                    $movement->metadata = ['customer_return_line_id' => $line->id, 'disposition' => 'restock'];
                    $movement->performed_by_user_id = $actor->id;
                    $movement->save();
                    $this->costs->recordMovement($movement, CostBasis::average(), $actor); // PUR-06: back in at the average (P6-2)
                    $balance->on_hand = $after;
                    $balance->save();
                }
            }

            $customerReturn->status = 'received';
            $customerReturn->received_at = now();
            $customerReturn->received_by_user_id = $actor->id;
            $customerReturn->save();
            Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->id)->where('status', InvoiceStatus::Draft->value)
                ->update(['status' => InvoiceStatus::Cancelled->value, 'cancelled_at' => now(), 'cancelled_by_user_id' => $actor->id,
                    'cancellation_reason' => 'Brouillon devenu obsolète après réception du retour '.$customerReturn->return_number]);
            $this->commissionReversals->execute($actor, $customerReturn);
            $this->payments->recalculate($customerReturn->salesOrder);
            $this->audit->record('sales_return.received', $actor, $customerReturn->organization, $customerReturn->store, $customerReturn, oldValues: ['status' => 'draft'], newValues: ['status' => 'received', 'disposition' => $customerReturn->disposition, 'stock_reintroduced' => $restockLines->isNotEmpty()]);

            $this->creditNotes->discardObsoleteDrafts($customerReturn, $order);
            // R04: the financial consequence is recorded as required and processed by whoever may issue credit notes -
            // in this same operation when the receiver can (combined workflow), later by finance otherwise.
            $required = $this->financials->awaitsCreditNote($order, $customerReturn);
            $customerReturn->financial_status = $required ? ProcessCustomerReturnFinancialsAction::PENDING : ProcessCustomerReturnFinancialsAction::NOT_REQUIRED;
            $customerReturn->save();
            if ($required && $processFinancials && $actor->hasPermission($customerReturn->organization_id, 'credit_notes.issue')) {
                // A refusal (closed accounting month) rolls the whole reception back, as before.
                $this->financials->execute($actor, $customerReturn);
            }

            return $customerReturn->fresh(['lines', 'creditNotes.lines', 'refunds']);
        }, 3);
    }
}
