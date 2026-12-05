<?php

namespace Tests\Feature\Finance;

use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\FinanceInvoiceRegister;
use App\Services\Finance\FinancePeriod;
use App\Services\Finance\InvoiceRegisterFilters;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\InvoiceRegisterTestCase;

/** FC-03.1: the one filtered selection behind the invoice register and its exports. */
class InvoiceRegisterFiltersTest extends InvoiceRegisterTestCase
{
    /**
     * @param  array<string, mixed>  $input
     * @return list<string> the invoice numbers the register page shows for these query parameters
     */
    private function numbers(array $input = []): array
    {
        $props = $this->get(route('finance.clients.invoicing', $input + ['month' => '2026-11', 'store_id' => '']))->assertOk()->viewData('page')['props'];

        return array_column($props['invoices']['data'], 'invoice_number');
    }

    public function test_search_covers_full_and_partial_numbers_customer_and_company_literally(): void
    {
        $this->invoice(['invoice_number' => 'FAC-2026-0101', 'customer_name' => 'Yassine Amrani']);
        $this->invoice(['invoice_number' => 'FAC-2026-0202', 'customer_name' => 'Salma', 'customer_company' => 'Atlas Trading']);
        $this->invoice(['invoice_number' => 'FAC-2026-0303', 'customer_name' => '100% Bio', 'customer_company' => null]);

        $this->assertSame(['FAC-2026-0101'], $this->numbers(['search' => 'FAC-2026-0101']));
        $this->assertSame(['FAC-2026-0202'], $this->numbers(['search' => '0202']));
        $this->assertSame(['FAC-2026-0101'], $this->numbers(['search' => 'amrani']));
        $this->assertSame(['FAC-2026-0202'], $this->numbers(['search' => 'Atlas Tra']));
        // Case-insensitive on every engine of the pipeline (this file also runs in the MySQL job).
        $this->assertSame(['FAC-2026-0101'], $this->numbers(['search' => 'AMRANI']));
        $this->assertSame(['FAC-2026-0101'], $this->numbers(['search' => 'fac-2026-0101']));
        $this->assertSame(['FAC-2026-0202'], $this->numbers(['search' => 'atlas TRADING']));
        $this->assertSame(['FAC-2026-0303'], $this->numbers(['search' => '100%']));
        $this->assertSame([], $this->numbers(['search' => '%_%']), 'wildcards are typed text, not patterns');
        $this->assertCount(3, $this->numbers(['search' => '   ']));
    }

    public function test_invoice_date_range_is_inclusive_supports_a_single_day_and_stays_inside_the_month(): void
    {
        $this->invoice(['invoice_number' => 'A', 'invoice_date' => '2026-11-05']);
        $this->invoice(['invoice_number' => 'B', 'invoice_date' => '2026-11-12']);
        $this->invoice(['invoice_number' => 'C', 'invoice_date' => '2026-11-20']);
        $this->invoice(['invoice_number' => 'OCT', 'invoice_date' => '2026-10-31']);

        $this->assertSame(['A', 'B', 'C'], $this->numbers(['date_from' => '2026-11-05', 'date_to' => '2026-11-20']));
        $this->assertSame(['B'], $this->numbers(['date_from' => '2026-11-12', 'date_to' => '2026-11-12']));
        $this->assertSame(['A', 'B', 'C'], $this->numbers(), 'no range, no further restriction');

        // A range left over from another month is dropped by the page (never widening beyond the month)...
        $this->get(route('finance.clients.invoicing', ['month' => '2026-11', 'date_from' => '2026-10-01', 'date_to' => '2026-10-31']))
            ->assertInertia(fn (Assert $page) => $page->where('invoices.total', 3)->where('filters.date_from', null)->where('filters.date_to', null));
        // ...and refused by an export.
        $this->getJson(route('finance.invoices.export.xlsx', ['month' => '2026-11', 'date_from' => '2026-10-01', 'date_to' => '2026-10-31']))
            ->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
    }

    public function test_due_date_range_may_leave_the_issuance_month_and_never_invents_a_missing_due_date(): void
    {
        $this->invoice(['invoice_number' => 'IN', 'due_date' => '2026-12-01']);
        $this->invoice(['invoice_number' => 'EDGE', 'due_date' => '2026-12-15']);
        $this->invoice(['invoice_number' => 'LATER', 'due_date' => '2026-12-16']);
        $this->invoice(['invoice_number' => 'UNDATED', 'due_date' => null]);
        // Due in the range but issued in another month: the issuance month still applies.
        $this->invoice(['invoice_number' => 'OCT', 'invoice_date' => '2026-10-20', 'due_date' => '2026-12-05']);

        $this->assertSame(['IN', 'EDGE'], $this->numbers(['date_type' => 'due', 'date_from' => '2026-12-01', 'date_to' => '2026-12-15']));
        $this->assertSame(['IN', 'EDGE', 'LATER'], $this->numbers(['date_type' => 'due', 'date_from' => '2026-12-01']));
        $this->assertSame(['IN', 'EDGE', 'LATER', 'UNDATED'], $this->numbers(['date_type' => 'due']), 'cleared range restricts nothing');
    }

