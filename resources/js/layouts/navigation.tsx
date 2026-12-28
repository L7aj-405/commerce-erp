import type { TranslationKey } from '@/i18n/translations';
import type { SharedPageProps } from '@/types/app';
import { isShown, type FinanceExperience } from '@/utils/financeExperience';
import type { ReactNode } from 'react';

/**
 * Single permission-aware navigation registry. The icon rail, the full drawer, the contextual header tabs, the local
 * navigation, breadcrumbs, the command palette and the account menu are all derived from it; never maintain a second
 * route list elsewhere. See docs/ux/NAVIGATION_ARCHITECTURE.md.
 *
 * Three levels:
 *  1. group   — one icon in the rail;
 *  2. entry   — one header tab: a single page (NavItem) or a section of related pages (NavSection, whose tab opens
 *               the first page the user may open);
 *  3. section pages — local navigation under the header.
 *
 * Visibility here is a convenience only: every destination is authorized again by its controller / policy.
 */
export type NavItem = {
    href: string;
    label: string;
    permission?: string | string[];
    /** Extra permissions that must ALL be held too (the server enforces the same AND). */
    alsoRequires?: string | string[];
    /** Hidden when the user holds this permission (a narrower entry superseded by a richer one); a list means "holds ALL of them". */
    hideWith?: string | string[];
    /** Legacy / sibling URLs that belong to this entry: active-state, breadcrumbs and deep links only (never listed twice). */
    aliases?: string[];
    needsStore?: boolean;
    /** UX-R13: Finance feature that decides whether this entry is displayed (never whether it is authorized). */
    feature?: string;
    /** UX-R13: `only` = offered by the three-workspace layout alone; `replaced` = that layout offers a workspace instead. */
    workspace?: 'only' | 'replaced';
    /** Name used by the three-workspace layout. */
    simplifiedLabel?: string;
    /** Served while the session is restricted to Test Mode; every other page redirects away there. */
    testMode?: boolean;
    /** Only for the organization's AI/MCP administrators (`tenant.administers_mcp`, computed by the server). */
    organizationAdmin?: boolean;
    /** Account menu and command palette only: not one of the account tabs. */
    menuOnly?: boolean;
    /** Opened from an action on a sibling page: it gets a local tab only when no sibling is available to the user. */
    contextual?: boolean;
    /** Destinations listed elsewhere in the registry, offered as shortcuts on this page when the user may open them. */
    related?: string[];
    icon: ReactNode;
};
export type NavSection = { key: string; label: string; icon: ReactNode; items: NavItem[] };
export type NavEntry = NavItem | NavSection;
/** `shortLabel` is used where space is tight (the phone bottom bar). */
export type NavGroup = { key: string; label: string; shortLabel?: string; icon: ReactNode; items: NavEntry[] };
export type NavMatch = { groupKey: string; sectionKey: string | null; item: NavItem };

type Tenant = SharedPageProps['tenant'];

/** The header never carries more primary tabs than this. */
export const MAX_PRIMARY_ENTRIES = 6;

export const isNavSection = (entry: NavEntry): entry is NavSection => 'items' in entry;

export const hasPermission = (tenant: Tenant, permission?: string | string[]) =>
    !permission || (Array.isArray(permission) ? permission.some((p) => tenant.permissions.includes(p)) : tenant.permissions.includes(permission));

const SETTINGS_PERMISSIONS = ['settings.view', 'settings.update'];
const SUPPLIER_INVOICES = '/finance/factures-fournisseurs';
const INVENTORY_INTEGRITY = '/settings/maintenance/inventory-integrity';

