<?php

namespace Tests\Feature\Platform;

use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\PlatformTestCase;

/**
 * The server side of the navigation contract. tests/Fixtures/navigation-manifest.json is generated from the registry
 * (resources/js/layouts/navigation.tsx; the frontend test fails when they drift) and every rule in it is checked here
 * in both directions: what the menu offers opens, and no other permission set, store context or Test Mode state opens
 * it. Menu visibility is never the authorization.
 */
class NavigationDestinationAuthorizationTest extends PlatformTestCase
{
    /**
     * The contact directory is ONE page. The server also serves it to a customers-only or suppliers-only member, forced to
     * that role; the menu offers them their own view and not the views the server would silently narrow.
     */
    private const DIRECTORY_PERMISSIONS = ['contacts.view', 'customers.view', 'suppliers.view'];

    /** POS renders without a store only to ask for one, so the menu keeps it for members who have an active store. */
    private const OPENS_ONLY_TO_ASK_FOR_A_STORE = ['/pos'];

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

    /** @return list<array{kind:string,href:string,anyOf:list<string>,allOf:list<string>,needsStore:bool,testMode:bool,organizationAdmin:bool}> */
    private function manifest(string $kind = 'page'): array
    {
        $entries = json_decode((string) file_get_contents(base_path('tests/Fixtures/navigation-manifest.json')), true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_filter($entries, fn (array $entry): bool => $entry['kind'] === $kind));
    }

    /** @return list<array<string,mixed>> menu destinations and the page tabs that link between Finance clients pages */
    private function destinations(): array
    {
        return [...$this->manifest('page'), ...$this->manifest('tab')];
    }

    /** @return list<string> every permission the application defines */
    private function universe(): array
    {
        return array_keys(config('platform.permissions'));
    }

