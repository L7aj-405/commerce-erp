// Run: npm run test:frontend  (this file alone: node --experimental-strip-types --test tests/Frontend/navigation-registry.test.ts)
//
// Guards the single permission-aware navigation registry (resources/js/layouts/navigation.tsx): the ten-group
// architecture, effective access compared with the previous navigation, permission / store / feature-flag / Test Mode
// filtering, active state, breadcrumbs, local navigation, header overflow and FR/AR labels.
// Pure data checks: no browser, no request, no database.
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

/* eslint-disable @typescript-eslint/no-explicit-any */
type Item = { href: string; label: string; permission?: string | string[]; alsoRequires?: string | string[]; hideWith?: string; testMode?: boolean; organizationAdmin?: boolean; menuOnly?: boolean; needsStore?: boolean; aliases?: string[]; related?: string[]; contextual?: boolean };
type Entry = Item & { key?: string; items?: Item[] };
type Group = { key: string; label: string; items: Entry[] };
type Baseline = { commit: string; items: (Item & { group: string; labelKey: string })[] };

const root = path.resolve(import.meta.dirname, '../..');
// The navigation as it was before the ten-group reorganisation (generated from that commit's registry).
const baseline = JSON.parse(readFileSync(path.join(import.meta.dirname, 'support/navigation-baseline.json'), 'utf8')) as Baseline;
let server: ViteDevServer;
let nav: any;
let kit: any;
let logic: any;
let i18n: { fr: Record<string, string>; ar: Record<string, string> };

before(async () => {
    server = await createServer({
        root,
        configFile: false,
        appType: 'custom',
        logLevel: 'silent',
        server: { middlewareMode: true, hmr: false, watch: null },
        optimizeDeps: { noDiscovery: true },
        resolve: { alias: { '@': path.join(root, 'resources/js') } },
    });
    nav = await server.ssrLoadModule('/resources/js/layouts/navigation.tsx');
    kit = await server.ssrLoadModule('/resources/js/components/finance/FinanceClientsKit.tsx');
    logic = await server.ssrLoadModule('/resources/js/components/shell/shellLogic.ts');
    i18n = (await server.ssrLoadModule('/resources/js/i18n/translations.ts')) as any;
});

after(async () => {
    await server?.close();
});

type Options = { store?: boolean; organization?: number | null; sandbox?: boolean; restricted?: boolean; admin?: boolean; supplierInvoices?: boolean; locale?: 'fr' | 'ar' };

const tenant = (permissions: string[], opts: Options = {}) =>
    ({
        permissions,
        store: opts.store === false ? null : { id: 1 },
        organization: opts.organization === null ? null : { id: opts.organization ?? 9 },
        administers_mcp: opts.admin ?? false,
    }) as any;
const tFor = (locale: 'fr' | 'ar') => (key: string) => i18n[locale][key] ?? `MISSING:${key}`;
const registry = (permissions: string[], opts: Options = {}) =>
    nav.buildNavGroups(tFor(opts.locale ?? 'fr'), tenant(permissions, opts), opts.sandbox ?? false, opts.supplierInvoices ?? true) as Group[];
const visible = (permissions: string[], opts: Options = {}) => nav.visibleNavGroups(registry(permissions, opts), tenant(permissions, opts), opts.restricted ?? false) as Group[];
const flat = (groups: Group[]): Item[] => groups.flatMap((g) => g.items.flatMap((e) => (e.items ? e.items : [e])));
const hrefs = (groups: Group[]) => flat(groups).map((i) => i.href);
const everyPermission = () => [
    ...new Set([...flat(registry([])), ...baseline.items].flatMap((i) => [...[i.permission ?? []].flat(), ...[i.alsoRequires ?? []].flat(), ...(i.hideWith ? [i.hideWith] : [])])),
];
const full = (opts: Options = {}) => visible(everyPermission(), { admin: true, ...opts });
const group = (groups: Group[], key: string) => groups.find((g) => g.key === key)!;
/** [tab label, [page hrefs]] for one group. */
const shape = (groups: Group[], key: string) => group(groups, key).items.map((e) => [e.label, (e.items ?? [e]).map((i) => i.href)]);

// ---------------------------------------------------------------- Architecture

const ARCHITECTURE: [string, string, [string, string[]][]][] = [
    ['dashboard', 'Tableau de bord', [
        ['Tableau de bord', ['/platform']],
        ['Mon travail', ['/work', '/work/recurring', '/work/templates', '/my-commissions']],
        ['Équipe', ['/work/team']],
        ['Alertes', ['/work/attention']],
    ]],
    ['sales', 'Ventes', [
        ['POS', ['/pos']],
        ['Devis', ['/quotations']],
        ['Commandes', ['/sales/orders']],
        ['Documents', ['/invoices', '/delivery-notes']],
        ['Retours', ['/sales/returns']],
        ['Échanges', ['/sales/exchanges']],
    ]],
    ['contacts', 'Contacts', [
        ['Répertoire', ['/contacts', '/contacts?role=internal', '/contacts?scope=external']],
        ['Clients', ['/contacts?role=client']],
        ['Fournisseurs', ['/contacts?role=supplier']],
        ['Partenaires', ['/contacts?group=partners']],
    ]],
    ['purchasing', 'Achats', [
        ['Approvisionnements', ['/procurement']],
        ['Commandes fournisseurs', ['/procurement/purchase-orders', '/procurement/archive', '/procurement/supplier-returns']],
        ['Demandes d’achat', ['/procurement/purchase-requests']],
        ['Réapprovisionnement', ['/procurement/replenishment']],
        ['Consultations', ['/procurement/consultations', '/procurement/supplier-requests']],
        ['Articles à traiter', ['/procurement/out-of-stock-articles']],
    ]],
    ['inventory', 'Stock & Logistique', [
        ['État du stock', ['/inventory/stock', '/inventory/counts']],
        ['Mouvements', ['/inventory/movements', '/inventory/condition-ledger']],
        ['Transferts', ['/inventory/transfers']],
        ['Demandes de transfert', ['/inventory/transfer-requests']],
        ['Entrepôts', ['/inventory/warehouses']],
        ['Valorisation', ['/inventory/valuation', '/inventory/valuation/unvalued', '/inventory/valuation/entries', '/inventory/valuation/openings', '/inventory/history/as-of', '/inventory/history/reconciliation', '/inventory/history/comparison', '/inventory/history/closures']],
    ]],
    ['catalog', 'Catalogue', [
        ['Produits', ['/catalog/products', '/catalog/products/import']],
        ['Articles hors stock', ['/catalog/non-stock-items']],
        ['Prix d’achat', ['/catalog/purchase-prices']],
        ['Promotions & Remises', ['/promotions']],
        ['Référentiels', ['/catalog/categories', '/catalog/brands', '/catalog/units', '/catalog/tax-rates']],
    ]],
    // GF-01: ONE Finance module, five destinations (sections). Customer money and supplier money keep separate destinations.
    ['finance', 'Finance', [
        ["Vue d'ensemble", ['/finance']],
        ['Revenus & Clients', ['/finance/clients/comptes', '/finance/clients/encaissements', '/finance/clients/facturation', '/finance/clients/creances', '/finance/clients']],
        ['Dépenses & Fournisseurs', ['/finance/depenses', '/finance/factures-fournisseurs', '/finance/supplier-credit-notes', '/finance/situation-fin-de-mois/echeanciers-fournisseurs', '/finance/situation-fin-de-mois/charges-recurrentes', '/finance/commissions', '/finance/commissions/ledger', '/finance/commissions/rules']],
        ['Trésorerie', ['/finance/espaces/tresorerie', '/financial-accounts']],
        ['Rapports & Documents', ['/finance/clients/rapports', '/finance/situation-fin-de-mois', '/finance/dossier-comptable']],
    ]],
    ['settings', 'Paramètres', [
        ['Organisation', ['/document-profile', '/settings/stores', '/contacts/settings']],
        ['Documents', ['/document-profile/studio', '/document-stamp']],
        ['Règles commerciales', ['/quotation-settings', '/settings/commercial-policies', '/return-policy', '/customer-credit-settings', '/settings/finance-experience']],
        ['Intégrations', ['/email-settings', '/integrations/woocommerce', '/integrations/woocommerce/stock-tasks', '/settings/ai-mcp']],
    ]],
    ['administration', 'Administration', [
        ['Utilisateurs & accès', ['/organizations/9/users-access']],
        ['Activité', ['/activity']],
        ['Maintenance', ['/system-health', '/settings/maintenance/inventory-integrity']],
        ['Données', ['/organization-backups', '/settings/data-reset']],
    ]],
];

