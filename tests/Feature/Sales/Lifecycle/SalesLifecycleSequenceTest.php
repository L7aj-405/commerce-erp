<?php

namespace Tests\Feature\Sales\Lifecycle;

use App\Models\DeliveryNote;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SalesLifecycleUatTestCase;

/** FC-03.3-UAT groups A (payment / delivery / invoice order) and B (payment x delivery eligibility matrix). */
class SalesLifecycleSequenceTest extends SalesLifecycleUatTestCase
{
    /** @return iterable<string, array{string, string}> steps: P = full payment, D = full delivery, I = invoice */
    public static function sequences(): iterable
    {
        $sequences = ['A01' => 'PDI', 'A02' => 'DPI', 'A03' => 'PID', 'A04' => 'IDP', 'A05' => 'IPD', 'A06' => 'DIP'];
        foreach ($sequences as $id => $steps) {
            yield "{$id} after full payment" => [$steps, 'individual'];
            yield "{$id} before payment allowed" => [$steps, 'company'];
        }
    }

    #[DataProvider('sequences')]
    public function test_full_lifecycle_sequence(string $steps, string $customer): void
    {
        $order = $this->sale($this->{$customer});
        $beforeAllowed = $customer === 'company';
        $paid = '0';
        $shipped = 0;
        $issued = false;
        $refusedDraft = null;
        $this->assertSame($this->expected(), $this->snapshot($order), 'confirmed order');

        foreach (str_split($steps) as $step) {
            if ($step === 'P') {
                $this->pay($order, '12000.0000');
                $paid = '12000';
            } elseif ($step === 'D') {
                $this->fulfillAll($order);
                $shipped = 10;
            } else {
                $draft = $this->draft($order);
                $this->assertSame($this->expected($paid, $shipped), $this->snapshot($order), 'a draft changes no figure');
                if (! $beforeAllowed && $paid === '0') {
                    $this->assertIssuanceRefused($draft);
                    $refusedDraft = $draft;
                } else {
                    $this->issue($draft);
                    $issued = true;
                }
            }
            $this->assertSame($this->expected($paid, $shipped, $issued), $this->snapshot($order), "after step {$step} of {$steps}");
        }

        // A refusal happens exactly for A04-A06 under the payment prerequisite; the same draft issues once settled.
        $this->assertSame(! $beforeAllowed && strpos($steps, 'I') < strpos($steps, 'P'), $refusedDraft !== null);
        if ($refusedDraft !== null) {
            $this->issue($refusedDraft);
        }
        $this->assertSame($this->expected('12000', 10, true), $this->snapshot($order), 'final state is identical for every sequence');
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function matrix(): iterable
    {
        $n = 0;
        foreach (['0', '4800', '12000'] as $paid) {
            foreach ([0, 4, 10] as $delivered) {
                $n++;
                yield sprintf('B%02d paid %s delivered %d after full payment', $n, $paid, $delivered) => [$paid, $delivered, 'individual'];
                yield sprintf('B%02d paid %s delivered %d before payment allowed', $n, $paid, $delivered) => [$paid, $delivered, 'company'];
            }
        }
    }

    #[DataProvider('matrix')]
    public function test_payment_and_delivery_matrix(string $paid, int $delivered, string $customer): void
    {
        $order = $this->sale($this->{$customer});
        if ($paid !== '0') {
            $this->pay($order, $paid);
        }
        $this->deliverUnits($order, $delivered);
        $this->assertSame($this->expected($paid, $delivered), $this->snapshot($order));

        // UI eligibility: the order page offers the draft in every combination; the payment rule is not pre-evaluated.
        $this->web()->get(route('sales.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.createInvoice', true));
        $draft = $this->draft($order);
        $this->assertSame(['draft', null], [$draft->status->value, $draft->invoice_number]);
        $this->assertSame('12000.0000', $this->money($draft->total_incl_tax), 'the draft always covers the full order');
        $this->assertSame($this->expected($paid, $delivered), $this->snapshot($order), 'a draft changes no figure');
        $this->web()->get(route('invoices.show', $draft))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.issue', true));

        $allowed = $customer === 'company' || $paid === '12000';
        if ($allowed) {
            $this->issue($draft);
        } else {
            $this->assertIssuanceRefused($draft);
        }
        $this->assertSame($this->expected($paid, $delivered, $allowed), $this->snapshot($order));
        $this->assertSame(0, DeliveryNote::query()->count(), 'neither delivery nor invoicing creates a delivery note');
    }
}
