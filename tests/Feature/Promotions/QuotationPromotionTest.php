<?php

namespace Tests\Feature\Promotions;

use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Actions\Quotations\SaveQuotationLineAction;
use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Tests\Support\QuotationTestCase;

/**
 * Devis: a line left at the catalogue price gets the live campaigns; a typed price is negotiated and is
 * not promoted; an issued Devis is never re-evaluated, and converting it keeps the quoted terms.
 */
class QuotationPromotionTest extends QuotationTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private ProductVariant $variant;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->owner, $this->org, $this->store, $this->variant] = $this->quotationCatalogFixture();
        $this->warehouse = $this->createWarehouse($this->org);
        $this->openStock($this->owner, $this->org, $this->warehouse, $this->variant, '50.0000');
    }

    private function campaign(string $value = '10.0000', ?CarbonImmutable $endsAt = null): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = 'Soldes devis';
        $promotion->type = PromotionType::Percentage;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = $value;
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->ends_at = $endsAt;
        $promotion->save();

        return $promotion;
    }

    public function test_a_devis_line_at_the_catalogue_price_gets_the_campaign_and_a_snapshot(): void
    {
        $promotion = $this->campaign('10.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);

        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '2']);

        $this->assertSame($promotion->getKey(), (int) $line->promotion_id);
        $this->assertSame('percentage', $line->promotion_snapshot['applied'][0]['type']);
        $subtotal = (string) $line->subtotal_excl_tax;
        $this->assertEqualsWithDelta((float) $subtotal * 0.10, (float) $line->promotion_discount_amount, 0.0001);
        $this->assertEqualsWithDelta((float) $line->promotion_discount_amount, (float) $line->discount_amount, 0.0001, 'the promotion is the whole discount here');
        $this->assertSame('none', $line->discount_type->value, 'the manual discount stays separate');
    }

    public function test_a_typed_negotiated_price_is_never_promoted(): void
    {
        $this->campaign('10.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);

        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '1', 'price_input_mode' => 'ht', 'unit_price' => '777']);

        $this->assertNull($line->promotion_id);
        $this->assertSame('0.0000', $line->promotion_discount_amount);
        $this->assertSame('777.0000', $line->unit_price_excl_tax);
    }

    public function test_re_saving_a_draft_line_after_the_campaign_ended_drops_the_promotion(): void
    {
        $promotion = $this->campaign('10.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '1']);
        $this->assertNotNull($line->promotion_id);

        $promotion->ends_at = CarbonImmutable::now()->subMinute();
        $promotion->save();
        $again = app(SaveQuotationLineAction::class)->execute($this->owner, $quotation->fresh(), [
            'line_type' => 'catalog', 'product_variant_id' => $this->variant->getKey(), 'quantity' => '1', 'discount_type' => 'none', 'discount_value' => '0',
        ], $line);

        $this->assertNull($again->promotion_id);
        $this->assertNull($again->promotion_snapshot);
    }

    public function test_converting_an_issued_devis_keeps_the_quoted_promotion_even_after_the_campaign_ended(): void
    {
        $promotion = $this->campaign('10.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '2']);
        $issued = $this->issueQuotation($this->owner, $quotation);
        $quoted = $issued->lines->sole();

        $promotion->ends_at = CarbonImmutable::now()->subMinute();
        $promotion->save();

        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $issued), ['warehouse_id' => $this->warehouse->id])['order'];

        $line = $order->lines()->sole();
        $this->assertSame($promotion->getKey(), (int) $line->promotion_id);
        $this->assertSame((string) $quoted->promotion_discount_amount, (string) $line->promotion_discount_amount);
        $this->assertSame((string) $quoted->total_incl_tax, (string) $line->total_incl_tax, 'the customer pays exactly the quoted amount');
    }

    public function test_a_campaign_that_started_after_the_devis_was_issued_is_not_applied_on_conversion(): void
    {
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '2']);
        $issued = $this->issueQuotation($this->owner, $quotation);
        $quoted = $issued->lines->sole();
        $this->assertNull($quoted->promotion_id);

        $this->campaign('50.0000');

        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $issued), ['warehouse_id' => $this->warehouse->id])['order'];

        $line = $order->lines()->sole();
        $this->assertNull($line->promotion_id);
        $this->assertSame((string) $quoted->total_incl_tax, (string) $line->total_incl_tax, 'the quoted price stands');
    }
}