export function buildNavGroups(t: (key: TranslationKey) => string, tenant: Tenant, sandboxActive = false, supplierInvoicesEnabled = false): NavGroup[] {
    const groups: NavGroup[] = [
        {
            key: 'dashboard',
            label: t('nav.dashboard'),
            shortLabel: t('nav.ia.home'),
            icon: <IconDashboard />,
            items: [
                { href: '/platform', label: t('nav.dashboard'), icon: <IconHome /> },
                {
                    key: 'my-work',
                    label: t('nav.myWork'),
                    icon: <IconChecklist />,
                    items: [
                        { href: '/work', label: t('nav.myWork'), permission: 'follow_ups.view', icon: <IconChecklist /> },
                        { href: '/work/recurring', label: t('work.navRecurring'), permission: 'follow_ups.view', icon: <IconSync /> },
                        { href: '/work/templates', label: t('work.navTemplates'), permission: 'follow_ups.manage_all', icon: <IconFileText /> },
                        // Personal commissions stand on their own permission: no follow-up permission is needed.
                        { href: '/my-commissions', label: t('nav.myCommissions'), permission: 'commissions.own.view', icon: <IconPercent /> },
                    ],
                },
                { href: '/work/team', label: t('team.nav'), permission: 'follow_ups.manage_all', icon: <IconUsers /> },
                // Same OR as the server: Attention is open to whoever may see one of the documents it watches.
                { href: '/work/attention', label: t('nav.ia.alerts'), permission: ['quotations.view', 'invoices.view', 'sales_orders.view'], icon: <IconBell /> },
            ],
        },
        {
            key: 'sales',
            label: t('nav.group.sales'),
            icon: <IconShoppingBag />,
            items: [
                { href: '/pos', testMode: true, label: t('nav.ia.pos'), permission: 'pos.access', needsStore: true, icon: <IconRegister /> },
                { href: '/quotations', testMode: true, label: t('nav.quotations'), permission: 'quotations.view', needsStore: true, icon: <IconFileText /> },
                { href: '/sales/orders', testMode: true, label: t('nav.orders'), permission: 'sales_orders.view', needsStore: true, icon: <IconClipboard /> },
                {
                    key: 'sales-documents',
                    label: t('nav.ia.documents'),
                    icon: <IconInvoice />,
                    items: [
                        { href: '/invoices', testMode: true, label: t('nav.customerInvoices'), permission: 'invoices.view', needsStore: true, aliases: ['/credit-notes'], icon: <IconInvoice /> },
                        { href: '/delivery-notes', testMode: true, label: t('nav.deliveryNotes'), permission: 'delivery_notes.view', needsStore: true, icon: <IconTruck /> },
                    ],
                },
                { href: '/sales/returns', testMode: true, label: t('nav.ia.returns'), permission: 'sales_returns.view', needsStore: true, icon: <IconRotateBack /> },
                { href: '/sales/exchanges', testMode: true, label: t('nav.ia.exchanges'), permission: 'sales_exchanges.view', needsStore: true, icon: <IconArrows /> },
            ],
        },
        {
            // Unified Contacts: ONE directory, queried by role. Every entry opens the same page with a different server-side filter.
            // The legacy customer / supplier URLs stay valid as aliases (bookmarks, links, breadcrumbs) of the matching view.
            key: 'contacts',
            label: t('nav.group.contacts'),
            icon: <IconContact />,
            items: [
                {
                    key: 'contacts-directory',
                    label: t('nav.ia.directory'),
                    icon: <IconContact />,
                    items: [
                        { href: '/contacts', label: t('nav.contacts.all'), permission: 'contacts.view', icon: <IconContact /> },
                        { href: '/contacts?role=internal', label: t('nav.contacts.internal'), permission: 'contacts.view', icon: <IconShield /> },
                        { href: '/contacts?scope=external', label: t('nav.contacts.external'), permission: 'contacts.view', icon: <IconRoute /> },
                    ],
                },
                { href: '/contacts?role=client', label: t('nav.contacts.clients'), permission: ['contacts.view', 'customers.view'], aliases: ['/sales/customers'], icon: <IconUsers /> },
                { href: '/contacts?role=supplier', label: t('nav.contacts.suppliers'), permission: ['contacts.view', 'suppliers.view'], aliases: ['/procurement/suppliers'], icon: <IconBuilding /> },
                { href: '/contacts?group=partners', label: t('nav.ia.partners'), permission: 'contacts.view', icon: <IconRoute /> },
            ],
        },
        {
            key: 'purchasing',
            label: t('nav.purchasing'),
            icon: <IconCart />,
            items: [
                { href: '/procurement', testMode: true, label: t('nav.ia.procurement'), permission: 'procurement.view', related: [SUPPLIER_INVOICES], icon: <IconCart /> },
                // PUR-04: the archive of issued revisions and sendings sits with the orders, within the six-tab maximum.
                {
                    key: 'purchasing-orders',
                    label: t('nav.ia.purchaseOrders'),
                    icon: <IconClipboard />,
                    items: [
                        { href: '/procurement/purchase-orders', testMode: true, label: t('nav.ia.purchaseOrders'), permission: 'procurement.view', related: [SUPPLIER_INVOICES], icon: <IconClipboard /> },
                        { href: '/procurement/archive', label: t('nav.ia.purchaseArchive'), permission: 'procurement.view', icon: <IconFileText /> },
                        // PUR-07: supplier returns (live only: not in the Test Mode allowlist).
                        { href: '/procurement/supplier-returns', label: t('nav.ia.supplierReturns'), permission: 'procurement.view', icon: <IconRotateBack /> },
                    ],
                },
                { href: '/procurement/purchase-requests', label: t('nav.ia.purchaseRequests'), permission: ['procurement.replenishment.manage', 'procurement.orders.create'], alsoRequires: 'procurement.view', icon: <IconList /> },
                { href: '/procurement/replenishment', label: t('nav.ia.replenishment'), permission: ['procurement.replenishment.manage', 'procurement.orders.create'], alsoRequires: 'procurement.view', icon: <IconSync /> },
                // PUR-04: the header is at its six-tab maximum, so supplier consultations and availability requests share one section.
                {
                    key: 'purchasing-consultations',
                    label: t('nav.ia.consultations'),
                    icon: <IconChecklist />,
                    items: [
                        // PUR-04: reading needs procurement.view (read-only page); creating, editing and converting stay server-gated.
                        { href: '/procurement/consultations', label: t('nav.ia.consultations'), permission: 'procurement.view', icon: <IconFileText /> },
                        { href: '/procurement/supplier-requests', testMode: true, label: t('nav.ia.supplierRequests'), permission: 'procurement.view', alsoRequires: ['suppliers.view', 'quotations.view'], needsStore: true, icon: <IconChecklist /> },
                    ],
                },
                { href: '/procurement/out-of-stock-articles', label: t('nav.ia.articlesToProcess'), permission: 'procurement.view', icon: <IconAlertBox /> },
            ],
        },
        {
            key: 'inventory',
            label: t('nav.ia.stockGroup'),
            shortLabel: t('nav.ia.stockShort'),
            icon: <IconWarehouse />,
            items: [
                // The header is at its six-tab maximum: the stock state and the physical counts share one section.
                {
                    key: 'inventory-stock',
                    label: t('nav.stockState'),
                    icon: <IconWarehouse />,
                    items: [
                        { href: '/inventory/stock', testMode: true, label: t('nav.stockState'), permission: 'inventory.view', related: [INVENTORY_INTEGRITY], icon: <IconWarehouse /> },
                        // INV-01: live only (not in the Test Mode allowlist).
                        { href: '/inventory/counts', label: t('nav.ia.inventoryCounts'), permission: 'inventory.counts.view', icon: <IconChecklist /> },
                    ],
                },
                // PUR-05: the movement journal and the condition ledger (stock outside sale) share one tab.
                {
                    key: 'inventory-journals',
                    label: t('nav.ia.movements'),
                    icon: <IconArrows />,
                    items: [
                        { href: '/inventory/movements', testMode: true, label: t('nav.ia.movements'), permission: 'inventory.view', related: [INVENTORY_INTEGRITY], icon: <IconArrows /> },
                        // Not in the Test Mode allowlist (the ledger joins goods receipts, a Production-only table).
                        { href: '/inventory/condition-ledger', label: t('nav.ia.conditionLedger'), permission: 'inventory.view', icon: <IconAlertBox /> },
                    ],
                },
                { href: '/inventory/transfers', testMode: true, label: t('nav.ia.transfers'), permission: 'inventory.view', icon: <IconTransfer /> },
                { href: '/inventory/transfer-requests', label: t('nav.ia.transferRequests'), permission: 'inventory.transfer_requests.view', icon: <IconRoute /> },
                { href: '/inventory/warehouses', label: t('nav.warehouses'), permission: 'warehouses.view', icon: <IconPin /> },
                // PUR-06: weighted-average valuation (live only: not in the Test Mode allowlist). Cost figures need both permissions.
                {
                    key: 'inventory-valuation',
                    label: t('nav.ia.valuation'),
                    icon: <IconChart />,
                    items: [
                        { href: '/inventory/valuation', label: t('nav.ia.stockValuation'), permission: 'inventory.valuation.view', alsoRequires: 'product_cost.view', icon: <IconChart /> },
                        { href: '/inventory/valuation/unvalued', label: t('nav.ia.unvaluedStock'), permission: 'inventory.valuation.view', alsoRequires: 'product_cost.view', icon: <IconAlertBox /> },
                        { href: '/inventory/valuation/entries', label: t('nav.ia.valuationJournal'), permission: 'inventory.valuation.view', alsoRequires: 'product_cost.view', icon: <IconList /> },
                        { href: '/inventory/valuation/openings', label: t('nav.ia.valuationOpenings'), permission: 'inventory.valuation.view', alsoRequires: 'product_cost.view', icon: <IconFileText /> },
                        // INV-02: history and period closings (live only). Values on these pages also need the valuation permissions.
                        { href: '/inventory/history/as-of', label: t('nav.ia.inventoryAsOf'), permission: 'inventory.periods.view', icon: <IconWarehouse /> },
                        { href: '/inventory/history/reconciliation', label: t('nav.ia.inventoryReconciliation'), permission: 'inventory.periods.view', icon: <IconSync /> },
                        { href: '/inventory/history/comparison', label: t('nav.ia.inventoryComparison'), permission: 'inventory.periods.view', icon: <IconArrows /> },
                        { href: '/inventory/history/closures', label: t('nav.ia.inventoryClosures'), permission: 'inventory.periods.view', icon: <IconChecklist /> },
                    ],
                },
            ],
        },
        {
            key: 'catalog',
            label: t('nav.catalog'),
            icon: <IconPackage />,
            items: [
                {
                    key: 'catalog-products',
                    label: t('nav.products'),
                    icon: <IconPackage />,
                    items: [
                        { href: '/catalog/products', label: t('nav.products'), permission: 'products.view', icon: <IconPackage /> },
                        // The product directory carries the import button; an import-only user lands here directly.
                        { href: '/catalog/products/import', label: t('nav.productImport'), permission: 'products.import', contextual: true, icon: <IconImport /> },
                    ],
                },
                { href: '/catalog/non-stock-items', label: t('nav.nonStockItems'), permission: 'quotations.view', icon: <IconAlertBox /> },
                { href: '/catalog/purchase-prices', label: t('nav.purchasePrices'), permission: 'product_cost.view', icon: <IconBanknote /> },
                { href: '/promotions', label: t('nav.promotions'), permission: 'promotions.view', icon: <IconPercent /> },
                {
                    key: 'catalog-reference',
                    label: t('nav.section.references'),
                    icon: <IconList />,
                    items: [
                        { href: '/catalog/categories', label: t('nav.categories'), permission: 'categories.view', icon: <IconFolder /> },
                        { href: '/catalog/brands', label: t('nav.brands'), permission: 'brands.view', icon: <IconTag /> },
                        { href: '/catalog/units', label: t('nav.units'), permission: 'units.view', icon: <IconBoxes /> },
                        { href: '/catalog/tax-rates', label: t('nav.taxes'), permission: 'tax_rates.view', icon: <IconPercent /> },
                    ],
                },
            ],
        },
        {
            // GF-01: ONE Finance module, five destinations. Every financial operation has one canonical entry; the legacy
            // URLs of the former « Finance clients » and « Trésorerie » groups stay valid as aliases (highlight, breadcrumbs,
            // bookmarks). Customer money and supplier money stay in separate destinations. No `needsStore` on the reporting
            // pages: they consolidate the whole organization.
            key: 'finance',
            label: t('nav.finance'),
            shortLabel: t('nav.finance'),
            icon: <IconBank />,
            items: [
                {
                    key: 'finance-overview',
                    label: t('gf.nav.overview'),
                    icon: <IconChart />,
                    items: [
                        // /finance/personnel is a not-yet-built page: the route stays, it is no longer a menu destination.
                        { href: '/finance', label: t('gf.nav.overview'), permission: 'finance.view', workspace: 'replaced', aliases: ['/finance/personnel'], icon: <IconChart /> },
                        // UX-R13: « Activité mensuelle & Comptabilité », first of the three workspaces (replaces the overview there).
                        { href: '/finance/espaces/activite', label: t('fx.ws.activity'), permission: 'finance.view', workspace: 'only', icon: <IconChart /> },
                    ],
                },
                {
                    key: 'finance-revenue',
                    label: t('gf.nav.revenue'),
                    icon: <IconWallet />,
                    items: [
                        { href: '/finance/clients/comptes', label: t('gf.nav.customerSituation'), simplifiedLabel: t('fx.ws.customers'), permission: 'finance.view', alsoRequires: 'customers.view', icon: <IconUsers /> },
                        { href: '/finance/clients/encaissements', aliases: ['/finance/encaissements', '/payments', '/finance/clients/avances', '/finance/clients/instruments', '/finance/ca-encaisse'], label: t('gf.nav.collections'), permission: 'finance.view', icon: <IconCoinsIn /> },
                        // A cashier-level user (payments.view, no finance.view) keeps their direct entry to the
                        // store-scoped payments list; Finance users reach it from « Encaissements ».
                        { href: '/payments', testMode: true, label: t('nav.customerPayments'), permission: 'payments.view', hideWith: 'finance.view', needsStore: true, icon: <IconWallet /> },
                        { href: '/finance/clients/facturation', aliases: ['/finance/facturation'], label: t('nav.ia.invoicing'), permission: 'finance.view', icon: <IconInvoice /> },
                        // Receivables keep their own entry: a member holding only finance.receivables.view still reaches them.
                        { href: '/finance/clients/creances', aliases: ['/finance/creances', '/finance/clients/credit'], label: t('gf.nav.receivables'), permission: ['finance.view', 'finance.receivables.view'], icon: <IconClockCoins /> },
                        // The customer-finance summary (position date, refund obligations, orders to invoice) is no longer a menu
                        // destination: it is opened from the overview's customer card, and keeps its URL, highlight and breadcrumbs.
                        { href: '/finance/clients', contextual: true, workspace: 'replaced', label: t('gf.nav.customerSummary'), permission: 'finance.view', icon: <IconChart /> },
                    ],
                },
                {
                    key: 'finance-expenses',
                    label: t('gf.nav.expenses'),
                    icon: <IconBuilding />,
                    items: [
                        // GF-04/05: the obligation register (expenses, supplier obligations, payments) without the month-end closing panels.
                        { href: '/finance/depenses', feature: 'fin.expenses.register', label: t('gf.nav.expensesRegister'), permission: 'finance.monthly_situation.view', icon: <IconList /> },
                        { href: SUPPLIER_INVOICES, feature: 'fin.suppliers.invoices', label: t('nav.supplierInvoices'), permission: 'supplier_invoices.view', icon: <IconInvoice /> },
                        // PUR-07: supplier credit notes (live only), at the same Finance level as the invoices.
                        { href: '/finance/supplier-credit-notes', feature: 'fin.suppliers.invoices', label: t('nav.supplierCreditNotes'), permission: 'supplier_invoices.view', icon: <IconRotateBack /> },
                        { href: '/finance/situation-fin-de-mois/echeanciers-fournisseurs', feature: 'fin.suppliers.installments', label: t('nav.supplierInstallments'), permission: 'finance.monthly_situation.view', icon: <IconList /> },
                        { href: '/finance/situation-fin-de-mois/charges-recurrentes', feature: 'fin.charges.recurring', label: t('nav.recurringCharges'), permission: 'finance.monthly_situation.view', icon: <IconSync /> },
                        { href: '/finance/commissions', feature: 'fin.commissions', label: t('nav.commissionDashboard'), permission: 'commissions.ledger.view', icon: <IconPercent /> },
                        { href: '/finance/commissions/ledger', feature: 'fin.commissions', label: t('nav.ledger'), permission: 'commissions.ledger.view', icon: <IconList /> },
                        { href: '/finance/commissions/rules', feature: 'fin.commissions', label: t('nav.rules'), permission: 'commissions.rules.view', icon: <IconSettings /> },
                    ],
                },
                {
                    key: 'finance-treasury',
                    label: t('gf.nav.treasury'),
                    icon: <IconBank />,
                    items: [
                        // GF-06: the single treasury workspace (balances, movements, pending instruments, projection) for every level; the accounts register stays one click away.
                        { href: '/finance/espaces/tresorerie', label: t('gf.nav.treasury'), permission: ['financial_accounts.view', 'finance.monthly_situation.view'], icon: <IconBank /> },
                        { href: '/financial-accounts', label: t('nav.banksCash'), permission: 'financial_accounts.view', icon: <IconBank /> },
                    ],
                },
                {
                    key: 'finance-reports',
                    label: t('gf.nav.reports'),
                    icon: <IconTrending />,
                    items: [
                        { href: '/finance/clients/rapports', aliases: ['/finance/ventes', '/finance/clients/journal', '/finance/journal'], label: t('nav.fin.reports'), permission: 'finance.view', icon: <IconTrending /> },
                        // The month-end situation (supplier payments, month review and closing) keeps its own page and exports.
                        { href: '/finance/situation-fin-de-mois', feature: 'fin.closing.month_situation', label: t('nav.monthEndSituation'), permission: 'finance.monthly_situation.view', icon: <IconCalendarChart /> },
                        // Central entry point of the accountant package (movement register, workbook, documents, ZIP).
                        { href: '/finance/dossier-comptable', label: t('nav.accountingPackage'), permission: 'finance.export', icon: <IconInvoice /> },
                    ],
                },
            ],
        },
        {
            key: 'settings',
            label: t('nav.settings'),
            icon: <IconSliders />,
            items: [
                {
                    key: 'settings-organization',
                    label: t('nav.ia.organization'),
                    icon: <IconBuilding />,
                    items: [
                        ...(tenant.organization
                            ? [{ href: '/document-profile', label: t('nav.ia.company'), permission: SETTINGS_PERMISSIONS, icon: <IconBuilding /> }]
                            : []),
                        { href: '/settings/stores', label: t('nav.stores'), permission: 'stores.view', icon: <IconPin /> },
                        { href: '/contacts/settings', label: t('nav.ia.contactSettings'), permission: 'contacts.view', icon: <IconContact /> },
                    ],
                },
                {
                    key: 'settings-documents',
                    label: t('nav.ia.documents'),
                    icon: <IconFileText />,
                    items: [
                        ...(tenant.organization
                            ? [{ href: '/document-profile/studio', label: t('nav.pdfStudio'), permission: SETTINGS_PERMISSIONS, icon: <IconFileText /> }]
                            : []),
                        { href: '/document-stamp', label: t('nav.companyStamp'), permission: SETTINGS_PERMISSIONS, icon: <IconStamp /> },
                    ],
                },
                {
                    key: 'settings-rules',
                    label: t('nav.ia.businessRules'),
                    icon: <IconChecklist />,
                    items: [
                        { href: '/quotation-settings', label: t('nav.ia.quotationSettings'), permission: SETTINGS_PERMISSIONS, icon: <IconFileText /> },
                        { href: '/settings/commercial-policies', label: t('nav.commercialPolicies'), permission: SETTINGS_PERMISSIONS, icon: <IconChecklist /> },
                        { href: '/return-policy', label: t('nav.returnPolicy'), permission: SETTINGS_PERMISSIONS, icon: <IconRotateBack /> },
                        { href: '/customer-credit-settings', label: t('nav.customerCreditPolicy'), permission: 'finance.customers.terms.manage', icon: <IconShield /> },
                        { href: '/settings/finance-experience', label: t('nav.financeExperience'), permission: SETTINGS_PERMISSIONS, icon: <IconSliders /> },
                    ],
                },
                {
                    key: 'settings-integrations',
                    label: t('nav.integrations'),
                    icon: <IconPlug />,
                    items: [
                        { href: '/email-settings', label: t('nav.email'), permission: SETTINGS_PERMISSIONS, icon: <IconMail /> },
                        { href: '/integrations/woocommerce', label: 'WooCommerce', permission: 'integrations.view', icon: <IconPlug /> },
                        { href: '/integrations/woocommerce/stock-tasks', label: t('nav.wooStock'), permission: 'integrations.woocommerce.stock_tasks.view', icon: <IconSync /> },
                        // Organization-wide connections and policy. Everyone reaches their own connections from the account menu.
                        { href: '/settings/ai-mcp', label: t('nav.aiMcp'), organizationAdmin: true, icon: <IconPlug /> },
                    ],
                },
            ],
        },
        {
            key: 'administration',
            label: t('nav.administration'),
            icon: <IconShield />,
            items: [
                ...(tenant.organization
                    ? [{ href: `/organizations/${tenant.organization.id}/users-access`, label: t('common.usersAccess'), permission: 'members.view', icon: <IconUsers /> }]
                    : []),
                { href: '/activity', label: t('nav.activity'), permission: 'audit.view', icon: <IconList /> },
                {
                    key: 'admin-maintenance',
                    label: t('nav.section.maintenance'),
                    icon: <IconChecklist />,
                    items: [
                        { href: '/system-health', label: t('nav.systemOperations'), permission: 'system.health.view', icon: <IconShield /> },
                        { href: INVENTORY_INTEGRITY, label: t('nav.inventoryIntegrity'), permission: 'inventory.integrity.view', icon: <IconChecklist /> },
                    ],
                },
                {
                    key: 'admin-data',
                    label: t('nav.ia.data'),
                    icon: <IconFolder />,
                    items: [
                        { href: '/organization-backups', label: t('nav.backups'), permission: 'organization_backups.view', icon: <IconShield /> },
                        { href: '/settings/data-reset', label: t('nav.dataReset'), permission: 'system.data_reset', icon: <IconTrash /> },
                    ],
                },
            ],
        },
    ];

    // Supplier invoices are behind a kill switch (off by default: the routes are 404) and are Production-only:
    // hide the entry unless the feature is enabled, and in Test Mode (routes are also denied server-side).
    if (supplierInvoicesEnabled && !sandboxActive) return groups;
    const keep = (item: NavItem) => !item.href.startsWith(SUPPLIER_INVOICES);
    const hide = (entry: NavEntry): NavEntry[] => (isNavSection(entry) ? [{ ...entry, items: entry.items.filter(keep) }] : keep(entry) ? [entry] : []);
    return groups.map((group) => ({ ...group, items: group.items.flatMap(hide) }));
}

