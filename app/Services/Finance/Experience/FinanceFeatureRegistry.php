<?php

namespace App\Services\Finance\Experience;

/**
 * UX-R12: the single list of Finance features a profile can show or hide.
 *
 * Presentation only. A feature never grants a permission and never switches a calculation, a rule or a job off.
 * Labels and descriptions are translation keys `fx.f.<id>` and `fx.d.<id>` (resources/js/i18n/translations.ts).
 * `permissions` states what the user needs anyway (any of them); the existing backend checks stay authoritative.
 * `signal` = the entry comes back while records need it (FinanceExperienceSignals).
 */
final class FinanceFeatureRegistry
{
    public const ESSENTIAL = 'essential';

    public const STANDARD = 'standard';

    public const ADVANCED = 'advanced';

    public const CUSTOM = 'custom';

    public const PRESETS = [self::ESSENTIAL, self::STANDARD, self::ADVANCED];

    public const PROFILES = [self::ESSENTIAL, self::STANDARD, self::ADVANCED, self::CUSTOM];

    public const GROUPS = ['home', 'customers', 'payments', 'invoicing', 'reports', 'suppliers', 'closing'];

    private const FINANCE = ['finance.view'];

    private const RECEIVABLES = ['finance.view', 'finance.receivables.view'];

    private const MONTH = ['finance.monthly_situation.view'];

    /**
     * id => [group, presets that show it ('ESA' letters), permissions (any of), requires, locked, signal].
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>, 3?: list<string>, 4?: bool, 5?: bool}>
     */
    private const FEATURES = [
        // Locked core: shown by every profile, cannot be switched off.
        'fin.home' => ['home', 'ESA', self::FINANCE, [], true],
        'fin.customers.accounts' => ['customers', 'ESA', self::FINANCE, [], true],
        'fin.receivables.list' => ['customers', 'ESA', self::RECEIVABLES, [], true],
        'fin.invoicing.invoices' => ['invoicing', 'ESA', self::FINANCE, [], true],
        'fin.invoicing.credit_notes' => ['invoicing', 'ESA', self::FINANCE, [], true],
        'fin.invoicing.to_invoice' => ['invoicing', 'ESA', self::FINANCE, [], true],
        'fin.payments.settlements' => ['payments', 'ESA', self::FINANCE, [], true],
        'fin.payments.advances' => ['payments', 'ESA', ['payments.view'], [], true],
        'fin.payments.refunds' => ['payments', 'ESA', self::FINANCE, [], true],
        'fin.treasury.accounts' => ['closing', 'ESA', ['financial_accounts.view'], [], true],
        'fin.closing.accounting_package' => ['closing', 'ESA', ['finance.export'], [], true],

        'fin.home.month_activity' => ['home', 'ESA', self::FINANCE],
        'fin.home.trend' => ['home', 'SA', self::FINANCE],
        'fin.overview.summary' => ['home', 'ESA', self::FINANCE],
        // GF-08: presentation of the unified overview, expenses register, treasury workspace and reports center.
        'fin.overview.forecast' => ['home', 'SA', self::MONTH],

        'fin.customers.terms' => ['customers', 'SA', ['finance.customers.terms.manage'], [], false, true],
        'fin.collection.schedules' => ['customers', 'SA', self::RECEIVABLES, [], false, true],
        'fin.collection.promises' => ['customers', 'SA', self::RECEIVABLES, [], false, true],
        'fin.collection.reminders' => ['customers', 'SA', self::RECEIVABLES],
        'fin.collection.aging' => ['customers', 'SA', self::RECEIVABLES],
        'fin.collection.forecast' => ['customers', 'A', self::RECEIVABLES, ['fin.collection.schedules', 'fin.collection.promises']],
        'fin.risk.credit' => ['customers', 'A', self::FINANCE, ['fin.customers.terms'], false, true],

        'fin.payments.instruments' => ['payments', 'SA', self::FINANCE, [], false, true],
        'fin.payments.monthly_analysis' => ['payments', 'ESA', self::FINANCE],

        'fin.reports.sales' => ['reports', 'ESA', self::FINANCE],
        'fin.reports.vat_reconciliation' => ['invoicing', 'SA', self::FINANCE],
        'fin.reports.journal' => ['reports', 'SA', self::FINANCE],
        'fin.reports.profitability' => ['reports', 'A', self::FINANCE],
        'fin.reports.trends' => ['reports', 'A', self::FINANCE],
        'fin.tables.accounting_columns' => ['invoicing', 'SA', self::FINANCE],

        'fin.suppliers.invoices' => ['suppliers', 'ESA', ['supplier_invoices.view']],
        'fin.suppliers.installments' => ['suppliers', 'SA', self::MONTH, ['fin.closing.month_situation'], false, true],
        'fin.charges.recurring' => ['suppliers', 'ESA', self::MONTH],
        'fin.expenses.register' => ['suppliers', 'ESA', self::MONTH],
        'fin.treasury.pending' => ['closing', 'SA', ['financial_accounts.view', 'finance.monthly_situation.view']],
        'fin.reports.payables' => ['reports', 'SA', self::MONTH],

        'fin.closing.month_situation' => ['closing', 'ESA', self::MONTH],
        'fin.closing.treasury_projection' => ['closing', 'ESA', self::MONTH, ['fin.closing.month_situation']],
        'fin.closing.supplier_instruments' => ['closing', 'SA', self::MONTH, ['fin.closing.month_situation'], false, true],
        'fin.closing.expected_collections' => ['closing', 'A', self::MONTH, ['fin.closing.month_situation'], false, true],
        'fin.closing.month_review' => ['closing', 'SA', self::MONTH, ['fin.closing.month_situation'], false, true],
        'fin.commissions' => ['closing', 'SA', ['commissions.ledger.view', 'commissions.rules.view'], [], false, true],
    ];

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::FEATURES);
    }

    public static function has(string $id): bool
    {
        return isset(self::FEATURES[$id]);
    }

    public static function isLocked(string $id): bool
    {
        return self::FEATURES[$id][4] ?? false;
    }

    public static function hasSignal(string $id): bool
    {
        return self::FEATURES[$id][5] ?? false;
    }

    /** @return list<string> */
    public static function requirements(string $id): array
    {
        return self::FEATURES[$id][3] ?? [];
    }

    /** @return list<string> */
    public static function permissions(string $id): array
    {
        return self::FEATURES[$id][2] ?? [];
    }

    /** @return list<string> ids shown by a predefined profile */
    public static function preset(string $profile): array
    {
        $letter = [self::ESSENTIAL => 'E', self::STANDARD => 'S', self::ADVANCED => 'A'][$profile];

        return array_values(array_filter(self::ids(), fn (string $id) => str_contains(self::FEATURES[$id][1], $letter)));
    }

    /**
     * The registry as the settings screen needs it.
     *
     * @return list<array{id: string, group: string, locked: bool, signal: bool, requires: list<string>, permissions: list<string>}>
     */
    public static function describe(): array
    {
        return array_map(fn (string $id) => [
            'id' => $id,
            'group' => self::FEATURES[$id][0],
            'locked' => self::isLocked($id),
            'signal' => self::hasSignal($id),
            'requires' => self::requirements($id),
            'permissions' => self::permissions($id),
        ], self::ids());
    }
}
