<?php

namespace App\Actions\Finance\Suppliers;

use App\Enums\FinanceOutgoingPaymentStatus;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinanceOutgoingPaymentAllocation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\Finance\FinanceInstrumentCommitmentService;
use App\Services\Finance\FinanceObligationCalculator;
use App\Services\Finance\SupplierAdvanceBalance;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-08 T01 (P8-2..P8-4): allocate the unallocated part of a supplier advance to open obligations of the same supplier,
 * currency and store, or take back an allocation made after the payment. The payment — and the cash movement — is never
 * touched. A de-allocation removes the allocation row (house pattern of customer advances, FC4-FIN-01); the audit keeps it.
 *
 * Lock order: payment (FOR UPDATE) → obligations ascending → the calculator's locked reads (cash, credit, instruments).
 */
class ManageSupplierAdvanceAction
{
    public function __construct(
        private readonly FinanceObligationCalculator $calculator,
        private readonly FinanceInstrumentCommitmentService $commitments,
        private readonly FinanceClosedPeriodGuard $periods,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{obligation_id: mixed, amount: mixed}>  $allocations
     */
    public function allocate(User $actor, FinanceOutgoingPayment $payment, array $allocations, ?string $effectiveDate = null): FinanceOutgoingPayment
    {
        $organization = $this->authorize($actor, $payment);
        $rows = [];
        foreach (array_values($allocations) as $index => $allocation) {
            $id = is_array($allocation) && is_numeric($allocation['obligation_id'] ?? null) ? (int) $allocation['obligation_id'] : 0;
            $amount = is_array($allocation) ? trim((string) ($allocation['amount'] ?? '')) : '';
            if ($id <= 0 || preg_match('/^\d+(\.\d{1,4})?$/D', $amount) !== 1 || Decimal::compare($amount, '0') <= 0) {
                throw ValidationException::withMessages(["allocations.{$index}.amount" => 'Indiquez une échéance et un montant positif (4 décimales au plus).']);
            }
            if (isset($rows[$id])) {
                throw ValidationException::withMessages(["allocations.{$index}.obligation_id" => 'Cette échéance est saisie deux fois.']);
            }
            $rows[$id] = Decimal::normalize($amount);
        }
        if ($rows === [] || count($rows) > 100) {
            throw ValidationException::withMessages(['allocations' => 'Choisissez entre 1 et 100 échéances.']);
        }
        ksort($rows);
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $payment, $rows, $effectiveDate) {
            // House lock order (as ReverseFinanceOutgoingPaymentAction): obligations ascending, then the payment.
            $obligations = FinanceObligation::query()->where('organization_id', $orgId)->whereKey(array_keys($rows))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $payment = $this->lockedAdvance($orgId, (int) $payment->getKey());
            $today = BusinessTime::today($organization);
            $effective = $effectiveDate ?: $today;
            $paymentDay = $payment->payment_date->toDateString();
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $effective) !== 1 || $effective > $today || $effective < $paymentDay) {
                throw ValidationException::withMessages(['effective_date' => 'La date d’effet doit être comprise entre la date de l’avance et aujourd’hui.']);
            }
            $this->periods->assertOpen($orgId, $effective, 'effective_date');
            if ($obligations->count() !== count($rows)) {
                throw ValidationException::withMessages(['allocations' => 'Une échéance sélectionnée est invalide pour cette organisation.']);
            }
            $available = SupplierAdvanceBalance::available($orgId, (int) $payment->supplier_id, lock: true, paymentId: (int) $payment->getKey())[(int) $payment->getKey()] ?? '0';
            $total = array_reduce($rows, fn (string $sum, string $amount) => Decimal::add($sum, $amount), '0');
            if (Decimal::compare($total, $available) > 0) {
                $available = Decimal::normalize($available);
                throw ValidationException::withMessages(['allocations' => "Le total imputé dépasse le solde disponible de l’avance ({$available})."]);
            }