/**
 * Filters by permission, store context and (while the session is restricted to Test Mode) what Test Mode serves,
 * then drops empty sections and groups.
 */
export function visibleNavGroups(groups: NavGroup[], tenant: Tenant, restricted = false, experience: FinanceExperience = null, currentPath = ''): NavGroup[] {
    const simplified = Boolean(experience?.simplified) && !restricted;
    // The page being read stays listed (highlight, breadcrumbs) even when the level hides it.
    const displayed = (item: NavItem) =>
        hrefPath(item.href) === currentPath || (isShown(experience, item.feature) && (item.workspace === undefined || (item.workspace === 'only') === simplified));
    const named = (item: NavItem): NavItem => (simplified && item.simplifiedLabel ? { ...item, label: item.simplifiedLabel } : item);
    const holds = (permission: string) => tenant.permissions.includes(permission);
    const allowed = (item: NavItem) =>
        hasPermission(tenant, item.permission) &&
        [item.alsoRequires ?? []].flat().every(holds) &&
        // The richer entry supersedes it only where that entry is served: Test Mode closes Finance reporting.
        (!item.hideWith || restricted || ![item.hideWith].flat().every(holds)) &&
        (!item.needsStore || tenant.store !== null) &&
        (!item.organizationAdmin || Boolean(tenant.administers_mcp)) &&
        (!restricted || Boolean(item.testMode));
    return groups
        .map((group): NavGroup => {
            const items: NavEntry[] = [];
            group.items.forEach((entry) => {
                if (!isNavSection(entry)) {
                    if (allowed(entry) && displayed(entry)) items.push(named(entry));
                    return;
                }
                const visibleItems = entry.items.filter((item) => allowed(item) && displayed(item)).map(named);
                if (visibleItems.length > 0) items.push({ ...entry, items: visibleItems });
            });
            return { ...group, items };
        })
        .filter((group) => group.items.length > 0);
}

