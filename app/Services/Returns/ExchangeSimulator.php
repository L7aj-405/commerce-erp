<?php

namespace App\Services\Returns;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Enums\CatalogStatus;
use App\Models\CustomerReturnLine;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\ProductPriceResolver;
use App\Services\Promotions\CataloguePromotionPricing;
use App\Services\SalesLineCalculator;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Read-only financial simulation of an exchange. It reuses the authoritative pieces (the return action's amount
 * allocation, the price resolver and line calculator used when the exchange is created, and the order payment
 * calculator), so the figures shown before confirming are the ones the server will record. It never writes anything:
 * no payment, refund, return, stock movement or document.
 */
class ExchangeSimulator
{
    public function __construct(
        private readonly CreateCustomerReturnAction $returns,
        private readonly ProductPriceResolver $prices,
        private readonly SalesLineCalculator $lines,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly CataloguePromotionPricing $promotions,
    ) {}

    /** Current position of the order, before any exchange. @return array<string, string> */
    public function position(SalesOrder $order): array
    {
        $summary = $this->payments->summary($order);

        return [
            'net_commercial' => Decimal::normalize($summary['commercial_total']),
            'collected' => Decimal::normalize($summary['collected']),
            'refunded' => Decimal::normalize($summary['refunded']),
            'net_collected' => Decimal::normalize($summary['net']),
            'outstanding' => Decimal::normalize($summary['remaining']),
            'refund_obligation' => Decimal::normalize($this->payments->owedBackAmount($order)),
        ];
    }

    /**
     * @param  list<array{sales_order_line_id:int|string,quantity:string}>  $returnedItems
     * @param  list<array{product_variant_id:int|string,quantity:string}>  $replacementItems
     * @return array<string, mixed>
     */
    public function simulate(SalesOrder $order, array $returnedItems, array $replacementItems): array
    {
        $order->loadMissing('store');
        $returned = [];
        $returnedTotal = '0.0000';
        $requested = collect($returnedItems)->keyBy(fn ($item) => (int) $item['sales_order_line_id']);
        $lines = SalesOrderLine::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->id)
            ->whereIn('id', $requested->keys())->orderBy('id')->get();
        if ($lines->count() !== $requested->count()) {
            throw ValidationException::withMessages(['returned_items' => 'Une ligne retournée n’appartient pas à cette commande.']);
        }
        foreach ($lines as $line) {
            $quantity = Decimal::positive($requested[$line->id]['quantity'], 'returned_items.quantity');
            $previous = CustomerReturnLine::query()->where('organization_id', $order->organization_id)->where('sales_order_line_id', $line->id)
                ->whereHas('customerReturn', fn ($query) => $query->whereIn('status', ['draft', 'received']))
                ->get(['quantity', 'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax']);
            $already = $previous->reduce(fn (string $sum, $row) => Decimal::add($sum, $row->quantity), '0.0000');
            $remaining = Decimal::subtract($line->quantity, $already);
            if (Decimal::compare($quantity, $remaining) > 0) {
                throw ValidationException::withMessages(['returned_items' => "La quantité retournée dépasse le solde pour {$line->product_name}."]);
            }
            $previousAmounts = collect(['subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax'])
                ->mapWithKeys(fn (string $field) => [$field => $previous->reduce(fn (string $sum, $row) => Decimal::add($sum, $row->{$field}), '0.0000')])->all();
            $amounts = $this->returns->amounts($line, $quantity, $remaining, $previousAmounts);
            $returnedTotal = Decimal::add($returnedTotal, $amounts['total_incl_tax']);
            $returned[] = [
                'sales_order_line_id' => (int) $line->id, 'article' => trim($line->product_name.($line->variant_name ? ' — '.$line->variant_name : '')),
                'quantity' => Decimal::normalize($quantity), 'value' => Decimal::normalize($amounts['total_incl_tax']),
            ];
        }

        $replacement = [];
        $newTotal = '0.0000';
        foreach ($replacementItems as $item) {
            $variant = ProductVariant::query()->where('organization_id', $order->organization_id)->whereKey((int) $item['product_variant_id'])
                ->with(['product', 'taxRate'])->first();
            if (! $variant || $variant->status !== CatalogStatus::Active || $variant->product->status !== CatalogStatus::Active) {
                throw ValidationException::withMessages(['replacement_items' => 'Seuls les articles actifs peuvent être échangés.']);
            }
            $price = $this->prices->resolve($variant, $order->store);
            if ($price['config_missing'] || $price['unit_price_ht'] === null) {
                throw ValidationException::withMessages(['replacement_items' => "Le prix ou la TVA de {$variant->product->name} n’est pas configuré."]);
            }
            $quantity = Decimal::positive($item['quantity'], 'replacement_items.quantity');
            $calculated = $this->promotions->line($variant, $order->store_id ? (int) $order->store_id : null, $order->source?->value ?? 'manual', Decimal::normalize($quantity), $price)['calculated'];
            $newTotal = Decimal::add($newTotal, $calculated['total_incl_tax']);
            $replacement[] = [
                'product_variant_id' => (int) $variant->id, 'article' => trim($variant->product->name.' — '.$variant->label, ' —'),
                'quantity' => Decimal::normalize($quantity), 'value' => Decimal::normalize($calculated['total_incl_tax']),
            ];
        }

        $position = $this->position($order);
        $difference = Decimal::subtract($newTotal, $returnedTotal);
        $projectedNet = Decimal::add($position['net_commercial'], $difference);
        if (Decimal::compare($projectedNet, '0') < 0) {
            $projectedNet = '0.0000';
        }
        $paid = Decimal::compare($position['net_collected'], '0') < 0 ? '0.0000' : $position['net_collected'];
        $obligation = Decimal::subtract($paid, $projectedNet);

        return [
            'position' => $position,
            'returned' => $returned,
            'replacement' => $replacement,
            'returned_total' => Decimal::normalize($returnedTotal),
            'replacement_total' => Decimal::normalize($newTotal),
            'difference' => Decimal::normalize($difference),
            'projected_net_commercial' => Decimal::normalize($projectedNet),
            'projected_outstanding' => Decimal::normalize(Money::outstanding($projectedNet, $paid, $order->currency_code)),
            'projected_refund_obligation' => Decimal::normalize(Decimal::compare($obligation, '0') > 0 ? $obligation : '0.0000'),
        ];
    }
}
