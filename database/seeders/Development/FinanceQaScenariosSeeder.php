<?php

namespace Database\Seeders\Development;

use App\Actions\Finance\Customers\ManageCustomerInstrumentAction;
use App\Actions\Finance\Customers\ManageCustomerOpeningBalanceAction;
use App\Actions\Finance\Customers\RecordCustomerSettlementAction;
use App\Actions\Sales\ConfirmSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LOCAL / TEST ONLY. Finance clients QA scenarios for browser validation (UX-R04…R06), created through the SAME actions the
 * application uses (create → confirm → settle → instrument): nothing is inserted into a financial table directly, except the
 * due dates (a confirmed order gets a default one) and the payment promises (a follow-up aid, never a financial fact).
 *
 * Run AFTER LocalVerificationSeeder on the same local database:
 *   php artisan db:seed --class="Database\Seeders\Development\FinanceQaScenariosSeeder"
 * It refuses to run outside APP_ENV=local|testing, on a non-local host, twice, or without the demo organization.
 *
 * Scenarios (customer — what it shows):
 *  - Atlas Distribution SARL  : overdue + upcoming + partly paid, a dated unbilled order.
 *  - Maroc Events             : overdue only.
 *  - Boutique Zahra           : undated unbilled debt.
 *  - Studio Nour SARL         : overdue with an open payment promise due today.
 *  - Karim Prépayé            : FULLY PREPAID, not yet invoiced (an invoicing task with no debt).
 *  - Samia Avance             : cash received with no order (an unallocated advance) and a pending cheque.
 *  - Gulf Trading LLC         : EUR only: overdue + upcoming, in its own currency.
 *  - Sahara Import            : MAD and EUR orders (a multi-currency customer: outside the headline totals, declared as such).
 *  - Client à nom très long…  : long-name layout check.
 *  - Samia Avance             : also owes an order (debt AND an unallocated advance at the same time).
 *  - Héritage Atlas           : an opening balance (historical debt, not a sale).
 *  - Chèques Sahli            : one cheque cleared, one rejected (the rejected one never counts as cash).
 * Returns, credit notes, refund obligations and reversed payments are covered by the automated suites (see CAPABILITY / FINAL_ACCEPTANCE docs).
 */
class FinanceQaScenariosSeeder extends Seeder
{
    private Organization $org;

    private Store $store;

    private User $owner;

    private FinancialAccount $mad;

    private FinancialAccount $eur;

    public function run(): void
    {
        $this->guard();
        $this->owner = User::query()->where('email', 'owner@erp.local')->firstOrFail();
        $this->org = Organization::query()->where('name', LocalVerificationSeeder::ORGANIZATION_NAME)->firstOrFail();
        $this->store = Store::query()->where('organization_id', $this->org->id)->firstOrFail();
        $this->owner->active_organization_id = $this->org->id;
        $this->owner->active_store_id = $this->store->id;
        $this->owner->save();
        $this->mad = $this->account('Banque MAD QA', 'BQ-MAD', 'MAD');
        $this->eur = $this->account('Banque EUR QA', 'BQ-EUR', 'EUR');

        if (! Customer::query()->where('display_name', 'Gulf Trading LLC')->exists()) {
            $this->base();
        }
        $this->extension();
    }

    private function base(): void
    {
        $atlas = $this->customer('Atlas Distribution SARL', 'company');
        $this->order($atlas, '8000', -26);
        $this->order($atlas, '3500', 20);
        $partly = $this->order($atlas, '2400', -3);
        $this->pay($atlas, $partly, '1000');

        $this->order($this->customer('Maroc Events', 'company'), '6000', -11);
        $this->order($this->customer('Boutique Zahra', 'company'), '5400', null);

        $nour = $this->customer('Studio Nour SARL', 'company');
        $nourOrder = $this->order($nour, '1000', -5);
        $this->promise($nour, $nourOrder, now()->toDateString(), '1000');
        $this->promise($nour, $nourOrder, now()->addDays(6)->toDateString(), '500');

        $karim = $this->customer('Karim Prépayé', 'individual');
        $this->pay($karim, $this->order($karim, '3000', null), '3000');

        $samia = $this->customer('Samia Avance', 'individual');
        $this->advance($samia, '700');
        app(ManageCustomerInstrumentAction::class)->receive($this->owner, $samia, [
            'type' => 'cheque', 'instrument_number' => 'CHQ-QA-001', 'issuing_bank' => 'BMCE', 'amount' => '4500.0000',
            'received_date' => now()->toDateString(), 'due_date' => now()->addDays(25)->toDateString(), 'financial_account_id' => $this->mad->id,
        ], (string) Str::uuid());

        $gulf = $this->customer('Gulf Trading LLC', 'company');
        $this->order($gulf, '1200', -9, 'EUR');
        $this->order($gulf, '800', 15, 'EUR');

        $sahara = $this->customer('Sahara Import', 'company');
        $this->order($sahara, '2000', -4);
        $this->order($sahara, '500', -4, 'EUR');

        $this->order($this->customer('Client à nom très long pour vérifier la mise en page des listes financières SARL AU', 'company'), '1850', -40);
    }

