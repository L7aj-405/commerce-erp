<?php

namespace Tests\Feature\Finance;

use App\Services\Finance\FinanceUnbilledOrderRegister;
use Tests\Support\UnbilledRegisterTestCase;

/**
 * UX-21 (UX-25) — the unbilled workspace states its FILTERED result and the FULL register apart: the full register ignores category,
 * period and every other filter (same store scope), so a filtered total is never mistaken for the global one. Clock: 2026-11-30.
 */
class UnbilledFilteredVersusFullTotalsTest extends UnbilledRegisterTestCase
{
    public function test_the_page_returns_filtered_rows_and_the_full_register_totals_separately(): void
    {
        $ready = $this->sale('640.0000');
        $this->payOrder($ready, '640.0000');
        $this->handOver($ready);
        $this->sale('300.0000'); // unpaid: « à encaisser »
        $this->sale('900.0000', ['sale_date' => '2026-10-05']); // another month

        $props = $this->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'month' => '2026-11']))->assertOk()->viewData('page')['props'];
        $unbilled = $props['unbilled'];

        // Default view = « Prêtes à facturer » of the month: one order.
        $this->assertSame(1, $unbilled['orders']['total']);
        $this->assertSame(1, $unbilled['indicators'][0]['count']);
        // The month holds two unbilled orders; the full register (all periods) holds three.
        $this->assertSame(2, $unbilled['counts']['all']);
        $this->assertSame(3, $unbilled['register']['counts']['all']);
        $this->assertSame(1, $unbilled['register']['counts']['finalized']);
        $this->assertSame(2, $unbilled['register']['counts']['to_collect']);
        $this->assertSame('1840.0000', $unbilled['register']['indicators'][0]['net'], 'all three orders, whatever the filter (TTC: no tax rate on these lines)');
        $this->assertSame('640.0000', $unbilled['indicators'][0]['net'], 'the filtered total is only the ready order');
    }

    public function test_narrowing_filters_never_change_the_full_register(): void
    {
        $this->sale('100.0000');
        $this->sale('250.0000');
        $base = $this->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'month' => '2026-11', 'u_category' => 'all']))->viewData('page')['props']['unbilled'];
        $narrow = $this->get(route('finance.clients.invoicing', ['section' => 'unbilled', 'month' => '2026-11', 'u_category' => 'to_collect', 'u_search' => 'inexistant']))->viewData('page')['props']['unbilled'];

        $this->assertSame(0, $narrow['orders']['total']);
        $this->assertSame($base['register'], $narrow['register']);
        $this->assertSame(2, $narrow['register']['counts']['all']);
    }

    public function test_the_streamed_full_register_equals_the_full_selection_whatever_the_batch_size(): void
    {
        $ready = $this->sale('640.0000');
        $this->payOrder($ready, '640.0000');
        $this->handOver($ready);
        foreach (['100.0000', '250.0000', '75.5000', '300.0000'] as $i => $total) {
            $this->sale($total, ['sale_date' => $i % 2 === 0 ? '2026-10-05' : '2026-11-05']);
        }
        $register = app(FinanceUnbilledOrderRegister::class);

        $selection = $register->selection($this->org, $this->filters(['u_period' => 'all', 'u_category' => 'all']));
        foreach ([1, 2, 500] as $batch) {
            $streamed = $register->register($this->org, null, $batch);
            $this->assertSame($selection['counts'], $streamed['counts'], "batch {$batch}");
            $this->assertSame($selection['indicators'], $streamed['indicators'], "batch {$batch}");
        }
        $this->assertSame(5, $selection['counts']['all']);
    }
}