/** Every page of a group (or of the whole registry), in registry order. */
export const navItems = (groups: NavGroup[]): NavItem[] => groups.flatMap((group) => group.items.flatMap((entry) => (isNavSection(entry) ? entry.items : [entry])));

/** The page a header tab opens: the page itself, or the first page of the section the user may open. */
export const entryItem = (entry: NavEntry): NavItem => (isNavSection(entry) ? entry.items[0]! : entry);

export const firstNavItem = (group: NavGroup): NavItem => entryItem(group.items[0]!);

/**
 * The pages a header tab offers in its floating submenu: the section's permitted pages, contextual actions excluded.
 * Empty when there is no choice to make, and the tab is then a direct link.
 */
export function submenuItems(entry: NavEntry): NavItem[] {
    if (!isNavSection(entry)) return [];
    const primary = entry.items.filter((item) => !item.contextual);
    return primary.length > 1 ? primary : [];
}

/**
 * Shortcuts the active page declares to pages listed elsewhere, already permission-filtered. They appear on the page
 * itself, not on its record or form pages. (Sibling pages of a section live in the header submenu, never twice.)
 */
export function relatedShortcuts(groups: NavGroup[], match: NavMatch | undefined, currentPath: string): NavItem[] {
    if (!match || currentPath !== hrefPath(match.item.href)) return [];
    const all = navItems(groups);
    return (match.item.related ?? []).flatMap((href) => all.filter((item) => item.href === href));
}