    /** Resumable: each block runs only when its own customer is missing / incomplete. */
    private function extension(): void
    {
        if (! Customer::query()->where('display_name', 'Héritage Atlas')->exists()) {
            $samia = Customer::query()->where('display_name', 'Samia Avance')->firstOrFail();
            $this->order($samia, '1500', 10);
            $heritage = $this->customer('Héritage Atlas', 'company');
            app(ManageCustomerOpeningBalanceAction::class)->record($this->owner, $heritage, [
                'effective_date' => now()->subMonths(2)->toDateString(), 'amount' => '2200.0000', 'currency_code' => 'MAD', 'reference' => 'OUV-QA-001', 'reason' => 'Reprise de la dette historique (QA)',
            ]);
        }

        $sahli = Customer::query()->where('display_name', 'Chèques Sahli')->first() ?? $this->customer('Chèques Sahli', 'individual');
        $instruments = app(ManageCustomerInstrumentAction::class);
        $existing = DB::table('customer_payment_instruments')->where('customer_id', $sahli->id)->pluck('state', 'instrument_number')->all();
        foreach (['CHQ-QA-OK' => 'cleared', 'CHQ-QA-KO' => 'rejected'] as $number => $final) {
            if (($existing[$number] ?? null) === $final) {
                continue;
            }
            $id = DB::table('customer_payment_instruments')->where('customer_id', $sahli->id)->where('instrument_number', $number)->value('id')
                ?? $instruments->receive($this->owner, $sahli, [
                    'type' => 'cheque', 'instrument_number' => $number, 'issuing_bank' => 'CIH', 'amount' => '900.0000',
                    'received_date' => now()->toDateString(), 'due_date' => now()->addDays(3)->toDateString(), 'financial_account_id' => $this->mad->id,
                ], (string) Str::uuid());
            foreach (['submitted', $final] as $state) {
                $instruments->transition($this->owner, (int) $id, $state, now()->toDateString(), null);
            }
        }
    }

    private function account(string $name, string $code, string $currency): FinancialAccount
    {
        $existing = FinancialAccount::query()->where('organization_id', $this->org->id)->where('code', $code)->first();
        if ($existing) {
            return $existing;
        }
        $account = new FinancialAccount;
        $account->organization_id = $this->org->id;
        $account->name = $name;
        $account->code = $code;
        $account->type = 'bank';
        $account->status = 'active';
        $account->currency_code = $currency;
        $account->accepted_methods = ['cash', 'bank_transfer', 'card', 'cheque'];
        $account->save();

        return $account;
    }

    private function customer(string $name, string $type): Customer
    {
        $customer = new Customer;
        $customer->organization_id = $this->org->id;
        $customer->type = $type;
        $customer->display_name = $name;
        $customer->company_name = $type === 'company' ? $name : null;
        $customer->status = 'active';
        $customer->save();

        return $customer;
    }

    /** Confirmed, not invoiced. `$dueInDays`: negative = already late, null = no due date at all. */
    private function order(Customer $customer, string $total, ?int $dueInDays, string $currency = 'MAD'): SalesOrder
    {
        $order = app(CreateSalesOrderAction::class)->execute($this->owner, $this->org, $this->store, [
            'customer_id' => $customer->id, 'sale_date' => now()->subDays(30)->toDateString(), 'currency_code' => $currency, 'notes' => null,
        ]);
        app(SaveSalesOrderLineAction::class)->execute($this->owner, $order->fresh(), [
            'line_type' => 'custom', 'description' => 'Prestation QA', 'reference' => null, 'unit_label' => 'u', 'quantity' => '1.0000',
            'unit_price_excl_tax' => $total.'.0000', 'tax_rate_id' => null, 'discount_type' => 'none', 'discount_value' => '0.0000',
        ]);
        $order = app(ConfirmSalesOrderAction::class)->execute($this->owner, $order->fresh())->fresh();
        DB::table('sales_orders')->where('id', $order->id)->update(['due_date' => $dueInDays === null ? null : now()->addDays($dueInDays)->toDateString()]);

        return $order->fresh();
    }

    private function pay(Customer $customer, SalesOrder $order, string $amount): void
    {
        app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
            'financial_account_id' => ($order->currency_code === 'EUR' ? $this->eur : $this->mad)->id, 'method' => 'bank_transfer', 'amount' => $amount.'.0000',
            'payment_date' => now()->toDateString(), 'allocations' => [['sales_order_id' => $order->id, 'amount' => $amount.'.0000']],
        ], (string) Str::uuid());
    }

    private function advance(Customer $customer, string $amount): void
    {
        app(RecordCustomerSettlementAction::class)->execute($this->owner, $customer, [
            'financial_account_id' => $this->mad->id, 'method' => 'bank_transfer', 'amount' => $amount.'.0000', 'payment_date' => now()->toDateString(), 'allocations' => [],
        ], (string) Str::uuid());
    }

    private function promise(Customer $customer, SalesOrder $order, string $date, string $amount): void
    {
        DB::table('customer_payment_promises')->insert([
            'organization_id' => $this->org->id, 'customer_id' => $customer->id, 'sales_order_id' => $order->id, 'promised_date' => $date,
            'amount' => $amount.'.0000', 'currency_code' => 'MAD', 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function guard(): void
    {
        $connection = DB::connection();
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('FinanceQaScenariosSeeder only runs with APP_ENV=local or testing.');
        }
        if ($connection->getDriverName() !== 'sqlite' && ! in_array((string) $connection->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('FinanceQaScenariosSeeder refuses a non-local database host.');
        }
    }
}
