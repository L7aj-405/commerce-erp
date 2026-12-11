<?php

namespace Tests\Feature\Pos;

use App\Models\User;
use Tests\Support\PosTestCase;

/**
 * POS catalogue: an imported (WooCommerce) promotion is shown as original price
 * + discount %, while the selling price stays exactly what was stored.
 */
class PosImportedPromotionTest extends PosTestCase
{
    public function test_the_catalogue_exposes_the_original_price_and_discount_of_an_imported_promotion(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $this->activate($owner, $organization, $store);

        $product = $this->createProduct($organization, 'Lampe', 'LAMPE-1');
        $variant = $product->variants->first();
        $variant->forceFill([
            'public_price_ttc' => '80.0000',
            'default_sale_price' => '80.0000',
            'regular_sale_price' => '100.0000',
            'promotional_sale_price' => '80.0000',
        ])->save();
        $this->openStock($owner, $organization, $warehouse, $variant, '4.0000');

        $plain = $this->createProduct($organization, 'Vase', 'VASE-1');
        $this->openStock($owner, $organization, $warehouse, $plain->variants->first(), '4.0000');

        $items = collect($this->actingAs($owner)->getJson('/pos/products?warehouse_id='.$warehouse->getKey())->assertOk()->json('data'));

        $promo = $items->firstWhere('sku', 'LAMPE-1');
        $this->assertSame('100.0000', $promo['imported_promotion']['regular_price_incl_tax']);
        $this->assertSame('20.0000', $promo['imported_promotion']['discount_percent']);
        $this->assertSame('80.0000', $promo['unit_price_incl_tax'], 'The selling price must not change.');

        $this->assertNull($items->firstWhere('sku', 'VASE-1')['imported_promotion']);
    }
}
