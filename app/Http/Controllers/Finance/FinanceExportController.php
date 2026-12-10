<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\ActiveTenantContext;
use App\Services\AuditLogger;
use App\Services\Finance\Export\FinanceAccountantWorkbookExport;
use App\Services\Finance\Export\FinanceCaEncaisseExcelExport;
use App\Services\Finance\Export\FinanceCaEncaisseFullPackageExport;
use App\Services\Finance\Export\FinanceCaEncaisseInvoiceZipExport;
use App\Services\Finance\Export\FinanceCaEncaissePdfExport;
use App\Services\Finance\Export\FinanceInvoiceRegisterExcelExport;
use App\Services\Finance\Export\FinanceInvoiceRegisterPdfExport;
use App\Services\Finance\Export\FinanceInvoiceRegisterZipExport;
use App\Services\Finance\Export\FinanceSituationExcelExport;
use App\Services\Finance\Export\FinanceSituationPdfExport;
use App\Services\Finance\Export\FinanceUnbilledOrderExcelExport;
use App\Services\Finance\Export\FinanceUnbilledOrderPdfExport;
use App\Services\Finance\Export\InvoiceRegisterColumns;
use App\Services\Finance\Export\MergedInvoicePdfExport;
use App\Services\Finance\Export\UnbilledOrderColumns;
use App\Services\Finance\FinanceAccessGuard;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Services\Finance\UnbilledOrderFilters;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Every Finance export requires `finance.export` specifically — holding
 * only `finance.view` (read the dashboard) is not enough to download data.
 */
class FinanceExportController extends Controller
{
    public function xlsx(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceSituationExcelExport $export): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        $bytes = $export->build($organization, $period, $store);

        return $this->download(
            $bytes,
            "Situation-{$period->month}.xlsx",
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
    }

    public function pdf(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceSituationPdfExport $export): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $months = (array) $request->query('months', [$request->query('month')]);
        $months = array_values(array_filter($months));
        if ($months === []) {
            $months = [FinancePeriod::current($organization)->month];
        }
        $periods = FinancePeriod::fromMonths($months);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        $result = $export->build($organization, $periods, $store);

