// Run: node --experimental-strip-types --test tests/Frontend/finance-ui.test.ts
// UX-R04 shared Finance components: the parts that carry financial meaning (missing ≠ zero, currencies never added,
// scope wording, filtered-empty vs empty). Server-side render only: no browser, no request.
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

/* eslint-disable @typescript-eslint/no-explicit-any */
const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let ui: any;
let React: any;
let render: (el: any) => string;
let I18nProvider: any;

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
    ui = await server.ssrLoadModule('/resources/js/components/finance/FinanceUi.tsx');
    React = await import('react');
    const dom = await import('react-dom/server');
    render = (el) => dom.renderToStaticMarkup(el);
    I18nProvider = (await server.ssrLoadModule('/resources/js/i18n/index.tsx')).I18nProvider;
});
after(async () => server?.close());

const h = (type: any, props: any, ...children: any[]) => React.createElement(type, props, ...children);
const inFr = (node: any) => render(h(I18nProvider, null, node));

test('a missing amount is an em dash, never 0,00', () => {
    const html = inFr(h(ui.Amount, { value: null, currency: 'MAD' }));
    assert.match(html, />—</);
    assert.doesNotMatch(html, /0,00/);
});

test('a real zero is still shown as zero (only missing values become a dash)', () => {
    assert.match(inFr(h(ui.Amount, { value: '0.00', currency: 'MAD' })), /0,00/);
});

test('amounts of two currencies are listed separately, never added', () => {
    const html = inFr(h(ui.MoneyLines, { amounts: [{ currency: 'MAD', value: '1000.00' }, { currency: 'EUR', value: '500.00' }] }));
    assert.match(html, /1[\s\u202f\u00a0]?000,00[\s\u00a0]DH/);
    assert.match(html, /500,00[\s\u00a0]EUR/);
    assert.doesNotMatch(html, /1[\s\u202f\u00a0]?500,00/);
});

test('zero-valued currencies are hidden unless every line is zero', () => {
    const html = inFr(h(ui.MoneyLines, { amounts: [{ currency: 'MAD', value: '1000.00' }, { currency: 'EUR', value: '0.00' }] }));
    assert.doesNotMatch(html, /EUR/);
});

test('scope note states the covered population', () => {
    assert.match(inFr(h(ui.ScopeNote, { filtered: true })), /Totaux limités au filtre actif/);
    assert.match(inFr(h(ui.ScopeNote, { filtered: false })), /Tous les clients/);
});

test('a filtered-empty register says so and offers to clear the filter; an empty one does not', () => {
    const filtered = inFr(h(ui.FinanceEmpty, { filtered: true, clearHref: '/finance/clients/comptes' }));
    assert.match(filtered, /Aucun résultat pour ce filtre/);
    assert.match(filtered, /Retirer le filtre/);
    const empty = inFr(h(ui.FinanceEmpty, { filtered: false }));
    assert.doesNotMatch(empty, /Retirer le filtre/);
});

test('new keys exist in French and Arabic', () => {
    // the Arabic table is typed Record<TranslationKey, string>; this guards against an empty value slipping in
    return server.ssrLoadModule('/resources/js/i18n/translations.ts').then((m: any) => {
        for (const key of Object.keys(m.fr).filter((k) => k.startsWith('fin.ui.') || k.startsWith('nav.fin.'))) {
            assert.ok(m.ar[key] && m.ar[key] !== m.fr[key], `${key} missing in Arabic`);
        }
    });
});

test('segmented bar: widths follow the backend amounts, amounts are printed, a zero total never produces NaN', () => {
    const seg = (key: string, value: string | null) => ({ key, label: key, value, tone: 'info' });
    const html = inFr(h(ui.SegmentedBar, { currency: 'MAD', label: 'Reste', segments: [seg('a', '750.0000'), seg('b', '250.0000'), seg('c', '0.0000')] }));
    assert.match(html, /width:75%/);
    assert.match(html, /width:25%/);
    assert.doesNotMatch(html, /NaN/);
    assert.match(html, /750,00[\s\u00a0]DH/);
    const empty = inFr(h(ui.SegmentedBar, { currency: 'MAD', label: 'Reste', segments: [seg('a', '0.0000'), seg('b', null)] }));
    assert.doesNotMatch(empty, /NaN|width:/);
});

test('trend bars: scaled to the series maximum, exact figures kept as a text table', () => {
    const html = inFr(h(ui.MiniBars, { label: 'Tendance', labelA: 'Ventes', labelB: 'Encaissé', format: (v: string) => `${v}!`, points: [{ month: '2026-11', a: '200.0000', b: '100.0000' }, { month: '2026-12', a: '0.0000', b: '0.0000' }] }));
    assert.match(html, /height:100%/);
    assert.match(html, /height:50%/);
    assert.doesNotMatch(html, /NaN/);
    assert.match(html, /200\.0000!/);
});
