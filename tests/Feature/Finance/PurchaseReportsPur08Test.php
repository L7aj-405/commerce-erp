<?php

namespace Tests\Feature\Finance;

use App\Actions\Finance\RecordFinanceOutgoingPaymentAction;
use App\Actions\Finance\Suppliers\ManageSupplierAdvanceAction;
use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\SupplierInvoices\ApproveSupplierInvoiceAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Actions\SupplierInvoices\VoidSupplierInvoiceAction;
use App\Models\FinanceObligation;
use App\Models\FinanceOutgoingPayment;
use App\Models\FinancialAccount;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceAttachment;
use App\Models\User;
use App\Services\Exports\ExportReportRegistry;
use App\Services\Finance\FinanceObligationCalculator;
use App\Services\SupplierInvoices\SupplierInvoiceWarnings;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Procurement\Pur07TestCase;
use ZipArchive;

/**
 * PUR-08 T03: the six supplier financial exports, on data built by the real actions.
 *
 * November: invoice A (1 200, two installments of 400 and 800), cash payment 200. December: credit note 240 allocated to
 * A, invoice B (600) approved then voided, advance 500 of which 300 allocated to A. A still owes 460, 200 stays in the
 * advance, the supplier balance is 260.
 */
class PurchaseReportsPur08Test extends Pur07TestCase
{
    private const REPORTS = ['purchase_journal', 'purchase_vat', 'supplier_ledger', 'supplier_invoices', 'supplier_installment_plans', 'supplier_aging'];

    private const NOW = '2026-12-28';

    private FinancialAccount $bank;

    private SupplierInvoice $invoiceA;

