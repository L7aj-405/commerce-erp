<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Store;
use App\Services\ActiveTenantContext;
use App\Services\Finance\Export\FinanceCaEncaisseFullPackageExport;
use App\Services\Finance\Export\FinanceInvoiceRegisterExcelExport;
use App\Services\Finance\Export\FinanceMonthlySituationExcelExport;
use App\Services\Finance\Export\InventoryAccountantParts;
use App\Services\Finance\Export\SupplierAccountantParts;
use App\Services\Finance\FinanceAccessGuard;
use App\Services\Finance\FinanceAccountingDocumentSelector;
use App\Services\Finance\FinanceCustomerMovementRegister;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\InvoiceRegisterFilters;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Trésorerie → Clôture mensuelle → Dossier comptable: the ONE entry point of the accountant package.
 *
 * It owns no figure and no document generator: the summary comes from FinanceCustomerMovementRegister, the document counts from
 * FinanceAccountingDocumentSelector, and every file from the generators the standalone exports already use. The standalone
 * registers keep their own export buttons; the month-end situation page and its export are unchanged.
 * Authorization is finance.export only (the page exists to export); the situation part additionally needs
 * finance.monthly_situation.export and the invoice register part finance.view, exactly like their own routes.
 */
class FinanceAccountingPackageController extends Controller
{
    public function index(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceCustomerMovementRegister $register, FinanceAccountingDocumentSelector $documents): Response
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);
        [$period, $store] = $this->scope($request, $organization, $guard);
        $totals = $register->totals($organization, $period, $store);
        $selection = $documents->select($organization, $period, $store);
        $user = $request->user();

        return Inertia::render('Finance/AccountingPackage', [
            'organization' => $organization->only(['id', 'name']),
            'period' => $period->month,
            'periodLabel' => $period->label(),
            'storeId' => $store?->id,
            'stores' => Store::query()->where('organization_id', $organization->getKey())->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code'])->toArray(),
            'summary' => ['gross' => $totals['gross'], 'refunds' => $totals['refunds'], 'net' => $totals['net'], 'in_count' => $totals['in_count'], 'out_count' => $totals['out_count']],
            'documents' => [
                'invoices_issued' => collect($selection['scopes'])->filter(fn ($v, $k) => $v === 'issued' && str_starts_with($k, 'invoice:'))->count(),
                'credit_notes_issued' => collect($selection['scopes'])->filter(fn ($v, $k) => $v === 'issued' && str_starts_with($k, 'credit_note:'))->count(),
                'referenced' => collect($selection['scopes'])->filter(fn ($v) => $v === 'referenced')->count(),
            ],
            'can' => [
                'situation' => $user->hasPermission($organization, 'finance.monthly_situation.export'),
                'registers' => $user->hasPermission($organization, 'finance.view'),
                'payments' => $user->hasPermission($organization, 'financial_accounts.view'),
                // PUR-08 P8-10: the supplier parts need the supplier-invoice reports (live only).
                'purchases' => ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organization, 'supplier_invoices.view'),
                // INV-02: the frozen inventory closing (live only, period and valuation permissions).
                'inventoryClosing' => app(InventoryAccountantParts::class)->allowed($user, $organization),
            ],
        ]);
    }

    /** Personalized package: only the checked parts, in one ZIP (same generators as the standalone exports). */
    public function export(Request $request, ActiveTenantContext $context, FinanceAccessGuard $guard, FinanceCaEncaisseFullPackageExport $package, FinanceMonthlySituationExcelExport $situation, FinanceInvoiceRegisterExcelExport $register, SupplierAccountantParts $supplierParts, InventoryAccountantParts $inventoryParts): BinaryFileResponse
    {
        $organization = $context->organizationOrFail();
        $guard->authorizeExport($request->user(), $organization);
        $data = $request->validate(['parts' => ['required', 'array', 'min:1'], 'parts.*' => ['string', Rule::in(FinanceCaEncaisseFullPackageExport::PARTS)]]);
        $parts = array_values(array_unique($data['parts']));
        [$period, $store] = $this->scope($request, $organization, $guard);

        if (in_array('situation', $parts, true)) {
            $guard->authorizeMonthlySituationExport($request->user(), $organization);
        }
        if (in_array('invoice_register', $parts, true)) {
            $guard->authorizeView($request->user(), $organization);
        }
        $supplierParts->authorize($request->user(), $organization, $parts);
        $inventoryParts->authorize($request->user(), $organization, $parts);
        $user = $request->user();

        $extra = function (array $selected) use ($organization, $period, $store, $situation, $register, $supplierParts, $inventoryParts, $user): array {
            $files = $supplierParts->files($user, $organization, $period, $store, $selected)
                + $inventoryParts->files($user, $organization, $period, $selected);
            if (in_array('situation', $selected, true)) {
                $files['Situation_fin_de_mois_'.$period->month.'.xlsx'] = $situation->build($organization, $period, $store, ['month' => $period->month]);
            }
            if (in_array('invoice_register', $selected, true)) {
                [$filters] = InvoiceRegisterFilters::fromInput($period, $store, []);
                try {
                    $built = $register->build($organization, $filters);
                    $files['Registre_factures_'.$period->month.'.xlsx'] = (string) file_get_contents($built['path']);
                    @unlink($built['path']);
                } catch (HttpException $e) {
                    // The standalone register refuses an empty selection (422). In a package that must never break the other
                    // parts: the absence is documented explicitly instead.
                    if ($e->getStatusCode() !== 422) {
                        throw $e;
                    }
                    $files['Registre_factures_'.$period->month.'_VIDE.txt'] = 'Aucune facture émise pour '.$period->month.($store ? ' — '.$store->name : ' — tous les magasins')."
Le registre de facturation est vide pour ce périmètre ; aucun document n'a été créé.
";
                }
            }

            return $files;
        };

        $result = $package->build($organization, $period, $store, $parts, $extra, $guard->mayExportDisbursements($request->user(), $organization));

        return response()->download($result['path'], 'Dossier_comptable_personnalise_'.$period->month.'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    /** @return array{0: FinancePeriod, 1: ?Store} */
    private function scope(Request $request, Organization $organization, FinanceAccessGuard $guard): array
    {
        $request->validate(['month' => ['nullable', 'string', 'date_format:Y-m'], 'store_id' => ['nullable', 'integer']]);
        $month = $request->query('month');
        $period = $month ? FinancePeriod::fromMonth($month) : FinancePeriod::current($organization);

        return [$period, $guard->resolveStore($organization, $request->query('store_id'))];
    }
}
