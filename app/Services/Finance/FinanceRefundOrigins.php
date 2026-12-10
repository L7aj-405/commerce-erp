<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;

/**
 * Read-only context for a refund obligation or a credit note: the returns, credit notes and exchanges recorded on the SAME order.
 * It computes no amount and claims no causality: an obligation is always the figure of FinanceReceivablesService, and a credit note
 * does not by itself create a refund.
 */
class FinanceRefundOrigins
{
    /**
     * @param  list<int>  $orderIds
     * @return array<int, list<array{type:string, id:int, number:?string, reason:?string}>> keyed by sales order id
     */
    public function forOrders(int $organizationId, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $out = [];
        $add = function (string $type, $rows) use (&$out): void {
            foreach ($rows as $row) {
                $out[(int) $row->sales_order_id][] = ['type' => $type, 'id' => (int) $row->id, 'number' => $row->number, 'reason' => $row->reason ?? null];
            }
        };
        $scope = fn (string $table) => DB::table($table)->where('organization_id', $organizationId)->whereIn('sales_order_id', $orderIds)->whereNull('sandbox_id')->orderBy('id');

        $add('credit_note', $scope('credit_notes')->where('status', 'issued')->get(['id', 'sales_order_id', 'credit_note_number as number', 'reason']));
        $add('return', $scope('customer_returns')->whereNotIn('status', ['draft', 'cancelled', 'rejected'])->get(['id', 'sales_order_id', 'return_number as number', 'reason']));
        $add('exchange', $scope('customer_exchanges')->where('status', '!=', 'cancelled')->get(['id', 'sales_order_id', 'exchange_number as number']));

        return $out;
    }
}
