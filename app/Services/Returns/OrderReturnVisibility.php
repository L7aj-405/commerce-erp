<?php

namespace App\Services\Returns;

use App\Models\CustomerExchange;
use App\Models\CustomerReturn;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * FC-03.3 read model: what the Sales Order screen shows about returns, per original line and as a financial recap.
 *
 * Read-only. Only RECEIVED returns reduce the retained quantity; a draft return is a pending claim (shown, never
 * subtracted); cancelled returns are ignored. Delivered quantity comes from ReturnableQuantities and money from the
 * order's authoritative payment summary, so the frontend never computes any figure itself.
 */
class OrderReturnVisibility
{
    public const NONE = 'none';

    /** A return exists for this line but the goods have not been received back yet. */
    public const AWAITING_RECEPTION = 'awaiting_reception';

    public const PARTIAL = 'partial';

    public const FULL = 'full';

    public function __construct(
        private readonly ReturnableQuantities $returnable,
        private readonly SalesOrderPaymentCalculator $payments,
    ) {}

    /**
     * @param  Collection<int, CustomerReturn>  $returns  all returns of the order, with `lines` loaded
     * @return array<int, array<string, mixed>> keyed by sales_order_line_id
     */
    public function lines(SalesOrder $order, Collection $returns, bool $withValues): array
    {
        $delivered = $this->returnable->delivered($order);
        $exchanges = CustomerExchange::query()->where('organization_id', $order->organization_id)
            ->where('sales_order_id', $order->id)->pluck('exchange_number', 'customer_return_id');
        $replacementOf = CustomerExchange::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->id)
            ->whereNotNull('sales_order_addendum_id')->pluck('exchange_number', 'sales_order_addendum_id');

        $result = [];
        foreach ($order->lines as $line) {
            $lineId = (int) $line->id;
            $deliveredQty = $delivered[$lineId] ?? '0.0000';
            $received = '0.0000';
            $pending = '0.0000';
            $value = '0.0000';
            $refs = [];
            foreach ($returns->whereIn('status', ['draft', 'received']) as $return) {
                foreach ($return->lines->where('sales_order_line_id', $lineId) as $returnLine) {
                    if ($return->status === 'received') {
                        $received = Decimal::add($received, $returnLine->quantity);
                        $value = Decimal::add($value, $returnLine->total_incl_tax);
                    } else {
                        $pending = Decimal::add($pending, $returnLine->quantity);
                    }
                    $refs[] = [
                        'id' => $return->id,
                        'number' => $return->return_number,
                        'status' => $return->status,
                        'quantity' => Decimal::normalize((string) $returnLine->quantity),
                        'exchange_number' => $exchanges[$return->id] ?? null,
                        ...($withValues ? ['value' => Decimal::normalize((string) $returnLine->total_incl_tax)] : []),
                    ];
                }
            }
            $retained = Decimal::subtract($deliveredQty, $received);
            if (Decimal::compare($retained, '0') < 0) {
                $retained = '0.0000';
            }
            $hasDelivery = Decimal::compare($deliveredQty, '0') > 0;
            $status = match (true) {
                Decimal::compare($received, '0') > 0 && $hasDelivery && Decimal::compare($received, $deliveredQty) >= 0 => self::FULL,
                Decimal::compare($received, '0') > 0 => self::PARTIAL,
                Decimal::compare($pending, '0') > 0 => self::AWAITING_RECEPTION,
                default => self::NONE,
            };

            $addendumId = $line->sales_order_addendum_id;
            $result[$lineId] = [
                // original | complement (ordinary POS addendum) | exchange_replacement (addendum created by an exchange)
                'origin' => $addendumId === null ? 'original' : ($replacementOf->has($addendumId) ? 'exchange_replacement' : 'complement'),
                'origin_exchange' => $addendumId !== null ? ($replacementOf[$addendumId] ?? null) : null,
                'ordered' => Decimal::normalize((string) $line->quantity),
                'delivered' => $deliveredQty,
                'returned' => Decimal::normalize($received),
                'pending_return' => Decimal::normalize($pending),
                'retained' => Decimal::normalize($retained),
                'status' => $status,
                'returns' => $refs,
                ...($withValues ? ['returned_value' => Decimal::normalize($value)] : []),
            ];
        }

