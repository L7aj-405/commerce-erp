<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\Periods\ManageInventoryPeriodAction;
use App\Models\InventoryPeriodClosure;
use App\Models\User;
use App\Services\Inventory\History\InventoryClosedPeriodGuard;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\InventoryHistoryTestCase;

/** INV-02: history pages and closing routes over HTTP — permissions, hidden values, tenancy, Test Mode and validation. */
class InventoryHistoryHttpInv02Test extends InventoryHistoryTestCase
{
    private const VIEW = 'inventory.periods.view';

    private const CLOSE = 'inventory.periods.close';

    private const REOPEN = 'inventory.periods.reopen';

    private const VALUES = ['inventory.valuation.view', 'product_cost.view'];

    public function test_guests_are_redirected_and_nothing_is_written(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);

        foreach ($this->pages($closure) as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->post(route('inventory.history.closures.store'), ['period_end' => '2026-12-28'])->assertRedirect(route('login'));
        $this->post(route('inventory.history.closures.reopen', $closure->id), ['reason' => 'Intrusion'])->assertRedirect(route('login'));

        $this->assertUntouched($closure);
    }

    public function test_every_page_and_post_needs_the_periods_view_permission(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);
        $user = $this->viewer([self::CLOSE, self::REOPEN, 'inventory.view', ...self::VALUES]);

        foreach ($this->pages($closure) as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
        $this->actingAs($user)->post(route('inventory.history.closures.store'), ['period_end' => '2026-12-28'])->assertForbidden();
        $this->actingAs($user)->post(route('inventory.history.closures.reopen', $closure->id), ['reason' => 'Sans lecture'])->assertForbidden();

        $this->assertUntouched($closure);
    }

    public function test_values_are_absent_without_both_valuation_and_cost_permissions(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);

