<?php

namespace App\Services\Returns;

use App\Models\CustomerReturnLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * Bonus-return policy for Buy X Get Y ("Offert") lines.
 *
 * A bonus is earned by the paid quantity that is KEPT. Returning qualifying paid units while keeping the
 * free ones would turn the promotion into a way to obtain free goods, so a return is accepted only when,
 * once it is done, the bonus units the customer keeps do not exceed what the remaining paid quantity still
 * earns under the rule that was applied to the sale (buy/get quantities frozen in the line snapshot).
 *
 * The return must therefore carry the surplus bonus units back with the paid ones. Returning only bonus
 * units is always allowed (the customer gives the gift up; it refunds nothing).
 */
class BonusReturnPolicy
{
    /**
     * @param  array<int, string>  $returning  line id => quantity this return takes back (paid and bonus lines)
     *
     * @throws ValidationException
     */
    public function assert(SalesOrder $order, array $returning): void
    {
        $bonusLines = $order->lines->where('is_bonus', true);
        if ($bonusLines->isEmpty()) {
            return;
        }

        $claimed = CustomerReturnLine::query()->where('organization_id', $order->organization_id)
            ->whereIn('sales_order_line_id', $order->lines->pluck('id')->all())
            ->whereHas('customerReturn', fn ($query) => $query->whereIn('status', ['draft', 'received']))
            ->get(['sales_order_line_id', 'quantity'])
            ->groupBy('sales_order_line_id')
            ->map(fn ($rows) => $rows->reduce(fn (string $sum, CustomerReturnLine $row) => Decimal::add($sum, $row->quantity), '0.0000'));

        $keptOf = fn (SalesOrderLine $line): string => Decimal::subtract(
            Decimal::subtract((string) $line->quantity, $claimed->get($line->id, '0.0000')),
            $returning[(int) $line->id] ?? '0.0000',
        );

        foreach ($bonusLines->groupBy('bonus_source_line_id') as $sourceId => $bonuses) {
            $source = $order->lines->firstWhere('id', (int) $sourceId);
            if (! $source) {
                continue;
            }
            $paidKept = $keptOf($source);
            foreach ($bonuses as $bonus) {
                $rule = $bonus->promotion_snapshot['bonus'] ?? [];
                $buy = max(1, (int) ($rule['buy_quantity'] ?? 1));
                $get = max(1, (int) ($rule['get_quantity'] ?? 1));
                $entitled = min(
                    (int) Decimal::normalize((string) $bonus->quantity),
                    intdiv(max(0, (int) Decimal::normalize($paidKept)), $buy) * $get,
                );
                $bonusKept = $keptOf($bonus);
                if (Decimal::compare($bonusKept, (string) $entitled) > 0) {
                    $surplus = Decimal::subtract($bonusKept, (string) $entitled);
                    throw ValidationException::withMessages(['lines' => __('returns.bonus_must_follow', [
                        'product' => $source->product_name,
                        'bonus' => $bonus->product_name,
                        'quantity' => rtrim(rtrim($surplus, '0'), '.'),
                    ])]);
                }
            }
        }
    }
}