test('exposes exactly the ten approved groups, in order, with their tabs and pages', () => {
    const groups = full();
    assert.deepEqual(groups.map((g) => [g.key, g.label]), ARCHITECTURE.map(([key, label]) => [key, label]));
    for (const [key, , tabs] of ARCHITECTURE) assert.deepEqual(shape(groups, key), tabs, key);
});

test('no header ever carries more than six tabs, whatever the permissions, and no page is listed twice', () => {
    const all = everyPermission();
    for (const permissions of [all, ...all.map((p) => all.filter((other) => other !== p)), [], ['payments.view']]) {
        for (const g of visible(permissions, { admin: true })) assert.ok(g.items.length <= nav.MAX_PRIMARY_ENTRIES, `${g.key}: ${g.items.length} tabs`);
        const list = hrefs(visible(permissions, { admin: true }));
        assert.equal(new Set(list).size, list.length, 'a destination is listed twice');
    }
});

// ---------------------------------------------------------------- Effective access, before and after

/** Not menu destinations any more, but still reachable: the account menu, and an unbuilt page whose route is kept. */
const RELOCATED = ['/account/notifications', '/finance/personnel'];
/** Pages that existed behind the old Work page tabs and are now listed by the registry, with the server's rule. */
const SURFACED: Record<string, string[]> = {
    '/work/team': ['follow_ups.manage_all'],
    // PUR-03 T05: live-only purchasing pages, for buyers who manage replenishment or create independent orders.
    '/procurement/purchase-requests': ['procurement.replenishment.manage', 'procurement.orders.create'],
    '/procurement/replenishment': ['procurement.replenishment.manage', 'procurement.orders.create'],
    // PUR-04: supplier consultations (quotation requests), grouped with the availability requests under one tab.
    // Read-only for procurement viewers (SupplierConsultationController); writes need procurement.consultations.manage.
    '/procurement/consultations': ['procurement.view'],
    // PUR-04: archive of issued purchase-order revisions and sendings, grouped with the orders.
    '/procurement/archive': ['procurement.view'],
    // PUR-05: condition ledger (quarantine, damaged), grouped with the stock movements.
    '/inventory/condition-ledger': ['inventory.view'],
    // INV-01: physical inventory counts (live only), grouped with the stock state.
    '/inventory/counts': ['inventory.counts.view'],
    // PUR-06: valuation pages need inventory.valuation.view and product_cost.view (live only).
    '/inventory/valuation': ['inventory.valuation.view', 'product_cost.view'],
    '/inventory/valuation/unvalued': ['inventory.valuation.view', 'product_cost.view'],
    '/inventory/valuation/entries': ['inventory.valuation.view', 'product_cost.view'],
    '/inventory/valuation/openings': ['inventory.valuation.view', 'product_cost.view'],
    // INV-02: history, reconciliation, comparison and period closings (live only).
    '/inventory/history/as-of': ['inventory.periods.view'],
    '/inventory/history/reconciliation': ['inventory.periods.view'],
    '/inventory/history/comparison': ['inventory.periods.view'],
    '/inventory/history/closures': ['inventory.periods.view'],
    // PUR-07: supplier returns and credit notes (live only).
    '/procurement/supplier-returns': ['procurement.view'],
    '/finance/supplier-credit-notes': ['supplier_invoices.view'],
    '/work/attention': ['quotations.view', 'invoices.view', 'sales_orders.view'],
    '/work/recurring': ['follow_ups.view'],
    '/work/templates': ['follow_ups.manage_all'],
    // FC-03.3: the exchange register is a new, separately authorized destination (not an old Work tab).
    '/sales/exchanges': ['sales_exchanges.view'],
    // FC-03.3-F: the accounting package page is a new destination, authorized by finance.export only.
    '/finance/dossier-comptable': ['finance.export'],
    // Promotions & Remises: a new destination authorized by promotions.view only.
    '/promotions': ['promotions.view'],
    // UX-R12: the Finance feature-level screen, readable with the settings permissions (saving needs settings.update).
    '/settings/finance-experience': ['settings.view', 'settings.update'],
    // CP-01: the commercial policy center, readable with the settings permissions (saving needs settings.billing.manage).
    '/settings/commercial-policies': ['settings.view', 'settings.update'],
    // GF-04/05: the expenses & disbursements register (same permission as the month-end situation).
    '/finance/depenses': ['finance.monthly_situation.view'],
    // GF-06: the treasury workspace is offered to every level (any of the two permissions, as the controller allows).
    '/finance/espaces/tresorerie': ['financial_accounts.view', 'finance.monthly_situation.view'],
};

