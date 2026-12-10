<?php

namespace Tests\Feature\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use App\Models\Promotion;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\PosTestCase;

/** A campaign that ends between "add to cart" and "pay" must never be charged silently. */
class PosCheckoutRevalidationTest extends PosTestCase
{
    private User $owner;

    private SalesOrder $draft;

    private $cash;

    private Promotion $promotion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $org = $this->createOrganization($this->owner);
        $store = $this->createStore($org, $this->owner);
        $warehouse = $this->createWarehouse($org);
        $this->activate($this->owner, $org, $store);
        $this->draft = $this->createPosDraft($this->owner, $org, $store, $warehouse);
        $this->cash = $this->createPosAccount($org, 'cash', 'CASH');
        $tax = $this->createTaxRate($org, 'TVA 20', '20.0000');
        $variant = $this->createProduct($org, 'Lampe', null, ['public_price_ttc' => '120.0000', 'tax_rate_id' => $tax->id])->variants->first();
        $this->openStock($this->owner, $org, $warehouse, $variant, '10.0000');

        $promotion = new Promotion;
        $promotion->organization_id = $org->getKey();
        $promotion->name = 'Flash';
        $promotion->type = PromotionType::Percentage;
        $promotion->status = PromotionStatus::Active;
        $promotion->value = '10.0000';
        $promotion->amount_basis = 'ttc';
        $promotion->conflict_mode = PromotionConflictMode::ExcludeExisting;
        $promotion->applies_to_all = true;
        $promotion->ends_at = CarbonImmutable::now()->addHour();
        $promotion->activated_at = CarbonImmutable::now()->subDay();
        $promotion->save();
        $this->promotion = $promotion;

        $this->actingAs($this->owner)->postJson("/pos/drafts/{$this->draft->id}/lines", $this->posCatalogLine($variant, ['warehouse_id' => $warehouse->getKey(), 'quantity' => '1']))->assertOk();
    }

    private function pay(string $amount, array $overrides = [])
    {
        return $this->actingAs($this->owner)->postJson(route('pos.sales.store'), $this->posDraftCheckoutPayload($this->draft, [$this->posPayment($this->cash, $amount)], $overrides));
    }

    private function expire(): void
    {
        $this->promotion->ends_at = CarbonImmutable::now()->subMinute();
        $this->promotion->save();
    }

    public function test_an_expired_promotion_is_not_charged_silently(): void
    {
        $this->assertSame('108.0000', SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->value('total_incl_tax'));
        $this->expire();

        $response = $this->pay('108.0000', ['expected_total' => '108.0000'])->assertStatus(409);

        $response->assertJsonPath('price_change.previous_total', '108.0000')
            ->assertJsonPath('price_change.new_total', '120.0000')
            ->assertJsonPath('price_change.changes.0.reason', 'expired')
            ->assertJsonPath('price_change.changes.0.previous_promotion', 'Flash');
        $line = SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->firstOrFail();
        $this->assertSame('120.0000', $line->total_incl_tax, 'the draft is re-priced');
        $this->assertNull($line->promotion_id);
        $this->assertSame('draft', $this->draft->fresh()->status->value, 'nothing was charged or confirmed');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_the_seller_can_acknowledge_the_new_amount_and_complete(): void
    {
        $this->expire();
        $this->pay('108.0000', ['expected_total' => '108.0000'])->assertStatus(409);

        $this->pay('120.0000', ['expected_total' => '120.0000'])->assertRedirect();

        $this->assertSame('120.0000', SalesOrder::query()->findOrFail($this->draft->id)->total_incl_tax);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_without_expected_total_a_changed_price_is_still_refused(): void
    {
        $this->expire();

        $this->pay('108.0000')->assertStatus(409)->assertJsonPath('price_change.new_total', '120.0000');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_an_unchanged_cart_completes_normally(): void
    {
        $this->pay('108.0000', ['expected_total' => '108.0000'])->assertRedirect();

        $this->assertDatabaseCount('payments', 1);
        $line = SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->firstOrFail();
        $this->assertSame('Flash', $line->promotion_name);
    }

    public function test_a_stale_expected_total_alone_blocks_the_charge(): void
    {
        $this->pay('108.0000', ['expected_total' => '90.0000'])->assertStatus(409);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_completed_sale_keeps_its_original_promotion_after_the_campaign_ends(): void
    {
        $operation = (string) Str::uuid();
        $this->pay('108.0000', ['expected_total' => '108.0000', 'client_operation_id' => $operation])->assertRedirect();
        $this->expire();

        // A later attempt on the completed sale is refused by the existing guard and must not re-price it.
        $this->pay('108.0000', ['expected_total' => '108.0000', 'client_operation_id' => $operation])->assertStatus(422);
        $this->assertDatabaseCount('payments', 1);
        $line = SalesOrderLine::query()->where('sales_order_id', $this->draft->id)->firstOrFail();
        $this->assertSame('108.0000', $line->total_incl_tax);
        $this->assertSame('Flash', $line->promotion_name);
    }
}