        foreach ([[], ['inventory.valuation.view'], ['product_cost.view']] as $extra) {
            $user = $this->viewer([self::VIEW, ...$extra]);
            foreach ($this->pages($closure) as $name => $url) {
                $props = $this->props($this->actingAs($user)->get($url)->assertOk());
                $this->assertFalse($props['can']['values'], $name);
                $this->assertSame([], $this->valueKeys($props), "{$name}: ".implode(',', $extra));
                $rows = $props['rows']['data'] ?? [];
                $this->assertNotEmpty($rows, $name);
                foreach ($rows as $row) {
                    $this->assertNotContains('unvalued', $row['flags'] ?? [], $name);
                }
            }
        }
    }

    public function test_a_member_with_both_permissions_receives_the_values(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);
        $user = $this->viewer([self::VIEW, ...self::VALUES]);
        $pages = $this->pages($closure);
        $cable = fn (array $props) => collect($props['rows']['data'])->firstWhere('product_variant_id', $this->cable->id);
        $stand = fn (array $props) => collect($props['rows']['data'])->firstWhere('product_variant_id', $this->stand->id);
        $get = fn (string $name) => $this->props($this->actingAs($user)->get($pages[$name])->assertOk());

        $asOf = $get('as-of');
        $this->assertTrue($asOf['can']['values']);
        $this->assertSame('100.0000', $cable($asOf)['value']);
        $this->assertNull($stand($asOf)['value']);
        $this->assertSame('unvalued', $stand($asOf)['valuation_status']);

        $reconciliation = $get('reconciliation');
        $this->assertSame('100.0000', $cable($reconciliation)['closing_value']);
        $this->assertNull($stand($reconciliation)['closing_value']);
        $this->assertArrayHasKey('closing_value', $reconciliation['totals']);

        $comparison = $get('comparison');
        $this->assertSame('100.0000', $cable($comparison)['current_closing_value']);
        $this->assertNull($stand($comparison)['current_closing_value']);

        $this->assertSame('106.0000', $get('closures.index')['rows']['data'][0]['total_value']);
        $show = $get('closures.show');
        $this->assertSame('106.0000', $show['closure']['total_value']);
        $this->assertSame('100.0000', $cable($show)['value']);
        $this->assertNull($stand($show)['value']);
    }

    public function test_the_pages_render_their_components_and_a_warehouse_filter_forces_warehouse_grouping(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);
        $components = ['as-of' => 'AsOf', 'reconciliation' => 'Reconciliation', 'comparison' => 'Comparison',
            'closures.index' => 'Closures/Index', 'closures.show' => 'Closures/Show'];

        foreach ($this->pages($closure) as $name => $url) {
            $this->actingAs($this->owner)->get($url)->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Inventory/History/'.$components[$name], false));
        }
        foreach (['as-of', 'reconciliation', 'comparison'] as $name) {
            $props = $this->props($this->actingAs($this->owner)
                ->get(route('inventory.history.'.$name, ['warehouse' => $this->warehouse->id, 'group' => 'variant', 'year' => 2026]))->assertOk());
            $this->assertSame('variant_warehouse', $props['filters']['group'], $name);
        }
    }

    public function test_closing_and_reopening_over_http_need_their_own_permissions(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);
        $viewer = $this->viewer([self::VIEW, self::REOPEN]);
        $this->actingAs($viewer)->post(route('inventory.history.closures.store'), ['period_end' => '2026-12-28'])->assertForbidden();
        $closer = $this->viewer([self::VIEW, self::CLOSE]);
        $this->actingAs($closer)->post(route('inventory.history.closures.reopen', $closure->id), ['reason' => 'Sans le droit'])->assertForbidden();

        $this->assertUntouched($closure);
    }

    public function test_a_closing_and_its_reopening_over_http(): void
    {
        $this->at('2026-12-29');
        $user = $this->viewer([self::VIEW, self::CLOSE, self::REOPEN]);

        $response = $this->actingAs($user)->post(route('inventory.history.closures.store'), ['period_end' => '2026-12-28', 'notes' => 'Fin de période']);
        $closure = InventoryPeriodClosure::query()->withoutGlobalScopes()->sole();
        $response->assertSessionHasNoErrors()->assertRedirect(route('inventory.history.closures.show', $closure->id));
        $this->assertSame('Fin de période', $closure->notes);

        $this->actingAs($user)->post(route('inventory.history.closures.reopen', $closure->id), ['reason' => 'abc'])->assertSessionHasErrors('reason');
        $this->assertSame('closed', $closure->fresh()->status);

        $this->actingAs($user)->post(route('inventory.history.closures.reopen', $closure->id), ['reason' => 'Réception oubliée'])
            ->assertSessionHasNoErrors()->assertRedirect(route('inventory.history.closures.index'));
        $this->assertSame('reopened', $closure->fresh()->status);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'inventory_period.reopened')->count());
    }

    public function test_another_organisations_closings_and_rows_are_invisible(): void
    {
        $otherOwner = User::factory()->create();
        $other = $this->createOrganization($otherOwner, 'Autre société');
        $this->activate($otherOwner, $other, $this->createStore($other, $otherOwner));
        $warehouse = $this->createWarehouse($other, 'Dépôt tiers');
        $variant = $this->createProduct($other, 'Micro tiers', 'MIC-OTHER')->variants->firstOrFail();
        $this->rawMovement($other, $warehouse, $variant, '2', null, $otherOwner);
        $this->at('2026-12-29');
        $foreign = app(ManageInventoryPeriodAction::class)->close($otherOwner, $other->fresh(), self::DAY0);

        $this->actingAs($this->owner)->get(route('inventory.history.closures.show', $foreign->id))->assertNotFound();
        $this->actingAs($this->owner)->post(route('inventory.history.closures.reopen', $foreign->id), ['reason' => 'Intrusion'])->assertNotFound();
        $this->assertSame('closed', (string) DB::table('inventory_period_closures')->where('id', $foreign->id)->value('status'));
        $this->assertNull(app(InventoryClosedPeriodGuard::class)->closedThrough($this->organization->id));

        $index = $this->props($this->actingAs($this->owner)->get(route('inventory.history.closures.index'))->assertOk());
        $this->assertSame([], $index['rows']['data']);
        $this->assertNull($index['closed_through']);
        foreach (['as-of', 'reconciliation', 'comparison'] as $name) {
            $props = $this->props($this->actingAs($this->owner)->get(route('inventory.history.'.$name, ['year' => 2026]))->assertOk());
            $this->assertNotContains($variant->id, array_column($props['rows']['data'], 'product_variant_id'), $name);
            $this->assertNotContains($warehouse->id, array_column($props['warehouses'], 'id'), $name);
            $this->actingAs($this->owner)->get(route('inventory.history.'.$name, ['warehouse' => $warehouse->id]))->assertSessionHasErrors('warehouse');
        }
    }

    /** Test Mode refuses routes outside its allowlist before the controller: GET goes back to Test Mode, POST is 403. */
    public function test_history_is_unavailable_in_test_mode(): void
    {
        $this->at('2026-12-29');
        $closure = $this->closePeriod(self::DAY0);
        $this->actingAs($this->owner)->post('/test-mode/policy', ['enabled' => true])->assertRedirect();
        $this->post('/test-mode/enter')->assertRedirect();
        $this->get('/test-mode')->assertOk();
        $this->assertTrue(app(SandboxContext::class)->isSandbox());

        foreach ($this->pages($closure) as $url) {
            $this->get($url)->assertRedirect('/test-mode');
        }
        $this->postJson(route('inventory.history.closures.store'), ['period_end' => '2026-12-28'])
            ->assertForbidden()->assertJsonPath('code', 'SANDBOX_DOMAIN_UNAVAILABLE');
        $this->postJson(route('inventory.history.closures.reopen', $closure->id), ['reason' => 'Mode test'])
            ->assertForbidden()->assertJsonPath('code', 'SANDBOX_DOMAIN_UNAVAILABLE');
        $this->post('/test-mode/leave')->assertRedirect();
        $this->get('/test-mode')->assertOk();
        $this->assertFalse(app(SandboxContext::class)->isSandbox());

        $this->assertSame(1, DB::table('inventory_period_closures')->count());
        $this->assertSame('closed', (string) DB::table('inventory_period_closures')->value('status'));
    }

    public function test_dates_ranges_and_years_are_validated(): void
    {
        $owner = fn () => $this->actingAs($this->owner);

        $owner()->get(route('inventory.history.as-of', ['date' => '27/12/2026']))->assertSessionHasErrors('date');
        $owner()->get(route('inventory.history.as-of', ['date' => '2099-01-01']))->assertSessionHasErrors('date');
        $owner()->get(route('inventory.history.reconciliation', ['from' => 'hier']))->assertSessionHasErrors('from');
        $owner()->get(route('inventory.history.reconciliation', ['to' => '2026-13-01']))->assertSessionHasErrors('to');
        $owner()->get(route('inventory.history.reconciliation', ['from' => '2026-12-27', 'to' => '2026-12-26']))->assertSessionHasErrors('to');
        $owner()->get(route('inventory.history.reconciliation', ['from' => '2024-01-01', 'to' => '2027-01-01']))->assertSessionHasErrors('to');
        $owner()->get(route('inventory.history.comparison', ['year' => 1999]))->assertSessionHasErrors('year');
        $owner()->get(route('inventory.history.comparison', ['year' => 2099]))->assertSessionHasErrors('year');
    }

    public function test_a_range_of_exactly_three_years_is_accepted(): void
    {
        $this->actingAs($this->owner)->get(route('inventory.history.reconciliation', ['from' => '2024-01-01', 'to' => '2026-12-31']))
            ->assertOk()->assertSessionHasNoErrors();
    }

    public function test_closing_today_a_future_day_or_an_invalid_date_is_refused(): void
    {
        $this->at('2026-12-29');

        foreach (['2026-12-29', '2026-12-30', '28/12/2026', ''] as $end) {
            $this->actingAs($this->owner)->post(route('inventory.history.closures.store'), ['period_end' => $end])->assertSessionHasErrors('period_end');
        }

        $this->assertSame(0, DB::table('inventory_period_closures')->count());
        $this->assertNull(app(InventoryClosedPeriodGuard::class)->closedThrough($this->organization->id));
    }

    /* ---------------------------------------------------------------- helpers */

    /** @return array<string, string> */
    private function pages(InventoryPeriodClosure $closure): array
    {
        return [
            'as-of' => route('inventory.history.as-of', ['date' => self::DAY0]),
            'reconciliation' => route('inventory.history.reconciliation', ['from' => self::DAY0, 'to' => self::DAY0]),
            'comparison' => route('inventory.history.comparison', ['year' => 2026]),
            'closures.index' => route('inventory.history.closures.index'),
            'closures.show' => route('inventory.history.closures.show', $closure->id),
        ];
    }

    /** @param list<string> $permissions */
    private function viewer(array $permissions): User
    {
        $user = $this->member($permissions);
        $this->addStoreMember($this->store, $user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response)->toArray()['props'];
    }

    /**
     * Keys carrying a cost or valuation figure anywhere in the data props.
     *
     * @param  array<string, mixed>  $props
     * @return list<string>
     */
    private function valueKeys(array $props): array
    {
        $found = [];
        $walk = function (array $data) use (&$walk, &$found): void {
            foreach ($data as $key => $item) {
                if (is_string($key) && preg_match('/value|average|unvalued|untracked|valued|valuation|coverage/', $key) === 1) {
                    $found[$key] = true;
                }
                if (is_array($item)) {
                    $walk($item);
                }
            }
        };
        $walk(array_intersect_key($props, array_flip(['rows', 'totals', 'current_totals', 'previous_totals', 'closure', 'checks'])));

        return array_keys($found);
    }

    private function assertUntouched(InventoryPeriodClosure $closure): void
    {
        $this->assertSame(1, DB::table('inventory_period_closures')->count());
        $this->assertSame('closed', (string) DB::table('inventory_period_closures')->where('id', $closure->id)->value('status'));
        $this->assertSame(self::DAY0, app(InventoryClosedPeriodGuard::class)->closedThrough($this->organization->id));
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'inventory_period.reopened')->count());
    }
}
