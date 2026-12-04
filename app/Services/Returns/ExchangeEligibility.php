<?php

namespace App\Services\Returns;

use App\Enums\SalesOrderFulfillmentStatus;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Enums\WarehouseStatus;
use App\Models\SalesOrder;
use App\Support\Decimal;

/**
 * The ONE structural rule deciding whether a customer exchange may start on an order (used by CreateCustomerExchangeAction
 * and by the order screen to explain a disabled action). Invoice state is deliberately NOT a criterion: an exchange is
 * supported before invoicing, with a draft invoice (made obsolete by the return, as for any return) and after issuance.
 * Quantities, return policy, stock and permissions are judged elsewhere (returns / action / policy).
 */
class ExchangeEligibility
{
    public function refusalReason(SalesOrder $order): ?string
    {
        if (($order->pos_global_discount_type ?? 'none') !== 'none' && Decimal::compare($order->pos_global_discount_value ?? '0', '0') > 0) {
            return 'Une remise globale historique empêche l’échange automatique.';
        }
        if ($order->source !== SalesOrderSource::Pos || $order->status !== SalesOrderStatus::Confirmed
            || $order->fulfillment_status !== SalesOrderFulfillmentStatus::Fulfilled || $order->pos_fulfillment_mode !== 'pickup'
            || ! $order->posWarehouse || $order->posWarehouse->status !== WarehouseStatus::Active) {
            return 'Seule une vente POS déjà remise depuis un entrepôt local actif peut être échangée.';
        }
        if ($order->hasActiveCorrection() || $order->deliveryNotes()->whereIn('status', ['draft', 'issued'])->exists()) {
            return 'Terminez les documents ou corrections en cours avant de créer l’échange.';
        }

        return null;
    }
}
