<?php

namespace App\Actions\Procurement\Returns;

use App\Actions\Procurement\Returns\Concerns\AuthorizesSupplierReturn;
use App\Enums\SupplierCreditNoteStatus;
use App\Models\FinanceObligation;
use App\Models\SupplierCreditAllocation;
use App\Models\SupplierCreditNote;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\Finance\FinanceInstrumentCommitmentService;
use App\Services\Finance\FinanceObligationCalculator;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-07 T04 (P7-4, P7-5): apply an approved supplier credit to open payables of the same supplier and currency, or take
 * an allocation back (flag, never deleted). Σ active allocations ≤ credit total; each ≤ the obligation's remaining not
 * committed to a cheque / draft (remaining = planned − posted cash − credit). Cash figures are untouched.
 *
 * Lock order: credit note (level 7) → finance obligations ascending (13, with their cash and credit allocations read
 * locked by the calculator) → the note's allocations.
 */
class AllocateSupplierCreditAction
{
    use AuthorizesSupplierReturn;

    public function __construct(
        private readonly FinanceObligationCalculator $calculator,
        private readonly FinanceInstrumentCommitmentService $commitments,
        private readonly FinanceClosedPeriodGuard $periods,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array{obligation_id: mixed, amount: mixed}>  $allocations
     * @return list<SupplierCreditAllocation>
     */
    public function allocate(User $actor, SupplierCreditNote $note, array $allocations): array
    {
        $note->loadMissing(['organization', 'store']);
        $organization = $note->organization;
        $this->authorizeSupplierDocument($actor, $organization, $note->store, 'supplier_credit_notes.allocate');
        $orgId = (int) $organization->getKey();
        $clean = [];
        foreach (array_values($allocations) as $index => $allocation) {
            $obligationId = is_array($allocation) && is_numeric($allocation['obligation_id'] ?? null) ? (int) $allocation['obligation_id'] : 0;
            $amount = is_array($allocation) ? trim((string) ($allocation['amount'] ?? '')) : '';
            if ($obligationId <= 0 || preg_match('/^\d+(\.\d{1,4})?$/D', $amount) !== 1 || Decimal::compare($amount, '0') <= 0) {
                throw ValidationException::withMessages(["allocations.{$index}.amount" => 'Indiquez une échéance et un montant positif (4 décimales au plus).']);
            }
            if (isset($clean[$obligationId])) {
                throw ValidationException::withMessages(["allocations.{$index}.obligation_id" => 'Cette échéance est saisie deux fois.']);
            }
            $clean[$obligationId] = Decimal::normalize($amount);
        }
        if ($clean === [] || count($clean) > 100) {
            throw ValidationException::withMessages(['allocations' => 'Choisissez entre 1 et 100 échéances.']);
        }
        ksort($clean);
        $today = BusinessTime::today($organization);

        return DB::transaction(function () use ($actor, $organization, $orgId, $note, $clean, $today) {
            $note = SupplierCreditNote::query()->where('organization_id', $orgId)->whereKey($note->getKey())->with('store')->lockForUpdate()->firstOrFail();
            if ($note->status !== SupplierCreditNoteStatus::Approved) {
                throw ValidationException::withMessages(['credit_note' => 'Seul un avoir approuvé peut être imputé.']);
            }
            $this->periods->assertOpen($orgId, $today, 'payment');
            $obligations = FinanceObligation::query()->where('organization_id', $orgId)->whereKey(array_keys($clean))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($obligations->count() !== count($clean)) {
                throw ValidationException::withMessages(['allocations' => 'Une échéance sélectionnée est invalide pour cette organisation.']);
            }
            $used = $this->allocated($orgId, (int) $note->getKey(), lock: true);
            $available = Decimal::subtract((string) $note->total_ttc, $used);
            $total = array_reduce($clean, fn (string $sum, string $amount) => Decimal::add($sum, $amount), '0');
            if (Decimal::compare($total, $available) > 0) {
                $available = Decimal::normalize($available);
                throw ValidationException::withMessages(['allocations' => "Le total imputé dépasse le crédit disponible de l’avoir ({$available})."]);
            }

            $written = [];
            foreach ($clean as $obligationId => $amount) {
                /** @var FinanceObligation $obligation */
                $obligation = $obligations->get($obligationId);
                if ($obligation->cancelled_at) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} est annulée."]);
                }
                if ((int) $obligation->supplier_id !== (int) $note->supplier_id) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} concerne un autre fournisseur."]);
                }
                if (strtoupper((string) $obligation->currency_code) !== strtoupper((string) $note->currency_code)) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} n’est pas dans la devise de l’avoir."]);
                }
                if ($obligation->store_id !== null && (int) $obligation->store_id !== (int) $note->store_id) {
                    throw ValidationException::withMessages(['allocations' => "L’échéance {$obligation->obligation_number} appartient à un autre magasin."]);
                }
                $values = $this->calculator->values($obligation, Carbon::parse($today), true);
                $open = Decimal::subtract($values['remaining'], $this->commitments->committed($obligation, null, true));
                if (Decimal::compare($amount, $open) > 0) {
                    $open = Decimal::normalize(Decimal::compare($open, '0') > 0 ? $open : '0');
                    throw ValidationException::withMessages(['allocations' => "L’imputation dépasse le reste dû non engagé de l’échéance {$obligation->obligation_number} ({$open})."]);
                }
                $row = new SupplierCreditAllocation;
                $row->organization_id = $orgId;
                $row->supplier_credit_note_id = $note->getKey();
                $row->obligation_id = $obligation->getKey();
                $row->amount = $amount;
                $row->allocated_on = $today;
                $row->allocated_by_user_id = $actor->getKey();
                $row->save();
                $written[] = $row;
            }

            $this->audit->record('supplier_credit_note.allocated', $actor, $organization, $note->store, $note, newValues: [
                'internal_number' => $note->internal_number, 'allocated_before' => Decimal::normalize($used),
                'allocations' => array_map(fn (SupplierCreditAllocation $row) => ['id' => (int) $row->getKey(), 'obligation_id' => (int) $row->obligation_id, 'amount' => (string) $row->amount], $written),
            ]);

            return $written;
        });
    }

    public function reverse(User $actor, SupplierCreditAllocation $allocation, string $reason): SupplierCreditAllocation
    {
        $note = SupplierCreditNote::query()->where('organization_id', $allocation->organization_id)->whereKey($allocation->supplier_credit_note_id)->with(['organization', 'store'])->firstOrFail();
        $organization = $note->organization;
        $this->authorizeSupplierDocument($actor, $organization, $note->store, 'supplier_credit_notes.allocate');
        $reason = trim(mb_substr($reason, 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif.']);
        }
        $orgId = (int) $organization->getKey();
        $today = BusinessTime::today($organization);

        return DB::transaction(function () use ($actor, $organization, $orgId, $note, $allocation, $reason, $today) {
            $note = SupplierCreditNote::query()->where('organization_id', $orgId)->whereKey($note->getKey())->with('store')->lockForUpdate()->firstOrFail();
            $this->periods->assertOpen($orgId, $today, 'payment');
            FinanceObligation::query()->where('organization_id', $orgId)->whereKey($allocation->obligation_id)->lockForUpdate()->firstOrFail();
            $allocation = SupplierCreditAllocation::query()->where('organization_id', $orgId)->whereKey($allocation->getKey())->lockForUpdate()->firstOrFail();
            if ($allocation->reversed_at !== null) {
                throw ValidationException::withMessages(['allocation' => 'Cette imputation est déjà annulée.']);
            }
            $allocation->reversed_at = now();
            $allocation->reversed_by_user_id = $actor->getKey();
            $allocation->reversal_reason = $reason;
            $allocation->save();

            $this->audit->record('supplier_credit_note.allocation_reversed', $actor, $organization, $note->store, $note, newValues: [
                'internal_number' => $note->internal_number, 'allocation_id' => (int) $allocation->getKey(), 'obligation_id' => (int) $allocation->obligation_id,
                'amount' => (string) $allocation->amount, 'reason' => $reason,
            ]);

            return $allocation;
        });
    }

    /** Σ active allocations of a credit note. */
    public function allocated(int $orgId, int $noteId, bool $lock = false): string
    {
        return Decimal::normalize((string) DB::table('supplier_credit_allocations')->where('organization_id', $orgId)->where('supplier_credit_note_id', $noteId)
            ->whereNull('reversed_at')->when($lock, fn ($query) => $query->lockForUpdate())->sum('amount'));
    }
}
