<?php

namespace App\Services\Policies;

use App\Enums\CustomerInvoicingPolicy;
use App\Enums\CustomerType;
use App\Enums\InvoiceTiming;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\SalesOrder;
use App\Services\ActiveTenantContext;
use App\Services\Finance\CustomerCreditGuard;
use App\Services\Fulfillment\FulfillmentEngine;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * CP-01: the ONE entry point for commercial policies. Every effective value carries its source.
 *
 * Precedence (ordinary commercial conditions): customer override (customer_financial_terms, non-null)
 *   > organization default for the customer category (organizations.settings.commercial_policies)
 *   > platform default (= the behaviour before CP-01, so nothing changes until an administrator decides).
 * A null override means "inherit", never false or zero.
 *
 * Domain resolvers stay authoritative for their own family and are only aggregated here: payment-term days
 * (PolicyResolver), credit enforcement (CustomerCreditGuard), return windows (ReturnPolicyService, organization > store).
 * Legal rules, permissions, closed periods and inventory invariants are never configurable here.
 *
 * Deliberately NOT read: organizations.invoice_issuance and organizations.credit_limit_enforcement (Step 11 skeleton
 * columns, superseded - see docs/qualification/commercial-policies/POLICY_MATRIX.md).
 */
final class CommercialPolicyResolver
{
    public const SETTINGS_KEY = 'commercial_policies';

    /** Corrected wording (an issued invoice does not mean a fully paid sale; that depends on the customer's policy). */
    public const FULL_PAYMENT_REQUIRED_MESSAGE = "La facture ne peut être émise qu'après le règlement intégral de la commande : c'est la condition de facturation de ce client (une facture émise est un document comptable définitif). Enregistrez d'abord le paiement du solde restant sur la commande (bouton « Enregistrer un paiement »), puis émettez la facture. Pour facturer avant paiement, modifiez la condition du client ou la règle de l'organisation.";

    public const SOURCE_CUSTOMER = 'customer';

    public const SOURCE_CATEGORY = 'organization_category';

    public const SOURCE_ORGANIZATION = 'organization';

    public const SOURCE_PLATFORM = 'platform';

    /** Platform default deposit when the requirement is "after deposit" and nobody set a percentage. */
    public const DEFAULT_DEPOSIT_PERCENT = '30.00';

    public function __construct(
        private readonly PolicyResolver $policies,
        private readonly SalesOrderPaymentCalculator $payments,
        private readonly FulfillmentEngine $fulfillment,
    ) {}

    /** @return array{individual: ?string, company: ?string, deposit_percent: ?string, timing: ?string} the stored organization defaults (null = platform default) */
    public function storedDefaults(Organization $organization): array
    {
        $stored = (array) data_get($organization->settings, self::SETTINGS_KEY.'.invoicing', []);

        return [
            'individual' => CustomerInvoicingPolicy::tryFrom((string) ($stored['payment_requirement']['individual'] ?? ''))?->value,
            'company' => CustomerInvoicingPolicy::tryFrom((string) ($stored['payment_requirement']['company'] ?? ''))?->value,
            'deposit_percent' => self::percent($stored['deposit_percent'] ?? null),
            'timing' => InvoiceTiming::tryFrom((string) ($stored['timing'] ?? ''))?->value,
        ];
    }