export type MobileSlot = {
    key: string;
    label: string;
    icon: ReactNode;
    entries: NavEntry[];
    /** Set when the slot leads to exactly one page; otherwise it opens a sheet listing the entries. */
    href?: string;
    active: boolean;
};
export type MobileNav = { slots: MobileSlot[]; more: NavGroup[]; moreActive: boolean };

/** Bottom bar of the phone layout: at most this many destinations, "Plus" included. */
export const MOBILE_SLOTS = 5;
const DOCUMENTS = 'sales-documents';
// The rest of the dashboard group (Mon travail, Alertes…) is never a slot of its own: it sits behind "Plus".
const MOBILE_PRIORITY = ['sales', 'inventory', 'purchasing', 'contacts', 'catalog', 'finance', 'settings', 'administration'];

/**
 * Derived only from the permission-filtered groups: Accueil, then Documents, Ventes and Stock when the member has them,
 * otherwise the next groups they do have. Everything else is behind "Plus".
 */
export function buildMobileNav(groups: NavGroup[], match: NavMatch | undefined, labels: { home: string; documents: string }): MobileNav {
    const slot = (key: string, label: string, icon: ReactNode, entries: NavEntry[], active: boolean): MobileSlot => {
        const pages = entries.flatMap((entry) => (isNavSection(entry) ? entry.items.filter((item, _, all) => !item.contextual || all.length === 1) : [entry]));
        return { key, label, icon, entries, href: pages.length === 1 ? pages[0]!.href : undefined, active };
    };
    const slots: MobileSlot[] = [];
    const dashboard = groups.find((group) => group.key === 'dashboard');
    const home = dashboard?.items.find((entry): entry is NavItem => !isNavSection(entry) && entry.href === '/platform');
    if (home) slots.push(slot('home', labels.home, home.icon, [home], match?.item.href === home.href));

    const documents = groups.find((group) => group.key === 'sales')?.items.find((entry): entry is NavSection => isNavSection(entry) && entry.key === DOCUMENTS);
    if (documents) slots.push(slot('documents', labels.documents, documents.icon, [documents], match?.sectionKey === DOCUMENTS));

    // The dashboard group without its home page: reachable from "Plus" when it still holds something.
    const remaining = groups.map((group) => (group.key === 'dashboard' ? { ...group, items: group.items.filter((entry) => entry !== home) } : group)).filter((group) => group.items.length > 0);
    const used = new Set<string>();
    for (const key of MOBILE_PRIORITY) {
        if (slots.length >= MOBILE_SLOTS - 1) break;
        const group = remaining.find((candidate) => candidate.key === key);
        if (!group) continue;
        // A sales access made of documents only is already the Documents destination.
        if (documents && group.key === 'sales' && group.items.length === 1) {
            used.add(group.key);
            continue;
        }
        used.add(group.key);
        const active = match?.groupKey === group.key && !(documents && match.sectionKey === DOCUMENTS) && match.item.href !== home?.href;
        slots.push(slot(group.key, group.shortLabel ?? group.label, group.icon, group.items, active));
    }
    const more = remaining.filter((group) => !used.has(group.key));
    return { slots, more, moreActive: Boolean(match) && !slots.some((item) => item.active) };
}

