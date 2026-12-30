<?php

namespace Tests\Feature\CommercialPolicies;

use App\Actions\Documents\CreateSourcedInvoiceAction;
use App\Actions\Documents\IssueInvoiceAction;
use App\Actions\Exchanges\CreateCustomerExchangeAction;
use App\Actions\Exchanges\FulfillCustomerExchangeReplacementAction;
use App\Actions\Exchanges\ReceiveCustomerExchangeReturnAction;
use App\Actions\Exchanges\SettleCustomerExchangePaymentAction;
use App\Models\CreditNote;
use App\Models\FinancialAccount;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Documents\InvoicedQuantityLedger;
use Illuminate\Support\Str;
use Tests\Support\PosTestCase;

/** CP-06: an exchange on a POS sale billed by partial invoices credits the right invoice and makes the replacement invoiceable. */
class SourcedExchangeTest extends PosTestCase
{
    public function test_exchange_credits_the_partial_invoice_and_the_replacement_can_be_invoiced_once(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $warehouse = $this->createWarehouse($organization);
        $settings = $organization->settings ?? [];
        $settings['return_policy'] = ['enabled' => true, 'window_minutes' => 10080, 'allow_partial' => true, 'allow_full' => true, 'manager_override_allowed' => false, 'require_reason' => true, 'default_disposition' => 'restock'];
        $settings['commercial_policies']['invoicing_modes'] = ['partial_invoices' => true, 'consolidated_invoices' => false];
        $organization->settings = $settings;
        $organization->save();
        $variant = $this->createProduct($organization, 'Lampe', 'EX-A', ['default_sale_price' => '1000.0000'])->variants->first();
        $replacement = $this->createProduct($organization, 'Lampe XL', 'EX-B', ['default_sale_price' => '1200.0000'])->variants->first();
        $this->activate($owner, $organization, $store);
        $this->openStock($owner, $organization, $warehouse, $variant, '3.0000');
        $this->openStock($owner, $organization, $warehouse, $replacement, '2.0000');
        $this->actingAs($owner)->post(route('pos.sales.store'), $this->posPayload($warehouse, [$this->posCatalogLine($variant, ['quantity' => '2.0000'])]))->assertRedirect();
        $order = SalesOrder::query()->where('organization_id', $organization->id)->sole()->fresh(['lines']);
        $line = $order->lines->sole();

        $invoice = app(IssueInvoiceAction::class)->execute($owner, app(CreateSourcedInvoiceAction::class)->execute($owner, ['lines' => [['sales_order_line_id' => $line->id, 'quantity' => '1']]]));
        $this->assertSame('1', (string) (int) $invoice->lines->sole()->quantity);

        // One unit exchanged: the not-invoiced unit comes back first (no credit note), then the replacement is invoiceable.
        $exchange = app(CreateCustomerExchangeAction::class)->execute($owner, $order->fresh(), (string) Str::uuid(),
            [['sales_order_line_id' => $line->id, 'quantity' => '1.0000']], [['product_variant_id' => $replacement->id, 'quantity' => '1.0000']], 'Échange', 'restock');
        app(ReceiveCustomerExchangeReturnAction::class)->execute($owner, $exchange);
        app(FulfillCustomerExchangeReplacementAction::class)->execute($owner, $exchange->fresh());
        $this->assertNull($exchange->customerReturn->lines()->sole()->invoice_line_id);
        $this->assertSame(0, CreditNote::query()->count());

        $account = FinancialAccount::query()->where('organization_id', $organization->id)->first()
            ?? $this->createFinancialAccount($organization, ['type' => 'cash', 'accepted_methods' => ['cash']]);
        app(SettleCustomerExchangePaymentAction::class)->execute($owner, $exchange->fresh(), [[
            'method' => 'cash', 'financial_account_id' => $account->id, 'amount' => $exchange->fresh()->difference_amount, 'payment_date' => now()->toDateString(),
        ]], (string) Str::uuid());

        $rows = app(InvoicedQuantityLedger::class)->rows($order->fresh(['lines']));
        $addendumLine = $order->fresh()->lines()->whereNotNull('sales_order_addendum_id')->sole();
        $this->assertSame(['0.0000', '1.0000'], [$rows[$line->id]['available'], $rows[$addendumLine->id]['available']]);
        $second = app(IssueInvoiceAction::class)->execute($owner, app(CreateSourcedInvoiceAction::class)->execute($owner, ['lines' => [['sales_order_line_id' => $addendumLine->id, 'quantity' => '1']]]));
        $this->assertSame($addendumLine->total_incl_tax, $second->total_incl_tax);
        $this->assertSame('0.0000', app(InvoicedQuantityLedger::class)->rows($order->fresh(['lines']))[$addendumLine->id]['available'], 'replacement invoiced once');
    }
}
