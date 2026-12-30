<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Returns\CreateCustomerReturnAction;
use App\Actions\Returns\ReceiveCustomerReturnAction;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\OrganizationContact;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommercialFlowTestCase;

/** invoices:source-report: per-organization scoping, exact decimal comparisons, sourced return attribution, read-only. */
class InvoiceSourceReportTest extends CommercialFlowTestCase
{
    public function test_findings_are_reported_per_organization_and_the_filter_keeps_only_the_named_one(): void
    {
        $first = $this->organization;
        $firstLine = $this->unsourcedInvoiceLine();
        $this->useSecondOrganization();
        $second = $this->organization;
        $secondLine = $this->unsourcedInvoiceLine();
        $tables = $this->snapshot();

        $all = $this->report();
        $this->assertFinding($all, 'unsourced_invoice_line', $first->id, $firstLine);
        $this->assertFinding($all, 'unsourced_invoice_line', $second->id, $secondLine);

        $onlyFirst = $this->report($first->id);
        $this->assertFinding($onlyFirst, 'unsourced_invoice_line', $first->id, $firstLine);
        $this->assertNoFinding($onlyFirst, 'unsourced_invoice_line', $second->id, $secondLine);

        $onlySecond = $this->report($second->id);
        $this->assertFinding($onlySecond, 'unsourced_invoice_line', $second->id, $secondLine);
        $this->assertNoFinding($onlySecond, 'unsourced_invoice_line', $first->id, $firstLine);

        $this->assertSame($tables, $this->snapshot(), 'the report is read-only in both modes');
    }

