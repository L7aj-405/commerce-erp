<?php

namespace App\Actions\Payments;

use App\Actions\Payments\Concerns\AuthorizesPaymentAction;
use App\Enums\FinancialAccountStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentCorrection;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PaymentNumberGenerator;
use App\Services\Payments\OrderPaymentMethodSummary;
use App\Services\Payments\PaymentCorrectionEligibility;
use App\Services\SalesOrderPaymentCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Corrects a keying error on a posted payment: its method, receiving account or reference.
 *
 * Posted payments are never edited. In ONE transaction the mis-keyed payment is reversed (no money
 * leaves: this is not a refund) and replaced by a payment of the SAME amount, currency and business
 * date, allocated to the same orders, and the two are linked. Net receipts, order balances, stock and
 * fulfilment do not change. Draft invoices follow the canonical payment methods; issued documents are
 * never written. Replaying the same operation returns the existing replacement.
 */
class CorrectPaymentAction
{
    use AuthorizesPaymentAction;

    public const REVERSAL_PREFIX = 'Correction de saisie';

    public function __construct(
        private readonly PaymentCorrectionEligibility $eligibility,
        private readonly PaymentNumberGenerator $numbers,
        private readonly SalesOrderPaymentCalculator $calculator,
        private readonly OrderPaymentMethodSummary $summaries,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array{operation_id: string, method: string, financial_account_id: int|string, reference?: ?string, reason: string} $data */
    public function execute(User $actor, Payment $payment, array $data): Payment
    {
        $first = $payment->allocations()->with('salesOrder')->first();
        abort_if($first === null, 404);
        $this->authorizePayment($actor, $first->salesOrder, 'payments.view');
        $this->authorizePayment($actor, $first->salesOrder, 'payments.correct');
        abort_unless($payment->store_id === $first->salesOrder->store_id, 403);

        $reason = trim((string) $data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Un motif de correction est obligatoire.']);
        }
        $method = PaymentMethod::tryFrom((string) ($data['method'] ?? ''));
        if (! $method) {
            throw ValidationException::withMessages(['method' => 'Veuillez sélectionner une modalité de paiement.']);
        }
        $reference = trim((string) ($data['reference'] ?? '')) ?: null;
        $accountId = (int) $data['financial_account_id'];
        // Read before the transaction (the first statement inside must be a locking read): the orders this payment is on.
        $orderIds = PaymentAllocation::query()->where('organization_id', $payment->organization_id)
            ->where('payment_id', $payment->getKey())->distinct()->orderBy('sales_order_id')->pluck('sales_order_id');

        return DB::transaction(function () use ($actor, $payment, $data, $reason, $method, $reference, $accountId, $orderIds) {
            // ERP lock order (FIX-02): sales orders -> invoices (by primary key) -> allocations -> payment -> account, as invoice
            // issuance (order -> invoice -> allocations -> payments) and payment reversal (orders -> payment) take them.
            // The former invoices -> orders sequence deadlocked against issuance.
            $orders = SalesOrder::query()->where('organization_id', $payment->organization_id)->whereIn('id', $orderIds)
                ->orderBy('id')->lockForUpdate()->get();
            // Invoice creators lock the order first: with the orders held, the ids read here are complete.
            $invoiceIds = Invoice::query()->where('organization_id', $payment->organization_id)->whereIn('sales_order_id', $orderIds)->orderBy('id')->pluck('id');
            Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $lockedOrderIds = PaymentAllocation::query()->where('organization_id', $payment->organization_id)
                ->where('payment_id', $payment->getKey())->orderBy('sales_order_id')->lockForUpdate()->pluck('sales_order_id')->unique()->values();
            if ($lockedOrderIds->diff($orderIds)->isNotEmpty()) {
                // The payment was allocated to another order meanwhile: that order is not locked, so nothing is changed.
                throw ValidationException::withMessages(['payment' => 'Ce règlement vient d’être affecté à une autre commande : réessayez la correction.']);
            }
            $original = Payment::query()->where('organization_id', $payment->organization_id)->where('store_id', $payment->store_id)
                ->whereKey($payment->getKey())->lockForUpdate()->with(['allocations', 'organization', 'store', 'financialAccount'])->firstOrFail();

            $replayed = $this->replay($original, (string) $data['operation_id'], $method, $accountId, $reference);
            if ($replayed) {
                return $replayed;
            }
            $blockers = $this->eligibility->blockers($original);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['payment' => array_values($blockers)]);
            }
            if ($original->method === $method && $original->financial_account_id === $accountId && ($original->reference ?: null) === $reference) {
                throw ValidationException::withMessages(['payment' => 'Aucune modification : changez la modalité, le compte ou la référence.']);
            }
            $account = $this->account($original, $accountId, $method);
            $netBefore = $orders->mapWithKeys(fn (SalesOrder $order) => [$order->id => $this->calculator->paidAmount($order)]);
            $summaryBefore = $orders->mapWithKeys(fn (SalesOrder $order) => [$order->id => $this->summaries->for($order)]);

            $original->status = PaymentStatus::Reversed;
            $original->reversed_at = now();
            $original->reversed_by_user_id = $actor->getKey();
            $original->reversal_reason = self::REVERSAL_PREFIX.' — '.$reason;
            $original->save();

            $replacement = $this->replacement($original, $account, $method, $reference, (string) $data['operation_id']);
            $this->carryExchangeLinks($original, $replacement);

            foreach ($orders as $order) {
                $this->calculator->recalculate($order);
                if ($this->calculator->paidAmount($order) !== $netBefore[$order->id]) {
                    throw new LogicException('A payment correction must not change the net paid amount.');
                }
            }
            $documents = $this->documents($actor, $orders, $summaryBefore);

            $correction = new PaymentCorrection;
            $correction->organization_id = $original->organization_id;
            $correction->store_id = $original->store_id;
            $correction->original_payment_id = $original->getKey();
            $correction->replacement_payment_id = $replacement->getKey();
            $correction->operation_id = $data['operation_id'];
            $correction->reason = $reason;
            $correction->document_effects = $documents;
            $correction->corrected_by_user_id = $actor->getKey();
            $correction->save();

            $this->audit->record('payment.corrected', $actor, $original->organization, $original->store, $original, oldValues: [
                'payment_id' => $original->getKey(), 'payment_number' => $original->payment_number,
                'method' => $original->method->value, 'financial_account_id' => $original->financial_account_id,
                'reference' => $original->reference, 'status' => PaymentStatus::Posted->value,
            ], newValues: [
                'correction_id' => $correction->getKey(),
                'replacement_payment_id' => $replacement->getKey(), 'replacement_payment_number' => $replacement->payment_number,
                'method' => $method->value, 'financial_account_id' => $account->getKey(), 'reference' => $reference,
                'amount' => $replacement->amount, 'currency_code' => $replacement->currency_code,
                'payment_date' => $replacement->payment_date->toDateString(),
                'sales_order_ids' => $orders->modelKeys(), 'order_numbers' => $orders->pluck('order_number')->all(),
                'accounting' => 'original_reversed_replaced_same_amount_and_date_no_refund',
                'documents' => $documents, 'reason' => $reason,
            ]);

            return $replacement->load(['financialAccount:id,name,code,type', 'allocations.salesOrder:id,order_number']);
        }, 3);
    }

    /** The existing replacement when this exact operation already ran; refused if reused differently. */
    private function replay(Payment $original, string $operationId, PaymentMethod $method, int $accountId, ?string $reference): ?Payment
    {
        $correction = PaymentCorrection::query()->where('organization_id', $original->organization_id)
            ->where('operation_id', $operationId)->first();
        if (! $correction) {
            return null;
        }
        $replacement = Payment::query()->where('organization_id', $original->organization_id)
            ->whereKey($correction->replacement_payment_id)->firstOrFail();
        if ($correction->original_payment_id !== $original->getKey() || $replacement->method !== $method
            || $replacement->financial_account_id !== $accountId || ($replacement->reference ?: null) !== $reference) {
            throw ValidationException::withMessages(['payment' => 'Cet identifiant de correction a déjà été utilisé avec des données différentes.']);
        }

        return $replacement;
    }

    private function account(Payment $original, int $accountId, PaymentMethod $method): FinancialAccount
    {
        $account = FinancialAccount::query()->where('organization_id', $original->organization_id)->whereKey($accountId)->lockForUpdate()->first();
        $error = match (true) {
            $account === null => 'Compte financier introuvable dans cette organisation.',
            $account->status !== FinancialAccountStatus::Active => 'Seul un compte financier actif peut recevoir un paiement.',
            $account->currency_code !== $original->currency_code => 'La devise du compte financier doit correspondre à celle du paiement.',
            ! $account->acceptsMethod($method) => 'Le compte financier sélectionné n’est pas compatible avec ce mode de paiement.',
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages(['financial_account_id' => $error]);
        }

        return $account;
    }

    /** Same money, same receipt: only the method, account and reference differ. */
    private function replacement(Payment $original, FinancialAccount $account, PaymentMethod $method, ?string $reference, string $operationId): Payment
    {
        $payment = new Payment;
        $payment->organization_id = $original->organization_id;
        $payment->store_id = $original->store_id;
        $payment->financial_account_id = $account->getKey();
        $payment->payment_number = $this->numbers->next($original->organization);
        $payment->method = $method;
        $payment->status = PaymentStatus::Posted;
        $payment->amount = $original->amount;
        $payment->currency_code = $original->currency_code;
        $payment->payment_date = $original->payment_date->toDateString();
        $payment->reference = $reference;
        $payment->external_reference = $original->external_reference;
        $payment->notes = $original->notes;
        $payment->received_by_user_id = $original->received_by_user_id;
        $payment->client_operation_id = $operationId;
        $payment->operation_sequence = 1;
        $payment->save();

        foreach ($original->allocations as $source) {
            $allocation = new PaymentAllocation;
            $allocation->organization_id = $source->organization_id;
            $allocation->payment_id = $payment->getKey();
            $allocation->sales_order_id = $source->sales_order_id;
            $allocation->amount = $source->amount;
            $allocation->effective_date = $source->effective_date;
            $allocation->save();
        }

        return $payment;
    }

    /** An exchange settled by this payment must keep counting it: link the replacement too (history kept). */
    private function carryExchangeLinks(Payment $original, Payment $replacement): void
    {
        $links = DB::table('customer_exchange_payments')->where('organization_id', $original->organization_id)
            ->where('payment_id', $original->getKey())->get(['customer_exchange_id']);
        foreach ($links as $link) {
            DB::table('customer_exchange_payments')->insert([
                'organization_id' => $original->organization_id, 'customer_exchange_id' => $link->customer_exchange_id,
                'payment_id' => $replacement->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * Draft invoices follow the canonical methods. Issued invoices are only listed, so the operator
     * knows a document still shows what was recorded before.
     *
     * @param  Collection<int, SalesOrder>  $orders
     * @param  Collection<int, ?string>  $previous  derived summary per order id, before the correction
     * @return array{drafts_updated: list<int>, drafts_kept: list<int>, issued_to_review: list<int>}
     */
    private function documents(User $actor, Collection $orders, Collection $previous): array
    {
        $effects = ['drafts_updated' => [], 'drafts_kept' => [], 'issued_to_review' => []];
        foreach ($orders as $order) {
            $current = $this->summaries->for($order);
            $invoices = Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())
                ->whereIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])->orderBy('id')->get();
            foreach ($invoices as $invoice) {
                if ($invoice->status === InvoiceStatus::Issued) {
                    if ($previous[$order->id] !== $current) {
                        $effects['issued_to_review'][] = $invoice->getKey();
                    }

                    continue;
                }
                if ($invoice->payment_method_summary === $current) {
                    continue;
                }
                if (! $this->summaries->isObsolete($invoice->payment_method_summary, $previous[$order->id], $current)) {
                    $effects['drafts_kept'][] = $invoice->getKey();

                    continue;
                }
                $old = $invoice->payment_method_summary;
                $invoice->payment_method_summary = $current;
                $invoice->save();
                $effects['drafts_updated'][] = $invoice->getKey();
                $this->audit->record('invoice.payment_summary_recalculated', $actor, $order->organization, $order->store, $invoice,
                    oldValues: ['payment_method_summary' => $old], newValues: ['payment_method_summary' => $current, 'sales_order_number' => $order->order_number]);
            }
        }

        return $effects;
    }
}
