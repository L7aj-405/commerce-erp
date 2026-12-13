<?php

namespace App\Services\Finance;

use App\Actions\Finance\Customers\ManageCustomerAdvanceAction;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CP-05 — which invoice part (invoice x order) the money of each payment on an order settles.
 *
 * The payment stays ONE cash event; its allocation to the order (payment_allocations) stays the debt rule. This ledger only
 * attributes that allocated money to the partial / consolidated invoices of the order, append-only (signed rows):
 *
 *   - sync(order): under the order row lock, trims what is no longer backed (reversed / refunded / de-allocated money,
 *     credit notes), then attributes the unattributed money oldest-due-first. Called from every payment-state recalculation.
 *   - assign(): manual settlement of an invoice by a payment (an advance is allocated to the order on the way), moving the
 *     payment's money off the order's other invoices when needed (re-allocation). Over-allocation is refused.
 *
 * Money of one order never settles another order's part of a consolidated invoice. Uncleared instruments are not payments
 * (they only become one at clearance), so they never settle anything.
 */
class InvoiceSettlementLedger
{
    /**
     * The payment a manual assignment is distributing (FIX-03). While it is set, the automatic oldest-due step of sync() leaves
     * that payment's free money alone, so the money the user assigns is written as ONE `manual` row (actor + reason) instead
     * of being attributed `auto` by the recalculation that the advance allocation triggers. Static because every caller
     * resolves its own ledger instance; always reset in a finally block (same request, same transaction).
     */
    private static ?int $manualPaymentId = null;

    public function __construct(private readonly FinanceClosedPeriodGuard $periods, private readonly AuditLogger $audit) {}

