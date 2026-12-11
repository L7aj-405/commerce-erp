<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\AuthorizesSalesAction;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Promotions\CartPromotionService;
use App\Services\Promotions\PromotionBonusService;
use App\Services\SalesOrderTotalsCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RemoveSalesOrderLineAction
{
    use AuthorizesSalesAction;

    public function __construct(
        private readonly SalesOrderTotalsCalculator $totals,
        private readonly PromotionBonusService $bonus,
        private readonly CartPromotionService $cartPromotion,
    ) {}

    public function execute(User $actor, SalesOrder $order, SalesOrderLine $line): void
    {
        $this->authorizeOrder($actor, $order, 'sales_orders.update');
        DB::transaction(function () use ($actor, $order, $line) {
            $order = SalesOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (! $order->isCommerciallyEditable()) {
                throw ValidationException::withMessages(['order' => 'Lines cannot be removed after confirmation.']);
            }
            $line = SalesOrderLine::query()->where('sales_order_id', $order->getKey())->whereKey($line->getKey())->firstOrFail();
            if ($line->is_bonus) {
                throw ValidationException::withMessages(['line' => 'Une ligne offerte est gérée automatiquement : modifiez l’article acheté.']);
            }
            if ($line->procurements()->whereNotIn('status', ['cancelled', 'unavailable'])->exists()) {
                throw ValidationException::withMessages([
                    'line' => 'Annulez d’abord l’approvisionnement fournisseur lié à cette ligne.',
                ]);
            }
            $line->allocations()->delete();
            // Pre-sale supplier availability evidence gathered for this cart line
            // (never a commitment) disappears with it, exactly like a Devis line's.
            $line->supplierAvailabilityRequests()->whereDoesntHave('derivedProcurement')->delete();
            $line->delete();
            $this->totals->recalculate($order);
            $this->bonus->sync($actor, $order);
            // Basket promotions follow the cart total (threshold reached / lost).
            $this->cartPromotion->sync($order->unsetRelation('lines'));
            $this->cartPromotion->syncDocument($order->unsetRelation('lines'));
        });
    }
}