/** Approved alignments with the server: the page now follows exactly these permissions (all of one inner list). */
const REALIGNED: Record<string, string[][]> = {
    '/procurement/supplier-requests': [['procurement.view', 'suppliers.view', 'quotations.view']],
    '/catalog/categories': [['categories.view']],
    '/catalog/brands': [['brands.view']],
    // (UX-R04) approved alignment: finance.view OR finance.receivables.view. GF-01: its own « Suivi des créances » entry for everyone.
    '/finance/clients/creances': [['finance.view'], ['finance.receivables.view']],
};
/**
 * UX-R04: the receivables page is the collection half of the merged « Clients » entry. Members who hold the accounts
 * entry (finance.view + customers.view) reach it through that entry (alias → highlighted); everyone else keeps the
 * standalone entry. Its permission set is unchanged: [finance.view | finance.receivables.view].
 */
/** Organization-wide AI/MCP moved behind the administrator rule; every member keeps the account-menu entry. */
const AI_MCP = '/settings/ai-mcp';

/** The previous visibility rules, applied to the frozen previous registry. */
function before_(permissions: string[], opts: Options) {
    const has = (p: string) => permissions.includes(p);
    return baseline.items
        .filter(
            (i) =>
                (!i.permission || [i.permission].flat().some(has)) &&
                (!i.alsoRequires || has(i.alsoRequires)) &&
                (!i.hideWith || !has(i.hideWith)) &&
                (!i.needsStore || opts.store !== false) &&
                (opts.organization !== null || !(i.href.startsWith('/organizations/') || i.href.startsWith('/document-profile'))) &&
                (((opts.supplierInvoices ?? true) && !opts.sandbox) || !i.href.startsWith('/finance/factures-fournisseurs')),
        )
        .map((i) => i.href);
}

function accessCases() {
    const all = everyPermission();
    const cases: string[][] = [[], all];
    for (let a = 0; a < all.length; a++) {
        cases.push([all[a]!], all.filter((_, index) => index !== a));
        for (let b = a + 1; b < all.length; b++) cases.push([all[a]!, all[b]!]);
    }
    // Deterministic pseudo-random custom roles.
    let seed = 20261129;
    const random = () => (seed = (seed * 48271) % 2147483647) / 2147483647;
    for (let n = 0; n < 1500; n++) {
        const density = random();
        cases.push(all.filter(() => random() < density));
    }
    return cases;
}

test('no authorized destination disappears and nothing new opens up, for isolated, paired and random custom roles', () => {
    const contexts: Options[] = [{}, { admin: true }, { store: false }, { sandbox: true }, { supplierInvoices: false }, { organization: null }];
    for (const opts of contexts) {
        for (const permissions of accessCases()) {
            const old = new Set(before_(permissions, opts));
            const now = new Set(hrefs(visible(permissions, opts)));
            for (const href of old) {
                if (RELOCATED.includes(href) || href in REALIGNED || (href === AI_MCP && !opts.admin)) continue;
                assert.ok(now.has(href), `lost ${href} for [${permissions}] ${JSON.stringify(opts)}`);
            }
            for (const [href, sets] of Object.entries(REALIGNED)) {
                const expected = sets.some((set) => set.every((p) => permissions.includes(p))) && (opts.store !== false || href !== '/procurement/supplier-requests');
                assert.equal(now.has(href), expected, `${href} for [${permissions}] ${JSON.stringify(opts)}`);
            }
            for (const href of now) {
                if (old.has(href) || href in REALIGNED) continue;
                assert.ok(href in SURFACED, `newly exposed ${href} for [${permissions}] ${JSON.stringify(opts)}`);
                assert.ok(SURFACED[href]!.some((p) => permissions.includes(p)), `${href} shown without its permission`);
            }
        }
    }
});

const MOVED_ALIASES: Record<string, string> = { '/finance/ca-encaisse': '/finance/clients/encaissements' };

test('every retained destination keeps its permission, AND / hide / store conditions and legacy aliases', () => {
    const current = new Map(flat(registry([])).map((i) => [i.href, i]));
    for (const old of baseline.items.filter((i) => !RELOCATED.includes(i.href) && i.href !== AI_MCP)) {
        const item = current.get(old.href);
        assert.ok(item, `${old.href} is gone`);
        const fields =
            old.href in REALIGNED
                  ? (['hideWith', 'needsStore'] as const)
                  : (['permission', 'alsoRequires', 'hideWith', 'needsStore'] as const);
        for (const field of fields) assert.deepEqual(item![field], old[field], `${old.href} ${field}`);
        for (const alias of old.aliases ?? []) {
            // UX-20: CA encaissé became « Analyse mensuelle », a tab of Encaissements: its URL now highlights that destination instead.
            const home = MOVED_ALIASES[alias] ?? old.href;
            // GF-01: receivables became their own entry, so its former aliases of « Clients » now live on that entry (or are its URL).
            const holder = current.get(home)?.aliases?.includes(alias) || [...current.values()].some((i) => i.href === alias || i.aliases?.includes(alias));
            assert.ok(holder, `${old.href} lost alias ${alias}`);
        }
    }
});

test('every previous URL still resolves to a highlighted entry or is a personal account page', () => {
    const groups = full();
    const account = (nav.buildAccountItems(tFor('fr'), tenant([])) as Item[]).map((i) => i.href);
    for (const old of baseline.items) {
        for (const url of [old.href, ...(old.aliases ?? [])]) {
            // A cashier-only entry is replaced by its Finance entry for finance users.
            const [p, search] = url.split('?');
            assert.ok(account.includes(url) || nav.matchActiveNav(groups, p, search ?? ''), `no destination for ${url}`);
        }
    }
});

test('a single child permission reaches that page and shows nothing else that is permission-gated', () => {
    const open = hrefs(visible([]));
    assert.deepEqual(open, ['/platform'], 'member-level pages only: no Paramètres for an ordinary member');
    for (const item of flat(registry([]))) {
        // The workspace entries belong to the three-workspace layout, covered by the UX-R13 tests below.
        if (!item.permission || (item as { workspace?: string }).workspace === 'only') continue;
        const permissions = [[item.permission].flat()[0]!, ...[item.alsoRequires ?? []].flat()];
        const groups = visible(permissions);
        const list = hrefs(groups);
        assert.ok(list.includes(item.href), `${item.href} unreachable with ${permissions}`);
        for (const other of flat(groups)) assert.ok(!other.permission || [other.permission].flat().some((p) => permissions.includes(p)), `${other.href} leaked`);
        for (const g of groups) assert.ok(g.items.length > 0 && g.items.every((e) => !e.items || e.items.length > 0), 'empty group or section kept');
    }
});