            $written = [];
            foreach ($rows as $obligationId => $amount) {
                /** @var FinanceObligation $obligation */
                $obligation = $obligations->get($obligationId);
                if ($obligation->cancelled_at) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} est annulée."]);
                }
                if ((int) $obligation->supplier_id !== (int) $payment->supplier_id) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} concerne un autre fournisseur."]);
                }
                if (strtoupper((string) $obligation->currency_code) !== strtoupper((string) $payment->currency_code)) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} n’est pas dans la devise de l’avance."]);
                }
                if ($payment->store_id !== null && $obligation->store_id !== null && (int) $obligation->store_id !== (int) $payment->store_id) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} appartient à un autre magasin."]);
                }
                // The settlement cannot take effect before the debt exists (dated as on the statement and the aging).
                $debtDay = $obligation->supplier_invoice_installment_id !== null
                    ? substr((string) DB::table('supplier_invoice_installments as i')->join('supplier_invoices as v', fn ($join) => $join->on('v.id', '=', 'i.supplier_invoice_id')->on('v.organization_id', '=', 'i.organization_id'))
                        ->where('i.organization_id', $orgId)->where('i.id', $obligation->supplier_invoice_installment_id)->value('v.invoice_date'), 0, 10)
                    : BusinessTime::toLocal($organization, $obligation->created_at)->toDateString();
                if ($effective < $debtDay) {
                    throw ValidationException::withMessages(['effective_date' => "La date d’effet précède la dette {$obligation->obligation_number} ({$debtDay})."]);
                }
                if (FinanceOutgoingPaymentAllocation::query()->where('organization_id', $orgId)->where('outgoing_payment_id', $payment->getKey())->where('obligation_id', $obligationId)->exists()) {
                    throw ValidationException::withMessages(['allocations' => "L’avance est déjà imputée sur l’échéance {$obligation->obligation_number} : retirez cette imputation puis imputez le nouveau total."]);
                }
                $values = $this->calculator->values($obligation, Carbon::parse($today), true);
                $open = Decimal::subtract($values['remaining'], $this->commitments->committed($obligation, null, true));
                if (Decimal::compare($amount, $open) > 0) {
                    $open = Decimal::normalize(Decimal::compare($open, '0') > 0 ? $open : '0');
                    throw ValidationException::withMessages(['allocations' => "L’imputation dépasse le reste dû non engagé de l’échéance {$obligation->obligation_number} ({$open})."]);
                }
                $row = new FinanceOutgoingPaymentAllocation;
                $row->organization_id = $orgId;
                $row->outgoing_payment_id = $payment->getKey();
                $row->obligation_id = $obligationId;
                $row->amount = $amount;
                $row->effective_date = $effective;
                $row->allocated_by_user_id = $actor->getKey();
                $row->save();
                $written[] = ['id' => (int) $row->getKey(), 'obligation_id' => $obligationId, 'obligation_number' => $obligation->obligation_number, 'amount' => $amount];
            }

            $this->audit->record('supplier_advance.allocated', $actor, $organization, $payment->store, $payment, newValues: [
                'payment_number' => $payment->payment_number, 'effective_date' => $effective, 'available_before' => Decimal::normalize($available), 'allocations' => $written,
            ]);

            return $payment->load('allocations');
        });
    }

    public function deallocate(User $actor, FinanceOutgoingPaymentAllocation $allocation, string $reason): FinanceOutgoingPayment
    {
        $payment = FinanceOutgoingPayment::query()->where('organization_id', $allocation->organization_id)->whereKey($allocation->outgoing_payment_id)->firstOrFail();
        $organization = $this->authorize($actor, $payment);
        $reason = trim(mb_substr($reason, 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif.']);
        }
        $orgId = (int) $organization->getKey();

        return DB::transaction(function () use ($actor, $organization, $orgId, $payment, $allocation, $reason) {
            FinanceObligation::query()->where('organization_id', $orgId)->whereKey($allocation->obligation_id)->lockForUpdate()->firstOrFail();
            $payment = $this->lockedAdvance($orgId, (int) $payment->getKey());
            $allocation = FinanceOutgoingPaymentAllocation::query()->where('organization_id', $orgId)->whereKey($allocation->getKey())
                ->where('outgoing_payment_id', $payment->getKey())->lockForUpdate()->first();
            if ($allocation === null) {
                throw ValidationException::withMessages(['allocation' => 'Cette imputation n’existe plus.']);
            }
            if ($allocation->effective_date === null) {
                throw ValidationException::withMessages(['allocation' => 'Cette imputation a été faite avec le paiement : seule l’annulation du paiement peut la retirer.']);
            }
            $this->periods->assertOpen($orgId, $allocation->effective_date->toDateString(), 'allocation');
            $snapshot = ['id' => (int) $allocation->getKey(), 'obligation_id' => (int) $allocation->obligation_id, 'amount' => (string) $allocation->amount,
                'effective_date' => $allocation->effective_date->toDateString(), 'allocated_by_user_id' => $allocation->allocated_by_user_id];
            $allocation->delete();

            $this->audit->record('supplier_advance.deallocated', $actor, $organization, $payment->store, $payment,
                oldValues: ['allocation' => $snapshot], newValues: ['payment_number' => $payment->payment_number, 'reason' => $reason]);

            return $payment->load('allocations');
        });
    }

    private function authorize(User $actor, FinanceOutgoingPayment $payment)
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $payment->loadMissing('organization');
        $organization = $payment->organization;
        abort_unless($organization->status === 'active' && (int) $actor->active_organization_id === (int) $organization->getKey()
            && $actor->hasPermission($organization, 'finance.outgoing_payments.manage'), 403);

        return $organization;
    }

    private function lockedAdvance(int $orgId, int $paymentId): FinanceOutgoingPayment
    {
        $payment = FinanceOutgoingPayment::query()->where('organization_id', $orgId)->whereKey($paymentId)->with('store')->lockForUpdate()->firstOrFail();
        if (! $payment->is_advance || $payment->status !== FinanceOutgoingPaymentStatus::Posted || $payment->supplier_id === null) {
            throw ValidationException::withMessages(['payment' => 'Seule une avance fournisseur enregistrée (non annulée) peut être imputée.']);
        }

        return $payment;
    }
}
