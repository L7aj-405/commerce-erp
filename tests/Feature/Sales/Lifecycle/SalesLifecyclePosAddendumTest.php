<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Actions\Documents\CreateFullInvoiceFromSalesOrderAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Pos\AddItemsToCompletedPosOrderAction;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Finance\CustomerFinancialPositionService;
use App\Services\SalesOrderPaymentCalculator;
use Illuminate\Support\Str;
use Tests\Support\PosTestCase;

/** FC-03.3-UAT group G: money visibility of an unpaid POS complement before and after invoicing. */
class SalesLifecyclePosAddendumTest extends PosTestCase
{
    /** @return array{string, string, string, string} order remaining, receivable, unbilled, total to collect */
    private function afterComplement(bool $invoiceFirst): array
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $variant = $this->createProduct($organization, 'Article comptoir', 'QA-ADD', ['default_sale_price' => '100.0000'])->variants->first();
        $customer = $this->createCustomer($organization, 'Client comptoir QA', ['type' => 'company', 'company_name' => 'QA SARL']);
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '5.0000');
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant)], ['customer_id' => $customer->id]))
            ->assertSessionHasNoErrors();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->sole();
        if ($invoiceFirst) {
            app(IssueInvoiceAction::class)->execute($owner, app(CreateFullInvoiceFromSalesOrderAction::class)->execute($owner, $order->fresh()));
        }

        app(AddItemsToCompletedPosOrderAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(), [['product_variant_id' => $variant->id, 'quantity' => '1.0000']]);

        $position = app(CustomerFinancialPositionService::class)->forCustomers($organization->fresh(), [$customer->id], $owner)[$customer->id];

        return array_map(fn ($value) => bcadd((string) $value, '0', 4), [
            app(SalesOrderPaymentCalculator::class)->remainingAmount($order->fresh()), $position['receivable'], $position['unbilled'], $position['total_to_collect'],
        ]);
    }

    public function test_g11_an_unpaid_complement_before_invoicing_is_unbilled_exposure(): void
    {
        $this->assertSame(['100.0000', '0.0000', '100.0000', '100.0000'], $this->afterComplement(false));
    }

    /**
     * FC033-D02 (DEFECT of visibility, current behaviour pinned): after an invoice, the unpaid complement is due on the
     * order but is neither a receivable nor unbilled exposure until a replacement invoice version is issued.
     */
    public function test_defect_fc033_d02_an_unpaid_complement_after_invoicing_disappears_from_the_amount_to_collect(): void
    {
        $this->assertSame(['100.0000', '0.0000', '0.0000', '0.0000'], $this->afterComplement(true));
    }
}
