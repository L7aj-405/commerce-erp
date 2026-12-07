<?php

namespace Tests\Feature\Settings;

use App\Models\Organization;
use App\Models\User;
use App\Services\Finance\Experience\FinanceExperienceResolver;
use App\Services\Finance\Experience\FinanceFeatureRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SalesTestCase;

class FinanceExperienceTest extends SalesTestCase
{
    use RefreshDatabase;

    private User $owner;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->org = $this->createOrganization($this->owner);
        $this->createStore($this->org, $this->owner);
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->addOrganizationMember($this->org, $user, $permissions);
        $this->activate($user, $this->org);

        return $user;
    }

    private function save(array $payload, ?User $actor = null)
    {
        $revision = app(FinanceExperienceResolver::class)->revision($this->org->fresh());

        return $this->actingAs($actor ?? $this->owner)->from('/settings/finance-experience')
            ->put('/settings/finance-experience', $payload + ['revision' => $revision]);
    }

    private function enabled(?Organization $organization = null): array
    {
        return app(FinanceExperienceResolver::class)->enabled(($organization ?? $this->org)->fresh());
    }

    private function shared(?User $actor = null): array
    {
        $props = null;
        $this->actingAs($actor ?? $this->owner)->get('/settings/finance-experience')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props['financeExperience'];
    }

    public function test_new_and_existing_organizations_keep_the_complete_experience_until_someone_chooses(): void
    {
        $this->assertNull($this->org->fresh()->finance_experience_profile);
        $this->assertSame(FinanceFeatureRegistry::ids(), $this->enabled());
        $this->assertSame(['profile' => null, 'enabled' => FinanceFeatureRegistry::ids(), 'live' => [], 'simplified' => false], $this->shared());

        // An unrecognised stored value fails open.
        DB::table('organizations')->where('id', $this->org->id)->update(['finance_experience_profile' => 'platinum']);
        $this->assertSame(FinanceFeatureRegistry::ids(), $this->enabled());
    }

    public function test_presets_are_nested_consistent_and_translated(): void
    {
        $essential = FinanceFeatureRegistry::preset('essential');
        $standard = FinanceFeatureRegistry::preset('standard');
        $advanced = FinanceFeatureRegistry::preset('advanced');
        $this->assertSame([], array_diff($essential, $standard));
        $this->assertSame([], array_diff($standard, $advanced));
        $this->assertSame(FinanceFeatureRegistry::ids(), $advanced);

        $translations = file_get_contents(resource_path('js/i18n/translations.ts'));
        foreach (FinanceFeatureRegistry::ids() as $id) {
            $this->assertSame(2, substr_count($translations, "\"fx.f.{$id}\":"), "label of {$id} in French and Arabic");
            $this->assertSame(2, substr_count($translations, "\"fx.d.{$id}\":"), "description of {$id}");
            if (FinanceFeatureRegistry::isLocked($id)) {
                $this->assertContains($id, $essential);
            }
        }
        foreach ([$essential, $standard, $advanced] as $set) {
            foreach ($set as $id) {
                $this->assertSame([], array_diff(FinanceFeatureRegistry::requirements($id), $set), "requirements of {$id}");
            }
        }
    }

    public function test_a_personalised_choice_adds_one_advanced_feature_to_essential_without_the_rest(): void
    {
        $essential = FinanceFeatureRegistry::preset('essential');
        $this->save(['profile' => 'custom', 'base' => 'essential', 'features' => [...$essential, 'fin.reports.profitability']])
            ->assertSessionHasNoErrors();

        $this->assertSame([], array_diff($essential, $this->enabled()));
        $this->assertSame(['fin.reports.profitability'], array_values(array_diff($this->enabled(), $essential)));
        $this->assertSame(['base' => 'essential', 'overrides' => ['fin.reports.profitability' => true]], $this->org->fresh()->finance_experience_config);
    }

    public function test_switching_profiles_keeps_and_restores_the_personalised_choice(): void
    {
        $custom = [...FinanceFeatureRegistry::preset('essential'), 'fin.collection.aging'];
        $this->save(['profile' => 'custom', 'base' => 'essential', 'features' => $custom])->assertSessionHasNoErrors();
        $stored = $this->org->fresh()->finance_experience_config;

        foreach (FinanceFeatureRegistry::PRESETS as $preset) {
            $this->save(['profile' => $preset])->assertSessionHasNoErrors();
            $this->assertSame(FinanceFeatureRegistry::preset($preset), $this->enabled());
            $this->assertEquals($stored, $this->org->fresh()->finance_experience_config);
        }

        $this->actingAs($this->owner)->get('/settings/finance-experience')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/FinanceExperience')
            ->where('profile', 'advanced')
            ->where('custom.base', 'essential')
            ->has('custom.features', count($custom)));
    }

    public function test_invalid_choices_and_stale_screens_are_refused_without_writing(): void
    {
        $all = FinanceFeatureRegistry::ids();
        $this->save(['profile' => 'platinum'])->assertSessionHasErrors('profile');
        $this->save(['profile' => 'custom', 'features' => $all])->assertSessionHasErrors('base');
        $this->save(['profile' => 'custom', 'base' => 'advanced'])->assertSessionHasErrors('features');
        $this->save(['profile' => 'custom', 'base' => 'advanced', 'features' => [...$all, 'fin.payroll']])->assertSessionHasErrors('features');
        // Forecast without the schedules and promises it is built from.
        $this->save(['profile' => 'custom', 'base' => 'essential', 'features' => ['fin.collection.forecast']])->assertSessionHasErrors('features');
        $this->assertNull($this->org->fresh()->finance_experience_profile);

        $this->save(['profile' => 'essential'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->put('/settings/finance-experience', ['profile' => 'standard', 'revision' => 'stale'])
            ->assertSessionHasErrors('revision');
        $this->assertSame('essential', $this->org->fresh()->finance_experience_profile);
    }

    public function test_locked_core_cannot_be_switched_off(): void
    {
        $this->save(['profile' => 'custom', 'base' => 'essential', 'features' => []])->assertSessionHasNoErrors();

        $locked = array_values(array_filter(FinanceFeatureRegistry::ids(), FinanceFeatureRegistry::isLocked(...)));
        $this->assertSame($locked, $this->enabled());
    }

    public function test_only_settings_managers_change_it_and_only_for_their_organization(): void
    {
        $viewer = $this->member(['settings.view']);
        $accountant = $this->member(['finance.view']);
        $this->actingAs($viewer)->get('/settings/finance-experience')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('canUpdate', false));
        $this->save(['profile' => 'essential'], $viewer)->assertForbidden();
        $this->actingAs($accountant)->get('/settings/finance-experience')->assertForbidden();
        $this->save(['profile' => 'essential'], $accountant)->assertForbidden();
        $this->assertNull($this->org->fresh()->finance_experience_profile);

        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner);
        $this->save(['profile' => 'essential'])->assertSessionHasNoErrors();
        $this->assertNull($other->fresh()->finance_experience_profile);
        $this->assertSame(FinanceFeatureRegistry::ids(), $this->enabled($other));
    }

    public function test_the_choice_grants_no_permission(): void
    {
        $this->save(['profile' => 'advanced'])->assertSessionHasNoErrors();
        $sales = $this->member(['sales_orders.view']);

        $this->actingAs($sales)->get('/finance/clients')->assertForbidden();
        $this->actingAs($sales)->get('/finance/situation-fin-de-mois')->assertForbidden();
    }

    public function test_saving_is_audited_and_leaves_other_settings_alone(): void
    {
        $this->org->update(['settings' => ['timezone' => 'Africa/Casablanca', 'fulfillment_mode' => 'advanced']]);

        $this->save(['profile' => 'standard'])->assertSessionHasNoErrors();

        $this->assertSame(['timezone' => 'Africa/Casablanca', 'fulfillment_mode' => 'advanced'], $this->org->fresh()->settings);
        $this->assertDatabaseHas('audit_logs', ['organization_id' => $this->org->id, 'event' => 'organization.settings_changed']);
    }

    public function test_the_generic_settings_update_is_partial_and_cannot_erase_the_choice(): void
    {
        $this->org->update(['settings' => ['fulfillment_mode' => 'advanced', 'return_policy' => ['enabled' => true, 'window_value' => 7]]]);
        $this->save(['profile' => 'essential'])->assertSessionHasNoErrors();
        $url = route('organizations.settings.update', $this->org);

        $this->actingAs($this->owner)->patch($url, ['settings' => ['timezone' => 'Africa/Casablanca']])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->patch($url, ['settings' => ['return_policy' => ['window_value' => 14]]])->assertSessionHasNoErrors();

        $organization = $this->org->fresh();
        $this->assertSame('essential', $organization->finance_experience_profile);
        $this->assertEquals([
            'fulfillment_mode' => 'advanced', 'timezone' => 'Africa/Casablanca',
            'return_policy' => ['enabled' => true, 'window_value' => 14],
        ], $organization->settings);

        // An explicit null is the way to reset a key.
        $this->actingAs($this->owner)->patch($url, ['settings' => ['return_policy' => null]])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('return_policy', $this->org->fresh()->settings);
        $this->assertSame('advanced', $this->org->fresh()->settings['fulfillment_mode']);
    }

    public function test_the_generic_settings_update_refuses_invalid_payloads(): void
    {
        $url = route('organizations.settings.update', $this->org);
        $before = $this->org->fresh()->settings;

        $this->actingAs($this->owner)->patch($url, ['settings' => ['a', 'b']])->assertSessionHasErrors('settings');
        $this->actingAs($this->owner)->patch($url, ['settings' => ['timezone' => 'Mars/Base']])->assertSessionHasErrors('settings.timezone');
        $this->actingAs($this->owner)->patch($url, ['settings' => ['fulfillment_mode' => 'teleport']])->assertSessionHasErrors('settings.fulfillment_mode');
        $this->actingAs($this->owner)->patch($url, ['settings' => ['finance_experience_profile' => 'essential']])->assertSessionHasErrors('settings.finance_experience_profile');

        $this->assertSame($before, $this->org->fresh()->settings);
        $this->assertNull($this->org->fresh()->finance_experience_profile);
    }

    public function test_records_needing_action_bring_a_hidden_view_back_for_permitted_members_only(): void
    {
        $this->save(['profile' => 'essential'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->shared()['live']);

        $customer = $this->createCustomer($this->org);
        DB::table('customer_payment_promises')->insert([
            'organization_id' => $this->org->id, 'customer_id' => $customer->id, 'promised_date' => '2026-12-20', 'amount' => '100.0000',
            'currency_code' => 'MAD', 'status' => 'open', 'created_by_user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_financial_terms')->insert([
            'organization_id' => $this->org->id, 'customer_id' => $customer->id, 'credit_enabled' => true, 'credit_limit' => '5000.0000',
            'updated_by_user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $shared = $this->shared();
        // The credit view comes back with the terms form it depends on; the rest of Standard stays hidden.
        $this->assertSame(['fin.customers.terms', 'fin.collection.promises', 'fin.risk.credit'], $shared['live']);
        $this->assertNotContains('fin.collection.aging', $shared['live']);

        $viewer = $this->member(['settings.view']);
        $this->assertSame([], $this->shared($viewer)['live']);

        DB::table('customer_payment_promises')->update(['status' => 'kept']);
        DB::table('customer_financial_terms')->update(['credit_enabled' => false]);
        $this->assertSame([], $this->shared()['live']);
    }

    public function test_the_migration_rolls_back_without_touching_organizations(): void
    {
        $migration = require database_path('migrations/2026_12_07_000001_add_finance_experience_to_organizations.php');
        $this->save(['profile' => 'essential'])->assertSessionHasNoErrors();
        $count = DB::table('organizations')->count();

        $migration->down();
        $this->assertSame($count, DB::table('organizations')->count());
        $migration->up();
        $this->assertNull(DB::table('organizations')->where('id', $this->org->id)->value('finance_experience_profile'));
    }
}
