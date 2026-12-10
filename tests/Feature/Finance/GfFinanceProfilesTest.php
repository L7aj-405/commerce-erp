<?php

namespace Tests\Feature\Finance;

use App\Services\Finance\Experience\FinanceFeatureRegistry;
use PHPUnit\Framework\TestCase;

/** GF-08: the unified module's new presentation features per profile. Presentation only: no feature is a permission or a calculation. */
class GfFinanceProfilesTest extends TestCase
{
    public function test_essential_keeps_the_daily_register_and_hides_the_analysis_extras(): void
    {
        $essential = FinanceFeatureRegistry::preset(FinanceFeatureRegistry::ESSENTIAL);
        $this->assertContains('fin.expenses.register', $essential, 'an ordinary expense can be recorded and paid at every level');
        $this->assertNotContains('fin.overview.forecast', $essential);
        $this->assertNotContains('fin.treasury.pending', $essential);
        $this->assertNotContains('fin.reports.payables', $essential);
    }

    public function test_standard_adds_the_operational_tools_and_advanced_shows_everything(): void
    {
        $standard = FinanceFeatureRegistry::preset(FinanceFeatureRegistry::STANDARD);
        $advanced = FinanceFeatureRegistry::preset(FinanceFeatureRegistry::ADVANCED);
        foreach (['fin.overview.forecast', 'fin.treasury.pending', 'fin.reports.payables', 'fin.expenses.register'] as $id) {
            $this->assertContains($id, $standard);
        }
        $this->assertEqualsCanonicalizing(FinanceFeatureRegistry::ids(), $advanced);
    }

    public function test_every_new_feature_is_listed_with_the_permission_it_still_needs(): void
    {
        $this->assertSame(['finance.monthly_situation.view'], FinanceFeatureRegistry::permissions('fin.expenses.register'));
        $this->assertSame(['finance.monthly_situation.view'], FinanceFeatureRegistry::permissions('fin.overview.forecast'));
        $this->assertContains('financial_accounts.view', FinanceFeatureRegistry::permissions('fin.treasury.pending'));
    }
}
