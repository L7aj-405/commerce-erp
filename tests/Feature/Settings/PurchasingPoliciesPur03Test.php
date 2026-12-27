<?php

namespace Tests\Feature\Settings;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Policies\PolicyAudit;
use App\Services\SupplierInvoices\SupplierInvoiceSettings;
use App\Support\InventoryQuantity;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SupplierInvoiceTestCase;

/** PUR-03 (D-A4, D-A7): organisation-level supplier-invoice activation and purchase approval threshold. */
class PurchasingPoliciesPur03Test extends SupplierInvoiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);
    }

    private function policy(Organization $organization, ?bool $value): void
    {
        $organization->forceFill(['supplier_invoices_enabled' => $value])->save();
    }

    private function assertSupplierInvoices(User $user, bool $enabled): void
    {
        $this->actingAs($user)->get(route('finance.supplier-invoices.index'))->assertStatus($enabled ? 200 : 404);
        $this->get(route('settings.commercial-policies.show'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.supplier_invoices', $enabled));
    }

    public function test_without_a_policy_the_platform_flag_applies(): void
    {
        [$owner, $organization] = $this->invoiceFixture();

        foreach ([true, false] as $flag) {
            config(['supplier_invoices.enabled' => $flag]);
            $this->assertSame($flag, app(SupplierInvoiceSettings::class)->enabledFor($organization->fresh()));
            $this->assertSame($flag, app(SupplierInvoiceSettings::class)->enabledFor(null));
            $this->assertSupplierInvoices($owner, $flag);
        }
    }

    public function test_disabling_one_organisation_leaves_the_others_on_the_platform_flag(): void
    {
        config(['supplier_invoices.enabled' => true]);
        [$owner, $organization] = $this->invoiceFixture('A');
        [$otherOwner] = $this->invoiceFixture('B');
        $this->policy($organization, false);

        $this->assertSupplierInvoices($owner, false);
        $this->assertSupplierInvoices($otherOwner, true);
    }

    public function test_an_organisation_can_enable_the_feature_while_the_platform_flag_is_off(): void
    {
        config(['supplier_invoices.enabled' => false]);
        [$owner, $organization] = $this->invoiceFixture('A');
        [$otherOwner] = $this->invoiceFixture('B');
        $this->policy($organization, true);

        $this->assertSupplierInvoices($owner, true);
        $this->assertSupplierInvoices($otherOwner, false);
    }

    public function test_the_settings_page_saves_both_policies_and_audits_them(): void
    {
        config(['supplier_invoices.enabled' => false]);
        [$owner, $organization] = $this->invoiceFixture();
        $url = route('settings.commercial-policies.purchasing');

        $this->actingAs($owner)->put($url, ['supplier_invoices_enabled' => true, 'reason' => 'Activation des factures'])
            ->assertSessionHasNoErrors();
        $this->put($url, ['purchase_approval_threshold' => '1500.5', 'reason' => 'Contrôle des achats'])
            ->assertSessionHasNoErrors();

        $organization->refresh();
        $this->assertTrue((bool) $organization->supplier_invoices_enabled);
        $this->assertSame('1500.5000', InventoryQuantity::normalize((string) $organization->purchase_approval_threshold));
        $this->assertSame(2, AuditLog::query()->where('organization_id', $organization->id)->where('event', PolicyAudit::EVENT)->count());

        $this->get(route('settings.commercial-policies.show'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('purchasing.supplier_invoices', true)
            ->where('purchasing.approval_threshold', '1500.5000'));

        // Empty values return to the platform flag and to « no approval ».
        $this->put($url, ['supplier_invoices_enabled' => null, 'reason' => 'Retour à la plateforme'])->assertSessionHasNoErrors();
        $this->put($url, ['purchase_approval_threshold' => null, 'reason' => 'Plus d’approbation'])->assertSessionHasNoErrors();
        $organization->refresh();
        $this->assertNull($organization->supplier_invoices_enabled);
        $this->assertNull($organization->purchase_approval_threshold);
    }

    public function test_users_without_settings_update_are_refused(): void
    {
        [, $organization, $store] = $this->invoiceFixture();
        $viewer = User::factory()->create();
        $this->addOrganizationMember($organization, $viewer, ['settings.view'], roleName: 'Lecteur');
        $this->addStoreMember($store, $viewer);
        $this->activate($viewer, $organization, $store);

        $this->actingAs($viewer)->put(route('settings.commercial-policies.purchasing'), ['supplier_invoices_enabled' => true, 'reason' => 'Tentative refusée'])
            ->assertForbidden();
        $this->get(route('settings.commercial-policies.show'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('purchasing', null));
        $this->assertNull($organization->fresh()->supplier_invoices_enabled);
    }
}