    public function test_settlement_status_filters_before_pagination_with_the_authoritative_statuses(): void
    {
        $this->invoice(['invoice_number' => 'UNPAID']);
        $partial = $this->invoice(['invoice_number' => 'PARTIAL']);
        $this->pay($partial, '40.0000');
        $paid = $this->invoice(['invoice_number' => 'PAID-1']);
        $this->pay($paid, (string) $paid->total_incl_tax);
        $paid2 = $this->invoice(['invoice_number' => 'PAID-2']);
        $this->pay($paid2, (string) $paid2->total_incl_tax);
        $credited = $this->returnableInvoice('CREDIT');
        $this->creditUnits($credited, '2.0000');
        $mixed = $this->returnableInvoice('MIXED');
        $this->pay($mixed, '120.0000');
        $this->creditUnits($mixed, '1.0000');

        $expected = ['unpaid' => ['UNPAID'], 'partial' => ['PARTIAL'], 'paid' => ['PAID-1', 'PAID-2'], 'settled_by_credit_note' => ['CREDIT'], 'settled_mixed' => ['MIXED']];
        foreach ($expected as $status => $numbers) {
            $this->assertSame($numbers, $this->numbers(['status' => $status]), $status);
        }

        $register = app(FinanceInvoiceRegister::class);
        $filters = new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null, status: 'paid');
        $this->app['request']->query->set('page', 2);
        Paginator::currentPageResolver(fn () => 2);
        $page = $register->paginate($this->org, $filters, perPage: 1);
        $this->assertSame(2, $page->total(), 'the count is the filtered count, not the month count');
        $this->assertSame(2, $page->lastPage());
        $this->assertSame(['PAID-2'], array_column($page->items(), 'invoice_number'));
        $this->assertCount(2, $register->rows($this->org, $filters));
        $this->assertCount(2, $register->ids($this->org, $filters));