        return $this->download($result['bytes'], $result['filename'], $result['mime']);
    }

    public function invoicesPdf(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, MergedInvoicePdfExport $export): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['issued', 'settled', 'received_payment', 'selection'])],
            'month' => ['nullable', 'date_format:Y-m'],
            'invoice_ids' => ['nullable', 'array'],
            'invoice_ids.*' => ['integer'],
        ]);

        $period = ($data['month'] ?? null) ? FinancePeriod::fromMonth($data['month']) : null;
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        $result = $export->build(
            $organization,
            $data['mode'],
            $period,
            $store,
            $data['invoice_ids'] ?? [],
        );

        return $this->download($result['bytes'], $result['filename'], $result['mime']);
    }

    public function caEncaisseXlsx(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceCaEncaisseExcelExport $export): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        $bytes = $export->build($organization, $period, $store);

        return $this->download(
            $bytes,
            "CA-encaisse-{$period->month}.xlsx",
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
    }

    /** Accountant workbook alone (5 sheets: résumé, mouvements, factures/avoirs, avances/instruments, comptes/modes). */
    public function caEncaisseDossier(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceAccountantWorkbookExport $export): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        return $this->download(
            $export->build($organization, $period, $store, $request->user()->hasPermission($organization, 'finance.monthly_situation.view')),
            "Dossier-comptable-{$period->month}.xlsx",
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
    }

    public function caEncaissePdf(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceCaEncaissePdfExport $export): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $months = (array) $request->query('months', [$request->query('month')]);
        $months = array_values(array_filter($months));
        if ($months === []) {
            $months = [FinancePeriod::current($organization)->month];
        }
        $periods = FinancePeriod::fromMonths($months);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        // An explicit, validated orientation only — never an arbitrary query
        // value passed through to Dompdf. Absent defaults to landscape: CA
        // encaissé has nine columns and reads far better wide than an
        // invoice-style portrait document.
        $data = $request->validate(['orientation' => ['nullable', Rule::in(['portrait', 'landscape'])]]);
        $orientation = $data['orientation'] ?? 'landscape';

        $result = $export->build($organization, $periods, $store, $orientation);

        return $this->download($result['bytes'], $result['filename'], $result['mime']);
    }

    /**
     * "Exporter les factures (.ZIP)" — the individual official PDF for every
     * issued invoice that received a Posted payment during the selected
     * month/store scope (the exact same scope as caEncaisseXlsx/caEncaissePdf
     * above), one file per invoice, deduplicated by invoice identity. A
     * read-only export: it never stamps, issues, or otherwise mutates a
     * document — see FinanceCaEncaisseInvoiceZipExport's own doc for the
     * memory/temp-file strategy.
     */
    public function caEncaisseInvoicesZip(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceCaEncaisseInvoiceZipExport $export): BinaryFileResponse
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        $result = $export->build($organization, $period, $store);

        return response()->download($result['path'], $result['filename'], [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    public function caEncaisseFullPackage(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceCaEncaisseFullPackageExport $export): BinaryFileResponse
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);

        $period = $this->period($request);
        $store = $guard->resolveStore($organization, $request->query('store_id'));

        $result = $export->build($organization, $period, $store, null, null, $request->user()->hasPermission($organization, 'finance.monthly_situation.view'));

        return response()->download($result['path'], $result['filename'], [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    /** Facturation register, XLSX: every invoice matching the page filters, all twelve columns. */
    public function invoiceRegisterXlsx(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceInvoiceRegisterExcelExport $export, AuditLogger $audit): BinaryFileResponse
    {
        [$organization, $filters] = $this->registerScope($request, $context, $guard);
        $result = $export->build($organization, $filters);
        $this->auditRegisterExport($audit, $request, $organization, $filters, 'xlsx', $result['rows']);

        return $this->privateFile($result, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    /** Facturation register, PDF report: chosen columns (allow-listed, register order), orientation and totals row. */
    public function invoiceRegisterPdf(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceInvoiceRegisterPdfExport $export, AuditLogger $audit): Response
    {
        [$organization, $filters] = $this->registerScope($request, $context, $guard);
        $options = $this->pdfOptions($request, InvoiceRegisterColumns::keys(), InvoiceRegisterColumns::defaults());

        $result = $export->build($organization, $filters, $options['columns'], $options['orientation'], $options['totals']);
        $this->auditRegisterExport($audit, $request, $organization, $filters, 'pdf', $result['rows']);

        return $this->download($result['bytes'], $result['filename'], 'application/pdf')
            ->header('Cache-Control', 'private, no-store, max-age=0')->header('X-Content-Type-Options', 'nosniff');
    }

    /** One individual official PDF per matching invoice, in a ZIP. Read-only: nothing is issued, stamped or modified. */
    public function invoiceRegisterZip(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceInvoiceRegisterZipExport $export, AuditLogger $audit): BinaryFileResponse
    {
        [$organization, $filters] = $this->registerScope($request, $context, $guard);
        $result = $export->build($organization, $filters);
        $this->auditRegisterExport($audit, $request, $organization, $filters, 'zip', $result['rows']);

        return $this->privateFile($result, 'application/zip');
    }

    /** Commandes non facturées, XLSX: every order of the filtered register, across all pages. */
    public function unbilledOrdersXlsx(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceUnbilledOrderExcelExport $export, AuditLogger $audit): BinaryFileResponse
    {
        [$organization, $filters] = $this->unbilledScope($request, $context, $guard);
        $result = $export->build($organization, $filters);
        $this->auditUnbilledExport($audit, $request, $organization, $filters, 'xlsx', $result['rows']);

        return $this->privateFile($result, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    /** Commandes non facturées, PDF report: chosen columns (allow-listed, register order), orientation and totals row. */
    public function unbilledOrdersPdf(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceUnbilledOrderPdfExport $export, AuditLogger $audit): Response
    {
        [$organization, $filters] = $this->unbilledScope($request, $context, $guard);
        $options = $this->pdfOptions($request, array_keys(UnbilledOrderColumns::pdf()), UnbilledOrderColumns::defaults());
        $result = $export->build($organization, $filters, $options['columns'], $options['orientation'], $options['totals']);
        $this->auditUnbilledExport($audit, $request, $organization, $filters, 'pdf', $result['rows']);

        return $this->download($result['bytes'], $result['filename'], 'application/pdf')
            ->header('Cache-Control', 'private, no-store, max-age=0')->header('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param  list<string>  $allowed
     * @param  list<string>  $defaults
     * @return array{columns: list<string>, orientation: string, totals: bool}
     */
    private function pdfOptions(Request $request, array $allowed, array $defaults): array
    {
        // "columns=" (nothing selected) is a refusal, never a request for the defaults.
        if (array_key_exists('columns', $request->query()) && ! is_array($request->query('columns'))) {
            throw ValidationException::withMessages(['columns' => 'Sélectionnez au moins une colonne.']);
        }
        $options = $request->validate([
            'columns' => ['sometimes', 'required', 'array', 'min:1'],
            'columns.*' => ['required', 'string', 'distinct', Rule::in($allowed)],
            'orientation' => ['nullable', Rule::in(['portrait', 'landscape'])],
            'totals' => ['nullable', 'boolean'],
        ], ['columns.required' => 'Sélectionnez au moins une colonne.', 'columns.*.in' => 'Colonne inconnue.']);

        return [
            'columns' => $options['columns'] ?? $defaults,
            'orientation' => $options['orientation'] ?? 'landscape',
            'totals' => filter_var($options['totals'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Same rules as registerScope(), for the unbilled sales register.
     *
     * @return array{Organization, UnbilledOrderFilters}
     */
    private function unbilledScope(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard): array
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $guard->authorizeExport($request->user(), $organization);
        $request->validate(['month' => ['nullable', 'string', 'date_format:Y-m'], 'store_id' => ['nullable', 'integer']]);

        [$filters, $errors] = UnbilledOrderFilters::fromInput(
            $this->period($request),
            $guard->resolveStore($organization, $request->query('store_id')),
            $request->query(),
        );
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$organization, $filters];
    }

    private function auditUnbilledExport(AuditLogger $audit, Request $request, Organization $organization, UnbilledOrderFilters $filters, string $format, int $rows): void
    {
        $audit->record('finance_clients.unbilled_register_exported', $request->user(), $organization, $filters->store, null, newValues: [
            'format' => $format, 'filters' => ['month' => $filters->period?->month] + $filters->toQuery(), 'row_count' => $rows,
        ]);
    }

    /**
     * Viewing authorization AND finance.export, then strictly validated filters: an export never silently widens a
     * selection because a parameter was unusable.
     *
     * @return array{Organization, InvoiceRegisterFilters}
     */
    private function registerScope(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard): array
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeView($request->user(), $organization);
        $guard->authorizeExport($request->user(), $organization);
        $request->validate(['month' => ['nullable', 'string', 'date_format:Y-m'], 'store_id' => ['nullable', 'integer']]);

        [$filters, $errors] = InvoiceRegisterFilters::fromInput(
            $this->period($request),
            $guard->resolveStore($organization, $request->query('store_id')),
            $request->query(),
        );
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$organization, $filters];
    }

    /** Audit scope only: format, filters and invoice count, never the exported data. */
    private function auditRegisterExport(AuditLogger $audit, Request $request, Organization $organization, InvoiceRegisterFilters $filters, string $format, int $rows): void
    {
        $audit->record('finance_clients.invoice_register_exported', $request->user(), $organization, $filters->store, null, newValues: [
            'format' => $format, 'filters' => ['month' => $filters->period->month] + $filters->toQuery(), 'row_count' => $rows,
        ]);
    }

    /** @param  array{path: string, filename: string}  $result  a private temporary file, deleted once sent */
    private function privateFile(array $result, string $mime): BinaryFileResponse
    {
        return response()->download($result['path'], $result['filename'], [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    private function period(Request $request): FinancePeriod
    {
        $month = $request->query('month');

        return $month ? FinancePeriod::fromMonth($month) : FinancePeriod::current(app(ActiveTenantContext::class)->organizationOrFail());
    }

    private function download(string $bytes, string $filename, string $mime): Response
    {
        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($bytes),
        ]);
    }
}