    /**
     * Effective invoicing conditions of a customer (null = anonymous / walk-in customer, resolved as an individual).
     *
     * @return array{requirement: CustomerInvoicingPolicy, requirement_source: string, deposit_percent: ?string, deposit_source: ?string, timing: InvoiceTiming, timing_source: string}
     */
    public function invoicing(Organization $organization, ?Customer $customer): array
    {
        $defaults = $this->storedDefaults($organization);
        $category = $customer?->type === CustomerType::Company ? 'company' : 'individual';
        $terms = $customer === null ? null : DB::table('customer_financial_terms')
            ->where('organization_id', $organization->getKey())->where('customer_id', $customer->getKey())
            ->first(['invoicing_policy', 'min_deposit_percent', 'invoice_timing']);

        if ($customerValue = CustomerInvoicingPolicy::tryFrom((string) ($terms->invoicing_policy ?? ''))) {
            [$requirement, $requirementSource] = [$customerValue, self::SOURCE_CUSTOMER];
        } elseif ($defaults[$category] !== null) {
            [$requirement, $requirementSource] = [CustomerInvoicingPolicy::from($defaults[$category]), self::SOURCE_CATEGORY];
        } else {
            [$requirement, $requirementSource] = [CustomerInvoicingPolicy::defaultFor($customer?->type), self::SOURCE_PLATFORM];
        }

        [$deposit, $depositSource] = [null, null];
        if ($requirement === CustomerInvoicingPolicy::AfterDeposit) {
            $customerDeposit = self::percent($terms->min_deposit_percent ?? null);
            [$deposit, $depositSource] = match (true) {
                $customerDeposit !== null => [$customerDeposit, self::SOURCE_CUSTOMER],
                $defaults['deposit_percent'] !== null => [$defaults['deposit_percent'], self::SOURCE_ORGANIZATION],
                default => [self::DEFAULT_DEPOSIT_PERCENT, self::SOURCE_PLATFORM],
            };
        }

        if ($customerTiming = InvoiceTiming::tryFrom((string) ($terms->invoice_timing ?? ''))) {
            [$timing, $timingSource] = [$customerTiming, self::SOURCE_CUSTOMER];
        } elseif ($defaults['timing'] !== null) {
            [$timing, $timingSource] = [InvoiceTiming::from($defaults['timing']), self::SOURCE_ORGANIZATION];
        } else {
            [$timing, $timingSource] = [InvoiceTiming::default(), self::SOURCE_PLATFORM];
        }

        return [
            'requirement' => $requirement, 'requirement_source' => $requirementSource,
            'deposit_percent' => $deposit, 'deposit_source' => $depositSource,
            'timing' => $timing, 'timing_source' => $timingSource,
        ];
    }

    /** @return array{requirement: CustomerInvoicingPolicy, requirement_source: string, deposit_percent: ?string, deposit_source: ?string, timing: InvoiceTiming, timing_source: string} */
    public function invoicingForOrder(SalesOrder $order): array
    {
        $order = $this->canonical($order);
        $customer = $order->customer_id === null ? null
            : ($order->relationLoaded('customer') ? $order->customer : $order->customer()->first());

        return $this->invoicing($order->organization, $customer);
    }

    /**
     * CP-03: may this customer receive partial / multiple delivery notes? customer override > organization > platform
     * default (false = one full delivery note per order, the historical behaviour).
     *
     * @return array{allowed: bool, source: string}
     */
    public function partialDeliveryNotes(Organization $organization, ?Customer $customer): array
    {
        $terms = $customer === null ? null : DB::table('customer_financial_terms')
            ->where('organization_id', $organization->getKey())->where('customer_id', $customer->getKey())->value('partial_delivery_notes');
        if ($terms !== null) {
            return ['allowed' => (bool) $terms, 'source' => self::SOURCE_CUSTOMER];
        }
        $stored = data_get($organization->settings, self::SETTINGS_KEY.'.delivery.partial_delivery_notes');
        if (is_bool($stored)) {
            return ['allowed' => $stored, 'source' => self::SOURCE_ORGANIZATION];
        }

        return ['allowed' => false, 'source' => self::SOURCE_PLATFORM];
    }