    public function test_source_and_settlement_amounts_are_compared_exactly(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $order = $this->order('10');
        $this->ship($order, '4');
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]]);
        $line = $invoice->lines->first();
        $this->assertSame('4000.0000', (string) $line->total_incl_tax);

        // 3999.7 + 0.3 is exactly the line: a float sum would drift, the decimal sum does not.
        $source = DB::table('invoice_line_sources')->where('organization_id', $this->organization->id)->where('invoice_line_id', $line->id)->sole();
        DB::table('invoice_line_sources')->where('id', $source->id)->update(['total_incl_tax' => '3999.7000']);
        $extra = DB::table('invoice_line_sources')->insertGetId(['organization_id' => $this->organization->id, 'invoice_id' => $invoice->id,
            'invoice_line_id' => $line->id, 'sales_order_id' => $order->id, 'sales_order_line_id' => $source->sales_order_line_id,
            'delivery_note_line_id' => null, 'quantity' => '0.0000', 'total_incl_tax' => '0.3000', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNoFinding($this->report(), 'source_amount_mismatch', $this->organization->id, $line->id);
        DB::table('invoice_line_sources')->where('id', $extra)->update(['total_incl_tax' => '0.3001']);
        $this->assertFinding($this->report(), 'source_amount_mismatch', $this->organization->id, $line->id);
        DB::table('invoice_line_sources')->where('id', $extra)->update(['total_incl_tax' => '0.3000', 'quantity' => '0.0001']);
        $this->assertFinding($this->report(), 'source_amount_mismatch', $this->organization->id, $line->id);
        DB::table('invoice_line_sources')->where('id', $extra)->delete();
        DB::table('invoice_line_sources')->where('id', $source->id)->update(['total_incl_tax' => '4000.0000']);

        // Settlements of one payment against its allocation to the order: equal passes, one ten-thousandth over is flagged.
        $payment = $this->receipt('4000', [[$order, '4000']]);
        DB::table('invoice_settlements')->where('organization_id', $this->organization->id)->where('payment_id', $payment->id)->delete();
        $settlement = fn (string $amount) => DB::table('invoice_settlements')->insertGetId(['organization_id' => $this->organization->id,
            'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'sales_order_id' => $order->id, 'amount' => $amount,
            'effective_date' => '2026-10-29', 'kind' => 'manual', 'reason' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        $settlement('3999.7000');
        $last = $settlement('0.3000');
        $this->assertNoFinding($this->report(), 'settlement_over_payment', $this->organization->id, $payment->id);
        DB::table('invoice_settlements')->where('id', $last)->update(['amount' => '0.3001']);
        $this->assertFinding($this->report(), 'settlement_over_payment', $this->organization->id, $payment->id);

        // Another organization's allocation to the same payment id is never counted.
        $this->assertStringNotContainsString('settlement_over_payment', $this->report($this->organization->id + 1000));
    }

    public function test_a_return_without_invoice_line_within_the_uninvoiced_quantity_is_legitimate(): void
    {
        $this->enableReturns();
        $order = $this->order('10');
        $this->ship($order, '10');
        $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]]);

        // 10 delivered, 4 invoiced: returning 3 of the 6 uninvoiced units needs no invoice line.
        $return = $this->receivedReturn($order, '3');
        $this->assertNull($return->lines->first()->invoice_line_id);
        $this->assertNoFinding($this->report(), 'unattributed_sourced_return', $this->organization->id, $return->lines->first()->id);

        // Once more units come back than were left uninvoiced, the unattributed lines need review.
        $second = $this->receivedReturn($order, '3');
        DB::table('customer_return_lines')->where('organization_id', $this->organization->id)->where('id', $return->lines->first()->id)->update(['quantity' => '6.0000']);
        $this->assertFinding($this->report(), 'unattributed_sourced_return', $this->organization->id, $second->lines->first()->id);
    }

    public function test_a_consolidated_invoice_bills_a_return_whatever_its_primary_order(): void
    {
        $this->enableReturns();
        $first = $this->order('4');
        $this->ship($first, '4');
        $note1 = $this->deliveryNote($first);
        $second = $this->order('6');
        $this->ship($second, '6');
        $note2 = $this->deliveryNote($second);
        $invoice = $this->sourcedInvoice(['delivery_note_ids' => [$note1->id, $note2->id]]);
        $this->assertSame(Invoice::SCOPE_CONSOLIDATED, $invoice->scope);
        $this->assertSame($first->id, (int) $invoice->sales_order_id, 'the invoice header names the first order only');

        $return = $this->receivedReturn($second, '2', $invoice->id);
        $returnLine = $return->lines->first();
        $this->assertNotNull($returnLine->invoice_line_id);
        $this->assertNoFinding($this->report(), 'unattributed_sourced_return', $this->organization->id, $returnLine->id);

        // The second order is fully invoiced through the consolidated invoice: losing the attribution is reported.
        DB::table('customer_return_lines')->where('organization_id', $this->organization->id)->where('id', $returnLine->id)->update(['invoice_line_id' => null]);
        $this->assertFinding($this->report(), 'unattributed_sourced_return', $this->organization->id, $returnLine->id);
    }

    public function test_partial_invoice_quantities_keep_their_decimal_precision_and_zero_lines_are_dropped(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $order = $this->order('10');
        $this->ship($order, '4');
        $line = $order->lines()->first();
        $this->actingAs($this->owner);

        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [
            ['sales_order_line_id' => $line->id, 'quantity' => '0.0000'], ['sales_order_line_id' => $line->id, 'quantity' => '2.5005'],
        ]])->assertRedirect();
        $invoice = Invoice::query()->where('organization_id', $this->organization->id)->where('sales_order_id', $order->id)->sole();
        $this->assertSame(['2.5005'], $invoice->lines->map(fn ($l) => (string) $l->quantity)->all());

        $this->post("/sales/orders/{$order->id}/partial-invoices", ['mode' => 'quantities', 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '0.00001']]])
            ->assertSessionHasErrors('quantity');
    }

    private function unsourcedInvoiceLine(): int
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $order = $this->order('10');
        $this->ship($order, '4');
        $line = $this->sourcedInvoice(['delivery_note_ids' => [$this->deliveryNote($order, '4')->id]])->lines->first();
        DB::table('invoice_line_sources')->where('organization_id', $this->organization->id)->where('invoice_line_id', $line->id)->delete();

        return (int) $line->id;
    }

    /** A second, independent tenant with the same fixture as setUp(); the helpers then act in it. */
    private function useSecondOrganization(): void
    {
        $this->organization = $this->createOrganization($this->owner, 'Second Organization');
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->variant = $this->createProduct($this->organization, 'Enceinte Atlas', 'ATL-10', ['default_sale_price' => '1000.0000'])->variants->first();
        $this->activate($this->owner, $this->organization, $this->store);
        $this->openStock($this->owner, $this->organization, $this->warehouse, $this->variant, '30.0000');
        $this->customer = $this->createCustomer($this->organization, 'Atlas Events SARL', ['type' => 'company', 'company_name' => 'Atlas Events SARL',
            'tax_identifier' => 'ICE-002', 'billing_address' => '12 Bd Zerktouni, Casablanca', 'email' => 'compta2@atlas.test', 'phone' => '0522000001']);
        $contact = new OrganizationContact;
        $contact->forceFill(['organization_id' => $this->organization->id, 'full_name' => 'Amana', 'company_name' => 'Amana', 'contact_type' => OrganizationContact::TYPE_TRANSPORT, 'active' => true])->save();
        $this->carrier = $contact;
        $this->account = null;
    }

    private function enableReturns(): void
    {
        $this->enablePartialDeliveries();
        $this->enablePartialInvoicing();
        $settings = $this->organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 30, 'window_unit' => 'days', 'window_minutes' => 43200, 'allow_partial' => true,
            'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->organization->settings = $settings;
        $this->organization->save();
    }

    private function receivedReturn(SalesOrder $order, string $quantity, ?int $invoiceId = null): CustomerReturn
    {
        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), [[
            'sales_order_line_id' => $order->lines()->first()->id, 'quantity' => $quantity, 'invoice_id' => $invoiceId,
        ]], 'Retour client', 'restock', (string) Str::uuid());

        return app(ReceiveCustomerReturnAction::class)->execute($this->owner, $return)->fresh(['lines']);
    }

    private function report(?int $organizationId = null): string
    {
        $this->assertSame(0, Artisan::call('invoices:source-report', $organizationId === null ? [] : ['--organization' => $organizationId]));

        return Artisan::output();
    }

    private function pattern(string $category, int $organizationId, int $id): string
    {
        return '/\|\s*'.$category.'\s*\|\s*'.$organizationId.'\s*\|\s*'.$id.'\s*\|/';
    }

    private function assertFinding(string $output, string $category, int $organizationId, int $id): void
    {
        $this->assertMatchesRegularExpression($this->pattern($category, $organizationId, $id), $output, "Expected {$category} for org {$organizationId} #{$id}.\n{$output}");
    }

    private function assertNoFinding(string $output, string $category, int $organizationId, int $id): void
    {
        $this->assertDoesNotMatchRegularExpression($this->pattern($category, $organizationId, $id), $output, "Unexpected {$category} for org {$organizationId} #{$id}.\n{$output}");
    }

    /** @return array<string, int> */
    private function snapshot(): array
    {
        return collect(['invoices', 'invoice_lines', 'invoice_line_sources', 'invoice_settlements', 'payment_allocations', 'customer_return_lines'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }
}