test('the default destination of a group is the first page the user may open', () => {
    const first = (permissions: string[], key: string, opts: Options = {}) => nav.firstNavItem(group(visible(permissions, opts), key)).href;
    assert.equal(first(everyPermission(), 'sales'), '/pos');
    assert.equal(first(['delivery_notes.view'], 'sales'), '/delivery-notes');
    assert.equal(first(['products.import'], 'catalog'), '/catalog/products/import');
    assert.equal(first(['tax_rates.view'], 'catalog'), '/catalog/tax-rates');
    assert.equal(first(['commissions.own.view'], 'dashboard'), '/platform');
    assert.equal(first(['payments.view'], 'finance'), '/payments');
    assert.equal(first(['commissions.rules.view'], 'finance'), '/finance/commissions/rules');
    assert.equal(first(['inventory.integrity.view'], 'administration'), '/settings/maintenance/inventory-integrity');
    assert.equal(first(['contacts.view'], 'settings'), '/contacts/settings');
});

test('isolated profiles: import, own commissions, payments, finance, inventory and maintenance only', () => {
    const keys = (permissions: string[]) => visible(permissions).map((g) => g.key);
    assert.deepEqual(keys(['products.import']), ['dashboard', 'catalog']);

    const commissions = visible(['commissions.own.view']);
    assert.deepEqual(shape(commissions, 'dashboard'), [['Tableau de bord', ['/platform']], ['Mon travail', ['/my-commissions']]]);
    assert.ok(!keys(['commissions.own.view']).includes('sales'));

    const cashier = visible(['payments.view']);
    assert.deepEqual(shape(cashier, 'finance'), [['Revenus & Clients', ['/payments']]]);
    assert.ok(!hrefs(cashier).includes('/finance'), 'no organization-wide reporting for a cashier');
    assert.ok(!hrefs(visible(['payments.view'], { store: false })).includes('/payments'), 'needs an active store');
    assert.ok(!hrefs(visible(['payments.view', 'finance.view'])).includes('/payments'));

    const finance = visible(['finance.view']);
    // finance.view alone (no customers.view): no « Situation des clients », but collections, invoicing and receivables stay.
    assert.deepEqual(group(finance, 'finance').items.map((e) => e.label), ["Vue d'ensemble", 'Revenus & Clients', 'Rapports & Documents']);
    assert.deepEqual(hrefs(visible(['finance.view', 'customers.view'])).filter((h) => h.startsWith('/finance/clients')), ['/finance/clients/comptes', '/finance/clients/encaissements', '/finance/clients/facturation', '/finance/clients/creances', '/finance/clients', '/finance/clients/rapports']);
    assert.deepEqual(hrefs(visible(['finance.receivables.view', 'customers.view'])).filter((h) => h.startsWith('/finance/clients')), ['/finance/clients/creances'], 'receivables-only member keeps access');
    assert.deepEqual(shape(finance, 'finance')[0], ["Vue d'ensemble", ['/finance']]);

    assert.deepEqual(keys(['inventory.view']), ['dashboard', 'inventory']);
    assert.deepEqual(keys(['system.health.view', 'inventory.integrity.view']), ['dashboard', 'administration']);
    assert.ok(!hrefs(visible(['inventory.view', 'inventory.adjust', 'system.data_reset'])).includes('/settings/maintenance/inventory-integrity'));
});

test('store-bound pages disappear without an active store; consolidated finance reporting stays', () => {
    const list = hrefs(full({ store: false }));
    for (const href of ['/pos', '/sales/orders', '/quotations', '/invoices', '/delivery-notes', '/sales/returns', '/sales/exchanges', '/procurement/supplier-requests', '/payments']) {
        assert.ok(!list.includes(href), `${href} must need an active store`);
    }
    assert.ok(list.includes('/finance/clients/encaissements'));
    assert.ok(!full({ store: false }).some((g) => g.key === 'sales'), 'an empty group is removed');
});

test('switching organization re-targets organization URLs and requires one for company pages', () => {
    assert.ok(hrefs(full({ organization: 41 })).includes('/organizations/41/users-access'));
    assert.ok(!hrefs(full({ organization: 41 })).includes('/organizations/9/users-access'));
    const none = hrefs(full({ organization: null }));
    assert.ok(!none.some((h) => h.startsWith('/organizations/') || h.startsWith('/document-profile')));
});

test('supplier invoices stay behind the kill switch and Test Mode, shortcuts included', () => {
    for (const [opts, expected] of [[{}, true], [{ supplierInvoices: false }, false], [{ sandbox: true }, false]] as [Options, boolean][]) {
        const groups = full(opts);
        assert.equal(hrefs(groups).includes('/finance/factures-fournisseurs'), expected, JSON.stringify(opts));
        const related = nav.relatedShortcuts(groups, nav.matchActiveNav(groups, '/procurement'), '/procurement') as Item[];
        assert.equal(related.length === 1, expected, 'purchasing shortcut');
    }
});

// ---------------------------------------------------------------- Header submenus and shortcuts

/** { tab label: [submenu pages] } of one group; an empty list is a direct link. */
const menus = (permissions: string[], key: string) =>
    Object.fromEntries(group(visible(permissions), key).items.map((e) => [e.label, (nav.submenuItems(e) as Item[]).map((i) => i.href)]));
const shortcuts = (permissions: string[], url: string) => {
    const groups = visible(permissions);
    return (nav.relatedShortcuts(groups, nav.matchActiveNav(groups, url), url) as Item[]).map((i) => i.href);
};

test('a tab with several permitted pages opens a submenu of exactly those pages; one page is a direct link', () => {
    const all = everyPermission();
    assert.deepEqual(menus(all, 'sales'), { POS: [], Devis: [], Commandes: [], Documents: ['/invoices', '/delivery-notes'], Retours: [], Échanges: [] });
    assert.deepEqual(menus(all, 'dashboard')['Mon travail'], ['/work', '/work/recurring', '/work/templates', '/my-commissions']);
    assert.deepEqual(menus(['delivery_notes.view'], 'sales'), { Documents: [] });
    assert.equal(nav.entryItem(group(visible(['delivery_notes.view']), 'sales').items[0]).href, '/delivery-notes');
    assert.deepEqual(menus(['products.view', 'products.import'], 'catalog'), { Produits: [] }, 'import stays a button on the directory');
});