    /**
     * CP-04: partial invoices (selected delivered quantities / delivery notes) and consolidated invoices (several notes or
     * orders of one customer). customer override (covers both) > organization > platform default (false: one full
     * invoice family per order, the historical behaviour).
     *
     * @return array{partial: bool, consolidated: bool, source: string}
     */
    public function invoicingModes(Organization $organization, ?Customer $customer): array
    {
        $override = $customer === null ? null : DB::table('customer_financial_terms')
            ->where('organization_id', $organization->getKey())->where('customer_id', $customer->getKey())->value('partial_invoicing');
        $stored = (array) data_get($organization->settings, self::SETTINGS_KEY.'.invoicing_modes', []);
        if ($override !== null) {
            return ['partial' => (bool) $override, 'consolidated' => (bool) $override && (bool) ($stored['consolidated_invoices'] ?? true), 'source' => self::SOURCE_CUSTOMER];
        }
        if (array_key_exists('partial_invoices', $stored)) {
            return ['partial' => (bool) $stored['partial_invoices'], 'consolidated' => (bool) $stored['partial_invoices'] && (bool) ($stored['consolidated_invoices'] ?? false), 'source' => self::SOURCE_ORGANIZATION];
        }

        return ['partial' => false, 'consolidated' => false, 'source' => self::SOURCE_PLATFORM];
    }

    /** @return array{allowed: bool, source: string} */
    public function partialDeliveryNotesForOrder(SalesOrder $order): array
    {
        $customer = $order->customer_id === null ? null : ($order->relationLoaded('customer') ? $order->customer : $order->customer()->first());

        return $this->partialDeliveryNotes($order->organization, $customer);
    }

    /**
     * Why the order cannot be invoiced yet, or null. Timing applies when drafting AND issuing; the payment requirement
     * applies when issuing (drafting an unpaid invoice was always allowed and stays so). Only POSTED payment allocations
     * count as received (SalesOrderPaymentCalculator): pending cheques, effets, promises and expected collections never do.
     * Call inside the invoicing transaction, after the order lock.
     */
    public function invoiceRefusal(SalesOrder $order, bool $issuing): ?string
    {
        $refusal = $this->invoiceRefusalDetail($order, $issuing);

        return $refusal === null ? null : self::refusalMessage($refusal);
    }

    /**
     * UAT-FIX-01: a partial or consolidated invoice is issued only when EVERY source order meets its own effective policy
     * (IssueInvoiceAction::issueSourced checks each one). Screens list each failing order, never the primary order alone.
     *
     * @param  iterable<SalesOrder>  $orders
     * @return list<array{order_id: int, order_number: ?string, refusal: array<string, string>, message: string}>
     */
    public function invoiceRefusalsForOrders(iterable $orders, bool $issuing): array
    {
        $refusals = [];
        foreach ($orders as $order) {
            if (($refusal = $this->invoiceRefusalDetail($order, $issuing)) !== null) {
                $refusals[] = ['order_id' => (int) $order->getKey(), 'order_number' => $order->order_number, 'refusal' => $refusal,
                    'message' => self::refusalMessage($refusal)];
            }
        }

        return $refusals;
    }

    /**
     * UAT-FIX-01 T35: the same refusal as data (code + parameters) so every screen can word it in the user's language;
     * invoiceRefusal() keeps the French sentence for actions, audit and MCP.
     *
     * @return array{code: string, source: string, percent?: string, required?: string, paid?: string, currency?: string}|null
     */
    public function invoiceRefusalDetail(SalesOrder $order, bool $issuing): ?array
    {
        $order = $this->canonical($order);
        $policy = $this->invoicingForOrder($order);

        if ($policy['timing'] !== InvoiceTiming::OnConfirmation) {
            $catalog = array_filter($this->fulfillment->lineState($order), fn (array $line) => $line['catalog']);
            $delivered = array_reduce($catalog, fn (string $sum, array $line) => InventoryQuantity::add($sum, $line['delivered']), InventoryQuantity::ZERO);
            if ($policy['timing'] === InvoiceTiming::AfterDelivery && $catalog !== [] && InventoryQuantity::compare($delivered, InventoryQuantity::ZERO) <= 0) {
                return ['code' => 'after_delivery', 'source' => $policy['timing_source']];
            }
            if ($policy['timing'] === InvoiceTiming::AfterCompleteDelivery) {
                foreach ($catalog as $line) {
                    if (InventoryQuantity::compare($line['delivered'], $line['quantity']) < 0) {
                        return ['code' => 'after_complete_delivery', 'source' => $policy['timing_source']];
                    }
                }
            }
        }

        if (! $issuing || $policy['requirement'] === CustomerInvoicingPolicy::BeforePaymentAllowed) {
            return null;
        }
        $remaining = $this->payments->remainingAmount($order);
        if (Decimal::compare($remaining, '0') <= 0) {
            return null;
        }
        if ($policy['requirement'] === CustomerInvoicingPolicy::AfterFullPayment) {
            return ['code' => 'after_full_payment', 'source' => $policy['requirement_source']];
        }

        $retention = $this->payments->retention($order);
        // UAT-FIX-03 FIX-01: the deposit is money, payable only in the currency's minor units. The threshold is the
        // percentage of the commercial total rounded half-up ONCE to the currency precision — the very amount the
        // refusal message shows — and compared at that precision. It used to be compared at the internal 4-decimal scale
        // (30 % of 1 234.57 = 370.3710) while 370.37 was displayed, so collecting the displayed deposit was refused.
        $required = self::depositThreshold($retention['commercial_total'], (string) $policy['deposit_percent'], (string) $order->currency_code);
        if (Money::compare($retention['paid'], $required, (string) $order->currency_code) >= 0) {
            return null;
        }

        return ['code' => 'after_deposit', 'source' => $policy['deposit_source'] ?? self::SOURCE_PLATFORM, 'percent' => (string) $policy['deposit_percent'],
            'required' => self::money($required, $order->currency_code), 'paid' => self::money($retention['paid'], $order->currency_code), 'currency' => (string) $order->currency_code];
    }

