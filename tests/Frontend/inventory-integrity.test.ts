// Correction rules and server renders of the preview and report: NOT a browser test.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

type Renderer = { renderPreview: (items: unknown[]) => string; renderResults: (results: unknown[]) => string };
type Rules = {
    canApply: (items: unknown[], reason: string, confirmed: boolean) => boolean;
    applyPayload: (items: unknown[]) => unknown[];
};

const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let ui: Renderer;
let rules: Rules;

const setLocale = (locale: 'fr' | 'ar') => {
    (globalThis as { window?: unknown }).window = { localStorage: { getItem: () => locale, setItem: () => {} } };
};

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
    ui = (await server.ssrLoadModule('/tests/Frontend/support/render-integrity.tsx')) as Renderer;
    rules = (await server.ssrLoadModule('/resources/js/components/inventory-integrity/types.ts')) as Rules;
});

after(async () => {
    delete (globalThis as { window?: unknown }).window;
    await server?.close();
});

const stock = (reserved: string, available: string) => ({ on_hand: '2.0000', reserved, available });
const safe = {
    key: 'reserved:1', type: 'reserved_without_holds', repair: 'reconcile_reserved', fingerprint: 'abc', sku: 'SKU-A', warehouse: 'Showroom',
    blockers: [], state: stock('1.0000', '1.0000'), proposed: stock('0.0000', '2.0000'),
};
const unsafe = {
    ...safe, key: 'reserved:2', repair: null, fingerprint: null, sku: 'SKU-C', proposed: null,
    blockers: [{ code: 'open_orders_without_hold', params: { orders: 'SO-000073' } }],
};

test('applying needs a safe record, a real reason and the confirmation', () => {
    assert.equal(rules.canApply([safe], 'Count #1', true), true);
    assert.equal(rules.canApply([safe], 'Count #1', false), false);
    assert.equal(rules.canApply([safe], '    abc ', true), false);
    assert.equal(rules.canApply([unsafe], 'Count #1', true), false);
    assert.equal(rules.canApply([], 'Count #1', true), false);
});

test('only previewed safe records are sent, with their fingerprint', () => {
    assert.deepEqual(rules.applyPayload([safe, unsafe, { key: 'x', type: null, repair: null, resolved: true }]), [{ key: 'reserved:1', fingerprint: 'abc' }]);
});

test('the preview shows before and after, and why a record is refused', () => {
    setLocale('fr');
    const html = ui.renderPreview([safe, unsafe]);
    assert.match(html, /Réconcilier le réservé/);
    assert.match(html, /Avant/);
    assert.match(html, /Après/);
    assert.match(html, /Vérification manuelle/);
    assert.match(html, /SO-000073/);
});

test('every selected record is reported, in Arabic too', () => {
    const result = { key: 'reserved:1', sku: 'SKU-A', warehouse: 'Showroom', type: 'reserved_without_holds', blockers: [], before: null, after: null, audit_id: null, message: 'server words' };
    setLocale('fr');
    const html = ui.renderResults([
        { ...result, status: 'applied', code: 'applied', before: stock('1.0000', '1.0000'), after: stock('0.0000', '2.0000'), audit_id: 42 },
        { ...result, key: 'reserved:2', sku: 'SKU-C', status: 'refused', code: 'changed' },
    ]);
    assert.match(html, /Certaines lignes n’ont pas été corrigées/);
    assert.match(html, /SKU-A/);
    assert.match(html, /SKU-C/);
    assert.match(html, /#42/);
    assert.match(html, /Relancez l’aperçu/);
    setLocale('ar');
    const arabic = ui.renderResults([{ ...result, status: 'resolved', code: 'resolved' }]);
    assert.match(arabic, /متسق مسبقاً/);
    assert.doesNotMatch(arabic, /server words/);
});

test('every anomaly type and blocker is translated in both languages', () => {
    const read = (file: string) => readFileSync(path.join(root, file), 'utf8');
    const translations = read('resources/js/i18n/translations.ts');
    const types = [...read('app/Services/Inventory/Integrity/AnomalyType.php').matchAll(/case \w+ = '(\w+)';/g)].map((match) => match[1]);
    const blockers = [...read('app/Actions/Inventory/ReconcileReservedBalanceAction.php').matchAll(/'code' => '(\w+)'/g)].map((match) => match[1]);
    assert.equal(types.length, 11);
    assert.equal(blockers.length, 4);
    for (const key of [...types.flatMap((type) => [`integrity.type.${type}`, `integrity.help.${type}`]), ...blockers.map((code) => `integrity.blocker.${code}`)]) {
        assert.equal(translations.split(`"${key}":`).length - 1, 2, key);
    }
});
