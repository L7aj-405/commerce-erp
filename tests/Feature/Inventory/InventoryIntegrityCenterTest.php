<?php

namespace Tests\Feature\Inventory;

use App\Models\AuditLog;
use App\Models\ProductVariant;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\InventoryIntegrityTestCase;

class InventoryIntegrityCenterTest extends InventoryIntegrityTestCase
{
    private const URL = '/settings/maintenance/inventory-integrity';

    private function broken(string $sku = 'SKU-C'): ProductVariant
    {
        $variant = $this->stocked($sku, '1.0000');
        $this->strand($variant);

        return $variant;
    }

    private function preview(User $user, array $keys)
    {
        return $this->actingAs($user)->postJson(self::URL.'/preview', ['keys' => $keys]);
    }

    private function applyBody(array $items, array $overrides = []): array
    {
        return array_replace([
            'items' => array_map(fn (array $item) => ['key' => $item['key'], 'fingerprint' => $item['fingerprint']], $items),
            'reason' => 'Physical count #7', 'confirmed' => true,
        ], $overrides);
    }

    public function test_page_lists_filters_and_counts_anomalies(): void
    {
        $this->broken('SKU-C');
        $this->broken('SKU-A');
        $second = $this->createWarehouse($this->org, 'Depot');

        $this->actingAs($this->owner)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Settings/InventoryIntegrity')
            ->where('summary.total', 2)->where('summary.repairable', 2)
            ->where('summary.by_type.0.type', 'reserved_without_holds')->where('summary.by_type.0.quantity', '2.0000')
            ->where('anomalies.total', 2)->where('lastScan', null)
            ->where('can', ['preview' => true, 'apply' => true, 'history' => true]));
        $this->get(self::URL.'?search=sku-a')->assertInertia(fn (Assert $page) => $page->where('anomalies.total', 1)->where('anomalies.data.0.sku', 'SKU-A'));
        $this->get(self::URL."?warehouse={$second->id}")->assertInertia(fn (Assert $page) => $page->where('summary.total', 0));
        $this->get(self::URL.'?type=ledger_mismatch')->assertInertia(fn (Assert $page) => $page->where('anomalies.total', 0)->where('summary.total', 2));
        $this->get(self::URL.'?repairable=no')->assertInertia(fn (Assert $page) => $page->where('anomalies.total', 0));
    }

    public function test_page_paginates(): void
    {
        for ($i = 0; $i < 27; $i++) {
            $this->broken("P{$i}");
        }

        $this->actingAs($this->owner)->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page
            ->where('anomalies.total', 27)->has('anomalies.data', 2));
    }

    public function test_manual_scan_records_the_date_without_touching_stock(): void
    {
        $variant = $this->broken();

        $this->actingAs($this->owner)->post(self::URL.'/scan')->assertRedirect();

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('lastScan.trigger', 'manual')->where('lastScan.total', 1));
        $this->assertStock($variant, '1.0000', '1.0000');
    }

    public function test_preview_apply_report_and_history(): void
    {
        $variant = $this->broken();
        $key = 'reserved:'.$this->balance($this->org, $this->showroom, $variant)->id;

        $item = $this->preview($this->owner, [$key])->assertOk()
            ->assertJsonPath('data.0.state.available', '0.0000')->assertJsonPath('data.0.proposed.available', '1.0000')->json('data.0');
        $this->assertStock($variant, '1.0000', '1.0000');

        foreach ([['reason' => ''], ['reason' => 'abc'], ['confirmed' => false], ['items' => []]] as $invalid) {
            $this->postJson(self::URL.'/apply', $this->applyBody([$item], $invalid))->assertUnprocessable();
        }
        $this->assertStock($variant, '1.0000', '1.0000');

        $this->postJson(self::URL.'/apply', $this->applyBody([$item]))->assertOk()
            ->assertJsonPath('data.0.status', 'applied')->assertJsonPath('data.0.code', 'applied')
            ->assertJsonPath('data.0.before.reserved', '1.0000')->assertJsonPath('data.0.after.reserved', '0.0000');
        $this->assertStock($variant, '1.0000', '0.0000');
        $this->postJson(self::URL.'/apply', $this->applyBody([$item]))->assertOk()->assertJsonPath('data.0.status', 'resolved');
        $this->preview($this->owner, [$key])->assertJsonPath('data.0.resolved', true);

        $this->assertSame(1, AuditLog::query()->where('event', 'inventory.balance.reserved_reconciled')->count());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('history.total', 1)->where('history.data.0.sku', 'SKU-C')->where('history.data.0.warehouse', 'Showroom')
            ->where('history.data.0.actor', $this->owner->name)->where('history.data.0.reason', 'Physical count #7')
            ->where('history.data.0.before.reserved', '1.0000')->where('history.data.0.after.reserved', '0.0000'));
    }

    public function test_each_permission_is_enforced_on_the_server(): void
    {
        $variant = $this->broken();
        $key = 'reserved:'.$this->balance($this->org, $this->showroom, $variant)->id;
        $item = $this->preview($this->owner, [$key])->json('data.0');
        $records = self::URL."/records?warehouse_id={$this->showroom->id}&product_variant_id={$variant->id}";

        $operator = $this->member(['inventory.view', 'inventory.adjust', 'inventory.release', 'settings.update', 'system.data_reset']);
        $this->actingAs($operator)->get(self::URL)->assertForbidden();
        $this->get($records)->assertForbidden();
        $this->post(self::URL.'/scan')->assertForbidden();
        $this->preview($operator, [$key])->assertForbidden();
        $this->postJson(self::URL.'/apply', $this->applyBody([$item]))->assertForbidden();

        $viewer = $this->member(['inventory.integrity.view']);
        $this->actingAs($viewer)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('history', null)->where('can', ['preview' => false, 'apply' => false, 'history' => false]));
        $this->get($records)->assertOk();
        $this->preview($viewer, [$key])->assertForbidden();
        $this->putJson(self::URL.'/schedule', ['enabled' => false, 'frequency' => 'daily'])->assertForbidden();

        $previewer = $this->member(['inventory.integrity.view', 'inventory.integrity.preview', 'inventory.integrity.history']);
        $this->preview($previewer, [$key])->assertOk();
        $this->postJson(self::URL.'/apply', $this->applyBody([$item]))->assertForbidden();
        $this->assertStock($variant, '1.0000', '1.0000');
    }

    public function test_another_organization_sees_and_changes_nothing(): void
    {
        $variant = $this->broken();
        $key = 'reserved:'.$this->balance($this->org, $this->showroom, $variant)->id;
        $item = $this->preview($this->owner, [$key])->json('data.0');
        $outsider = User::factory()->create();
        $other = $this->createOrganization($outsider, 'Other');
        $this->activate($outsider, $other, $this->createStore($other, $outsider));

        $this->actingAs($outsider)->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->where('summary.total', 0)->where('history.total', 0));
        $this->get(self::URL."?warehouse={$this->showroom->id}")->assertNotFound();
        $this->getJson(self::URL."/records?warehouse_id={$this->showroom->id}&product_variant_id={$variant->id}")->assertUnprocessable();
        $this->preview($outsider, [$key])->assertJsonPath('data.0.resolved', true);
        $this->postJson(self::URL.'/apply', $this->applyBody([$item]))->assertOk()->assertJsonPath('data.0.status', 'resolved');
        $this->postJson(self::URL.'/apply', $this->applyBody([$item], ['organization_id' => $this->org->id]))->assertUnprocessable();
        $this->assertStock($variant, '1.0000', '1.0000');
    }

    public function test_records_link_the_business_documents(): void
    {
        $variant = $this->broken();

        $this->actingAs($this->owner)->getJson(self::URL."/records?warehouse_id={$this->showroom->id}&product_variant_id={$variant->id}")
            ->assertOk()->assertJsonCount(1, 'data.vanished_reservations')->assertJsonCount(1, 'data.movements')
            ->assertJsonStructure(['data' => ['reservations', 'orders', 'procurements', 'transfers', 'data_resets']]);
    }

    public function test_schedule_is_saved_per_organization_and_audited(): void
    {
        $this->actingAs($this->owner)->put(self::URL.'/schedule', ['enabled' => true, 'frequency' => 'weekly'])->assertRedirect();

        $this->assertSame(['enabled' => true, 'frequency' => 'weekly'], $this->org->fresh()->settings['inventory_integrity']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.integrity.schedule_updated', 'organization_id' => $this->org->id]);
        $this->putJson(self::URL.'/schedule', ['enabled' => true, 'frequency' => 'hourly'])->assertUnprocessable();
    }

    public function test_product_page_warns_only_authorized_members(): void
    {
        $variant = $this->broken();
        $healthy = $this->stocked('FINE', '1.0000');

        $this->actingAs($this->owner)->get("/catalog/products/{$variant->product_id}")->assertInertia(fn (Assert $page) => $page
            ->where('integrity.anomalies.0.type', 'reserved_without_holds')
            ->where('integrity.url', self::URL.'?product='.$variant->product_id));
        $this->get("/catalog/products/{$healthy->product_id}")->assertInertia(fn (Assert $page) => $page->has('integrity.anomalies', 0));
        $this->get(self::URL.'?product='.$healthy->product_id)->assertInertia(fn (Assert $page) => $page->where('summary.total', 0));

        $this->actingAs($this->member(['products.view', 'inventory.view']))->get("/catalog/products/{$variant->product_id}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('integrity', null));
    }
}
