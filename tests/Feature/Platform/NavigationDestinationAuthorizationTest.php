<?php

namespace Tests\Feature\Platform;

use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\PlatformTestCase;

/**
 * Server side of the navigation permission matrix (docs/ux/NAVIGATION_PERMISSION_MATRIX.md): every destination the
 * registry (resources/js/layouts/navigation.tsx) shows for a permission is served to a member holding only that
 * permission, and refused to a member holding none. Menu visibility is never the authorization.
 */
class NavigationDestinationAuthorizationTest extends PlatformTestCase
{
    private User $owner;

    private Organization $organization;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['supplier_invoices.enabled' => true]);

        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner, 'Navigation');
        $this->store = $this->createStore($this->organization, $this->owner, 'Showroom');
    }

    /** Destination => each inner list is one minimal permission set that opens it. @return array<string,list<list<string>>> */
    private function destinations(): array
    {
        $settings = [['settings.view'], ['settings.update']];

        return [
            '/work' => [['follow_ups.view']],
            '/work/recurring' => [['follow_ups.view']],
            '/work/templates' => [['follow_ups.manage_all']],
            '/my-commissions' => [['commissions.own.view']],
            '/work/team' => [['follow_ups.manage_all']],
            '/work/attention' => [['quotations.view'], ['invoices.view'], ['sales_orders.view']],
            '/pos' => [['pos.access']],
            '/quotations' => [['quotations.view']],
            '/sales/orders' => [['sales_orders.view']],
            '/invoices' => [['invoices.view']],
            '/delivery-notes' => [['delivery_notes.view']],
            '/sales/returns' => [['sales_returns.view']],
            '/contacts' => [['contacts.view']],
            '/contacts?role=internal' => [['contacts.view']],
            '/contacts?scope=external' => [['contacts.view']],
            '/contacts?role=client' => [['contacts.view'], ['customers.view']],
            '/contacts?role=supplier' => [['contacts.view'], ['suppliers.view']],
            '/contacts?group=partners' => [['contacts.view']],
            '/procurement' => [['procurement.view']],
            '/procurement/purchase-orders' => [['procurement.view']],
            '/procurement/out-of-stock-articles' => [['procurement.view']],
            '/inventory/stock' => [['inventory.view']],
            '/inventory/movements' => [['inventory.view']],
            '/inventory/transfers' => [['inventory.view']],
            '/inventory/transfer-requests' => [['inventory.transfer_requests.view']],
            '/inventory/warehouses' => [['warehouses.view']],
            '/catalog/products' => [['products.view']],
            '/catalog/products/import' => [['products.import']],
            '/catalog/non-stock-items' => [['quotations.view']],
            '/catalog/purchase-prices' => [['product_cost.view']],
            '/catalog/categories' => [['categories.manage', 'categories.view']],
            '/catalog/brands' => [['brands.manage', 'brands.view']],
            '/catalog/units' => [['units.view']],
            '/catalog/tax-rates' => [['tax_rates.view']],
            '/finance/clients' => [['finance.view']],
            '/finance/clients/comptes' => [['finance.view', 'customers.view']],
            '/finance/clients/facturation' => [['finance.view']],
            '/finance/clients/encaissements' => [['finance.view']],
            '/payments' => [['payments.view']],
            '/finance/clients/creances' => [['finance.view']],
            '/finance/clients/rapports' => [['finance.view']],
            '/finance' => [['finance.view']],
            '/financial-accounts' => [['financial_accounts.view']],
            '/finance/factures-fournisseurs' => [['supplier_invoices.view']],
            '/finance/situation-fin-de-mois/echeanciers-fournisseurs' => [['finance.monthly_situation.view']],
            '/finance/situation-fin-de-mois' => [['finance.monthly_situation.view']],
            '/finance/situation-fin-de-mois/charges-recurrentes' => [['finance.monthly_situation.view']],
            '/finance/commissions' => [['commissions.ledger.view']],
            '/finance/commissions/ledger' => [['commissions.ledger.view']],
            '/finance/commissions/rules' => [['commissions.rules.view']],
            '/document-profile' => $settings,
            '/settings/stores' => [['stores.view']],
            '/contacts/settings' => [['contacts.view']],
            '/document-profile/studio' => $settings,
            '/document-stamp' => $settings,
            '/quotation-settings' => $settings,
            '/return-policy' => $settings,
            '/customer-credit-settings' => [['finance.customers.terms.manage']],
            '/email-settings' => $settings,
            '/integrations/woocommerce' => [['integrations.view']],
            '/integrations/woocommerce/stock-tasks' => [['integrations.woocommerce.stock_tasks.view']],
            '/organizations/{organization}/users-access' => [['members.view']],
            '/activity' => [['audit.view']],
            '/system-health' => [['system.health.view']],
            '/settings/maintenance/inventory-integrity' => [['inventory.integrity.view']],
            '/organization-backups' => [['organization_backups.view']],
            '/settings/data-reset' => [['system.data_reset']],
        ];
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, 'active', 'R'.Str::random(6));
        $this->addStoreMember($this->store, $user);
        $this->activate($user, $this->organization, $this->store);

        return $user;
    }

    private function statusFor(User $user, string $destination): int
    {
        return $this->actingAs($user)->get(str_replace('{organization}', (string) $this->organization->getKey(), $destination))->getStatusCode();
    }

    public function test_every_permission_gated_destination_is_refused_to_a_member_without_permissions(): void
    {
        $nobody = $this->member([]);
        $served = [];
        foreach (array_keys($this->destinations()) as $destination) {
            if (($status = $this->statusFor($nobody, $destination)) !== 403) {
                $served[$destination] = $status;
            }
        }

        $this->assertSame([], $served);
    }

    public function test_each_destination_opens_with_only_the_permission_the_menu_asks_for(): void
    {
        $refused = [];
        foreach ($this->destinations() as $destination => $alternatives) {
            foreach ($alternatives as $permissions) {
                if (($status = $this->statusFor($this->member($permissions), $destination)) !== 200) {
                    $refused[$destination.' ['.implode('+', $permissions).']'] = $status;
                }
            }
        }

        $this->assertSame([], $refused);
    }

    public function test_supplier_consultations_need_more_than_the_menu_permission(): void
    {
        // Pre-existing and unchanged: the menu asks for procurement.view; the page also requires supplier and quotation access.
        $this->assertSame(403, $this->statusFor($this->member(['procurement.view']), '/procurement/supplier-requests'));
        $this->assertSame(200, $this->statusFor($this->member(['procurement.view', 'suppliers.view', 'quotations.view']), '/procurement/supplier-requests'));
    }

    public function test_category_and_brand_pages_need_the_view_permission_besides_the_menu_one(): void
    {
        // Pre-existing and unchanged: the menu asks for *.manage while the server authorizes *.view.
        foreach (['categories' => '/catalog/categories', 'brands' => '/catalog/brands'] as $resource => $destination) {
            $this->assertSame(403, $this->statusFor($this->member([$resource.'.manage']), $destination), $destination);
            $this->assertSame(200, $this->statusFor($this->member([$resource.'.view']), $destination), $destination);
        }
    }

    public function test_member_level_pages_stay_open_to_every_member(): void
    {
        $nobody = $this->member([]);
        foreach (['/platform', '/settings/ai-mcp', '/account/profile', '/account/notifications', '/security', '/security/sessions'] as $destination) {
            $this->assertSame(200, $this->statusFor($nobody, $destination), $destination);
        }
    }
}