        $row = $register->rows($this->org, new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null, status: 'settled_by_credit_note'))->first();
        $this->assertSame('0.0000', $row['paid_amount'], 'a credit note is not a cash payment');
    }

    public function test_page_pagination_keeps_every_filter_and_counts_the_whole_selection(): void
    {
        $first = null;
        for ($i = 1; $i <= 32; $i++) {
            $first ??= $this->invoice(['customer_company' => 'Rif SARL']);
            if ($i > 1) {
                $this->invoice(['customer_company' => 'Rif SARL']);
            }
        }
        $this->invoice(['customer_company' => 'Autre']);

        foreach ([[], ['status' => 'unpaid']] as $extra) {
            $this->get(route('finance.clients.invoicing', $extra + ['month' => '2026-11', 'search' => 'Rif', 'page' => 2]))
                ->assertInertia(fn (Assert $page) => $page->where('invoices.total', 32)->has('invoices.data', 2)->where('counts.invoices', 33)
                    ->where('filters.search', 'Rif')->where('invoices.links.1.url', fn ($url) => str_contains((string) $url, 'search=Rif') && str_contains((string) $url, 'month=2026-11')));
        }
        $this->assertCount(32, app(FinanceInvoiceRegister::class)->ids($this->org, new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null, search: 'Rif')));
    }

    public function test_combined_filters_and_store_scope_within_the_organization_only(): void
    {
        $rabat = $this->createStore($this->org, $this->owner, 'Rabat');
        $this->invoice(['invoice_number' => 'CASA', 'customer_company' => 'Rif', 'due_date' => '2026-12-03']);
        $this->invoice(['invoice_number' => 'RABAT', 'customer_company' => 'Rif', 'due_date' => '2026-12-03'], store: $rabat);
        $this->invoice(['invoice_number' => 'RABAT-LATE', 'customer_company' => 'Rif', 'due_date' => '2027-01-03'], store: $rabat);
        $combined = ['store_id' => $rabat->id, 'search' => 'rif', 'date_type' => 'due', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'status' => 'unpaid'];

        $this->assertSame(['RABAT'], $this->numbers($combined));
        $this->assertSame(['CASA', 'RABAT', 'RABAT-LATE'], $this->numbers(), 'Finance reads every store of the organization');

        // Another tenant: its invoices never appear and its store id is not found.
        $foreignOwner = User::factory()->create();
        $foreign = $this->createOrganization($foreignOwner, 'Foreign');
        $foreignStore = $this->createStore($foreign, $foreignOwner, 'Foreign store');
        DB::table('invoices')->where('invoice_number', 'CASA')->update(['organization_id' => $this->org->id]);
        $this->assertSame([], app(FinanceInvoiceRegister::class)->ids($foreign, new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null)));
        foreach (['finance.clients.invoicing', 'finance.invoices.export.xlsx', 'finance.invoices.export.pdf', 'finance.invoices.export.zip'] as $route) {
            $this->get(route($route, ['month' => '2026-11', 'store_id' => $foreignStore->id]))->assertNotFound();
        }
        $this->activate($foreignOwner, $foreign, $foreignStore);
        $this->actingAs($foreignOwner)->getJson(route('finance.invoices.export.zip', ['month' => '2026-11']))->assertUnprocessable();
    }

    public function test_only_effective_issued_production_invoices_belong_to_the_register(): void
    {
        $this->invoice(['invoice_number' => 'KEEP']);
        foreach (['draft', 'cancelled', 'superseded'] as $status) {
            $this->invoice(['invoice_number' => strtoupper($status), 'status' => $status]);
        }
        $test = $this->invoice(['invoice_number' => 'SANDBOX']);
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $sandboxId = DB::table('sandboxes')->where('organization_id', $this->org->id)->value('id');
        foreach (['finance.invoices.export.xlsx', 'finance.invoices.export.pdf', 'finance.invoices.export.zip'] as $route) {
            $this->assertNotSame(200, $this->get(route($route, ['month' => '2026-11']))->getStatusCode(), $route.' must not export in Test Mode');
        }
        $this->post('/test-mode/leave')->assertRedirect();
        DB::table('invoices')->where('id', $test->id)->update(['sandbox_id' => $sandboxId]);

        $this->assertSame(['KEEP'], $this->numbers());
        $this->assertSame(1, count(app(FinanceInvoiceRegister::class)->ids($this->org, new InvoiceRegisterFilters(FinancePeriod::fromMonth('2026-11'), null))));
        $this->assertSame(1, Invoice::query()->where('organization_id', $this->org->id)->where('status', 'issued')->count());
    }

    public function test_unusable_values_are_ignored_by_the_page_and_refused_by_every_export(): void
    {
        $this->invoice();
        $bad = [
            'status' => ['status' => 'cancelled'], 'date_type' => ['date_type' => 'payment'], 'date_from' => ['date_from' => '2026-02-30'],
            'date_to' => ['date_from' => '2026-11-20', 'date_to' => '2026-11-01'], 'search' => ['search' => str_repeat('a', 101)],
        ];
        foreach ($bad as $field => $query) {
            $this->get(route('finance.clients.invoicing', $query + ['month' => '2026-11']))->assertOk()->assertInertia(fn (Assert $page) => $page->where('invoices.total', 1));
            foreach (['xlsx', 'pdf', 'zip'] as $format) {
                $this->getJson(route('finance.invoices.export.'.$format, $query + ['month' => '2026-11']))->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        $this->get(route('finance.clients.invoicing', ['month' => '2026-11', 'search' => ['a']]))->assertOk();
        $this->getJson(route('finance.invoices.export.xlsx', ['month' => '2026-13']))->assertUnprocessable();
        $this->getJson(route('finance.invoices.export.xlsx', ['month' => '2026-11', 'store_id' => 'abc']))->assertUnprocessable();
    }

    public function test_exports_need_finance_view_and_finance_export_and_the_page_says_so(): void
    {
        $this->recordPdfRendering();
        $this->invoice();
        $this->actingAs($this->member(['finance.view']));
        $this->get(route('finance.clients.invoicing'))->assertInertia(fn (Assert $page) => $page->where('can.export', false));
        foreach (['xlsx', 'pdf', 'zip'] as $format) {
            $this->get(route('finance.invoices.export.'.$format, ['month' => '2026-11']))->assertForbidden();
        }
        $this->actingAs($this->member(['finance.export']));
        foreach (['xlsx', 'pdf', 'zip'] as $format) {
            $this->get(route('finance.invoices.export.'.$format, ['month' => '2026-11']))->assertForbidden();
        }
        $this->actingAs($this->member(['finance.view', 'finance.export']));
        $this->get(route('finance.clients.invoicing'))->assertInertia(fn (Assert $page) => $page->where('can.export', true)->has('pdfLayout.columns', 12));
        foreach (['xlsx', 'pdf', 'zip'] as $format) {
            $this->get(route('finance.invoices.export.'.$format, ['month' => '2026-11']))->assertOk();
        }
        $this->assertSame(3, DB::table('audit_logs')->where('event', 'finance_clients.invoice_register_exported')->where('organization_id', $this->org->id)->count());
    }
}
