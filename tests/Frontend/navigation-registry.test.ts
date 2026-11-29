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
    ]],
    ['contacts', 'Contacts', [
        ['Répertoire', ['/contacts', '/contacts?role=internal', '/contacts?scope=external']],
        ['Clients', ['/contacts?role=client']],
        ['Fournisseurs', ['/contacts?role=supplier']],
        ['Partenaires', ['/contacts?group=partners']],
    ]],
    ['purchasing', 'Achats', [
        ['Approvisionnements', ['/procurement']],
        ['Commandes fournisseurs', ['/procurement/purchase-orders']],
        ['Consultations', ['/procurement/supplier-requests']],
        ['Articles à traiter', ['/procurement/out-of-stock-articles']],
    ]],
    ['inventory', 'Stock & Logistique', [
        ['État du stock', ['/inventory/stock']],
        ['Mouvements', ['/inventory/movements']],
        ['Transferts', ['/inventory/transfers']],
        ['Demandes de transfert', ['/inventory/transfer-requests']],
        ['Entrepôts', ['/inventory/warehouses']],
    ]],
    ['catalog', 'Catalogue', [
        ['Produits', ['/catalog/products', '/catalog/products/import']],
        ['Articles hors stock', ['/catalog/non-stock-items']],
        ['Prix d’achat', ['/catalog/purchase-prices']],
        ['Référentiels', ['/catalog/categories', '/catalog/brands', '/catalog/units', '/catalog/tax-rates']],
    ]],
    ['finance-clients', 'Finance clients', [
        ['Synthèse', ['/finance/clients']],
        ['Comptes', ['/finance/clients/comptes']],
        ['Facturation', ['/finance/clients/facturation']],
        ['Encaissements', ['/finance/clients/encaissements']],
        ['Recouvrement', ['/finance/clients/creances']],
        ['Rapports', ['/finance/clients/rapports']],
    ]],
    ['finance', 'Finance & Trésorerie', [
        ['Synthèse', ['/finance']],
        ['Trésorerie', ['/financial-accounts']],
        ['Fournisseurs', ['/finance/factures-fournisseurs', '/finance/situation-fin-de-mois/echeanciers-fournisseurs']],
        ['Clôture', ['/finance/situation-fin-de-mois', '/finance/situation-fin-de-mois/charges-recurrentes']],
        ['Commissions', ['/finance/commissions', '/finance/commissions/ledger', '/finance/commissions/rules']],
    ]],
    ['settings', 'Paramètres', [
        ['Organisation', ['/document-profile', '/settings/stores', '/contacts/settings']],
        ['Documents', ['/document-profile/studio', '/document-stamp']],
        ['Règles commerciales', ['/quotation-settings', '/return-policy', '/customer-credit-settings']],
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
    '/work/attention': ['quotations.view', 'invoices.view', 'sales_orders.view'],
    '/work/recurring': ['follow_ups.view'],
    '/work/templates': ['follow_ups.manage_all'],
};

/** Approved alignments with the server: the page now follows exactly these permissions (all of one inner list). */
const REALIGNED: Record<string, string[][]> = {
    '/procurement/supplier-requests': [['procurement.view', 'suppliers.view', 'quotations.view']],
    '/catalog/categories': [['categories.view']],
    '/catalog/brands': [['brands.view']],
    '/finance/clients/creances': [['finance.view'], ['finance.receivables.view']],
};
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

test('every retained destination keeps its permission, AND / hide / store conditions and legacy aliases', () => {
    const current = new Map(flat(registry([])).map((i) => [i.href, i]));
    for (const old of baseline.items.filter((i) => !RELOCATED.includes(i.href) && i.href !== AI_MCP)) {
        const item = current.get(old.href);
        assert.ok(item, `${old.href} is gone`);
        const fields = old.href in REALIGNED ? (['hideWith', 'needsStore'] as const) : (['permission', 'alsoRequires', 'hideWith', 'needsStore'] as const);
        for (const field of fields) assert.deepEqual(item![field], old[field], `${old.href} ${field}`);
        for (const alias of old.aliases ?? []) assert.ok(item!.aliases?.includes(alias), `${old.href} lost alias ${alias}`);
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
        if (!item.permission) continue;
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
    assert.equal(first(['payments.view'], 'finance-clients'), '/payments');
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
    assert.deepEqual(shape(cashier, 'finance-clients'), [['Paiements clients', ['/payments']]]);
    assert.ok(!cashier.some((g) => g.key === 'finance'), 'no organization-wide reporting for a cashier');
    assert.ok(!hrefs(visible(['payments.view'], { store: false })).includes('/payments'), 'needs an active store');
    assert.ok(!hrefs(visible(['payments.view', 'finance.view'])).includes('/payments'));

    const finance = visible(['finance.view']);
    assert.deepEqual(group(finance, 'finance-clients').items.map((e) => e.label), ['Synthèse', 'Facturation', 'Encaissements', 'Recouvrement', 'Rapports']);
    assert.deepEqual(shape(finance, 'finance'), [['Synthèse', ['/finance']]]);

    assert.deepEqual(keys(['inventory.view']), ['dashboard', 'inventory']);
    assert.deepEqual(keys(['system.health.view', 'inventory.integrity.view']), ['dashboard', 'administration']);
    assert.ok(!hrefs(visible(['inventory.view', 'inventory.adjust', 'system.data_reset'])).includes('/settings/maintenance/inventory-integrity'));
});

test('store-bound pages disappear without an active store; consolidated finance reporting stays', () => {
    const list = hrefs(full({ store: false }));
    for (const href of ['/pos', '/sales/orders', '/quotations', '/invoices', '/delivery-notes', '/sales/returns', '/procurement/supplier-requests', '/payments']) {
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
        const model = nav.buildLocalNav(groups, nav.matchActiveNav(groups, '/procurement'), '/procurement');
        assert.equal((model?.related ?? []).length === 1, expected, 'purchasing shortcut');
    }
});

// ---------------------------------------------------------------- Local navigation

const local = (permissions: string[], url: string) => {
    const [p, search] = url.split('?');
    const groups = visible(permissions);
    const model = nav.buildLocalNav(groups, nav.matchActiveNav(groups, p, search ?? ''), p);
    return model && { tabs: model.tabs.map((i: Item) => i.href), related: model.related.map((i: Item) => i.href) };
};

test('local navigation lists the permitted pages of the active section and only offers a real choice', () => {
    const all = everyPermission();
    assert.deepEqual(local(all, '/work')?.tabs, ['/work', '/work/recurring', '/work/templates', '/my-commissions']);
    assert.deepEqual(local(all, '/finance/commissions/ledger/4')?.tabs, ['/finance/commissions', '/finance/commissions/ledger', '/finance/commissions/rules']);
    assert.deepEqual(local(all, '/document-stamp')?.tabs, ['/document-profile/studio', '/document-stamp']);
    assert.equal(local(['delivery_notes.view'], '/delivery-notes'), null, 'a single page needs no local tabs');
    assert.equal(local(all, '/quotations'), null);
    assert.equal(local(all, '/finance/clients/comptes'), null, 'finance client pages keep their own page tabs');
});

test('product import is a contextual action: never a tab beside the directory, still the entry for import-only users', () => {
    assert.equal(local(['products.view', 'products.import'], '/catalog/products'), null);
    assert.equal(local(['products.import'], '/catalog/products/import'), null);
    const groups = visible(['products.import']);
    assert.equal(nav.firstNavItem(group(groups, 'catalog')).href, '/catalog/products/import');
    assert.match(readFileSync(path.join(root, 'resources/js/pages/Catalog/Products/Index.tsx'), 'utf8'), /href="\/catalog\/products\/import"/);
});

test('shortcuts to Inventory Integrity and supplier invoices follow their own permissions', () => {
    assert.deepEqual(local(['inventory.view', 'inventory.integrity.view'], '/inventory/stock')?.related, ['/settings/maintenance/inventory-integrity']);
    assert.equal(local(['inventory.view'], '/inventory/stock'), null);
    assert.deepEqual(local(['procurement.view', 'supplier_invoices.view'], '/procurement/purchase-orders')?.related, ['/finance/factures-fournisseurs']);
    assert.equal(local(['procurement.view'], '/procurement/purchase-orders'), null);
    assert.equal(local(['procurement.view', 'supplier_invoices.view'], '/procurement/purchase-orders/5'), null, 'not on record pages');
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
        '/sales/exchanges/8': 'sales /sales/returns',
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
        '/payments/12': 'finance-clients /finance/clients/encaissements',
        '/finance/clients/avances': 'finance-clients /finance/clients/encaissements',
        '/finance/clients/instruments': 'finance-clients /finance/clients/encaissements',
        '/finance/clients/credit': 'finance-clients /finance/clients/creances',
        '/finance/clients/journal': 'finance-clients /finance/clients/rapports',
        '/finance/clients/comptes/42': 'finance-clients /finance/clients/comptes',
        '/finance/facturation': 'finance-clients /finance/clients/facturation',
        '/finance/encaissements': 'finance-clients /finance/clients/encaissements',
        '/finance/creances': 'finance-clients /finance/clients/creances',
        '/finance/ventes': 'finance-clients /finance/clients/rapports',
        '/finance/ca-encaisse': 'finance-clients /finance/clients/rapports',
        '/finance/journal': 'finance-clients /finance/clients/rapports',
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
    assert.deepEqual(labels('/payments/7'), ['Finance clients', 'Encaissements', 'Détail']);
    assert.deepEqual(labels('/finance/factures-fournisseurs/nouvelle'), ['Finance & Trésorerie', 'Fournisseurs', 'Factures fournisseurs', 'Création']);
    assert.deepEqual(labels('/finance/encaissements'), ['Finance clients', 'Encaissements']);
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
    assert.deepEqual(keys('collections', ['finance.view']), ['settlements', 'refunds', 'instruments']);
    assert.deepEqual(keys('collections', ['finance.view', 'payments.view']), ['settlements', 'advances', 'refunds', 'instruments']);
    assert.deepEqual(keys('reports', ['finance.receivables.view']), []);
});

test('the payments list stays discoverable for finance users: from Encaissements, and in the menu under Test Mode', () => {
    const both = ['payments.view', 'finance.view'];
    assert.ok(!hrefs(visible(both)).includes('/payments'));
    assert.ok(hrefs(visible(both, { restricted: true, sandbox: true })).includes('/payments'));
    assert.match(readFileSync(path.join(root, 'resources/js/pages/Finance/Encaissements.tsx'), 'utf8'), /canListPayments && <ButtonLink href="\/payments"/);
});
