<?php

namespace App\Services\Payments;

use App\Enums\FinancialAccountStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\FinancialAccount;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentCorrection;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;

/** What the payment page shows about correcting a payment and its correction history. Read-only. */
class PaymentCorrectionSummary
{
    public function __construct(
        private readonly PaymentCorrectionEligibility $eligibility,
        private readonly OrderPaymentMethodSummary $summaries,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user, Payment $payment): array
    {
        $test = app(SandboxContext::class)->isSandbox();
        $permitted = ! $test && $user->can('correct', $payment);
        $blockers = $permitted ? array_values($this->eligibility->blockers($payment)) : [];
        $offered = $permitted && $blockers === [];

        return [
            'permitted' => $permitted,
            // A posted payment only: a reversed one is history and gets no explanation.
            'blockers' => $payment->status === PaymentStatus::Posted ? $blockers : [],
            'submit_url' => route('payments.correct', $payment, false),
            'accounts' => $offered ? FinancialAccount::query()->where('organization_id', $payment->organization_id)
                ->where('status', FinancialAccountStatus::Active->value)->where('currency_code', $payment->currency_code)
                ->orderBy('name')->get(['id', 'name', 'code', 'type', 'currency_code', 'accepted_methods']) : [],
            'invoices' => $test ? [] : $this->invoices($payment),
            'history' => $test ? [] : $this->history($payment),
        ];
    }

    /** @return list<array{id: int, invoice_number: ?string, version: int, status: string, payment_method_summary: ?string, differs: bool, sales_order_id: int}> */
    private function invoices(Payment $payment): array
    {
        // Read the orders in full: the page loads them with a few display columns only.
        $orders = SalesOrder::query()->where('organization_id', $payment->organization_id)
            ->whereIn('id', $payment->allocations()->pluck('sales_order_id'))->orderBy('id')->get();
        $rows = [];
        foreach ($orders as $order) {
            $canonical = $this->summaries->for($order);
            $invoices = Invoice::query()->where('organization_id', $order->organization_id)->where('sales_order_id', $order->getKey())
                ->whereIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Issued->value])->orderBy('id')->get();
            foreach ($invoices as $invoice) {
                $rows[] = [
                    'id' => (int) $invoice->getKey(), 'invoice_number' => $invoice->invoice_number, 'version' => $invoice->version,
                    'status' => $invoice->status->value, 'payment_method_summary' => $invoice->payment_method_summary,
                    'differs' => $invoice->payment_method_summary !== $canonical, 'sales_order_id' => (int) $order->getKey(),
                ];
            }
        }

        return $rows;
    }

    /**
     * Every correction of the chain this payment belongs to, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function history(Payment $payment): array
    {
        $query = fn () => PaymentCorrection::query()->where('organization_id', $payment->organization_id)
            ->with(['originalPayment.financialAccount', 'replacementPayment.financialAccount', 'correctedBy:id,name']);
        $chain = collect();
        for ($id = $payment->getKey(); $row = $query()->where('replacement_payment_id', $id)->first(); $id = $row->original_payment_id) {
            $chain->prepend($row);
        }
        for ($id = $payment->getKey(); $row = $query()->where('original_payment_id', $id)->first(); $id = $row->replacement_payment_id) {
            $chain->push($row);
        }
        $side = fn (Payment $side) => [
            'id' => (int) $side->getKey(), 'payment_number' => $side->payment_number, 'method' => $side->method->value,
            'account' => $side->financialAccount->code.' · '.$side->financialAccount->name, 'reference' => $side->reference,
        ];

        return $chain->map(fn (PaymentCorrection $row) => [
            'id' => (int) $row->getKey(),
            'original' => $side($row->originalPayment),
            'replacement' => $side($row->replacementPayment),
            'reason' => $row->reason,
            'corrected_by' => $row->correctedBy?->name,
            'corrected_at' => $row->created_at?->toIso8601String(),
        ])->values()->all();
    }
}