    public function hasSourcedInvoices(SalesOrder $order): bool
    {
        return DB::table('invoice_line_sources as s')->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $order->organization_id)->where('s.sales_order_id', $order->getKey())->where('i.scope', '!=', Invoice::SCOPE_FULL)->exists();
    }

    /** Re-establish the invariants of one order (the caller holds its row lock). */
    public function sync(SalesOrder $order, ?User $actor = null): void
    {
        if (! $this->hasSourcedInvoices($order)) {
            return;
        }
        $organizationId = (int) $order->organization_id;
        $today = BusinessTime::today($order->organization);
        $parts = $this->parts($order);
        $money = $this->money($order);
        $attr = $this->attributed($order);

        // 1. Money no longer there (reversal, refund, release): release from the latest-due invoices first.
        foreach ($money as $paymentId => $row) {
            $excess = Decimal::subtract($this->sum($attr[$paymentId] ?? []), $row['net']);
            foreach (array_reverse(array_keys($parts)) as $invoiceId) {
                if (Decimal::compare($excess, '0') <= 0) {
                    break;
                }
                $take = $this->min($excess, $attr[$paymentId][$invoiceId] ?? '0');
                if (Decimal::compare($take, '0') > 0) {
                    $this->write($order, $paymentId, $invoiceId, Decimal::subtract('0', $take), $today, 'release', 'Montant du paiement retiré de la commande', $actor);
                    $attr[$paymentId][$invoiceId] = Decimal::subtract($attr[$paymentId][$invoiceId], $take);
                    $excess = Decimal::subtract($excess, $take);
                }
            }
        }
        // 2. Invoice parts reduced (credit note, cancelled draft): release the newest payments first.
        foreach ($parts as $invoiceId => $part) {
            $excess = Decimal::subtract($this->column($attr, $invoiceId), $part['cap']);
            foreach (array_reverse(array_keys($money), true) as $paymentId) {
                if (Decimal::compare($excess, '0') <= 0) {
                    break;
                }
                $take = $this->min($excess, $attr[$paymentId][$invoiceId] ?? '0');
                if (Decimal::compare($take, '0') > 0) {
                    $this->write($order, $paymentId, $invoiceId, Decimal::subtract('0', $take), $today, 'release', 'Facture réduite (avoir)', $actor);
                    $attr[$paymentId][$invoiceId] = Decimal::subtract($attr[$paymentId][$invoiceId], $take);
                    $excess = Decimal::subtract($excess, $take);
                }
            }
        }
        // 3. Unattributed money settles the open invoices, oldest due date first, oldest money first.
        foreach ($parts as $invoiceId => $part) {
            $open = Decimal::subtract($part['cap'], $this->column($attr, $invoiceId));
            foreach ($money as $paymentId => $row) {
                if (Decimal::compare($open, '0') <= 0) {
                    break;
                }
                if ($paymentId === self::$manualPaymentId) {
                    continue;
                }
                $free = Decimal::subtract($row['net'], $this->sum($attr[$paymentId] ?? []));
                $take = $this->min($open, $free);
                if (Decimal::compare($take, '0') > 0) {
                    $date = max($part['invoice_date'], $row['date']);
                    if ($this->periods->isClosed($organizationId, substr($date, 0, 7))) {
                        $date = $today;
                    }
                    $this->write($order, $paymentId, $invoiceId, $take, $date, 'auto', null, $actor);
                    $attr[$paymentId][$invoiceId] = Decimal::add($attr[$paymentId][$invoiceId] ?? '0', $take);
                    $open = Decimal::subtract($open, $take);
                }
            }
        }
    }

    /**
     * Manual settlement: `amount` more of `payment` settles `invoice`. Money already allocated to one of the invoice's orders
     * is used first, then money of the same payment settling the order's other invoices (re-allocation), then the
     * payment's available advance, which is allocated to the order on the way.
     */
    public function assign(User $actor, Payment $payment, Invoice $invoice, string $amount, ?string $reason = null): void
    {
        $amount = Decimal::positive($amount, 'amount');
        abort_unless($actor->active_organization_id === $payment->organization_id && $payment->organization_id === $invoice->organization_id
            && $actor->hasPermission($payment->organization_id, 'finance.customers.settlements.manage'), 403);

        // Read BEFORE the transaction (the sources of an invoice never change): on MySQL REPEATABLE READ the first plain
        // read inside a transaction fixes its snapshot, so the first statement inside must be the locking read. Otherwise
        // a session that waited for the order lock would compute from money other sessions have already taken.
        $orderIds = DB::table('invoice_line_sources')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->getKey())
            ->distinct()->orderBy('sales_order_id')->pluck('sales_order_id');
        DB::transaction(function () use ($actor, $payment, $invoice, $amount, $reason, $orderIds) {
            $orders = SalesOrder::query()->where('organization_id', $invoice->organization_id)->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->with('organization')->get();
            $payment = Payment::query()->where('organization_id', $payment->organization_id)->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $invoice = Invoice::query()->where('organization_id', $invoice->organization_id)->whereKey($invoice->getKey())->firstOrFail();
            if (! $invoice->isSourced() || $invoice->status !== InvoiceStatus::Issued) {
                throw ValidationException::withMessages(['invoice' => 'Seule une facture partielle ou groupée émise reçoit un règlement affecté.']);
            }
            if ($payment->status !== PaymentStatus::Posted || $payment->currency_code !== $invoice->currency_code
                || ($payment->customer_id !== null && (int) $payment->customer_id !== (int) $invoice->customer_id)) {
                throw ValidationException::withMessages(['payment' => 'Ce règlement ne peut pas régler cette facture (statut, devise ou client).']);
            }
            $target = Decimal::add($this->attributedTo($payment, $invoice), $amount);
            self::$manualPaymentId = (int) $payment->getKey();
            try {
                $this->assignOrders($actor, $orders, $payment, $invoice, $target, $reason);
            } finally {
                self::$manualPaymentId = null;
            }
            // Whatever the user did not assign is attributed exactly as before (oldest due first, `auto`).
            foreach ($orders as $order) {
                $this->sync($order, $actor);
            }
            $left = Decimal::subtract($target, $this->attributedTo($payment, $invoice));
            if (Decimal::compare($left, '0') > 0) {
                throw ValidationException::withMessages(['amount' => sprintf(
                    'Affectation refusée : %s ne peut pas être affecté à %s (reste dû de la facture ou montant disponible du règlement insuffisant).',
                    $amount, $invoice->invoice_number)]);
            }
            $this->audit->record('invoice_settlement.assigned', $actor, $orders->first()->organization, null, $invoice, newValues: [
                'payment_number' => $payment->payment_number, 'invoice_number' => $invoice->invoice_number, 'amount' => $amount, 'reason' => $reason,
                'settled' => $this->attributedTo($payment, $invoice),
            ]);
        }, 3);
    }

    /** @param  Collection<int, SalesOrder>  $orders  locked, ascending */
    private function assignOrders(User $actor, $orders, Payment $payment, Invoice $invoice, string $target, ?string $reason): void
    {
        foreach ($orders as $order) {
            $wanted = Decimal::subtract($target, $this->attributedTo($payment, $invoice));
            if (Decimal::compare($wanted, '0') <= 0) {
                break;
            }
            $this->sync($order, $actor);
            [$parts, $attr, $want, $free, $movable] = $this->assignState($order, $payment, $invoice, $wanted);
            if ($parts === null) {
                continue;
            }
            if (Decimal::compare($movable, $want) < 0 && Decimal::compare($advance = $this->availableAdvance($payment), '0') > 0) {
                // The allocation recalculates the order; its sync leaves this payment's money free (manual hold above).
                app(ManageCustomerAdvanceAction::class)->allocate($actor, $payment,
                    [['sales_order_id' => $order->getKey(), 'amount' => $this->min(Decimal::subtract($want, $movable), $advance)]]);
                $wanted = Decimal::subtract($target, $this->attributedTo($payment, $invoice));
                [$parts, $attr, $want, $free, $movable] = $this->assignState($order, $payment, $invoice, $wanted);
            }
            $today = BusinessTime::today($order->organization);
            $this->periods->assertOpen($order->organization_id, $today, 'payment_date');
            // Free money first, then the same payment's money moved off the order's other invoices (latest due first).
            $take = $this->min($want, $free);
            $fromOthers = Decimal::subtract($want, $take);
            foreach (array_reverse(array_keys($parts)) as $otherId) {
                if (Decimal::compare($fromOthers, '0') <= 0) {
                    break;
                }
                $move = $otherId === $invoice->getKey() ? '0.0000' : $this->min($fromOthers, $attr[$payment->getKey()][$otherId] ?? '0');
                if (Decimal::compare($move, '0') > 0) {
                    $this->write($order, $payment->getKey(), $otherId, Decimal::subtract('0', $move), $today, 'release', 'Réaffectation vers '.$invoice->invoice_number, $actor);
                    $fromOthers = Decimal::subtract($fromOthers, $move);
                    $take = Decimal::add($take, $move);
                }
            }
            if (Decimal::compare($take, '0') > 0) {
                $this->write($order, $payment->getKey(), $invoice->getKey(), $take, $today, 'manual', $reason, $actor);
            }
        }
    }

    /** @return array{0: ?array, 1: array, 2: string, 3: string, 4: string} parts, attributions, wanted here, free money, movable money */
    private function assignState(SalesOrder $order, Payment $payment, Invoice $invoice, string $wanted): array
    {
        $parts = $this->parts($order);
        if (! isset($parts[$invoice->getKey()])) {
            return [null, [], '0.0000', '0.0000', '0.0000'];
        }
        $attr = $this->attributed($order);
        $open = Decimal::subtract($parts[$invoice->getKey()]['cap'], $this->column($attr, $invoice->getKey()));
        $money = $this->money($order);
        $free = $this->min(Decimal::subtract($money[$payment->getKey()]['net'] ?? '0', $this->sum($attr[$payment->getKey()] ?? [])), '999999999999');
        $movable = $free;
        foreach ($attr[$payment->getKey()] ?? [] as $invoiceId => $value) {
            if ($invoiceId !== $invoice->getKey()) {
                $movable = Decimal::add($movable, $value);
            }
        }

        return [$parts, $attr, $this->min($wanted, $open), $free, $movable];
    }

    /** @return array{total: string, credited: string, settled: string, outstanding: string} for one sourced invoice (posted money only) */
    public function invoicePosition(Invoice $invoice, ?string $asOf = null): array
    {
        $credited = Decimal::normalize((string) DB::table('credit_notes')->where('organization_id', $invoice->organization_id)->where('invoice_id', $invoice->getKey())
            ->where('status', 'issued')->when($asOf, fn ($q, $d) => $q->whereDate('credit_note_date', '<=', $d))->sum('total_incl_tax'));
        $settled = Decimal::normalize((string) DB::table('invoice_settlements as s')
            ->join('payments as p', fn ($j) => $j->on('p.id', '=', 's.payment_id')->on('p.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $invoice->organization_id)->where('s.invoice_id', $invoice->getKey())->where('p.status', PaymentStatus::Posted->value)
            ->when($asOf, fn ($q, $d) => $q->whereDate('s.effective_date', '<=', $d))->sum('s.amount'));
        $net = Decimal::subtract((string) $invoice->total_incl_tax, $credited);
        $outstanding = Decimal::subtract($net, $settled);

        return ['total' => Decimal::normalize((string) $invoice->total_incl_tax), 'credited' => $credited, 'settled' => $settled,
            'outstanding' => Decimal::compare($outstanding, '0') > 0 ? $outstanding : '0.0000'];
    }

    public function attributedTo(Payment $payment, Invoice $invoice): string
    {
        return Decimal::normalize((string) DB::table('invoice_settlements')->where('organization_id', $payment->organization_id)
            ->where('payment_id', $payment->getKey())->where('invoice_id', $invoice->getKey())->sum('amount'));
    }

    /** @return array<int, array{cap: string, invoice_date: string, due_date: ?string}> issued sourced invoice parts of the order, oldest due first */
    private function parts(SalesOrder $order): array
    {
        $organizationId = (int) $order->organization_id;
        $credits = DB::table('credit_notes')->where('organization_id', $organizationId)->where('sales_order_id', $order->getKey())->where('status', 'issued')
            ->groupBy('invoice_id')->selectRaw('invoice_id, SUM(total_incl_tax) as amount')->pluck('amount', 'invoice_id');
        $rows = DB::table('invoice_line_sources as s')
            ->join('invoices as i', fn ($j) => $j->on('i.id', '=', 's.invoice_id')->on('i.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $organizationId)->where('s.sales_order_id', $order->getKey())
            ->where('i.scope', '!=', Invoice::SCOPE_FULL)->where('i.status', InvoiceStatus::Issued->value)->whereNull('i.sandbox_id')
            ->groupBy('i.id', 'i.invoice_date', 'i.due_date')
            ->select('i.id', 'i.invoice_date', 'i.due_date')->selectRaw('SUM(s.total_incl_tax) as part')
            ->orderByRaw('CASE WHEN i.due_date IS NULL THEN 1 ELSE 0 END')->orderBy('i.due_date')->orderBy('i.id')->get();
        $parts = [];
        foreach ($rows as $row) {
            $cap = Decimal::subtract(Decimal::normalize((string) $row->part), Decimal::normalize((string) ($credits[$row->id] ?? '0')));
            $parts[(int) $row->id] = ['cap' => Decimal::compare($cap, '0') > 0 ? $cap : '0.0000',
                'invoice_date' => substr((string) $row->invoice_date, 0, 10), 'due_date' => $row->due_date ? substr((string) $row->due_date, 0, 10) : null];
        }

        return $parts;
    }

    /** @return array<int, array{net: string, date: string}> posted money of each payment on the order (allocation - refunds), oldest first */
    private function money(SalesOrder $order): array
    {
        $organizationId = (int) $order->organization_id;
        $refunds = DB::table('payment_refunds')->where('organization_id', $organizationId)->where('sales_order_id', $order->getKey())->where('status', 'posted')
            ->groupBy('payment_id')->selectRaw('payment_id, SUM(amount) as amount')->pluck('amount', 'payment_id');
        $rows = DB::table('payment_allocations as a')
            ->join('payments as p', fn ($j) => $j->on('p.id', '=', 'a.payment_id')->on('p.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $organizationId)->where('a.sales_order_id', $order->getKey())->where('p.status', PaymentStatus::Posted->value)
            ->groupBy('a.payment_id', 'p.payment_date')->select('a.payment_id', 'p.payment_date')
            ->selectRaw('SUM(a.amount) as amount, MAX(COALESCE(a.effective_date, p.payment_date)) as effective')
            ->orderBy('effective')->orderBy('a.payment_id')->get();
        $money = [];
        foreach ($rows as $row) {
            $net = Decimal::subtract(Decimal::normalize((string) $row->amount), Decimal::normalize((string) ($refunds[$row->payment_id] ?? '0')));
            $money[(int) $row->payment_id] = ['net' => Decimal::compare($net, '0') > 0 ? $net : '0.0000', 'date' => substr((string) $row->effective, 0, 10)];
        }
        // A posted payment no longer allocated to the order (released) still has rows to trim: its money here is zero.
        foreach ($this->attributedPayments($order) as $paymentId) {
            $money[$paymentId] ??= ['net' => '0.0000', 'date' => '0000-00-00'];
        }

        return $money;
    }

    /** @return list<int> */
    private function attributedPayments(SalesOrder $order): array
    {
        return DB::table('invoice_settlements as s')->join('payments as p', 'p.id', '=', 's.payment_id')
            ->where('s.organization_id', $order->organization_id)->where('s.sales_order_id', $order->getKey())->where('p.status', PaymentStatus::Posted->value)
            ->distinct()->pluck('s.payment_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int, array<int, string>> payment => invoice => attributed (posted payments only) */
    private function attributed(SalesOrder $order): array
    {
        $out = [];
        $rows = DB::table('invoice_settlements as s')->join('payments as p', fn ($j) => $j->on('p.id', '=', 's.payment_id')->on('p.organization_id', '=', 's.organization_id'))
            ->where('s.organization_id', $order->organization_id)->where('s.sales_order_id', $order->getKey())->where('p.status', PaymentStatus::Posted->value)
            ->groupBy('s.payment_id', 's.invoice_id')->selectRaw('s.payment_id, s.invoice_id, SUM(s.amount) as amount')->get();
        foreach ($rows as $row) {
            $out[(int) $row->payment_id][(int) $row->invoice_id] = Decimal::normalize((string) $row->amount);
        }

        return $out;
    }

    private function availableAdvance(Payment $payment): string
    {
        return $payment->customer_id === null ? '0.0000' : app(ManageCustomerAdvanceAction::class)->available($payment);
    }

    private function write(SalesOrder $order, int $paymentId, int $invoiceId, string $amount, string $date, string $kind, ?string $reason, ?User $actor): void
    {
        DB::table('invoice_settlements')->insert([
            'organization_id' => $order->organization_id, 'payment_id' => $paymentId, 'invoice_id' => $invoiceId, 'sales_order_id' => $order->getKey(),
            'amount' => $amount, 'effective_date' => $date, 'kind' => $kind, 'reason' => $reason, 'created_by_user_id' => $actor?->getKey(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sum(array $values): string
    {
        return array_reduce($values, fn (string $carry, string $v) => Decimal::add($carry, $v), '0.0000');
    }

    private function column(array $attr, int $invoiceId): string
    {
        return array_reduce($attr, fn (string $carry, array $row) => Decimal::add($carry, $row[$invoiceId] ?? '0'), '0.0000');
    }

    private function min(string $a, string $b): string
    {
        $min = Decimal::compare($a, $b) <= 0 ? $a : $b;

        return Decimal::compare($min, '0') > 0 ? Decimal::normalize($min) : '0.0000';
    }
}