    private SupplierInvoice $invoiceB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->actingAs($this->owner);
        $this->bank = new FinancialAccount;
        $this->bank->forceFill(['organization_id' => $this->organization->id, 'name' => 'Banque', 'code' => 'BQ1', 'type' => 'bank',
            'status' => 'active', 'currency_code' => 'MAD', 'accepted_methods' => ['bank_transfer']])->save();
        $this->scenario();
    }

    public function test_the_journal_signs_documents_and_shows_a_void_as_a_reversal(): void
    {
        $december = $this->cells('purchase_journal', ['from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->assertSame(['Facture', 'Avoir', 'Annulation facture'], array_column($december, 'type'));
        $this->assertSame(['2026-12-05', '2026-12-05', '2026-12-08'], array_column($december, 'date'));
        $this->assertSame(['600.0000', '-240.0000', '-600.0000'], array_column($december, 'ttc'));
        $this->assertSame(['500.0000', '-200.0000', '-500.0000'], array_column($december, 'ht'));
        $this->assertSame(array_column($december, 'ttc'), array_column($december, 'base_ttc'));
        // The void does not rewrite the period in which the invoice was recorded.
        $before = $this->cells('purchase_journal', ['from' => '2026-12-01', 'to' => '2026-12-07']);
        $this->assertSame(['Facture', 'Avoir'], array_column($before, 'type'));
        $this->assertSame(['1200.0000'], array_column($this->cells('purchase_journal', ['from' => '2026-11-01', 'to' => '2026-11-30']), 'ttc'));
    }

    public function test_purchase_vat_is_grouped_by_rate_with_the_journal_signs(): void
    {
        $november = $this->cells('purchase_vat', ['from' => '2026-11-01', 'to' => '2026-11-30']);
        $december = $this->cells('purchase_vat', ['from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->assertSame([['rate' => '20 %', 'currency' => 'MAD', 'base_ht' => '1000.0000', 'tva' => '200.0000', 'documents' => 1]], $november);
        $this->assertSame([['rate' => '20 %', 'currency' => 'MAD', 'base_ht' => '-200.0000', 'tva' => '-40.0000', 'documents' => 2]], $december);
    }

    public function test_the_ledger_closing_of_a_period_is_the_opening_of_the_next(): void
    {
        $november = $this->cells('supplier_ledger', ['supplier_id' => (string) $this->supplier->id, 'from' => '2026-11-01', 'to' => '2026-11-30']);
        $december = $this->cells('supplier_ledger', ['from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->assertSame(['Solde d’ouverture', 'Facture', 'Règlement', 'Solde de clôture'], array_column($november, 'kind'));
        $this->assertSame('0.0000', $november[0]['balance']);
        $this->assertSame('1000.0000', $november[3]['balance']);
        $this->assertSame($november[3]['balance'], $december[0]['balance']);
        // Chronological: invoice and credit note on 12-05, the void on 12-08, the advance on 12-10.
        $this->assertSame(['Solde d’ouverture', 'Facture', 'Avoir', 'Annulation facture', 'Avance', 'Solde de clôture'], array_column($december, 'kind'));
        $this->assertSame('260.0000', $december[array_key_last($december)]['balance']);
    }

    public function test_aging_buckets_and_today_open_total_match_the_obligations(): void
    {
        $today = $this->cells('supplier_aging', [])[0];

        $this->assertSame(['200.0000', '260.0000'], [$today['d31_60'], $today['current']]);
        $this->assertSame(['460.0000', '200.0000', '0.0000', '260.0000'], [$today['open'], $today['advances'], $today['credits'], $today['net']]);

        $expected = '0.0000';
        foreach (FinanceObligation::query()->where('organization_id', $this->organization->id)->where('supplier_id', $this->supplier->id)->get() as $obligation) {
            $values = app(FinanceObligationCalculator::class)->values($obligation, Carbon::parse(self::NOW));
            $expected = Decimal::add($expected, $values['remaining']);
        }
        $this->assertSame($expected, $today['open']);

        // As of the end of November: the whole invoice less the cash payment, as the ledger closes.
        $november = $this->cells('supplier_aging', ['as_of' => '2026-11-30'])[0];
        $this->assertSame(['1000.0000', '0.0000', '1000.0000'], [$november['open'], $november['advances'], $november['net']]);
    }

    public function test_the_register_and_the_schedule_show_cash_credit_and_remaining(): void
    {
        $invoices = $this->cells('supplier_invoices', ['from' => '2026-11-01', 'to' => '2026-12-31']);

        $this->assertSame([$this->invoiceA->internal_number, $this->invoiceB->internal_number], array_column($invoices, 'number'));
        $this->assertSame(['Approuvée', 'Annulée'], array_column($invoices, 'status'));
        $this->assertSame(['500.0000', '240.0000', '460.0000'], [$invoices[0]['paid'], $invoices[0]['credited'], $invoices[0]['remaining']]);
        $this->assertSame('0.0000', $invoices[1]['remaining']);

        $schedule = $this->cells('supplier_installment_plans', []);
        $this->assertSame(['En retard', 'Annulée', 'Partiellement payée'], array_column($schedule, 'status'));
        $this->assertSame(['200.0000', '0.0000', '260.0000'], array_column($schedule, 'remaining'));
        $this->assertSame(['0.0000', '0.0000', '240.0000'], array_column($schedule, 'credited'));
        $this->assertCount(1, $this->cells('supplier_installment_plans', ['status' => 'overdue']));
    }

    public function test_every_report_previews_and_downloads_in_both_formats(): void
    {
        foreach (self::REPORTS as $report) {
            $options = $this->getJson("/exports/{$report}/options")->assertOk();
            foreach (['xlsx', 'pdf'] as $format) {
                foreach ($options->json("formats.{$format}.templates") as $template) {
                    $body = ['config' => $template['config'], 'filters' => []];
                    $this->postJson("/exports/{$report}/preview", $body)->assertOk();
                    $this->postJson("/exports/{$report}/download", $body)->assertOk();
                }
            }
        }
    }

    public function test_the_reports_require_their_permissions_and_store_membership(): void
    {
        $documents = ['purchase_journal', 'purchase_vat', 'supplier_invoices'];
        $monthEnd = ['finance.monthly_situation.view', 'finance.monthly_situation.export'];

        $this->actAsMember(['finance.view', 'finance.export', ...$monthEnd], 'Comptable');
        foreach (self::REPORTS as $report) {
            $this->getJson("/exports/{$report}/options")->assertForbidden();
        }

        $this->actAsMember(['supplier_invoices.view'], 'Acheteur');
        foreach (self::REPORTS as $report) {
            $this->getJson("/exports/{$report}/options")->assertStatus(in_array($report, $documents, true) ? 200 : 403);
        }

        $outsider = $this->actAsMember(['supplier_invoices.view', ...$monthEnd], 'Sans magasin', store: false);
        foreach (self::REPORTS as $report) {
            $this->assertSame([], $this->cells($report, [], $outsider), $report);
        }
    }

    public function test_the_accountant_dossier_carries_the_supplier_parts_and_their_permissions(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('sinv/a.pdf', '%PDF-1.4 facture A');
        $attachment = new SupplierInvoiceAttachment;
        $attachment->forceFill(['organization_id' => $this->organization->id, 'supplier_invoice_id' => $this->invoiceA->id, 'disk' => 'local',
            'storage_key' => 'sinv/a.pdf', 'original_name' => 'facture A.pdf', 'mime' => 'application/pdf', 'size_bytes' => 18,
            'sha256' => hash('sha256', '%PDF-1.4 facture A'), 'uploaded_by_user_id' => $this->owner->id])->save();
        $parts = ['purchase_journal', 'purchase_vat', 'supplier_invoice_register', 'supplier_invoice_attachments'];

        $this->get(route('finance.accounting-package', ['month' => '2026-11']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.purchases', true));
        $november = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => $parts]))->assertOk());
        foreach (['Journal_achats_2026-11.xlsx', 'TVA_achats_2026-11.xlsx', 'Registre_factures_fournisseurs_2026-11.xlsx'] as $file) {
            $this->assertContains('Package_CA_2026-11/'.$file, $november, $file);
        }
        $pieces = array_values(array_filter($november, fn (string $name) => str_contains($name, 'Pieces_fournisseurs/')));
        $this->assertCount(1, $pieces);
        $this->assertStringContainsString((string) $this->invoiceA->internal_number, $pieces[0]);

        // An empty month documents each absence and never breaks the package.
        $empty = $this->zipEntries($this->get(route('finance.accounting-package.export', ['month' => '2027-02', 'parts' => $parts]))->assertOk());
        $this->assertContains('Package_CA_2027-02/Journal_achats_2027-02_VIDE.txt', $empty);
        $this->assertContains('Package_CA_2027-02/Pieces_fournisseurs_2027-02_VIDE.txt', $empty);

        // Each supplier part needs the supplier-invoice reports' permission.
        $this->actAsMember(['finance.view', 'finance.export'], 'Comptable');
        $this->flushSession();
        $this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['purchase_journal']]))->assertForbidden();
        $this->get(route('finance.accounting-package.export', ['month' => '2026-11', 'parts' => ['supplier_invoice_attachments']]))->assertForbidden();
    }

    /** @return list<string> */
    private function zipEntries($response): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
        $zip->close();

        return $names;
    }

    private function scenario(): void
    {
        $this->on('2026-11-10');
        $this->invoiceA = $this->invoiceOn('2026-11-10', '10', [
            ['due_date' => '2026-11-15', 'amount' => '400'], ['due_date' => '2027-01-15', 'amount' => '800'],
        ]);
        [$first, $second] = FinanceObligation::query()->withoutGlobalScopes()->where('organization_id', $this->organization->id)
            ->orderBy('due_date')->get()->all();

        $this->on('2026-11-20');
        $this->money('200', [['obligation_id' => $first->id, 'amount' => '200']]);

        $this->on('2026-12-05');
        $note = $this->approveNote($this->draftNote([['kind' => 'other', 'description' => 'Remise', 'quantity' => '1', 'unit_price_ht' => '200', 'tax_rate_percent' => '20']],
            ['credit_note_date' => '2026-12-05']));
        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $note, [['obligation_id' => $second->id, 'amount' => '240']]);
        $this->invoiceB = $this->invoiceOn('2026-12-05', '5', [['due_date' => '2026-12-05', 'amount' => '600']]);

        $this->on('2026-12-08');
        app(VoidSupplierInvoiceAction::class)->execute($this->owner, $this->invoiceB->fresh(), ['reason_code' => 'wrong_data_entry', 'reason' => 'Erreur']);
        $this->invoiceB = $this->invoiceB->fresh();

        $this->on('2026-12-10');
        $advance = $this->money('500', [], ['is_advance' => true, 'supplier_id' => $this->supplier->id]);
        app(ManageSupplierAdvanceAction::class)->allocate($this->owner, $advance, [['obligation_id' => $second->id, 'amount' => '300']]);

        // Queried later than every movement: "today" for the reports.
        $this->on(self::NOW);
    }

    private function on(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 10:00:00'));
    }

    /** @param  list<array{due_date: string, amount: string}>  $installments */
    private function invoiceOn(string $date, string $quantity, array $installments): SupplierInvoice
    {
        $po = $this->received($quantity);
        $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id,
            'invoice_number' => 'P8-'.Str::random(6), 'invoice_date' => $date, 'currency_code' => $po->currency_code,
            'lines' => [['cost_nature' => 'inventory', 'description' => 'Câble', 'quantity' => $quantity, 'unit_price_ht' => '100',
                'tax_rate_id' => $this->tax->id, 'purchase_order_line_id' => $po->lines->sole()->id]],
            'installments' => $installments,
        ])['invoice'];
        $codes = array_values(array_unique(array_column(app(SupplierInvoiceWarnings::class)->forInvoice($invoice->fresh(['installments'])), 'code')));
        app(ApproveSupplierInvoiceAction::class)->execute($this->owner, $invoice->fresh(), [
            'control_total_ttc' => (string) $invoice->total_ttc, 'acknowledge_unmatched' => true, 'match_note' => 'Test', 'acknowledged_warnings' => $codes,
        ]);

        return $invoice->fresh();
    }

    /**
     * A bank payment dated today (the travelled date).
     *
     * @param  list<array{obligation_id: int, amount: string}>  $allocations
     * @param  array<string, mixed>  $extra
     */
    private function money(string $amount, array $allocations, array $extra = []): FinanceOutgoingPayment
    {
        return app(RecordFinanceOutgoingPaymentAction::class)->execute($this->owner, $this->organization, $extra + [
            'store_id' => null, 'financial_account_id' => $this->bank->id, 'supplier_id' => null, 'beneficiary_name' => 'Fournisseur',
            'payment_method' => 'bank_transfer', 'amount' => $amount, 'currency_code' => 'MAD', 'payment_date' => now()->toDateString(),
            'reference' => null, 'notes' => null, 'idempotency_key' => (string) Str::uuid(), 'allocations' => $allocations,
        ]);
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    private function cells(string $key, array $filters, ?User $user = null): array
    {
        $user ??= $this->owner;
        $report = app(ExportReportRegistry::class)->forMember($key, $user, $this->organization);

        return array_column($report->dataset($user, $this->organization, $filters, 1000)->records, 'cells');
    }

    /** @param  list<string>  $permissions */
    private function actAsMember(array $permissions, string $role, bool $store = true): User
    {
        $member = User::factory()->create();
        $this->addOrganizationMember($this->organization, $member, $permissions, roleName: $role);
        if ($store) {
            $this->addStoreMember($this->store, $member);
        }
        $this->activate($member, $this->organization, $store ? $this->store : null);
        $this->actingAs($member);

        return $member;
    }
}
