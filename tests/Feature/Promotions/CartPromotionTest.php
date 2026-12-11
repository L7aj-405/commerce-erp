<?php

namespace Tests\Feature\Promotions;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Returns\CreateCustomerReturnAction;
use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Models\CreditNote;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\PosTestCase;

/**
 * Basket promotions (percentage / fixed amount off the eligible cart lines above a minimum purchase),
 * their stacking with line promotions and manual discounts, and the money that comes back on a return.
 */
class CartPromotionTest extends PosTestCase
{
    private User $owner;

    private Organization $org;

    private Store $store;

    private Warehouse $warehouse;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->store = $this->createStore($this->org, $this->owner);
        $this->warehouse = $this->createWarehouse($this->org);
        $settings = $this->org->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_value' => 7, 'window_unit' => 'days', 'window_minutes' => 10080, 'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $this->org->settings = $settings;
        $this->org->save();
        $this->activate($this->owner, $this->org, $this->store);
    }

    /** A 120 TTC article (100 HT, 20 % VAT). */
    private function variant(string $ttc = '120.0000'): ProductVariant
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), '20.0000');
        $product = $this->createProduct($this->org, 'Article '.$this->sequence, null, ['public_price_ttc' => $ttc, 'tax_rate_id' => $tax->id]);
        $variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, '100.0000');

        return $variant;
    }

    /** An article at an arbitrary VAT rate. */
    private function variantAt(string $ttc, string $rate): ProductVariant
    {
        $tax = $this->createTaxRate($this->org, 'TVA '.(++$this->sequence), $rate);
        $product = $this->createProduct($this->org, 'Article '.$this->sequence, null, ['public_price_ttc' => $ttc, 'tax_rate_id' => $tax->id]);
        $variant = $product->variants->first();
        $this->openStock($this->owner, $this->org, $this->warehouse, $variant, '100.0000');

        return $variant;
    }

    private function campaign(PromotionType $type, string $value, array $attrs = []): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = $attrs['name'] ?? 'Panier';
        $promotion->type = $type;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = $value;
        $promotion->amount_basis = $attrs['basis'] ?? 'ttc';
        $promotion->conflict_mode = $attrs['mode'] ?? PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->allows_manual_discount = $attrs['manual'] ?? true;
        $promotion->activated_at = $attrs['activated_at'] ?? CarbonImmutable::now()->subDay();
        $promotion->ends_at = $attrs['ends_at'] ?? null;
        $promotion->conditions = ['min_purchase' => $attrs['min'] ?? '0.0000'];
        $promotion->save();

        return $promotion;
    }

    private function priceCampaign(string $percent): Promotion
    {
        $promotion = new Promotion;
        $promotion->organization_id = $this->org->getKey();
        $promotion->name = 'Soldes article';
        $promotion->type = PromotionType::Percentage;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = $percent;
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = false;
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->save();

        return $promotion;
    }

    private function draft(): SalesOrder
    {
        return $this->createPosDraft($this->owner, $this->org, $this->store, $this->warehouse);
    }

    /** @return array<string, mixed> the cart state after adding the line */
    private function add(SalesOrder $draft, ProductVariant $variant, string $quantity, array $extra = [])
    {
        return $this->actingAs($this->owner)->postJson("/pos/drafts/{$draft->id}/lines", $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => $quantity] + $extra));
    }

    private function pay(SalesOrder $draft, string $amount)
    {
        $cash = $this->createPosAccount($this->org, 'cash', 'CASH'.(++$this->sequence));

        return $this->actingAs($this->owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($draft, [$this->posPayment($cash, $amount)], ['expected_total' => $amount]));
    }

    public function test_the_discount_starts_once_the_minimum_purchase_is_reached(): void
    {
        $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '300.0000']);
        $variant = $this->variant();
        $draft = $this->draft();

        $below = $this->add($draft, $variant, '2')->assertOk()->json('active_sale.summary');
        $this->assertSame('0.0000', $below['cart_promotion_amount']);
        $this->assertSame('240.0000', $below['total']);
        $this->assertSame('60.0000', $below['cart_promotion_pending']['missing_incl_tax'], 'the seller sees how much is missing');

        $reached = $this->add($draft, $variant, '3')->assertOk()->json('active_sale.summary');
        $this->assertSame('50.0000', $reached['cart_promotion_amount'], '10 % of 500 HT');
        $this->assertSame('Panier', $reached['cart_promotion_name']);
        $this->assertSame('540.0000', $reached['total'], '600 TTC less 10 %');
        $this->assertNull($reached['cart_promotion_pending']);
    }

    public function test_removing_items_below_the_minimum_takes_the_discount_away(): void
    {
        $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '300.0000']);
        $variant = $this->variant();
        $draft = $this->draft();
        $state = $this->add($draft, $variant, '3')->assertOk();
        $lineId = $state->json('active_sale.lines.0.id');
        $this->assertSame('324.0000', $state->json('active_sale.summary.total'));

        $after = $this->actingAs($this->owner)->patchJson("/pos/drafts/{$draft->id}/lines/{$lineId}", $this->posCatalogLine($variant, ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '2']))->assertOk();

        $this->assertSame('240.0000', $after->json('active_sale.summary.total'));
        $this->assertSame('0.0000', $after->json('active_sale.summary.cart_promotion_amount'));
    }

    public function test_a_fixed_amount_discount_is_allocated_before_tax_and_charged_exactly(): void
    {
        $this->campaign(PromotionType::CartFixed, '50.0000', ['min' => '200.0000']);
        $a = $this->variant();
        $b = $this->variant('60.0000');
        $draft = $this->draft();
        $this->add($draft, $a, '2')->assertOk();
        $state = $this->add($draft, $b, '2')->assertOk()->json('active_sale');

        $this->assertSame('310.0000', $state['summary']['total'], '360 TTC less 50 TTC');

        $this->pay($draft, '310.0000')->assertRedirect();
        $order = $draft->fresh();
        $this->assertSame('310.0000', $order->total_incl_tax);
        // The discount lives in the lines: the lines add up to the order, HT + VAT = TTC on every line.
        $this->assertSame($order->total_incl_tax, $order->lines->reduce(fn ($c, $l) => bcadd($c, $l->total_incl_tax, 4), '0.0000'));
        foreach ($order->lines as $line) {
            $this->assertSame($line->total_incl_tax, bcadd($line->taxable_amount, $line->tax_amount, 4));
        }
        $snapshot = $order->cart_promotion_snapshot;
        $this->assertTrue($snapshot['baked']);
        $this->assertEqualsWithDelta(41.6667, array_sum(array_map('floatval', $snapshot['allocation'])), 0.0002);
    }

    public function test_default_stacking_leaves_already_promoted_lines_out_and_cumulative_includes_them(): void
    {
        $promoted = $this->variant();
        $normal = $this->variant();
        $price = $this->priceCampaign('50.0000');
        $target = new PromotionTarget;
        $target->organization_id = $this->org->getKey();
        $target->promotion_id = $price->getKey();
        $target->target_type = PromotionTargetType::Variant;
        $target->target_id = $promoted->getKey();
        $target->is_exclusion = false;
        $target->save();
        $basket = $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '100.0000']);

        $draft = $this->draft();
        $this->add($draft, $promoted, '1')->assertOk(); // 60 TTC (50 % off)
        $state = $this->add($draft, $normal, '3')->assertOk()->json('active_sale.summary'); // 360 TTC
        $this->assertSame('30.0000', $state['cart_promotion_amount'], 'only the un-promoted line: 10 % of 300 HT');
        $this->assertSame('384.0000', $state['total']);

        $basket->conflict_mode = PromotionConflictMode::Cumulative;
        $basket->save();
        $again = $this->add($draft, $normal, '1')->assertOk()->json('active_sale.summary'); // 60 + 480 TTC
        $this->assertSame('45.0000', $again['cart_promotion_amount'], 'cumulative: 10 % of (50 + 400) HT');
        $this->assertSame('486.0000', $again['total']);
    }

    public function test_an_expired_basket_campaign_is_caught_at_checkout_and_never_charged_silently(): void
    {
        $campaign = $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '100.0000']);
        $draft = $this->draft();
        $this->add($draft, $this->variant(), '3')->assertOk();
        $this->assertSame('324.0000', $this->draft2Total($draft));

        $campaign->ends_at = CarbonImmutable::now()->subMinute();
        $campaign->save();

        $response = $this->pay($draft, '324.0000')->assertStatus(409);
        $this->assertSame('cart_ended', $response->json('price_change.changes.0.reason'));
        $this->assertSame('360.0000', $response->json('price_change.new_total'));
        $this->assertSame('0.0000', $draft->fresh()->cart_promotion_amount);
        $this->pay($draft, '360.0000')->assertRedirect();
    }

    private function draft2Total(SalesOrder $draft): string
    {
        return $this->actingAs($this->owner)->patchJson(route('pos.drafts.update', $draft), [])->json('active_sale.summary.total');
    }

    public function test_a_manual_cart_discount_stacks_on_the_basket_promotion_when_allowed(): void
    {
        $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '100.0000']);
        $draft = $this->draft();
        $this->add($draft, $this->variant(), '5')->assertOk(); // 600 TTC, basket -10 % = 540

        $state = $this->actingAs($this->owner)->patchJson(route('pos.drafts.update', $draft), ['global_discount_type' => 'fixed', 'global_discount_value' => '50'])->assertOk();

        $this->assertSame('50.0000', $state->json('active_sale.summary.cart_promotion_amount'));
        $this->assertSame('50.0000', $state->json('active_sale.summary.global_discount_amount'));
        $this->assertSame('480.0000', $state->json('active_sale.summary.total'), '600 TTC - 60 (basket) - 60 (manual 50 HT)');
    }

    public function test_a_campaign_that_forbids_extra_discounts_refuses_a_manual_cart_discount(): void
    {
        $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '100.0000', 'manual' => false, 'name' => 'Sans cumul']);
        $draft = $this->draft();
        $this->add($draft, $this->variant(), '5')->assertOk();

        $this->actingAs($this->owner)->patchJson(route('pos.drafts.update', $draft), ['global_discount_type' => 'fixed', 'global_discount_value' => '50'])
            ->assertStatus(422)->assertJsonValidationErrors('global_discount_type');
        $this->assertSame('none', $draft->fresh()->pos_global_discount_type);
    }

    public function test_a_manual_cart_discount_needs_the_discount_permission(): void
    {
        $employee = User::factory()->create();
        $this->addDefaultSalesEmployee($this->org, $this->store, $employee);
        $draft = $this->createPosDraft($employee, $this->org, $this->store, $this->warehouse);
        $this->actingAs($employee)->postJson("/pos/drafts/{$draft->id}/lines", $this->posCatalogLine($this->variant(), ['warehouse_id' => $this->warehouse->getKey(), 'quantity' => '2']))->assertOk();

        // Same cart, same user: editing the cart is allowed, a discount on it is not.
        $this->actingAs($employee)->patchJson(route('pos.drafts.update', $draft), ['global_discount_type' => 'none'])->assertOk();
        $this->actingAs($employee)->patchJson(route('pos.drafts.update', $draft), ['global_discount_type' => 'fixed', 'global_discount_value' => '20'])->assertForbidden();
        $this->assertSame('none', $draft->fresh()->pos_global_discount_type);
    }

    public function test_a_manual_discount_on_an_already_promoted_article_needs_an_explicit_confirmation(): void
    {
        $variant = $this->variant();
        $price = $this->priceCampaign('10.0000');
        $target = new PromotionTarget;
        $target->organization_id = $this->org->getKey();
        $target->promotion_id = $price->getKey();
        $target->target_type = PromotionTargetType::Variant;
        $target->target_id = $variant->getKey();
        $target->is_exclusion = false;
        $target->save();
        $draft = $this->draft();

        $asked = $this->add($draft, $variant, '1', ['discount_type' => 'percentage', 'discount_value' => '5'])->assertStatus(409);
        $this->assertSame('additional_discount_confirmation_required', $asked->json('code'));
        $this->assertSame('Cet article bénéficie déjà d’une promotion. Souhaitez-vous appliquer une remise supplémentaire ?', $asked->json('message'));
        $this->assertSame('120.0000', $asked->json('confirmation.original_unit_price_incl_tax'));
        $this->assertSame('Soldes article', $asked->json('confirmation.existing_promotions.0.name'));
        $this->assertSame('5.0000', $asked->json('confirmation.additional_discount.value'));
        $this->assertSame('102.6000', $asked->json('confirmation.final_total_incl_tax'), '120 - 10 % = 108, then -5 % = 102.60');
        $this->assertSame(0, $draft->fresh()->lines()->count(), 'nothing was added without the confirmation');

        $this->add($draft, $variant, '1', ['discount_type' => 'percentage', 'discount_value' => '5', 'confirm_additional_discount' => true])->assertOk();
        $this->assertSame('102.6000', $draft->fresh()->lines()->sole()->total_incl_tax);
    }

    public function test_an_article_without_any_promotion_takes_a_manual_discount_without_a_prompt(): void
    {
        $draft = $this->draft();

        $this->add($draft, $this->variant(), '1', ['discount_type' => 'percentage', 'discount_value' => '5'])->assertOk();
    }

    public function test_a_campaign_that_forbids_extra_discounts_refuses_them_even_when_confirmed(): void
    {
        $variant = $this->variant();
        $price = $this->priceCampaign('10.0000');
        $price->allows_manual_discount = false;
        $price->save();
        $target = new PromotionTarget;
        $target->organization_id = $this->org->getKey();
        $target->promotion_id = $price->getKey();
        $target->target_type = PromotionTargetType::Variant;
        $target->target_id = $variant->getKey();
        $target->is_exclusion = false;
        $target->save();
        $draft = $this->draft();

        $this->add($draft, $variant, '1', ['discount_type' => 'percentage', 'discount_value' => '5', 'confirm_additional_discount' => true])
            ->assertStatus(422)->assertJsonValidationErrors('discount_type');
        $this->assertSame(0, $draft->fresh()->lines()->count());
    }

    public function test_the_invoice_keeps_an_immutable_record_of_the_basket_discount(): void
    {
        $campaign = $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '100.0000']);
        $draft = $this->draft();
        $this->add($draft, $this->variant(), '3')->assertOk();
        $this->pay($draft, '324.0000')->assertRedirect();

        $invoice = app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $draft->fresh(), ['invoice_date' => now()->toDateString()]);
        $campaign->ends_at = CarbonImmutable::now()->subMinute();
        $campaign->save();

        $this->assertSame($campaign->getKey(), (int) $invoice->cart_promotion_id);
        $this->assertSame('30.0000', $invoice->cart_promotion_amount);
        $this->assertSame('Panier', $invoice->cart_promotion_name);
        $this->assertSame('cart_percentage', $invoice->cart_promotion_snapshot['campaigns'][0]['type']);
        $this->assertSame('324.0000', $invoice->total_incl_tax);
    }

    public function test_a_return_refunds_the_line_share_of_the_basket_discount_not_the_catalogue_price(): void
    {
        $campaign = $this->campaign(PromotionType::CartPercentage, '10.0000', ['min' => '100.0000']);
        $a = $this->variant();
        $b = $this->variant('60.0000');
        $draft = $this->draft();
        $this->add($draft, $a, '2')->assertOk(); // 240
        $this->add($draft, $b, '2')->assertOk(); // 120  => 360, basket -10 % = 324
        $this->pay($draft, '324.0000')->assertRedirect();

        // The campaign is over and the catalogue price has changed: neither matters for a refund.
        $campaign->ends_at = CarbonImmutable::now()->subMinute();
        $campaign->save();
        $lineA = $draft->fresh()->lines()->orderBy('id')->first();
        $this->assertSame('216.0000', $lineA->total_incl_tax);

        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $draft->fresh(), [['sales_order_line_id' => $lineA->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('108.0000', $return->total_incl_tax, 'half of 216 (240 less its 10 % share), not 120');

        $rest = app(CreateCustomerReturnAction::class)->execute($this->owner, $draft->fresh(), [['sales_order_line_id' => $lineA->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('108.0000', $rest->total_incl_tax);
        $this->expectException(ValidationException::class); // nothing left to refund on that line
        app(CreateCustomerReturnAction::class)->execute($this->owner, $draft->fresh(), [['sales_order_line_id' => $lineA->id, 'quantity' => '1.0000']], 'Retour', 'restock', (string) Str::uuid());
    }

    public function test_best_offer_keeps_only_the_larger_basket_discount(): void
    {
        $best = PromotionConflictMode::BestOffer;
        $this->campaign(PromotionType::CartPercentage, '10.0000', ['name' => '10 %', 'mode' => $best, 'activated_at' => CarbonImmutable::now()->subDays(3)]);
        $this->campaign(PromotionType::CartFixed, '100.0000', ['name' => '100 DH', 'mode' => $best, 'activated_at' => CarbonImmutable::now()->subDays(2)]);
        $draft = $this->draft();

        $summary = $this->add($draft, $this->variant(), '5')->assertOk()->json('active_sale.summary'); // 600 TTC
        $this->assertSame('100 DH', $summary['cart_promotion_name'], '100 beats 10 % of 600 = 60');
        $this->assertSame('500.0000', $summary['total']);

        $smaller = $this->campaign(PromotionType::CartFixed, '20.0000', ['name' => '20 DH', 'mode' => $best, 'activated_at' => CarbonImmutable::now()->subDay()]);
        $again = $this->add($draft, $this->variant(), '1')->assertOk()->json('active_sale.summary'); // 720 TTC: 10 % = 72, fixed 100
        $this->assertSame('100 DH', $again['cart_promotion_name']);
        $this->assertSame('620.0000', $again['total'], 'only one basket discount: never 100 + 72');
        $this->assertNotNull($smaller);
    }

    public function test_a_basket_discount_over_mixed_vat_rates_reconciles_across_order_invoice_and_return(): void
    {
        $this->campaign(PromotionType::CartPercentage, '10.0000');
        $draft = $this->draft();
        $this->add($draft, $this->variantAt('120.0000', '20.0000'), '1')->assertOk();
        $this->add($draft, $this->variantAt('110.0000', '10.0000'), '1')->assertOk(); // 230 TTC, basket -10 % = 207
        $this->pay($draft, '207.0000')->assertRedirect();

        $order = $draft->fresh()->load('lines');
        $this->assertSame('207.0000', $order->total_incl_tax);
        $sum = fn (string $field) => $order->lines->reduce(fn (string $c, $l) => Decimal::add($c, (string) $l->{$field}), '0.0000');
        $this->assertSame($order->total_incl_tax, $sum('total_incl_tax'), 'line totals add up to the order total');
        $this->assertSame($order->tax_total, $sum('tax_amount'), 'order VAT is the sum of each line at its own rate');
        $this->assertSame($order->total_incl_tax, Decimal::add($sum('taxable_amount'), $order->tax_total), 'HT + VAT = TTC');
        $this->assertNotSame($sum('tax_amount'), Decimal::multiply($order->total_incl_tax, '0.1667'), 'VAT is not a single blended rate');

        $invoice = app(IssueInvoiceAction::class)->execute($this->owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($this->owner, $order, ['invoice_date' => now()->toDateString()]));
        $this->assertSame('207.0000', $invoice->total_incl_tax);
        $this->assertSame($order->tax_total, $invoice->tax_total);

        $return = app(CreateCustomerReturnAction::class)->execute($this->owner, $order->fresh(), $order->lines->map(fn ($l) => ['sales_order_line_id' => $l->id, 'quantity' => '1.0000'])->all(), 'Retour', 'restock', (string) Str::uuid());
        $this->assertSame('207.0000', $return->total_incl_tax, 'a full return refunds exactly what was paid');
        $this->assertSame($order->tax_total, $return->tax_total, 'and gives back the same VAT per rate');
        $notes = CreditNote::query()->where('customer_return_id', $return->id)->get();
        $this->assertSame('207.0000', $notes->reduce(fn (string $c, $n) => Decimal::add($c, (string) $n->total_incl_tax), '0.0000'));
        $this->assertSame($invoice->tax_total, $notes->reduce(fn (string $c, $n) => Decimal::add($c, (string) $n->tax_total), '0.0000'), 'credit notes reverse the invoice VAT exactly');
    }
}
