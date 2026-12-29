<?php

namespace Tests\Feature\Finance;

use App\Actions\Procurement\Returns\AllocateSupplierCreditAction;
use App\Actions\SupplierInvoices\SaveSupplierInvoiceDraftAction;
use App\Enums\SupplierCreditNoteStatus;
use App\Mail\SupplierCreditNoteDocumentMail;
use App\Mail\SupplierInvoiceDocumentMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Procurement\Pur07TestCase;

/**
 * Block C: the supplier credit-note fiche PDF, the activation gating of credit notes, and e-mailing the supplier fiches.
 */
class SupplierDocumentsBlockCTest extends Pur07TestCase
{
    public function test_the_credit_note_fiche_is_a_pdf_for_a_viewer_of_the_organization_only(): void
    {
        $note = $this->approvedCredit('50');
        $url = route('finance.supplier-credit-notes.pdf', $note->id);

        $this->actingAs($this->owner)->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->member(['suppliers.view']))->get($url)->assertForbidden();

        $other = User::factory()->create();
        $organization = $this->createOrganization($other, 'Autre');
        $this->activate($other, $organization, $this->createStore($organization, $other));
        $this->actingAs($other)->get($url)->assertNotFound();
    }

    public function test_the_credit_note_fiche_stays_available_when_supplier_invoices_are_disabled(): void
    {
        $note = $this->approvedCredit('50');
        $this->disableSupplierInvoices();

        $this->actingAs($this->owner)->get(route('finance.supplier-credit-notes.pdf', $note->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_disabled_supplier_invoices_refuse_new_and_approved_credit_notes(): void
    {
        $draft = $this->draftNote([$this->otherLine('50')]);
        $this->disableSupplierInvoices();

        $this->assertRefused(fn () => $this->draftNote([$this->otherLine('10')]), 'supplier_id');
        try {
            $this->approveNote($draft);
            $this->fail('Approval must be refused while supplier invoices are disabled.');
        } catch (ValidationException) {
            $this->assertSame(SupplierCreditNoteStatus::Draft, $draft->fresh()->status);
        }
        $this->assertDatabaseCount('supplier_credit_notes', 1);
        $this->actingAs($this->owner)->get(route('finance.supplier-credit-notes.create'))->assertNotFound();
    }

    public function test_disabled_supplier_invoices_keep_existing_credit_notes_usable(): void
    {
        $obligation = $this->obligationOf($this->approvedInvoice($this->received('10'), '10'));
        $allocatable = $this->approvedCredit('50');
        $voidable = $this->approvedCredit('20');
        $this->disableSupplierInvoices();

        app(AllocateSupplierCreditAction::class)->allocate($this->owner, $allocatable->fresh(), [['obligation_id' => $obligation->id, 'amount' => '50']]);
        $this->voidNote($voidable);

        $this->assertDatabaseCount('supplier_credit_allocations', 1);
        $this->assertSame(SupplierCreditNoteStatus::Void, $voidable->fresh()->status);
        $this->actingAs($this->owner)->get(route('finance.supplier-credit-notes.show', $allocatable->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Finance/SupplierCreditNotes/Show', false)
                ->where('can.edit', false)->where('can.approve', false));
    }

    public function test_an_approved_invoice_fiche_is_sent_once_and_logged(): void
    {
        Mail::fake();
        $this->configureOrganizationMail($this->organization);
        $invoice = $this->approvedInvoice($this->received('10'), '10');

        $this->actingAs($this->owner)->post(route('finance.supplier-invoices.send', $invoice->id), $this->recipients())
            ->assertSessionHasNoErrors()->assertRedirect();

        Mail::assertSent(SupplierInvoiceDocumentMail::class, 1);
        $this->assertDatabaseHas('supplier_communications', ['organization_id' => $this->organization->id,
            'document_type' => 'supplier_invoice', 'document_id' => $invoice->id, 'status' => 'sent']);
    }

    public function test_an_approved_credit_note_fiche_is_sent_even_when_supplier_invoices_are_disabled(): void
    {
        Mail::fake();
        $this->configureOrganizationMail($this->organization);
        $note = $this->approvedCredit('50');
        $this->disableSupplierInvoices();

        $this->actingAs($this->owner)->post(route('finance.supplier-credit-notes.send', $note->id), $this->recipients())
            ->assertSessionHasNoErrors()->assertRedirect();

        Mail::assertSent(SupplierCreditNoteDocumentMail::class, 1);
        $this->assertDatabaseHas('supplier_communications', ['organization_id' => $this->organization->id,
            'document_type' => 'supplier_credit_note', 'document_id' => $note->id, 'status' => 'sent']);
    }

    public function test_a_draft_fiche_is_never_sent(): void
    {
        Mail::fake();
        $this->configureOrganizationMail($this->organization);
        $po = $this->received('10');
        $invoice = app(SaveSupplierInvoiceDraftAction::class)->execute($this->owner, $this->organization, [
            'store_id' => $this->store->id, 'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id,
            'invoice_number' => 'F-DRAFT', 'invoice_date' => self::TODAY, 'currency_code' => 'MAD',
            'lines' => [['cost_nature' => 'inventory', 'description' => 'Câble', 'quantity' => '10', 'unit_price_ht' => '100',
                'tax_rate_id' => $this->tax->id, 'purchase_order_line_id' => $po->lines->sole()->id]],
        ])['invoice'];
        $note = $this->draftNote([$this->otherLine('50')]);

        $this->actingAs($this->owner)->post(route('finance.supplier-invoices.send', $invoice->id), $this->recipients())
            ->assertSessionHasErrors('email');
        $this->actingAs($this->owner)->post(route('finance.supplier-credit-notes.send', $note->id), $this->recipients())
            ->assertSessionHasErrors('email');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('supplier_communications', 0);
    }

    public function test_a_member_without_the_manage_permission_cannot_send(): void
    {
        Mail::fake();
        $this->configureOrganizationMail($this->organization);
        $invoice = $this->approvedInvoice($this->received('10'), '10');
        $note = $this->approvedCredit('50');
        $viewer = $this->member(['supplier_invoices.view']);

        $this->actingAs($viewer)->post(route('finance.supplier-invoices.send', $invoice->id), $this->recipients())->assertForbidden();
        $this->actingAs($viewer)->post(route('finance.supplier-credit-notes.send', $note->id), $this->recipients())->assertForbidden();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('supplier_communications', 0);
    }

    private function disableSupplierInvoices(): void
    {
        $this->organization->forceFill(['supplier_invoices_enabled' => false])->save();
    }

    /** @return array<string, mixed> */
    private function recipients(): array
    {
        return ['to' => [['email' => 'fournisseur@example.test']]];
    }

    /** A member of the first store only. @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, roleName: 'Rôle '.Str::random(6));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }
}
