<?php

namespace Tests\Feature\Pos;

use App\Models\SalesOrderLine;
use App\Models\User;
use Tests\Support\PosTestCase;

/** What the POS card shows (TTC) must be exactly what the cart line charges, on either price basis. */
class PosDisplayedPriceMatchesChargeTest extends PosTestCase
{
    public function test_card_price_equals_cart_line_total_for_ht_mirror_and_ttc_variants(): void
    {
        $owner = User::factory()->create();
        $org = $this->createOrganization($owner);
        $store = $this->createStore($org, $owner);
        $warehouse = $this->createWarehouse($org);
        $this->activate($owner, $org, $store);
        $draft = $this->createPosDraft($owner, $org, $store, $warehouse);
        $tax = $this->createTaxRate($org, 'TVA 20', '20.0000');

        $htMirror = $this->createProduct($org, 'HT sync', null, ['public_price_ttc' => null, 'unit_price_ht' => '100.0000', 'default_sale_price' => '100.0000', 'tax_rate_id' => $tax->id])->variants->first();
        $ttc = $this->createProduct($org, 'TTC import', null, ['public_price_ttc' => '120.0000', 'default_sale_price' => '120.0000', 'tax_rate_id' => $tax->id])->variants->first();
        foreach ([$htMirror, $ttc] as $variant) {
            $this->openStock($owner, $org, $warehouse, $variant, '5.0000');
        }

        $cards = collect($this->actingAs($owner)->getJson('/pos/products?warehouse_id='.$warehouse->getKey())->assertOk()->json('data'))->keyBy('id');

        foreach ([$htMirror, $ttc] as $variant) {
            $this->actingAs($owner)->postJson("/pos/drafts/{$draft->id}/lines", $this->posCatalogLine($variant, ['warehouse_id' => $warehouse->getKey(), 'quantity' => '1']))->assertOk();
            $line = SalesOrderLine::query()->where('sales_order_id', $draft->id)->where('product_variant_id', $variant->getKey())->firstOrFail();

            $this->assertSame('120.0000', $cards[$variant->getKey()]['unit_price_incl_tax'], 'card shows HT + VAT');
            $this->assertSame($cards[$variant->getKey()]['unit_price_incl_tax'], $line->total_incl_tax, 'and that is what is charged');
            $this->assertSame('100.0000', $line->unit_price_excl_tax);
        }
    }
}