/**
 * Responsive header: which tabs stay in the bar when they cannot all fit. The active tab is always kept (the current
 * page never hides inside "More"); the others fill the remaining room in registry order.
 */
export function fitTabs(widths: number[], moreWidth: number, available: number, activeIndex: number): number[] {
    const all = widths.map((_, index) => index);
    if (widths.reduce((sum, width) => sum + width, 0) <= available) return all;
    const kept = new Set<number>();
    let used = moreWidth;
    if (activeIndex >= 0 && activeIndex < widths.length) {
        kept.add(activeIndex);
        used += widths[activeIndex]!;
    }
    for (const index of all) {
        if (kept.has(index)) continue;
        if (used + widths[index]! > available) break;
        used += widths[index]!;
        kept.add(index);
    }
    return all.filter((index) => kept.has(index));
}

/** Personal account pages: the user menu, the account tabs and the command palette list exactly these. */
export function buildAccountItems(t: (key: TranslationKey) => string, tenant: Tenant, restricted = false): NavItem[] {
    const items: NavItem[] = [
        { href: '/account/profile', label: t('common.profile'), icon: <IconContact /> },
        { href: '/security', label: t('common.security'), icon: <IconShield /> },
        { href: '/security/sessions', label: t('sessions.title'), icon: <IconRegister /> },
        { href: '/account/notifications', label: t('nav.ia.notificationPreferences'), icon: <IconBell /> },
        // The member's own AI/MCP connections (same page, scoped by the server to what they own).
        ...(tenant.organization ? [{ href: '/settings/ai-mcp', label: t('nav.ia.myAiConnections'), menuOnly: true, icon: <IconPlug /> }] : []),
    ];
    return items.filter((item) => !restricted || item.testMode);
}

/** Path part of a registry href (an href may carry a query string that selects a filtered view of the same page). */
export const hrefPath = (href: string) => href.split('?')[0]!;
const hrefParams = (href: string) => new URLSearchParams(href.split('?')[1] ?? '');

/**
 * Longest-prefix match so deep links (e.g. /sales/orders/42) highlight their parent.
 *
 * An entry whose href carries a query string (e.g. `/contacts?role=client`) matches only when the current URL has the same
 * parameters, and ranks above its plain sibling (`/contacts`) when it does: that is how several entries of ONE directory
 * page highlight the right view. Aliases are path prefixes only.
 */
export function matchActiveNav(groups: NavGroup[], currentPath: string, currentSearch = ''): NavMatch | undefined {
    const candidates: NavMatch[] = [];
    groups.forEach((group) =>
        group.items.forEach((entry) => {
            if (isNavSection(entry)) entry.items.forEach((item) => candidates.push({ groupKey: group.key, sectionKey: entry.key, item }));
            else candidates.push({ groupKey: group.key, sectionKey: null, item: entry });
        }),
    );
    const current = new URLSearchParams(currentSearch);
    const onPath = (href: string) => currentPath === href || currentPath.startsWith(`${href}/`);
    /** Score of an item for the current URL: 0 = no match. Longer matched path wins; each matched query parameter breaks ties. */
    const score = (item: NavItem): number => {
        let best = 0;
        const own = hrefPath(item.href);
        if (onPath(own)) {
            const wanted = [...hrefParams(item.href).entries()];
            const satisfied = wanted.every(([key, value]) => current.getAll(key).includes(value) || current.getAll(`${key}[]`).includes(value));
            if (satisfied) best = own.length * 100 + wanted.length;
        }
        for (const alias of item.aliases ?? []) if (onPath(alias)) best = Math.max(best, alias.length * 100);

        return best;
    };
    return candidates.filter(({ item }) => score(item) > 0).sort((a, b) => score(b.item) - score(a.item))[0];
}

export type Crumb = { label: string; href?: string };

/**
 * Contextual breadcrumb derived from the registry (never a second route list):
 * Group › [Section] › Page, plus a terminal "Détail / Création / Modification" crumb on deeper URLs.
 * A section named like its page is not repeated.
 * Empty on the dashboard root and on routes that are not in the (permission-filtered) navigation.
 */
export function buildBreadcrumbs(groups: NavGroup[], currentPath: string, t: (key: TranslationKey) => string, currentSearch = ''): Crumb[] {
    const match = matchActiveNav(groups, currentPath, currentSearch);
    if (!match || currentPath === '/platform') return [];
    const group = groups.find((candidate) => candidate.key === match.groupKey);
    if (!group) return [];

    const deeper = currentPath !== hrefPath(match.item.href) && !(match.item.aliases ?? []).includes(currentPath);
    const crumbs: Crumb[] = [{ label: group.label, href: firstNavItem(group).href }];
    if (match.sectionKey) {
        const section = group.items.find((entry): entry is NavSection => isNavSection(entry) && entry.key === match.sectionKey);
        if (section && section.label !== match.item.label) {
            const target = entryItem(section).href;
            crumbs.push(target === match.item.href ? { label: section.label } : { label: section.label, href: target });
        }
    }
    crumbs.push(deeper ? { label: match.item.label, href: match.item.href } : { label: match.item.label });
    if (deeper) {
        const last = currentPath.split('/').filter(Boolean).pop() ?? '';
        crumbs.push({ label: ['create', 'nouvelle'].includes(last) ? t('breadcrumb.create') : ['edit', 'modifier'].includes(last) ? t('breadcrumb.edit') : t('breadcrumb.detail') });
    }
    return crumbs;
}

