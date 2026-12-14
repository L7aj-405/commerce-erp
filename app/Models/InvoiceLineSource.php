<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** CP-04: an invoiced quantity and its exact amounts, traced to its order line (and delivery-note line). */
class InvoiceLineSource extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'subtotal_excl_tax' => 'decimal:4', 'discount_amount' => 'decimal:4',
            'taxable_amount' => 'decimal:4', 'tax_amount' => 'decimal:4', 'total_incl_tax' => 'decimal:4'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }

    public function salesOrderLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class);
    }

    public function deliveryNoteLine(): BelongsTo
    {
        return $this->belongsTo(DeliveryNoteLine::class);
    }

    /** CP-04: a full invoice's lines are their own sources (same rule as the migration backfill). Idempotent. */
    public static function recordFullInvoice(Invoice $invoice): void
    {
        if ($invoice->sandbox_id !== null || static::query()->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->getKey())->exists()) {
            return;
        }
        DB::table('invoice_line_sources')->insertUsing(
            ['organization_id', 'invoice_id', 'invoice_line_id', 'sales_order_id', 'sales_order_line_id', 'quantity',
                'subtotal_excl_tax', 'discount_amount', 'taxable_amount', 'tax_amount', 'total_incl_tax', 'created_at', 'updated_at'],
            DB::table('invoice_lines as l')
                ->join('sales_order_lines as sol', fn ($j) => $j->on('sol.id', '=', 'l.sales_order_line_id')->on('sol.organization_id', '=', 'l.organization_id'))
                ->where('l.organization_id', $invoice->organization_id)->where('l.invoice_id', $invoice->getKey())
                ->where('sol.sales_order_id', $invoice->sales_order_id)
                ->select(['l.organization_id', 'l.invoice_id', 'l.id', 'sol.sales_order_id', 'l.sales_order_line_id', 'l.quantity',
                    'l.subtotal_excl_tax', 'l.discount_amount', 'l.taxable_amount', 'l.tax_amount', 'l.total_incl_tax', 'l.created_at', 'l.updated_at']),
        );
    }
}
