<?php

namespace App\Services\Finance;

use App\Models\Invoice;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The filtered invoice register (Finance clients, Factures): the single selection behind the page, the XLSX, the PDF
 * report and the ZIP of official PDFs. Eligibility and every amount come from FinanceInvoiceReadModel; this class only
 * narrows the selection.
 *
 * The settlement status is derived (never stored), so filtering on it means summarising every candidate of the selection
 * in bounded batches and filtering BEFORE pagination. Balances are those at the reference date `$asOf` (now by default),
 * not historical month-end values.
 */
class FinanceInvoiceRegister
{
    private const BATCH = 500;

    /** Only what a summary row needs: never the (large, logo-embedding) seller snapshot. */
    private const COLUMNS = ['id', 'organization_id', 'store_id', 'sales_order_id', 'invoice_number', 'version', 'invoice_date', 'due_date', 'currency_code',
        'customer_name', 'customer_company', 'subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax', 'scope'];

    public function __construct(private readonly FinanceInvoiceReadModel $invoices) {}

    public function paginate(Organization $organization, InvoiceRegisterFilters $filters, int $perPage = 30): LengthAwarePaginator
    {
        if ($filters->status === null) {
            $paginator = $this->query($organization, $filters)->paginate($perPage, self::COLUMNS)->withQueryString();
            $rows = $this->summaries($paginator->getCollection())->keyBy('id');

            return $paginator->through(fn (Invoice $invoice) => $rows[$invoice->id]);
        }

        $rows = $this->rows($organization, $filters);
        $page = LengthAwarePaginator::resolveCurrentPage();

        return (new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]))->withQueryString();
    }

    /**
     * Every matching row, across all pages, in register order.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Organization $organization, InvoiceRegisterFilters $filters, ?Carbon $asOf = null): Collection
    {
        $asOf ??= now();

        return $this->query($organization, $filters)->get(self::COLUMNS)->chunk(self::BATCH)
            ->flatMap(fn (Collection $batch) => $this->summaries($batch->values(), $asOf))
            ->when($filters->status !== null, fn (Collection $rows) => $rows->where('settlement_status', $filters->status))
            ->values();
    }

    /** @return list<int> ids of every matching invoice, in register order */
    public function ids(Organization $organization, InvoiceRegisterFilters $filters): array
    {
        if ($filters->status === null) {
            return $this->query($organization, $filters)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return $this->rows($organization, $filters)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return Builder<Invoice> everything but the derived settlement status */
    private function query(Organization $organization, InvoiceRegisterFilters $filters): Builder
    {
        $dateColumn = $filters->dateType === 'due' ? 'due_date' : 'invoice_date';

        return $this->invoices->issuedQuery($organization, $filters->period, $filters->store)
            ->when($filters->search !== null, function (Builder $query) use ($filters) {
                // The typed text is a literal: % and _ are not wildcards.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters->search).'%';
                $query->where(fn (Builder $match) => $match
                    ->whereRaw("invoice_number LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("customer_company LIKE ? ESCAPE '!'", [$like]));
            })
            // A NULL due date never satisfies a comparison: undated invoices leave a due-date interval, none is invented.
            ->when($filters->dateFrom !== null, fn (Builder $query) => $query->whereDate($dateColumn, '>=', $filters->dateFrom))
            ->when($filters->dateTo !== null, fn (Builder $query) => $query->whereDate($dateColumn, '<=', $filters->dateTo))
            ->orderBy('invoice_date')->orderBy('id');
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     * @return Collection<int, array<string, mixed>>
     */
    private function summaries(Collection $invoices, ?Carbon $asOf = null): Collection
    {
        $currencies = $invoices->pluck('currency_code', 'id');

        return $this->invoices->withPaymentSummaries($invoices, $asOf)
            ->map(fn (array $row) => $row + ['currency_code' => $currencies[$row['id']]]);
    }
}