    /** @param array{code: string, source: string, percent?: string, required?: string, paid?: string, currency?: string} $refusal */
    public static function refusalMessage(array $refusal): string
    {
        return match ($refusal['code']) {
            'after_delivery' => 'Facturation après livraison effective ('.self::sourceLabel($refusal['source']).') : aucune quantité de cette commande n’a encore été livrée. Confirmez la livraison, puis facturez.',
            'after_complete_delivery' => 'Facturation après livraison complète ('.self::sourceLabel($refusal['source']).') : la commande n’est pas entièrement livrée. Confirmez la livraison de toutes les lignes, puis facturez.',
            'after_full_payment' => self::FULL_PAYMENT_REQUIRED_MESSAGE,
            default => 'Un acompte minimum de '.$refusal['percent'].' % ('.$refusal['required'].' '.$refusal['currency'].') doit être encaissé avant l’émission ('
                .self::sourceLabel($refusal['source']).'). Encaissé à ce jour : '.$refusal['paid'].' '.$refusal['currency']
                .'. Les chèques et effets en portefeuille ne comptent qu’une fois compensés.',
        };
    }

    /**
     * Everything the settings center shows: effective organization defaults with their source.
     *
     * @return array<string, mixed>
     */
    public function describe(Organization $organization): array
    {
        $stored = $this->storedDefaults($organization);
        $requirement = fn (string $category, CustomerType $type) => [
            'value' => $stored[$category] ?? CustomerInvoicingPolicy::defaultFor($type)->value,
            'source' => $stored[$category] !== null ? self::SOURCE_ORGANIZATION : self::SOURCE_PLATFORM,
            'inherited_value' => CustomerInvoicingPolicy::defaultFor($type)->value,
        ];

        return [
            'invoicing' => [
                'individual' => $requirement('individual', CustomerType::Individual),
                'company' => $requirement('company', CustomerType::Company),
                'deposit_percent' => ['value' => $stored['deposit_percent'] ?? self::DEFAULT_DEPOSIT_PERCENT, 'source' => $stored['deposit_percent'] !== null ? self::SOURCE_ORGANIZATION : self::SOURCE_PLATFORM, 'inherited_value' => self::DEFAULT_DEPOSIT_PERCENT],
                'timing' => ['value' => $stored['timing'] ?? InvoiceTiming::default()->value, 'source' => $stored['timing'] !== null ? self::SOURCE_ORGANIZATION : self::SOURCE_PLATFORM, 'inherited_value' => InvoiceTiming::default()->value],
            ],
            'payment_terms' => [
                'sales_order_days' => ['value' => $this->policies->salesOrderPaymentTermDays($organization), 'source' => $organization->getAttribute('sales_order_payment_term_days') === null ? self::SOURCE_PLATFORM : self::SOURCE_ORGANIZATION],
                'invoice_days' => ['value' => $this->policies->invoicePaymentTermDays($organization), 'source' => $organization->getAttribute('invoice_payment_term_days') === null ? self::SOURCE_PLATFORM : self::SOURCE_ORGANIZATION],
            ],
            'credit' => ['enforcement' => CustomerCreditGuard::enforcement($organization), 'deduct_advances' => CustomerCreditGuard::deductsAdvances($organization)],
            // CP-03..CP-06: organization-level effective values (customers may override partial delivery / partial invoicing).
            'delivery' => ['partial_delivery_notes' => ['value' => ($d = $this->partialDeliveryNotes($organization, null))['allowed'], 'source' => $d['source'], 'inherited_value' => false]],
            'invoicing_modes' => (function () use ($organization) {
                $m = $this->invoicingModes($organization, null);

                return ['partial_invoices' => ['value' => $m['partial'], 'source' => $m['source'], 'inherited_value' => false],
                    'consolidated_invoices' => ['value' => $m['consolidated'], 'source' => $m['source'], 'inherited_value' => false]];
            })(),
        ];
    }