        return $result;
    }

    /**
     * Linked commercial operations: each exchange with its returned and replacement products, received/delivered state,
     * the authoritative settlement requirement and the related documents. Money, documents and links are only included
     * for the permissions the viewer holds.
     *
     * @return array<int, array<string, mixed>> keyed by exchange id
     */
    public function exchanges(SalesOrder $order, bool $withFinance, bool $canOpenReturns, bool $canOpenCreditNotes): array
    {
        $exchanges = $order->customerExchanges()->with([
            'customerReturn.lines', 'customerReturn.creditNotes:id,customer_return_id,credit_note_number,status,total_incl_tax',
            'customerReturn.refunds:id,customer_return_id,status,amount,refund_number', 'salesOrderAddendum.lines', 'payments:id,payment_number,amount,status',
        ])->latest('id')->get();
        $variantIds = $exchanges->flatMap(fn ($exchange) => collect($exchange->replacement_items)->pluck('product_variant_id'))->unique()->all();
        $variants = ProductVariant::query()->where('organization_id', $order->organization_id)->whereIn('id', $variantIds)->with('product:id,name')->get()->keyBy('id');
        $settlement = app(ExchangeSettlement::class);

        $result = [];
        foreach ($exchanges as $exchange) {
            $return = $exchange->customerReturn;
            $received = $return?->status === 'received';
            $delivered = $exchange->sales_order_addendum_id !== null;
            $addendumLines = $exchange->salesOrderAddendum?->lines ?? collect();
            $replacement = $delivered && $addendumLines->isNotEmpty()
                ? $addendumLines->map(fn ($line) => ['article' => trim($line->product_name.($line->variant_name ? ' — '.$line->variant_name : '')), 'quantity' => Decimal::normalize((string) $line->quantity)])->values()->all()
                : collect($exchange->replacement_items)->map(fn ($item) => [
                    'article' => ($variant = $variants->get((int) $item['product_variant_id'])) ? trim($variant->product->name.' — '.$variant->label, ' —') : '—',
                    'quantity' => Decimal::normalize((string) $item['quantity']),
                ])->values()->all();
            $returned = $return ? $return->lines->map(fn ($line) => ['article' => trim($line->product_name.($line->variant_name ? ' — '.$line->variant_name : '')), 'quantity' => Decimal::normalize((string) $line->quantity)])->values()->all() : [];

            $result[$exchange->id] = [
                'returned_items' => $returned,
                'replacement_items' => $replacement,
                'return_received' => $received,
                'replacement_delivered' => $delivered,
                'return_id' => $canOpenReturns ? $return?->id : null,
                'return_number' => $return?->return_number,
                ...($withFinance ? [
                    'settlement' => $exchange->status === 'awaiting_settlement' ? $settlement->requirement($exchange) : null,
                    'credit_notes' => $return ? $return->creditNotes->where('status', 'issued')->map(fn ($note) => [
                        'id' => $canOpenCreditNotes ? $note->id : null, 'number' => $note->credit_note_number, 'total' => Decimal::normalize((string) $note->total_incl_tax),
                    ])->values()->all() : [],
                    'payments' => $exchange->payments->where('status', 'posted')->map(fn ($payment) => ['number' => $payment->payment_number, 'amount' => Decimal::normalize((string) $payment->amount)])->values()->all(),
                    'refunds' => $return ? $return->refunds->where('status', 'posted')->map(fn ($refund) => ['number' => $refund->refund_number, 'amount' => Decimal::normalize((string) $refund->amount)])->values()->all() : [],
                ] : []),
            ];
        }

        return $result;
    }

    /**
     * Financial recap built from the authoritative backend figures. Pending treatment, issued credit notes and
     * completed refunds are kept apart. Callers must only expose it to viewers allowed to see payments.
     *
     * @param  Collection<int, CustomerReturn>  $returns  with `creditNotes` and `refunds` loaded
     * @return array<string, string>
     */
    public function financialRecap(SalesOrder $order, Collection $returns): array
    {
        $summary = $this->payments->summary($order);
        $additions = $order->addenda->reduce(fn (string $sum, $addendum) => Decimal::add($sum, $addendum->added_total), '0.0000');
        $initial = Decimal::subtract($order->total_incl_tax, $additions);
        $received = $returns->where('status', 'received');

        $pendingTreatment = $received->where('financial_status', 'pending')
            ->reduce(fn (string $sum, $return) => Decimal::add($sum, $return->total_incl_tax), '0.0000');
        $creditNotes = $received->flatMap->creditNotes->where('status', 'issued')
            ->reduce(fn (string $sum, $note) => Decimal::add($sum, $note->total_incl_tax), '0.0000');

        // Over-collection against the net commercial amount: money owed back to the customer, never negative.
        $obligation = Decimal::subtract($summary['paid'], $summary['commercial_total']);
        if (Decimal::compare($obligation, '0') < 0 || $order->status->value === 'cancelled') {
            $obligation = '0.0000';
        }

        return [
            'initial' => Decimal::normalize($initial),
            'additions' => Decimal::normalize($additions),
            // Initial sale + additions, BEFORE returns: a commercial reference, never an amount payable.
            'gross' => Decimal::normalize(Decimal::add($initial, $additions)),
            'returns' => Decimal::normalize($summary['returned']),
            'net_commercial' => Decimal::normalize($summary['commercial_total']),
            'collected' => Decimal::normalize($summary['collected']),
            'refunded' => Decimal::normalize($summary['refunded']),
            'net_collected' => Decimal::normalize($summary['net']),
            'outstanding_receivable' => Decimal::normalize($summary['remaining']),
            'refund_obligation' => Decimal::normalize($obligation),
            'pending_treatment' => Decimal::normalize($pendingTreatment),
            'credit_notes_issued' => Decimal::normalize($creditNotes),
        ];
    }
}