/* The permission behind each action is checked against the server by NavigationDestinationAuthorizationTest. */
export type QuickAction ={ href: string; label: string; icon: ReactNode; testMode?: boolean };

/**
 * Create shortcuts shared by the header "Créer" menu and the command palette.
 * Each one routes to an existing workflow and is shown only when permitted.
 */
export function buildQuickActions(
    t: (key: TranslationKey) => string,
    tenant: Tenant,
    options: { supplierInvoicesEnabled?: boolean; sandboxActive?: boolean; restricted?: boolean } = {},
): QuickAction[] {
    const can = (permission: string) => tenant.permissions.includes(permission);
    // Supplier invoices are Production-only and behind a kill switch (the route answers 404 otherwise).
    const canCreateSupplierInvoice = can('supplier_invoices.manage') && !!options.supplierInvoicesEnabled && !options.sandboxActive;
    return [
        { href: '/pos', label: t('platform.newSale'), icon: <IconRegister />, show: can('pos.access') && !!tenant.store, testMode: true },
        // Standalone purchase-order creation does not exist yet (POs are created from a sales order), so the
        // purchasing shortcut is the supplier-invoice entry form, a genuine creation workflow.
        { href: '/finance/factures-fournisseurs/nouvelle', label: t('shell.newSupplierInvoice'), icon: <IconInvoice />, show: canCreateSupplierInvoice, testMode: false },
        { href: '/catalog/products/create', label: t('platform.addProduct'), icon: <IconPackage />, show: can('products.create'), testMode: false },
        { href: '/contacts/create', label: t('shell.addContact'), icon: <IconContact />, show: can('contacts.create'), testMode: false },
    ]
        .filter((action) => action.show && (!options.restricted || action.testMode))
        .map(({ href, label, icon, testMode }) => ({ href, label, icon, testMode }));
}

/** Index routes whose controllers accept `?search=` (verified server-side). */
export const SEARCHABLE_INDEX_HREFS = [
    '/catalog/products',
    '/sales/orders',
    '/quotations',
    '/invoices',
    '/payments',
    '/procurement/purchase-orders',
    '/contacts',
] as const;