    /** @param list<string> $permissions */
    private function member(array $permissions, bool $withStore = true): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->organization, $user, $permissions, 'active', 'R'.Str::random(8));
        if ($withStore) {
            $this->addStoreMember($this->store, $user);
            $this->activate($user, $this->organization, $this->store);
        } else {
            $user->active_organization_id = $this->organization->getKey();
            $user->active_store_id = null;
            $user->save();
        }

        return $user;
    }

    private function url(string $href): string
    {
        return str_replace('{organization}', (string) $this->organization->getKey(), $href);
    }

    private function statusFor(User $user, string $href): int
    {
        return $this->actingAs($user)->get($this->url($href))->getStatusCode();
    }

    public function test_the_permissions_the_menu_asks_for_open_each_page(): void
    {
        $refused = [];
        $members = [];
        foreach ($this->destinations() as $entry) {
            if ($entry['organizationAdmin']) {
                continue;
            }
            foreach ($entry['anyOf'] === [] ? [null] : $entry['anyOf'] as $permission) {
                $set = array_values(array_unique(array_filter([$permission, ...$entry['allOf']])));
                $user = $members[implode(',', $set)] ??= $this->member($set);
                if (($status = $this->statusFor($user, $entry['href'])) !== 200) {
                    $refused[$entry['href'].' ['.implode('+', $set).']'] = $status;
                }
            }
        }

        $this->assertSame([], $refused);
    }

    public function test_no_other_permission_set_opens_a_page_the_menu_hides(): void
    {
        $served = [];
        $members = [];
        foreach ($this->destinations() as $entry) {
            if ($entry['anyOf'] === []) {
                continue; // member-level pages
            }
            $directory = $entry['href'] === '/contacts' || str_starts_with($entry['href'], '/contacts?');
            // The largest permission sets the menu rejects: everything but one required group.
            $withheld = [$directory ? self::DIRECTORY_PERMISSIONS : $entry['anyOf'], ...array_map(fn (string $p): array => [$p], $entry['allOf'])];
            foreach ($withheld as $missing) {
                $user = $members[implode(',', $missing)] ??= $this->member(array_values(array_diff($this->universe(), $missing)));
                if (($status = $this->statusFor($user, $entry['href'])) !== 403) {
                    $served[$entry['href'].' without '.implode('+', $missing)] = $status;
                }
            }
        }

        $this->assertSame([], $served);
    }

    public function test_the_store_requirement_matches_the_server(): void
    {
        $everything = $this->member($this->universe(), withStore: false);
        $wrong = [];
        foreach ($this->destinations() as $entry) {
            $status = $this->statusFor($everything, $entry['href']);
            if (in_array($entry['href'], self::OPENS_ONLY_TO_ASK_FOR_A_STORE, true)) {
                $this->assertSame(200, $status);
                $this->assertTrue($entry['needsStore']);

                continue;
            }
            if ($entry['needsStore'] === ($status === 200)) {
                $wrong[$entry['href']] = ['needsStore' => $entry['needsStore'], 'status without a store' => $status];
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_test_mode_serves_exactly_what_the_menu_keeps(): void
    {
        $this->activate($this->owner, $this->organization, $this->store);
        $this->actingAs($this->owner);
        $this->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();

        $wrong = [];
        foreach (['page', 'tab', 'account', 'action'] as $kind) {
            foreach ($this->manifest($kind) as $entry) {
                $status = $this->get($this->url($entry['href']))->getStatusCode();
                if ($entry['testMode'] !== ($status === 200)) {
                    $wrong[$kind.' '.$entry['href']] = ['testMode' => $entry['testMode'], 'status' => $status];
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_the_supplier_invoice_flag_closes_the_routes_the_menu_hides(): void
    {
        $user = $this->member($this->universe());
        $this->assertSame(200, $this->statusFor($user, '/finance/factures-fournisseurs'));

        config(['supplier_invoices.enabled' => false]);
        foreach (['/finance/factures-fournisseurs', '/finance/factures-fournisseurs/nouvelle'] as $href) {
            $this->assertSame(404, $this->statusFor($user, $href), $href);
        }
    }

    public function test_account_pages_stay_open_to_every_member(): void
    {
        $nobody = $this->member([]);
        foreach ($this->manifest('account') as $entry) {
            $this->assertSame(200, $this->statusFor($nobody, $entry['href']), $entry['href']);
        }
    }

    public function test_each_quick_create_action_opens_with_only_its_menu_permission(): void
    {
        // The permission buildQuickActions() asks for before offering each action.
        $permissions = [
            '/pos' => 'pos.access',
            '/finance/factures-fournisseurs/nouvelle' => 'supplier_invoices.manage',
            '/catalog/products/create' => 'products.create',
            '/contacts/create' => 'contacts.create',
        ];
        $this->assertSame(array_keys($permissions), array_column($this->manifest('action'), 'href'));

        $wrong = [];
        foreach ($permissions as $href => $permission) {
            $allowed = $this->statusFor($this->member([$permission]), $href);
            $denied = $this->statusFor($this->member([]), $href);
            if ([$allowed, $denied] !== [200, 403]) {
                $wrong[$href] = ['with '.$permission => $allowed, 'without' => $denied];
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_the_shared_mcp_administrator_fact_matches_the_ai_mcp_page(): void
    {
        $admin = $this->member([]);
        $membership = $admin->organizationMemberships()->where('organization_id', $this->organization->getKey())->firstOrFail();
        $membership->role_id = $this->organization->roles()->where('slug', 'admin')->firstOrFail()->getKey();
        $membership->save();
        $this->activate($this->owner, $this->organization, $this->store);

        // Settings permissions alone do not make an AI/MCP administrator.
        $cases = [[$this->owner, true], [$admin, true], [$this->member(['settings.view', 'settings.update']), false], [$this->member([]), false]];
        foreach ($cases as [$user, $expected]) {
            $props = $this->actingAs($user)->get('/settings/ai-mcp')->assertOk()->viewData('page')['props'];
            $this->assertSame($expected, $props['tenant']['administers_mcp']);
            $this->assertSame($expected, $props['canAdminister']);
        }
    }
}