    /**
     * UAT-FIX-01 T05-T07: a Sales Order eager-loaded with a column list (e.g. `salesOrder:id,order_number`) has no customer_id
     * attribute, which would silently resolve the anonymous-customer rule and ignore the customer's override. Policies always
     * read the complete row; a complete model (e.g. the locked order inside the invoicing transaction) is used as is. The
     * reload stays inside the order's own organization (the active tenant when even organization_id was not selected).
     */
    private function canonical(SalesOrder $order): SalesOrder
    {
        $attributes = $order->getAttributes();
        foreach (['organization_id', 'customer_id', 'status', 'currency_code', 'total_incl_tax'] as $column) {
            if (! array_key_exists($column, $attributes)) {
                $organizationId = $attributes['organization_id'] ?? app(ActiveTenantContext::class)->organizationOrFail()->getKey();

                return SalesOrder::query()->where('organization_id', $organizationId)->whereKey($order->getKey())->firstOrFail();
            }
        }

        return $order;
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::SOURCE_CUSTOMER => 'condition particulière du client',
            self::SOURCE_CATEGORY => 'règle de l’organisation pour cette catégorie de client',
            self::SOURCE_ORGANIZATION => 'règle de l’organisation',
            default => 'règle par défaut',
        };
    }

    /**
     * UAT-FIX-03 FIX-01: minimum deposit = commercial total x percent / 100, rounded half-up once to the currency's minor
     * units (Money::scale). Returned at the internal 4-decimal scale (e.g. 370.3700).
     */
    public static function depositThreshold(string $commercialTotal, string $percent, ?string $currencyCode): string
    {
        return Decimal::normalize(Decimal::divide(Decimal::multiply($commercialTotal, $percent), '100', Money::scale($currencyCode)));
    }

    /**
     * Display amount at the currency precision (string arithmetic, no float). UAT-FIX-03: the same precision as the enforced
     * threshold, so a three-decimal currency never shows 370.37 while 370.371 is required.
     */
    private static function money(string $amount, ?string $currencyCode = null): string
    {
        $scale = Money::scale($currencyCode);
        $rounded = Decimal::round($amount, $scale);

        return $scale === 0 ? substr($rounded, 0, strpos($rounded, '.')) : substr($rounded, 0, strpos($rounded, '.') + 1 + $scale);
    }

    /** A percentage in ]0, 100] with two decimals, or null. */
    public static function percent(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }
        $normalized = Decimal::round((string) $value, 2);
        if (Decimal::compare($normalized, '0') <= 0 || Decimal::compare($normalized, '100') > 0) {
            return null;
        }

        return substr($normalized, 0, strpos($normalized, '.') + 3); // display scale: 2 decimals
    }
}