test('the parent tab stays active on every child page and record', () => {
    const groups = full();
    for (const url of ['/invoices', '/invoices/4', '/delivery-notes', '/delivery-notes/9', '/credit-notes/1']) {
        assert.equal(nav.matchActiveNav(groups, url)?.sectionKey, 'sales-documents', url);
    }
});

test('section pages are never repeated above the page title', () => {
    const shell = readFileSync(path.join(root, 'resources/js/layouts/ApplicationShell.tsx'), 'utf8');
    assert.doesNotMatch(shell, /LocalNav|buildLocalNav/);
    assert.match(shell, /<PageShortcuts items=\{shortcuts\} \/>/);
    assert.equal((nav as Record<string, unknown>).buildLocalNav, undefined);
});

test('product import: contextual for directory users, still the entry for import-only users', () => {
    const groups = visible(['products.import']);
    assert.equal(nav.firstNavItem(group(groups, 'catalog')).href, '/catalog/products/import');
    assert.match(readFileSync(path.join(root, 'resources/js/pages/Catalog/Products/Index.tsx'), 'utf8'), /href="\/catalog\/products\/import"/);
});

test('shortcuts to Inventory Integrity and supplier invoices follow their own permissions', () => {
    assert.deepEqual(shortcuts(['inventory.view', 'inventory.integrity.view'], '/inventory/stock'), ['/settings/maintenance/inventory-integrity']);
    assert.deepEqual(shortcuts(['inventory.view'], '/inventory/stock'), []);
    assert.deepEqual(shortcuts(['procurement.view', 'supplier_invoices.view'], '/procurement/purchase-orders'), ['/finance/factures-fournisseurs']);
    assert.deepEqual(shortcuts(['procurement.view'], '/procurement/purchase-orders'), []);
    assert.deepEqual(shortcuts(['procurement.view', 'supplier_invoices.view'], '/procurement/purchase-orders/5'), [], 'not on record pages');
});

// ---------------------------------------------------------------- Active state and breadcrumbs

test('record, form, filtered and legacy URLs highlight the right page', () => {
    const groups = full();
    const at = (url: string) => {
        const [p, search] = url.split('?');
        const match = nav.matchActiveNav(groups, p, search ?? '');
        return match && `${match.groupKey} ${match.item.href}`;
    };
    const cases: Record<string, string> = {
        '/sales/orders/42': 'sales /sales/orders',
        '/sales/orders/42/edit': 'sales /sales/orders',
        '/sales/orders/42/returns/create': 'sales /sales/orders',
        '/sales/returns/3': 'sales /sales/returns',
        '/sales/exchanges': 'sales /sales/exchanges',
        '/sales/exchanges/8': 'sales /sales/exchanges',
        '/credit-notes/2': 'sales /invoices',
        '/delivery-notes/5': 'sales /delivery-notes',
        '/quotations/create': 'sales /quotations',
        '/catalog/products/12': 'catalog /catalog/products',
        '/catalog/products/12/edit': 'catalog /catalog/products',
        '/catalog/products/import/4': 'catalog /catalog/products/import',
        '/inventory/transfers/operations/abc': 'inventory /inventory/transfers',
        '/inventory/transfer-requests/7/edit': 'inventory /inventory/transfer-requests',
        '/contacts/parties/12': 'contacts /contacts',
        '/contacts?search=acme': 'contacts /contacts',
        '/contacts?role=client&search=ac': 'contacts /contacts?role=client',
        '/contacts?role=internal': 'contacts /contacts?role=internal',
        '/contacts?scope=external': 'contacts /contacts?scope=external',
        '/contacts?group=partners': 'contacts /contacts?group=partners',
        '/contacts/create?role%5B%5D=client': 'contacts /contacts?role=client',
        '/contacts/settings': 'settings /contacts/settings',
        '/sales/customers/7/edit': 'contacts /contacts?role=client',
        '/procurement/suppliers/3': 'contacts /contacts?role=supplier',
        '/procurement/purchase-orders/5': 'purchasing /procurement/purchase-orders',
        '/payments/12': 'finance /finance/clients/encaissements',
        '/finance/clients/avances': 'finance /finance/clients/encaissements',
        '/finance/clients/instruments': 'finance /finance/clients/encaissements',
        '/finance/clients/credit': 'finance /finance/clients/creances',
        '/finance/clients/journal': 'finance /finance/clients/rapports',
        '/finance/clients/comptes/42': 'finance /finance/clients/comptes',
        '/finance/facturation': 'finance /finance/clients/facturation',
        '/finance/encaissements': 'finance /finance/clients/encaissements',
        '/finance/creances': 'finance /finance/clients/creances',
        '/finance/ventes': 'finance /finance/clients/rapports',
        '/finance/ca-encaisse': 'finance /finance/clients/encaissements',
        '/finance/journal': 'finance /finance/clients/rapports',
        '/finance/personnel': 'finance /finance',
        '/finance/factures-fournisseurs/3/modifier': 'finance /finance/factures-fournisseurs',
        '/finance/situation-fin-de-mois/echeanciers-fournisseurs/3': 'finance /finance/situation-fin-de-mois/echeanciers-fournisseurs',
        '/finance/commissions/salespeople/2': 'finance /finance/commissions',
        '/financial-accounts/5/movements': 'finance /financial-accounts',
        '/document-profile/studio': 'settings /document-profile/studio',
        '/integrations/woocommerce/stock-tasks': 'settings /integrations/woocommerce/stock-tasks',
        '/work/team/3': 'dashboard /work/team',
        '/my-commissions': 'dashboard /my-commissions',
    };
    for (const [url, expected] of Object.entries(cases)) assert.equal(at(url), expected, url);
});

test('a cashier sees their payments entry highlighted', () => {
    assert.equal(nav.matchActiveNav(visible(['payments.view']), '/payments/7')?.item.href, '/payments');
});

