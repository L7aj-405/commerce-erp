<?php

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\ProductVariant;
use App\Services\OrganizationDataReset\OrganizationDataResetExecutor;
use App\Services\OrganizationDataReset\OrganizationDataResetFailedException;
use App\Services\OrganizationDataReset\OrganizationDataResetPreviewService;
use App\Services\OrganizationDataReset\OrganizationDataResetScope;
use Tests\Support\InventoryIntegrityTestCase;

/**
 * The 2026-10-22 data reset (commit 3cd4d35) deleted Sales reservations without
 * lowering `reserved`. These pin that deleting test orders frees their stock.
 */
class ReservedBalanceResetRegressionTest extends InventoryIntegrityTestCase
{
    private function reset(): void
    {
        $plan = app(OrganizationDataResetPreviewService::class)->preview($this->org, OrganizationDataResetScope::SalesAndDocuments);
        app(OrganizationDataResetExecutor::class)->execute($this->org, $this->owner, $plan);
    }

    private function confirmedOrder(string $sku): ProductVariant
    {
        $variant = $this->stocked($sku, '1.0000');
        $draft = $this->createPosDraft($this->owner, $this->org, $this->store, $this->showroom);
        $this->addCatalogLine($this->owner, $draft, $variant, $this->showroom, ['quantity' => '1.0000']);
        app(ConfirmSalesOrderAction::class)->execute($this->owner, $draft->fresh());
        $this->assertStock($variant, '1.0000', '1.0000');

        return $variant;
    }

    public function test_deleting_sales_orders_releases_their_reserved_quantity_and_keeps_other_holds(): void
    {
        $ordered = $this->confirmedOrder('RESET');
        $manual = $this->stocked('MANUAL', '2.0000');
        $this->hold($manual);

        $this->reset();

        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertStock($ordered, '1.0000', '0.0000');
        $this->assertStock($manual, '2.0000', '1.0000');
    }

    public function test_an_existing_mismatch_refuses_the_reset_until_it_is_reconciled(): void
    {
        $ordered = $this->confirmedOrder('RESET');
        $stranded = $this->stocked('STRANDED', '1.0000');
        $balanceId = $this->strand($stranded);

        try {
            $this->reset();
            $this->fail('The reset must not complete over an inconsistent balance.');
        } catch (OrganizationDataResetFailedException) {
            $this->assertDatabaseCount('sales_orders', 1);
            $this->assertStock($ordered, '1.0000', '1.0000');
        }

        app(ReconcileReservedBalanceAction::class)->execute($this->owner, $this->org, $balanceId, 'Counted');
        $this->reset();

        $this->assertStock($ordered, '1.0000', '0.0000');
        $this->assertStock($stranded, '1.0000', '0.0000');
    }
}