/* --- icons (currentColor, sized by the `size` prop) --- */
const s = { width: 16, height: 16, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.7, strokeLinecap: 'round' as const, strokeLinejoin: 'round' as const };
export function IconDashboard() { return <svg {...s}><rect x="3" y="3" width="7" height="7" rx="1.5" /><rect x="14" y="3" width="7" height="7" rx="1.5" /><rect x="3" y="14" width="7" height="7" rx="1.5" /><rect x="14" y="14" width="7" height="7" rx="1.5" /></svg>; }
export function IconHome() { return <svg {...s}><path d="M4 11 12 4l8 7M6 10v10h12V10" /></svg>; }
export function IconRegister() { return <svg {...s}><rect x="3" y="4" width="18" height="13" rx="2" /><path d="M3 9h18M8 21h8M12 17v4" /></svg>; }
export function IconShoppingBag() { return <svg {...s}><path d="M6 8h12l-1 13H7L6 8Z" /><path d="M9 8a3 3 0 0 1 6 0" /></svg>; }
export function IconClipboard() { return <svg {...s}><path d="M8 4h8l1 3H7l1-3Z" /><path d="M7 6H5v15h14V6h-2M8 12h8M8 16h6" /></svg>; }
export function IconFileText() { return <svg {...s}><path d="M7 3h7l5 5v13H7V3Z" /><path d="M14 3v5h5M10 13h6M10 17h6" /></svg>; }
export function IconTruck() { return <svg {...s}><path d="M3 6h11v10H3V6ZM14 10h4l3 3v3h-7v-6Z" /><circle cx="7" cy="18" r="2" /><circle cx="18" cy="18" r="2" /></svg>; }
export function IconRotateBack() { return <svg {...s}><path d="M9 7H4v-5M4 7a9 9 0 1 1 3 6.7" /></svg>; }
export function IconPackage() { return <svg {...s}><path d="M12 3 4 7v10l8 4 8-4V7l-8-4Z" /><path d="M4 7l8 4 8-4M12 11v10" /></svg>; }
export function IconTag() { return <svg {...s}><path d="M4 4h8l8 8-8 8-8-8V4Z" /><circle cx="8.5" cy="8.5" r="1.3" /></svg>; }
export function IconImport() { return <svg {...s}><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 21h14" /></svg>; }
export function IconAlertBox() { return <svg {...s}><path d="M12 3 4 7v10l8 4 8-4V7l-8-4Z" /><path d="M12 8v5M12 16h.01" /></svg>; }
export function IconBoxes() { return <svg {...s}><path d="M7 3h7l4 4v7l-7 4-7-4V7l3-4Z" /><path d="M4 7l7 4 7-4M11 11v7M14 3l-7 4" /></svg>; }
export function IconWarehouse() { return <svg {...s}><path d="M3 10 12 4l9 6v10H3V10Z" /><path d="M7 20v-7h10v7M7 13h10M10 16h4" /></svg>; }
export function IconPin() { return <svg {...s}><path d="M12 21s7-5.2 7-11a7 7 0 1 0-14 0c0 5.8 7 11 7 11Z" /><circle cx="12" cy="10" r="2.4" /></svg>; }
export function IconTransfer() { return <svg {...s}><path d="M4 8h13l-3-3M20 16H7l3 3" /></svg>; }
export function IconArrows() { return <svg {...s}><path d="M7 7h13l-3-3M17 17H4l3 3M5 12h14" /></svg>; }
export function IconRoute() { return <svg {...s}><circle cx="6" cy="6" r="2" /><circle cx="18" cy="18" r="2" /><path d="M8 6h4a4 4 0 0 1 0 8h-1a4 4 0 0 0 0 8h7" /></svg>; }
export function IconList() { return <svg {...s}><path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01" /></svg>; }
export function IconCart() { return <svg {...s}><path d="M4 4h2l2 11h10l2-8H7" /><circle cx="10" cy="20" r="1.5" /><circle cx="17" cy="20" r="1.5" /></svg>; }
export function IconUsers() { return <svg {...s}><circle cx="9" cy="8" r="3" /><path d="M3 20c0-3.3 2.7-5 6-5s6 1.7 6 5M16 6.5a3 3 0 0 1 0 5.5M21 20c0-2.6-1.5-4.2-3.5-4.7" /></svg>; }
export function IconContact() { return <svg {...s}><rect x="4" y="3" width="16" height="18" rx="2" /><circle cx="12" cy="9" r="2.5" /><path d="M8 17c.5-2.2 2-3.5 4-3.5s3.5 1.3 4 3.5M2 7h4M2 12h4M2 17h4" /></svg>; }
export function IconChart() { return <svg {...s}><path d="M4 19V5M4 19h16" /><path d="M8 15v-4M12 15V8M16 15v-7" /></svg>; }
export function IconTrending() { return <svg {...s}><path d="M4 17 9 12l4 4 7-8" /><path d="M15 8h5v5" /></svg>; }
export function IconBanknote() { return <svg {...s}><rect x="3" y="6" width="18" height="12" rx="2" /><circle cx="12" cy="12" r="3" /><path d="M6 9h.01M18 15h.01" /></svg>; }
export function IconClockCoins() { return <svg {...s}><circle cx="9" cy="10" r="5" /><path d="M9 7v3l2 2M15 14c3 0 5 1.2 5 2.7s-2 2.7-5 2.7-5-1.2-5-2.7" /></svg>; }
export function IconCalendarChart() { return <svg {...s}><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M7 3v4M17 3v4M3 10h18M7 17l3-3 3 2 4-4" /></svg>; }
export function IconCoinsIn() { return <svg {...s}><ellipse cx="12" cy="17" rx="7" ry="3" /><path d="M5 17v3c0 1.7 3.1 3 7 3s7-1.3 7-3v-3M12 3v9M8 8l4 4 4-4" /></svg>; }
export function IconInvoice() { return <svg {...s}><path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Z" /><path d="M9 8h6M9 12h6" /></svg>; }
export function IconWallet() { return <svg {...s}><path d="M4 7a2 2 0 0 1 2-2h11v4M4 7v10a2 2 0 0 0 2 2h13V9H6a2 2 0 0 1-2-2Z" /><circle cx="16" cy="14" r="1.3" /></svg>; }
export function IconBank() { return <svg {...s}><path d="M4 10h16L12 4 4 10ZM6 10v8M10 10v8M14 10v8M18 10v8M4 20h16" /></svg>; }
export function IconBuilding() { return <svg {...s}><path d="M5 21V5a2 2 0 0 1 2-2h7a2 2 0 0 1 2 2v16M9 8h.01M12 8h.01M9 12h.01M12 12h.01M9 16h.01M12 16h.01M17 21V10h2a2 2 0 0 1 2 2v9" /></svg>; }
export function IconPlug() { return <svg {...s}><path d="M9 2v6M15 2v6M7 8h10v3a5 5 0 0 1-10 0V8ZM12 16v6" /></svg>; }
export function IconSync() { return <svg {...s}><path d="M4 12a8 8 0 0 1 13.7-5.7L20 8M20 4v4h-4M20 12a8 8 0 0 1-13.7 5.7L4 16M4 20v-4h4" /></svg>; }
export function IconShield() { return <svg {...s}><path d="M12 3 5 6v5c0 4.5 2.8 8 7 10 4.2-2 7-5.5 7-10V6l-7-3Z" /></svg>; }
export function IconChecklist() { return <svg {...s}><path d="M9 6h11M9 12h11M9 18h11" /><path d="m3.5 6 1.5 1.5L7.5 5M3.5 12l1.5 1.5L7.5 11M3.5 18l1.5 1.5L7.5 17" /></svg>; }
export function IconSettings() { return <svg {...s}><path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z" /><path d="M3 12h2M19 12h2M12 3v2M12 19v2M5.6 5.6 7 7M17 17l1.4 1.4M18.4 5.6 17 7M7 17l-1.4 1.4" /></svg>; }
export function IconSliders() { return <svg {...s}><path d="M4 7h10M18 7h2M4 17h2M10 17h10" /><circle cx="16" cy="7" r="2" /><circle cx="8" cy="17" r="2" /></svg>; }
export function IconTrash() { return <svg {...s}><path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5" /></svg>; }
export function IconFolder() { return <svg {...s}><path d="M3 6h7l2 3h9v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6Z" /></svg>; }
export function IconPercent() { return <svg {...s}><path d="M19 5 5 19" /><circle cx="7" cy="7" r="2" /><circle cx="17" cy="17" r="2" /></svg>; }
export function IconMail() { return <svg {...s}><rect x="3" y="5" width="18" height="14" rx="2" /><path d="m4 7 8 6 8-6" /></svg>; }
export function IconBell() { return <svg {...s}><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" /></svg>; }
export function IconStamp() { return <svg {...s}><circle cx="12" cy="8" r="5" /><path d="M9 8h6M9 6.5h6M9 9.5h4M6 21h12l-1.5-5h-9L6 21Z" /></svg>; }
export function DisclosureChevron({ open, direction }: { open: boolean; direction: 'ltr' | 'rtl' }) {
    const path = open ? 'm5 9 7 7 7-7' : direction === 'rtl' ? 'm15 5-7 7 7 7' : 'm9 5 7 7-7 7';
    return <span className="directional-icon shrink-0 text-ink-faint"><svg {...s} width={14} height={14}><path d={path} /></svg></span>;
}
export function IconCollapse({ direction }: { direction: 'ltr' | 'rtl' }) { return <svg {...s}><path d={direction === 'rtl' ? 'M10 6l6 6-6 6' : 'M14 6 8 12l6 6'} /></svg>; }
export function IconMenu() { return <svg {...s}><path d="M4 6h16M4 12h16M4 18h16" /></svg>; }
export function IconClose() { return <svg {...s}><path d="M6 6l12 12M18 6 6 18" /></svg>; }
export function IconPlus() { return <svg {...s}><path d="M12 5v14M5 12h14" /></svg>; }
export function IconSun() { return <svg {...s}><circle cx="12" cy="12" r="4" /><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" /></svg>; }
export function IconMoon() { return <svg {...s}><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z" /></svg>; }
export function IconSearch() { return <svg {...s}><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>; }
export function IconChevronDown() { return <svg {...s} width={14} height={14}><path d="m6 9 6 6 6-6" /></svg>; }
export function IconMore() { return <svg {...s}><circle cx="5" cy="12" r="1" /><circle cx="12" cy="12" r="1" /><circle cx="19" cy="12" r="1" /></svg>; }
export function IconStore() { return <svg {...s}><path d="M4 9h16l-1-5H5L4 9ZM5 9v11h14V9M9 20v-6h6v6" /></svg>; }
