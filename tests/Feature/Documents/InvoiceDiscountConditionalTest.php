<?php

namespace Tests\Feature\Documents;

use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Models\User;
use App\Services\InvoiceDocumentRenderer;
use App\Support\Decimal;
use Tests\Support\DocumentTestCase;

class InvoiceDiscountConditionalTest extends DocumentTestCase
{
    public function test_invoice_without_any_discount_hides_the_remise_column_and_row(): void
    {
        [$owner, , , $order] = $this->documentFixture();

        $invoice = $this->createInvoice($owner, $order);

        $payload = app(InvoiceDocumentRenderer::class)->payload($invoice);

        $this->assertFalse($payload['has_discount']);

        $html = app(InvoiceDocumentRenderer::class)->html($invoice);
        $itemsThead = $this->itemsThead($html);

        $this->assertStringNotContainsString('Remise', $itemsThead);
        $this->assertStringContainsString('Total HT', $html);
        $this->assertStringNotContainsString('Total brut HT', $html);
    }

    public function test_invoice_with_a_line_discount_shows_the_remise_column_and_row(): void
    {
        $owner = User::factory()->create();
        $organization = $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);

        $order = $this->createDraftOrder($owner, $organization, $store);

        $this->addCustomLine($owner, $order, [
            'description' => 'Prestation',
            'unit_price_excl_tax' => '1000.0000',
            'discount_type' => 'percentage',
            'discount_value' => '10.0000',
        ]);

        $order = app(ConfirmSalesOrderAction::class)
            ->execute($owner, $order)
            ->fresh();

        $invoice = $this->createInvoice($owner, $order);

        $payload = app(InvoiceDocumentRenderer::class)->payload($invoice);

        $this->assertTrue($payload['has_discount']);
        $this->assertSame(
            'Remise HT (10 %)',
            $payload['totals']['discount_label']
        );
        $this->assertNotSame('0.0000', $invoice->discount_total);

        $html = app(InvoiceDocumentRenderer::class)->html($invoice);

        $this->assertStringContainsString(
            'Remise',
            $this->itemsThead($html)
        );

        $this->assertStringContainsString('Total brut HT', $html);
        $this->assertStringContainsString('Remise HT (10 %)', $html);
        $this->assertStringContainsString('Total HT', $html);
    }

    public function test_the_totals_rate_appears_only_when_every_line_carries_the_same_percentage(): void
    {
        // FIX-04: one line at 10 % and one undiscounted line: "Remise HT (10 %)" would claim 10 % of the whole subtotal.
        [$owner, $mixed] = $this->twoLineInvoice(['10.0000', null]);
        $payload = app(InvoiceDocumentRenderer::class)->payload($mixed);
        $this->assertSame('Remise HT', $payload['totals']['discount_label']);
        $this->assertSame(['2 000,00', '100,00', '1 900,00'], [$payload['totals']['subtotal'], $payload['totals']['discount'], $payload['totals']['net']]);
        $this->assertSame('100.0000', Decimal::normalize((string) $mixed->discount_total), 'amounts unchanged');
        $this->assertStringNotContainsString('(10 %)', app(InvoiceDocumentRenderer::class)->html($mixed));

        // Two different rates: no single rate is true either.
        [, $rates] = $this->twoLineInvoice(['10.0000', '5.0000'], $owner);
        $this->assertSame('Remise HT', app(InvoiceDocumentRenderer::class)->payload($rates)['totals']['discount_label']);

        // Every line at 10 %: the rate is the rate of the subtotal.
        [, $uniform] = $this->twoLineInvoice(['10.0000', '10.0000'], $owner);
        $this->assertSame('Remise HT (10 %)', app(InvoiceDocumentRenderer::class)->payload($uniform)['totals']['discount_label']);
    }

    /** @param  array<int, ?string>  $rates  one custom line of 1 000 HT per entry; null = no discount */
    private function twoLineInvoice(array $rates, ?User $owner = null): array
    {
        $owner ??= User::factory()->create();
        $organization = $owner->organizations()->first() ?? $this->createOrganization($owner);
        $store = $this->createStore($organization, $owner);
        $order = $this->createDraftOrder($owner, $organization, $store);
        foreach ($rates as $i => $rate) {
            $this->addCustomLine($owner, $order, ['description' => 'Prestation '.$i, 'unit_price_excl_tax' => '1000.0000']
                + ($rate === null ? [] : ['discount_type' => 'percentage', 'discount_value' => $rate]));
        }
        $order = app(ConfirmSalesOrderAction::class)->execute($owner, $order)->fresh();

        return [$owner, $this->createInvoice($owner, $order)];
    }

    private function itemsThead(string $html): string
    {
        $start = strpos($html, '<table class="items">');
        $end = strpos($html, '</thead>', $start ?: 0);

        return substr(
            $html,
            (int) $start,
            (int) $end - (int) $start
        );
    }
}