test('breadcrumbs name group, section and page without repeating a label', () => {
    const groups = full();
    const labels = (url: string) => {
        const [p, search] = url.split('?');
        return (nav.buildBreadcrumbs(groups, p, tFor('fr'), search ?? '') as { label: string }[]).map((c) => c.label);
    };
    assert.deepEqual(labels('/platform'), []);
    assert.deepEqual(labels('/unknown/page'), []);
    assert.deepEqual(labels('/work'), ['Tableau de bord', 'Mon travail']);
    assert.deepEqual(labels('/contacts?role=client'), ['Contacts', 'Clients']);
    assert.deepEqual(labels('/contacts/parties/5'), ['Contacts', 'Répertoire', 'Tous les contacts', 'Détail']);
    assert.deepEqual(labels('/sales/customers/7/edit'), ['Contacts', 'Clients', 'Modification']);
    assert.deepEqual(labels('/catalog/products/create'), ['Catalogue', 'Produits', 'Création']);
    assert.deepEqual(labels('/payments/7'), ['Finance', 'Revenus & Clients', 'Encaissements', 'Détail']);
    assert.deepEqual(labels('/finance/factures-fournisseurs/nouvelle'), ['Finance', 'Dépenses & Fournisseurs', 'Factures fournisseurs', 'Création']);
    assert.deepEqual(labels('/finance/encaissements'), ['Finance', 'Revenus & Clients', 'Encaissements']);
    assert.deepEqual(labels('/return-policy'), ['Paramètres', 'Règles commerciales', 'Politique de retour']);
    const detail = nav.buildBreadcrumbs(groups, '/procurement/purchase-orders/5', tFor('fr')) as { href?: string }[];
    assert.equal(detail[1]!.href, '/procurement/purchase-orders');
    assert.equal(detail[2]!.href, undefined);
});

test('breadcrumbs never reveal a page the user may not open', () => {
    assert.deepEqual(nav.buildBreadcrumbs(visible(['products.view']), '/finance/encaissements', tFor('fr')), []);
});

// ---------------------------------------------------------------- Header overflow

test('overflow keeps the active tab visible, keeps registry order and uses More only when needed', () => {
    const widths = [100, 100, 100, 100, 100, 100];
    assert.deepEqual(nav.fitTabs(widths, 80, 600, 5), [0, 1, 2, 3, 4, 5]);
    assert.deepEqual(nav.fitTabs(widths, 80, 400, 0), [0, 1, 2]);
    assert.deepEqual(nav.fitTabs(widths, 80, 400, 5), [0, 1, 5]);
    assert.deepEqual(nav.fitTabs(widths, 80, 120, 3), [3], 'phone width: the current page and More');
    assert.deepEqual(nav.fitTabs(widths, 80, 120, -1), []);
});

// ---------------------------------------------------------------- Account, quick actions, labels

test('personal account pages belong to the user menu, not to any business group', () => {
    const account = (nav.buildAccountItems(tFor('fr'), tenant([])) as Item[]).map((i) => [i.href, i.label]);
    assert.deepEqual(account, [
        ['/account/profile', 'Mon profil'],
        ['/security', 'Sécurité'],
        ['/security/sessions', 'Sessions actives'],
        ['/account/notifications', 'Préférences de notification'],
        ['/settings/ai-mcp', 'Mes connexions IA & MCP'],
    ]);
    const listed = hrefs(full());
    for (const [href] of account) assert.equal(listed.includes(href!), href === AI_MCP, href);
    assert.ok(!hrefs(full({ admin: false })).includes(AI_MCP));
    assert.ok(!(nav.buildAccountItems(tFor('fr'), tenant([], { organization: null })) as Item[]).some((i) => i.href === AI_MCP), 'needs an organization');
});

test('quick actions point at genuine creation workflows and respect permission, flag and Test Mode', () => {
    const all = ['pos.access', 'supplier_invoices.manage', 'products.create', 'contacts.create', 'procurement.manage'];
    const actions = (permissions: string[], options?: object) => (nav.buildQuickActions(tFor('fr'), tenant(permissions), options) as Item[]).map((a) => a.href);
    const on = { supplierInvoicesEnabled: true, sandboxActive: false };
    assert.deepEqual(actions(all, on), ['/pos', '/finance/factures-fournisseurs/nouvelle', '/catalog/products/create', '/contacts/create']);
    assert.ok(!actions(all, { ...on, supplierInvoicesEnabled: false }).includes('/finance/factures-fournisseurs/nouvelle'), 'flag off');
    assert.ok(!actions(all, { ...on, sandboxActive: true }).includes('/finance/factures-fournisseurs/nouvelle'), 'Test Mode');
    assert.deepEqual(actions([], on), []);
});

test('every label resolves in French and Arabic, and Arabic is translated', () => {
    const labels = (locale: 'fr' | 'ar') => [
        ...registry(everyPermission(), { locale }).flatMap((g) => [g.label, ...g.items.flatMap((e) => [e.label, ...(e.items ?? []).map((i) => i.label)])]),
        ...(nav.buildAccountItems(tFor(locale), tenant([])) as Item[]).map((i) => i.label),
    ];
    for (const locale of ['fr', 'ar'] as const) for (const label of labels(locale)) assert.ok(label && !label.startsWith('MISSING:'), `${locale}: ${label}`);
    const french = labels('fr');
    labels('ar').forEach((label, index) => {
        if (label !== 'WooCommerce') assert.notEqual(label, french[index], `${french[index]} is not translated`);
    });
    for (const key of Object.keys(i18n.fr).filter((k) => k.startsWith('nav.ia.'))) assert.ok(i18n.ar[key], `Arabic missing for ${key}`);
});

// ---------------------------------------------------------------- AI / MCP, Test Mode, server contract

test('Paramètres is not shown to an ordinary member because of AI/MCP; administrators keep the organization entry', () => {
    assert.ok(!visible([]).some((g) => g.key === 'settings'));
    const admin = visible([], { admin: true });
    assert.deepEqual(shape(admin, 'settings'), [['Intégrations', [AI_MCP]]]);
});

test('supplier consultations need procurement, supplier and quotation access plus a store', () => {
    const all = ['procurement.view', 'suppliers.view', 'quotations.view'];
    const has = (permissions: string[], opts: Options = {}) => hrefs(visible(permissions, opts)).includes('/procurement/supplier-requests');
    assert.ok(has(all));
    assert.ok(!has(all, { store: false }));
    for (const missing of all) assert.ok(!has(all.filter((p) => p !== missing)), missing);
});

test('categories and brands are listed by their view permission', () => {
    for (const kind of ['categories', 'brands']) {
        assert.ok(hrefs(visible([`${kind}.view`])).includes(`/catalog/${kind}`));
        assert.ok(!hrefs(visible([`${kind}.manage`])).includes(`/catalog/${kind}`));
    }
});

