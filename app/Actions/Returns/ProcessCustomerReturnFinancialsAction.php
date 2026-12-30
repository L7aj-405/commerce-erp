<?php

namespace App\Actions\Returns;

use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CreditNoteNumberGenerator;
use App\Services\Documents\InvoiceCoverage;
use App\Services\Finance\FinanceClosedPeriodGuard;
use App\Services\Finance\InvoiceSettlementLedger;
use App\Services\Returns\CreditNoteDrafter;
use App\Services\Sandbox\SandboxContext;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R04 - the financial consequence of a RECEIVED return, separate from the physical reception: issue the credit note(s)
 * the effective invoice needs. Requires credit_notes.issue only. Moves no stock and no money. Idempotent: a return
 * with nothing awaiting a credit note is left as it is.
 */
class ProcessCustomerReturnFinancialsAction
{
    public const PENDING = 'pending';

    public const PROCESSED = 'processed';

    public const NOT_REQUIRED = 'not_required';

    public function __construct(
        private readonly CreditNoteNumberGenerator $numbers,
        private readonly CreditNoteDrafter $creditNotes,
        private readonly InvoiceCoverage $coverage,
        private readonly AuditLogger $audit,
        private readonly FinanceClosedPeriodGuard $periods,
    ) {}

    public function execute(User $actor, CustomerReturn $customerReturn): CustomerReturn
    {
        app(SandboxContext::class)->assertSameEnvironment($customerReturn->sandbox_id);
        abort_unless($actor->active_organization_id === $customerReturn->organization_id && $actor->active_store_id === $customerReturn->store_id, 404);
        abort_unless($customerReturn->store()->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id))->exists(), 404);
        abort_unless($actor->hasPermission($customerReturn->organization_id, 'credit_notes.issue'), 403);

        return DB::transaction(function () use ($actor, $customerReturn) {
            // Lock order shared with reception, invoicing and refunds: Sales Order first.
            $order = SalesOrder::query()->where('organization_id', $customerReturn->organization_id)
                ->whereKey($customerReturn->sales_order_id)->lockForUpdate()->with(['organization', 'store'])->firstOrFail();
            $customerReturn = CustomerReturn::query()->where('organization_id', $customerReturn->organization_id)->where('store_id', $customerReturn->store_id)
                ->whereKey($customerReturn->id)->lockForUpdate()->with(['organization', 'store', 'salesOrder'])->firstOrFail();
            if ($customerReturn->status !== 'received') {
                throw ValidationException::withMessages(['return' => __('returns.financials_need_reception')]);
            }
            if (! $this->awaitsCreditNote($order, $customerReturn)) {
                return $customerReturn->fresh(['lines', 'creditNotes.lines', 'refunds']);
            }
            $this->creditNotes->discardObsoleteDrafts($customerReturn, $order);
            $this->creditNotes->draftMissing($actor, $customerReturn, $order);
            $drafts = CreditNote::query()->where('organization_id', $order->organization_id)->where('customer_return_id', $customerReturn->id)
                ->where('status', 'draft')->orderBy('id')->get();
            foreach ($drafts as $note) {
                $this->issueCreditNote($actor, $note, $customerReturn);
            }
            // CP-05/06: a credit note reduces its invoice part; settlements above it move to the order's other open invoices.
            app(InvoiceSettlementLedger::class)->sync($order, $actor);

            $customerReturn->financial_status = self::PROCESSED;
            $customerReturn->financial_processed_at = now();
            $customerReturn->financial_processed_by_user_id = $actor->id;
            $customerReturn->save();
            $this->audit->record('sales_return.financials_processed', $actor, $customerReturn->organization, $customerReturn->store, $customerReturn,
                newValues: ['return_number' => $customerReturn->return_number, 'credit_note_ids' => $drafts->pluck('id')->all()]);

            return $customerReturn->fresh(['lines', 'creditNotes.lines', 'refunds']);
        }, 3);
    }

    /** True while units of THIS return are billed on the effective invoice with no issued credit note. */
    public function awaitsCreditNote(SalesOrder $order, CustomerReturn $customerReturn): bool
    {
        return $this->coverage->returns($order)['awaiting']->contains(fn ($line) => (int) $line->customer_return_id === (int) $customerReturn->id);
    }

    private function issueCreditNote(User $actor, CreditNote $note, CustomerReturn $customerReturn): void
    {
        $note = CreditNote::query()->where('organization_id', $customerReturn->organization_id)->whereKey($note->id)->lockForUpdate()->with(['organization', 'invoice'])->firstOrFail();
        if ($note->status === 'issued') {
            return;
        }
        if ($note->status !== 'draft') {
            throw ValidationException::withMessages(['credit_note' => 'Seul un avoir brouillon peut être émis.']);
        }
        // Document date = business date of the organization; the sequence year below follows it (never the UTC year).
        $note->credit_note_date = BusinessTime::today($note->organization);
        $this->periods->assertOpen($note->organization, $note->credit_note_date, 'credit_note_date');
        $note->credit_note_number = $this->numbers->next($note->organization, (int) $note->credit_note_date->format('Y'));
        $note->status = 'issued';
        $note->issued_at = now();
        $note->issued_by_user_id = $actor->id;
        $note->save();
        $this->audit->record('credit_note.issued', $actor, $customerReturn->organization, $customerReturn->store, $note, newValues: [
            'credit_note_number' => $note->credit_note_number,
            'credit_note_date' => $note->credit_note_date->toDateString(),
            'invoice_id' => $note->invoice_id,
            'invoice_number' => $note->invoice->invoice_number,
            'invoice_version' => $note->invoice->version,
            'order_number' => $customerReturn->salesOrder->order_number,
            'return_number' => $customerReturn->return_number,
            'total_incl_tax' => $note->total_incl_tax,
        ]);
    }
}
