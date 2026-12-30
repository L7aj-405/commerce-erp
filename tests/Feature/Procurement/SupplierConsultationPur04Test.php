<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\Consultations\AwardSupplierConsultationAction;
use App\Actions\Procurement\Consultations\RecordSupplierQuotationAction;
use App\Actions\Procurement\Consultations\SaveSupplierConsultationAction;
use App\Actions\Procurement\Consultations\TransitionSupplierConsultationAction;
use App\Actions\Procurement\CreatePurchaseRequestAction;
use App\Actions\Procurement\UpdatePurchaseOrderDraftAction;
use App\Enums\PurchaseRequestStatus;
use App\Enums\SupplierConsultationStatus;
use App\Enums\SupplierQuotationStatus;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Models\SupplierQuotation;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\QuotationTestCase;

/** PUR-04 T02/T03 (R-07, R-24, Q-04-1, Q-04-4): consultations, immutable answers, award per article, conversion. */
class SupplierConsultationPur04Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    private Warehouse $warehouse;

    private Supplier $mifa;

    private Supplier $sono;

    private ProductVariant $cable;

    private ProductVariant $mixer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00'));
        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->organization, $this->owner);
        $this->warehouse = $this->createWarehouse($this->organization);
        $this->activate($this->owner, $this->organization, $this->store);
        $this->cable = $this->createProduct($this->organization, 'Câble XLR', 'XLR-10')->variants->firstOrFail();
        $this->mixer = $this->createProduct($this->organization, 'Table de mixage', 'MIX-8')->variants->firstOrFail();
        $this->mifa = $this->supplier('MIFA');
        $this->sono = $this->supplier('Sono Pro');
    }

    public function test_answers_are_compared_awarded_per_article_and_converted_once_into_one_draft_per_supplier(): void
    {
        $consultation = $this->sentConsultation();
        [$cableLine, $mixerLine] = $consultation->lines->sortBy('position')->values()->all();
        $mifaAnswer = $this->answer($consultation, $this->mifa, [[$cableLine->id, '12.5000'], [$mixerLine->id, '900']], ['lead_time_days' => 5, 'freight_ht' => '30']);
        $sonoAnswer = $this->answer($consultation, $this->sono, [[$cableLine->id, '11'], [$mixerLine->id, '950']]);

        $award = app(AwardSupplierConsultationAction::class);
        $award->award($this->owner, $consultation, [
            ['supplier_consultation_line_id' => $cableLine->id, 'supplier_quotation_line_id' => $sonoAnswer->lines->firstWhere('supplier_consultation_line_id', $cableLine->id)->id],
            ['supplier_consultation_line_id' => $mixerLine->id, 'supplier_quotation_line_id' => $mifaAnswer->lines->firstWhere('supplier_consultation_line_id', $mixerLine->id)->id],
        ]);
        $this->assertSame(SupplierQuotationStatus::Accepted, $mifaAnswer->refresh()->status);
        $this->assertSame(SupplierQuotationStatus::Accepted, $sonoAnswer->refresh()->status);

        $orders = $award->convert($this->owner, $consultation->refresh());
        $this->assertCount(2, $orders);
        $mifaOrder = $orders->firstWhere('supplier_id', $this->mifa->id)->load('lines');
        $line = $mifaOrder->lines->sole();
        $this->assertSame($this->mixer->id, $line->product_variant_id);
        $this->assertSame('900.0000', (string) $line->unit_price);
        $this->assertSame('quotation', $line->price_source);
        $this->assertSame($mifaAnswer->lines->firstWhere('supplier_consultation_line_id', $mixerLine->id)->id, $line->supplier_quotation_line_id);
        $this->assertSame('30.0000', (string) $mifaOrder->freight_ht);
        $this->assertSame('2027-01-02', $mifaOrder->expected_delivery_date->toDateString());
        $this->assertSame('11.0000', (string) $orders->firstWhere('supplier_id', $this->sono->id)->lines->sole()->unit_price);
        $this->assertSame(SupplierConsultationStatus::Closed, $consultation->refresh()->status);

        $this->assertCount(0, $award->convert($this->owner, $consultation->refresh()), 'a repeat creates nothing');
        $this->assertSame(2, PurchaseOrder::query()->where('organization_id', $this->organization->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('organization_id', $this->organization->id)->where('event', 'supplier_consultation.converted')->count());

        $this->expectException(ValidationException::class);
        $award->award($this->owner, $consultation->refresh(), [['supplier_consultation_line_id' => $mixerLine->id, 'supplier_quotation_line_id' => null]]);
    }

    public function test_a_new_answer_supersedes_the_previous_one_which_can_no_longer_be_awarded(): void
    {
        $consultation = $this->sentConsultation();
        $cableLine = $consultation->lines->firstWhere('product_variant_id', $this->cable->id);
        $first = $this->answer($consultation, $this->mifa, [[$cableLine->id, '12']]);
        $second = $this->answer($consultation, $this->mifa, [[$cableLine->id, '10']]);

        $this->assertSame(SupplierQuotationStatus::Superseded, $first->refresh()->status);
        $this->assertSame($first->id, $second->supersedes_quotation_id);
        $this->assertSame('12.0000', (string) $first->lines->sole()->unit_price, 'the recorded answer is kept unchanged');

        $this->expectException(ValidationException::class);
        app(AwardSupplierConsultationAction::class)->award($this->owner, $consultation, [
            ['supplier_consultation_line_id' => $cableLine->id, 'supplier_quotation_line_id' => $first->lines->sole()->id],
        ]);
    }

    public function test_expired_unpriced_and_other_currency_answers_are_refused(): void
    {
        $consultation = $this->sentConsultation();
        $cableLine = $consultation->lines->firstWhere('product_variant_id', $this->cable->id);
        $mixerLine = $consultation->lines->firstWhere('product_variant_id', $this->mixer->id);
        $expired = $this->answer($consultation, $this->mifa, [[$cableLine->id, '12']], ['received_on' => '2026-12-20', 'valid_until' => '2026-12-27']);
        $refused = fn (callable $call) => $this->assertThrows($call, ValidationException::class);

        $refused(fn () => app(AwardSupplierConsultationAction::class)->award($this->owner, $consultation, [
            ['supplier_consultation_line_id' => $cableLine->id, 'supplier_quotation_line_id' => $expired->lines->sole()->id]]));
        $unavailable = app(RecordSupplierQuotationAction::class)->execute($this->owner, $consultation, ['supplier_id' => $this->sono->id,
            'lines' => [['supplier_consultation_line_id' => $mixerLine->id, 'available' => false]]]);
        $refused(fn () => app(AwardSupplierConsultationAction::class)->award($this->owner, $consultation, [
            ['supplier_consultation_line_id' => $mixerLine->id, 'supplier_quotation_line_id' => $unavailable->lines->sole()->id]]));
        $refused(fn () => app(RecordSupplierQuotationAction::class)->execute($this->owner, $consultation, ['supplier_id' => $this->sono->id,
            'received_on' => '2026-12-29', 'lines' => [['supplier_consultation_line_id' => $cableLine->id, 'unit_price' => '1']]]));

        $euro = $this->supplier('Euro Audio', 'EUR');
        $answer = $this->answer($consultation, $euro, [[$cableLine->id, '9']]);
        app(AwardSupplierConsultationAction::class)->award($this->owner, $consultation, [
            ['supplier_consultation_line_id' => $cableLine->id, 'supplier_quotation_line_id' => $answer->lines->sole()->id]]);
        $refused(fn () => app(AwardSupplierConsultationAction::class)->convert($this->owner, $consultation->refresh()));
        $this->assertSame(0, PurchaseOrder::query()->where('organization_id', $this->organization->id)->count());
    }

    public function test_purchase_request_lines_are_linked_and_the_request_converted(): void
    {
        $request = app(CreatePurchaseRequestAction::class)->execute($this->owner, $this->organization, ['store_id' => $this->store->id,
            'lines' => [['product_variant_id' => $this->cable->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => '40']]]);
        $requestLine = $request->lines->sole();
        $consultation = $this->sentConsultation([['product_variant_id' => $this->cable->id, 'quantity' => '40', 'purchase_request_line_id' => $requestLine->id]]);
        $answer = $this->answer($consultation, $this->mifa, [[$consultation->lines->sole()->id, '12']]);
        $award = app(AwardSupplierConsultationAction::class);
        $award->award($this->owner, $consultation, [['supplier_consultation_line_id' => $consultation->lines->sole()->id, 'supplier_quotation_line_id' => $answer->lines->sole()->id]]);
        $order = $award->convert($this->owner, $consultation->refresh())->sole();

        $this->assertSame($order->lines()->sole()->id, $requestLine->refresh()->purchase_order_line_id);
        $this->assertSame(PurchaseRequestStatus::Converted, $request->refresh()->status);
        $this->assertThrows(fn () => app(TransitionSupplierConsultationAction::class)->cancel($this->owner, $consultation->refresh(), 'erreur'), ValidationException::class);
    }

    public function test_a_draft_edit_keeps_the_quotation_source_while_the_price_is_unchanged(): void
    {
        $consultation = $this->sentConsultation([['product_variant_id' => $this->cable->id, 'quantity' => '10']]);
        $answer = $this->answer($consultation, $this->mifa, [[$consultation->lines->sole()->id, '12']]);
        $award = app(AwardSupplierConsultationAction::class);
        $award->award($this->owner, $consultation, [['supplier_consultation_line_id' => $consultation->lines->sole()->id, 'supplier_quotation_line_id' => $answer->lines->sole()->id]]);
        $order = $award->convert($this->owner, $consultation->refresh())->sole()->load('lines');
        $line = $order->lines->sole();
        $payload = fn (string $quantity, string $price) => ['supplier_id' => $this->mifa->id, 'expected_updated_at' => $order->refresh()->updated_at->toIso8601String(),
            'lines' => [['id' => $line->id, 'product_variant_id' => $this->cable->id, 'demand_type' => 'stock', 'quantity' => $quantity, 'unit_price' => $price]]];

        app(UpdatePurchaseOrderDraftAction::class)->execute($this->owner, $order, $payload('15', '12'));
        $this->assertSame('quotation', $line->refresh()->price_source);
        $this->assertSame($answer->lines->sole()->id, $line->supplier_quotation_line_id);

        app(UpdatePurchaseOrderDraftAction::class)->execute($this->owner, $order->refresh(), $payload('15', '11'));
        $this->assertSame('manual', $line->refresh()->price_source);
    }

    public function test_access_needs_the_permission_and_the_consultation_store(): void
    {
        $buyer = User::factory()->create();
        $this->addOrganizationMember($this->organization, $buyer, ['procurement.view']);
        $this->addStoreMember($this->store, $buyer);
        $this->activate($buyer, $this->organization, $this->store);
        $this->assertThrows(fn () => app(SaveSupplierConsultationAction::class)->execute($buyer, $this->organization, null, $this->draftData()), HttpException::class);

        $consultation = $this->sentConsultation();
        $other = $this->createStore($this->organization, $this->owner, 'Annexe');
        $this->activate($this->owner, $this->organization, $other);
        $this->assertThrows(fn () => app(TransitionSupplierConsultationAction::class)->close($this->owner, $consultation), HttpException::class);
    }

    /** @param list<array<string, mixed>>|null $lines */
    private function sentConsultation(?array $lines = null): SupplierConsultation
    {
        $consultation = app(SaveSupplierConsultationAction::class)->execute($this->owner, $this->organization, null, $this->draftData($lines));
        $this->assertSame(SupplierConsultationStatus::Draft, $consultation->status);
        $this->assertStringStartsWith('CF-', $consultation->consultation_number);

        return app(TransitionSupplierConsultationAction::class)->send($this->owner, $consultation)->load('lines');
    }

    /** @param list<array<string, mixed>>|null $lines @return array<string, mixed> */
    private function draftData(?array $lines = null): array
    {
        return ['store_id' => $this->store->id, 'currency_code' => 'MAD', 'reply_by' => '2027-01-05', 'supplier_ids' => [$this->mifa->id, $this->sono->id],
            'lines' => $lines ?? [['product_variant_id' => $this->cable->id, 'quantity' => '50'], ['product_variant_id' => $this->mixer->id, 'quantity' => '2']]];
    }

    /** @param list<array{int, string}> $prices @param array<string, mixed> $extra */
    private function answer(SupplierConsultation $consultation, Supplier $supplier, array $prices, array $extra = []): SupplierQuotation
    {
        return app(RecordSupplierQuotationAction::class)->execute($this->owner, $consultation, [
            'supplier_id' => $supplier->id, ...$extra,
            'lines' => array_map(fn (array $row) => ['supplier_consultation_line_id' => $row[0], 'unit_price' => $row[1], 'tax_rate' => '20'], $prices),
        ])->load('lines');
    }

    private function supplier(string $name, string $currency = 'MAD'): Supplier
    {
        $supplier = new Supplier;
        $supplier->forceFill(['organization_id' => $this->organization->id, 'name' => $name, 'active' => true, 'default_currency_code' => $currency])->save();

        return $supplier;
    }
}