test('a Test Mode session lists only what Test Mode serves, in menus, shortcuts, account menu and quick actions', () => {
    const groups = full({ restricted: true, sandbox: true });
    assert.ok(flat(groups).length > 0);
    for (const item of flat(groups)) assert.ok(item.testMode, item.href);
    for (const hidden of ['/platform', '/finance', '/settings/ai-mcp', '/catalog/products']) assert.ok(!hrefs(groups).includes(hidden), hidden);
    assert.deepEqual((nav.buildAccountItems(tFor('fr'), tenant([]), true) as Item[]).filter((i) => !i.testMode), []);
    const actions = nav.buildQuickActions(tFor('fr'), tenant(everyPermission()), { supplierInvoicesEnabled: true, sandboxActive: true, restricted: true }) as Item[];
    for (const action of actions) assert.ok(action.testMode, action.href);
});

test('the Échanges destination needs sales_exchanges.view, and returns permissions do not grant it', () => {
    assert.ok(hrefs(visible(['sales_exchanges.view'])).includes('/sales/exchanges'));
    assert.ok(!hrefs(visible(['sales_returns.view'])).includes('/sales/exchanges'), 'return access must not open the exchange register');
    assert.ok(!hrefs(visible(['sales_orders.view', 'payments.view'])).includes('/sales/exchanges'));
    assert.ok(!hrefs(visible(['sales_exchanges.view'])).includes('/sales/returns'), 'exchange access must not open returns');
    assert.ok(!hrefs(full({ store: false })).includes('/sales/exchanges'), 'the exchange register is store-bound');
});

// The manifest is what tests/Feature/Platform/NavigationDestinationAuthorizationTest.php checks against the server.
// Regenerate after a registry change: UPDATE_NAV_MANIFEST=1 npm run test:frontend
test('the server contract manifest matches the registry', () => {
    const entry = (i: Item, kind: string) => ({
        kind,
        href: i.href.replace('/organizations/9/', '/organizations/{organization}/'),
        anyOf: [i.permission ?? []].flat(),
        allOf: [i.alsoRequires ?? []].flat(),
        needsStore: Boolean(i.needsStore),
        testMode: Boolean(i.testMode),
        organizationAdmin: Boolean(i.organizationAdmin),
    });
    const options = { supplierInvoicesEnabled: true, sandboxActive: false };
    const manifest = [
        ...flat(registry([], { admin: true })).map((i) => entry(i, 'page')),
        ...(nav.buildAccountItems(tFor('fr'), tenant([])) as Item[]).map((i) => entry(i, 'account')),
        ...Object.values(kit.PARENT_TABS as Record<string, (Item & { path: string; section?: string })[]>)
            .flat()
            .map((tab) => entry({ ...tab, href: tab.section ? `${tab.path}?section=${tab.section}` : tab.path }, 'tab')),
        ...(nav.buildQuickActions(tFor('fr'), tenant(everyPermission().concat('pos.access', 'supplier_invoices.manage', 'products.create', 'contacts.create')), options) as Item[]).map((i) => entry(i, 'action')),
    ];
    const file = path.join(root, 'tests/Fixtures/navigation-manifest.json');
    const json = JSON.stringify(manifest, null, 2) + '\n';
    if (process.env.UPDATE_NAV_MANIFEST) writeFileSync(file, json);
    assert.equal(readFileSync(file, 'utf8').replace(/\r\n/g, '\n'), json);
});

test('finance page tabs never offer a page the member may not open', () => {
    const keys = (group: string, permissions: string[]) => (kit.parentTabsFor(group, permissions) as { key: string }[]).map((tab) => tab.key);
    assert.deepEqual(keys('receivables', ['finance.receivables.view']), ['receivables', 'dues', 'aging', 'reminders', 'forecasts']);
    assert.deepEqual(keys('collections', ['finance.view']), ['settlements', 'refunds', 'instruments', 'analysis']);
    assert.deepEqual(keys('collections', ['finance.view', 'payments.view']), ['settlements', 'advances', 'refunds', 'instruments', 'analysis']);
    assert.deepEqual(keys('reports', ['finance.receivables.view']), []);
});

test('the payments list stays discoverable for finance users: from Encaissements, and in the menu under Test Mode', () => {
    const both = ['payments.view', 'finance.view'];
    assert.ok(!hrefs(visible(both)).includes('/payments'));
    assert.ok(hrefs(visible(both, { restricted: true, sandbox: true })).includes('/payments'));
    assert.match(readFileSync(path.join(root, 'resources/js/pages/Finance/Encaissements.tsx'), 'utf8'), /canListPayments && <ButtonLink href="\/payments"/);
});

// ---------------------------------------------------------------- Phone bottom bar

const mobile = (permissions: string[], url = '/platform', opts: Options = {}) => {
    const groups = visible(permissions, opts);
    return nav.buildMobileNav(groups, nav.matchActiveNav(groups, url), { home: 'Accueil', documents: 'Documents' }) as {
        slots: { key: string; label: string; href?: string; active: boolean; entries: Entry[] }[];
        more: Group[];
        moreActive: boolean;
    };
};
const slotLabels = (model: ReturnType<typeof mobile>) => model.slots.map((slot) => slot.label);
/** Every page a bar offers, through a slot or through Plus. */
const barPages = (model: ReturnType<typeof mobile>) =>
    new Set([...model.slots.flatMap((slot) => slot.entries.flatMap((e) => e.items ?? [e])), ...flat(model.more)].map((i) => i.href));

test('the full bar is the approved example: Accueil, Documents, Ventes, Stock, Plus', () => {
    const model = mobile(everyPermission(), '/invoices', { admin: true });
    assert.deepEqual(slotLabels(model), ['Accueil', 'Documents', 'Ventes', 'Stock']);
    assert.ok(model.more.length > 0);
    assert.deepEqual(model.slots.filter((slot) => slot.active).map((slot) => slot.key), ['documents'], 'documents win over Ventes');
    assert.equal(model.slots[1]!.href, undefined, 'two documents: a sheet');
});

test('the bar never exceeds five destinations, and offers exactly the permitted pages for any role', () => {
    const all = everyPermission();
    for (const permissions of accessCases().filter((_, index) => index % 7 === 0)) {
        for (const opts of [{}, { store: false }, { restricted: true, sandbox: true }] as Options[]) {
            const model = mobile(permissions, '/platform', opts);
            assert.ok(model.slots.length + (model.more.length ? 1 : 0) <= 5);
            const allowed = new Set(hrefs(visible(permissions, opts)));
            const offered = barPages(model);
            for (const href of offered) assert.ok(allowed.has(href), `${href} offered without permission [${permissions}]`);
            for (const href of allowed) assert.ok(offered.has(href), `${href} unreachable on the phone bar [${permissions}] ${JSON.stringify(opts)}`);
        }
    }
    assert.ok(all.length > 0);
});

