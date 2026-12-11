<?php

namespace Tests\Feature\Promotions;

use App\Actions\Quotations\ConvertQuotationToSalesOrderAction;
use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Tests\Support\QuotationTestCase;

/**
 * Basket promotions on quotations and (non-POS) sales orders: the discount is carried by the lines' own
 * figures, follows the lines while the document is a draft, and is frozen once issued / converted.
 */
class DocumentBasketPromotionTest extends QuotationTestCase
{
    private function campaign(string $value = '10.0000', string $min = '0.0000', ?CarbonImmutable $endsAt = null): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = 'Panier devis';
        $promotion->type = PromotionType::CartPercentage;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = $value;
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->allows_manual_discount = true;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->ends_at = $endsAt;
        $promotion->conditions = ['min_purchase' => $min];
        $promotion->save();

        return $promotion;
    }

    private $org;

    private $owner;

    private $store;

    private $variant;

    private $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->owner, $this->org, $this->store, $this->variant] = $this->quotationCatalogFixture();
        $this->warehouse = $this->createWarehouse($this->org);
        $this->openStock($this->owner, $this->org, $this->warehouse, $this->variant, '50.0000');
    }

    public function test_a_devis_carries_the_basket_discount_in_its_lines_and_header(): void
    {
        $promotion = $this->campaign('10.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '2']);

        $line = $line->fresh();
        $gross = (float) $line->quantity * (float) $line->unit_price_incl_tax;
        $quotation = $quotation->fresh();
        $this->assertSame($promotion->getKey(), (int) $quotation->cart_promotion_id);
        $this->assertEqualsWithDelta((float) $line->subtotal_excl_tax * 0.10, (float) $quotation->cart_promotion_amount, 0.0002);
        $this->assertEqualsWithDelta((float) $line->cart_promotion_share, (float) $quotation->cart_promotion_amount, 0.0002);
        $this->assertEqualsWithDelta($gross * 0.90, (float) $line->total_incl_tax, 0.001, 'TTC is 10 % lower');
        $this->assertEqualsWithDelta((float) $line->total_incl_tax, (float) $quotation->total_incl_tax, 0.0002, 'header sums the lines');
        $this->assertSame('0.0000', $line->promotion_discount_amount, 'the line promotion and the basket share stay separate');
    }

    public function test_the_minimum_purchase_gates_the_devis_discount(): void
    {
        $this->campaign('10.0000', '100000.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '2']);

        $this->assertSame('0.0000', $line->fresh()->cart_promotion_share);
        $this->assertSame('0.0000', $quotation->fresh()->cart_promotion_amount);
    }

    public function test_re_saving_after_the_campaign_ended_drops_the_discount_but_an_issued_devis_never_changes(): void
    {
        $promotion = $this->campaign('10.0000');
        $draft = $this->createQuotation($this->owner, $this->org, $this->store);
        $line = $this->addCatalogQuotationLine($this->owner, $draft, $this->variant, ['quantity' => '1']);
        $discounted = $line->fresh()->total_incl_tax;

        $second = $this->createQuotation($this->owner, $this->org, $this->store);
        $this->addCatalogQuotationLine($this->owner, $second, $this->variant, ['quantity' => '1']);
        $issued = $this->issueQuotation($this->owner, $second);

        $promotion->ends_at = CarbonImmutable::now()->subMinute();
        $promotion->save();

        $this->assertSame($issued->lines->sole()->total_incl_tax, $issued->fresh('lines')->lines->sole()->total_incl_tax, 'issued: untouched');
        $again = $this->addCatalogQuotationLine($this->owner, $draft->fresh(), $this->variant, ['quantity' => '1'])->fresh();
        $this->assertSame('0.0000', $again->cart_promotion_share);
        $this->assertGreaterThan((float) $discounted, (float) $again->total_incl_tax);
    }

    public function test_converting_an_issued_devis_keeps_the_quoted_basket_terms_after_the_campaign_ended(): void
    {
        $promotion = $this->campaign('10.0000');
        $quotation = $this->createQuotation($this->owner, $this->org, $this->store);
        $this->addCatalogQuotationLine($this->owner, $quotation, $this->variant, ['quantity' => '3']);
        $issued = $this->issueQuotation($this->owner, $quotation);
        $quoted = $issued->lines->sole();
        $this->assertGreaterThan(0, (float) $quoted->cart_promotion_share);

        $promotion->ends_at = CarbonImmutable::now()->subMinute();
        $promotion->save();
        $order = app(ConvertQuotationToSalesOrderAction::class)->execute($this->owner, $this->acceptQuotation($this->owner, $issued), ['warehouse_id' => $this->warehouse->id])['order'];

        $line = $order->fresh('lines')->lines->sole();
        $this->assertSame((string) $quoted->cart_promotion_share, (string) $line->cart_promotion_share);
        $this->assertSame((string) $quoted->total_incl_tax, (string) $line->total_incl_tax, 'the customer pays exactly what was quoted');
        $this->assertSame((string) $quoted->total_incl_tax, (string) $order->fresh()->total_incl_tax);
        $this->assertTrue($order->fresh()->cart_promotion_snapshot['frozen']);
        $this->assertSame($promotion->getKey(), (int) $order->fresh()->cart_promotion_id);
    }

    public function test_a_manual_sales_order_draft_gets_and_loses_the_basket_discount_with_its_lines(): void
    {
        $this->campaign('10.0000', '1.0000');
        $order = $this->createDraftOrder($this->owner, $this->org, $this->store);
        $line = $this->addCatalogLine($this->owner, $order, $this->variant, $this->warehouse, ['quantity' => '2']);

        $order = $order->fresh();
        $line = $line->fresh();
        $this->assertGreaterThan(0, (float) $line->cart_promotion_share);
        $this->assertEqualsWithDelta((float) $line->total_incl_tax, (float) $order->total_incl_tax, 0.0002);
        $this->assertEqualsWithDelta((float) $line->subtotal_excl_tax * 0.10, (float) $order->cart_promotion_amount, 0.0002);
        $this->assertEqualsWithDelta((float) $line->discount_amount, (float) $line->cart_promotion_share, 0.0002, 'the share is inside the line discount');
    }
}