test('restricted roles get their own destinations and a direct link when there is only one page', () => {
    const cashier = mobile(['payments.view'], '/payments');
    assert.deepEqual(slotLabels(cashier), ['Accueil', 'Finance']);
    assert.equal(cashier.slots[1]!.href, '/payments');
    assert.ok(cashier.slots[1]!.active);
    const invoicesOnly = mobile(['invoices.view'], '/invoices');
    assert.deepEqual(slotLabels(invoicesOnly), ['Accueil', 'Documents'], 'Ventes would only repeat Documents');
    assert.equal(invoicesOnly.slots[1]!.href, '/invoices');
    assert.deepEqual(slotLabels(mobile([])), ['Accueil']);
    assert.ok(!slotLabels(mobile(everyPermission(), '/sales/orders', { restricted: true, sandbox: true })).includes('Accueil'), 'Test Mode closes the dashboard');
});

test('a module outside the bar highlights Plus', () => {
    const model = mobile(everyPermission(), '/finance/commissions', { admin: true });
    assert.ok(model.moreActive);
    assert.ok(model.slots.every((slot) => !slot.active));
});

// ---------------------------------------------------------------- Header layout and submenu behaviour

test('submenu: hover previews, click or tap pins, a second click closes, leaving never closes a pinned menu', () => {
    const next = logic.submenuNext as (state: string, event: string) => string;
    assert.equal(next('closed', 'hover-open'), 'hover');
    assert.equal(next('hover', 'click'), 'pinned');
    assert.equal(next('pinned', 'hover-close'), 'pinned');
    assert.equal(next('pinned', 'click'), 'closed');
    assert.equal(next('closed', 'click'), 'pinned');
    assert.equal(next('hover', 'hover-close'), 'closed');
    assert.equal(next('closed', 'keyboard-open'), 'pinned');
    assert.equal(next('pinned', 'dismiss'), 'closed');
    assert.ok(logic.SUBMENU_OPEN_DELAY >= 100 && logic.SUBMENU_OPEN_DELAY <= 150);
    assert.ok(logic.SUBMENU_CLOSE_DELAY >= 150 && logic.SUBMENU_CLOSE_DELAY <= 250);
});

test('header rows: two on tablets and touch screens, one on desktop only while the tabs fit', () => {
    const mode = (viewport: number, extra: object = {}) => logic.headerMode({ viewport, coarse: false, inner: viewport - 64, start: 230, end: 420, tabs: 520, ...extra });
    assert.equal(mode(1920, { end: 620 }), 'centered');
    assert.equal(mode(1440, { tabs: 600 }), 'inline');
    assert.equal(mode(1280, { tabs: 700 }), 'stacked');
    for (const width of [768, 820, 1024, 1180]) assert.equal(mode(width), 'stacked', String(width));
    assert.equal(mode(1366, { coarse: true }), 'stacked', 'iPad landscape');
    assert.notEqual(mode(1366), 'stacked');
});

test('overlays stay below dialogs and sheets', () => {
    const read = (file: string) => readFileSync(path.join(root, 'resources/js', file), 'utf8');
    assert.match(read('components/shell/HeaderTabs.tsx'), /z-\[45\]/);
    assert.match(read('components/shell/MobileNav.tsx'), /fixed inset-x-0 bottom-0 z-30/);
    assert.match(read('components/ui/Sheet.tsx'), /z-\[60\]/);
    assert.match(read('layouts/ApplicationShell.tsx'), /phone && !flush && <MobileNav/, 'POS keeps its full height');
});

// ---------------------------------------------------------------- UX-R13: the organization's Finance feature level

const level = (hidden: string[], extra: { live?: string[]; simplified?: boolean } = {}) => ({
    profile: 'custom',
    // Everything the registry names, minus what the level hides.
    enabled: [...flat(registry([])), ...Object.values(kit.PARENT_TABS as Record<string, { feature?: string }[]>).flat()]
        .map((entry) => (entry as { feature?: string }).feature)
        .filter((id): id is string => Boolean(id) && !hidden.includes(id!)),
    live: extra.live ?? [],
    simplified: extra.simplified ?? false,
});
const shownAt = (permissions: string[], experience: unknown, path = '') =>
    nav.visibleNavGroups(registry(permissions), tenant(permissions), false, experience, path) as Group[];

test('without a configured level the menu is unchanged', () => {
    const all = everyPermission();
    assert.deepEqual(hrefs(shownAt(all, null)), hrefs(visible(all)));
});

test('a hidden feature leaves the menu, a live one stays, and the page being read stays listed', () => {
    const all = everyPermission();
    const installments = '/finance/situation-fin-de-mois/echeanciers-fournisseurs';
    const hidden = level(['fin.suppliers.installments', 'fin.commissions']);
    assert.ok(!hrefs(shownAt(all, hidden)).includes(installments));
    assert.ok(!hrefs(shownAt(all, hidden)).includes('/finance/commissions'));
    assert.ok(hrefs(shownAt(all, level(['fin.suppliers.installments'], { live: ['fin.suppliers.installments'] }))).includes(installments));
    assert.ok(hrefs(shownAt(all, hidden, installments)).includes(installments));
});

test('the three-workspace layout leads with the workspaces and grants nothing', () => {
    const all = everyPermission();
    const groups = shownAt(all, level([], { simplified: true }));
    const finance = hrefs([group(groups, 'finance')]);
    assert.deepEqual(finance.filter((h) => h.startsWith('/finance/espaces')), ['/finance/espaces/activite', '/finance/espaces/tresorerie']);
    assert.ok(finance.includes('/finance/clients/comptes'));
    assert.ok(!finance.includes('/finance'), 'the workspace replaces the overview');
    assert.ok(group(groups, 'finance').items.length <= nav.MAX_PRIMARY_ENTRIES);
    assert.deepEqual(hrefs(shownAt([], level([], { simplified: true }))), ['/platform']);
    assert.ok(!hrefs(shownAt(all, level([]))).includes('/finance/espaces/activite'));
});

test('page tabs follow the level and keep the tab being read', () => {
    const keys = (experience: unknown, active = '') => (kit.parentTabsFor('receivables', ['finance.view'], experience, active) as { key: string }[]).map((tab) => tab.key);
    const hidden = level(['fin.collection.schedules', 'fin.collection.aging', 'fin.collection.reminders', 'fin.collection.forecast', 'fin.risk.credit']);
    assert.deepEqual(keys(hidden), ['receivables']);
    assert.deepEqual(keys(hidden, 'aging'), ['receivables', 'aging']);
    assert.deepEqual(keys({ ...hidden, live: ['fin.risk.credit'] }), ['receivables', 'credit']);
});
