// Run: node --experimental-strip-types --test tests/Frontend/invoice-guidance-ar.test.ts
// UAT-FIX-01 T35: invoice-policy guidance and finance confirmations are worded in Arabic, never left in French.
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

/* eslint-disable @typescript-eslint/no-explicit-any */
const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let ar: Record<string, string>;
let fr: Record<string, string>;
let refusalText: any;
let localizeFlash: any;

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
    const translations = await server.ssrLoadModule('/resources/js/i18n/translations.ts');
    ar = translations.ar;
    fr = translations.fr;
    refusalText = (await server.ssrLoadModule('/resources/js/utils/invoicePolicyRefusal.ts')).invoicePolicyRefusalText;
    localizeFlash = (await server.ssrLoadModule('/resources/js/i18n/flashMessages.ts')).localizeFlash;
});
after(async () => server?.close());

const arabic = /[؀-ۿ]/;
const latinWords = /[A-Za-zÀ-ÿ]{4,}/;
const inAr = (key: string) => ar[key] ?? key;

test('every invoice-policy refusal is worded in Arabic, with its source and amounts filled in', () => {
    const cases = [
        { code: 'after_delivery', source: 'customer' },
        { code: 'after_complete_delivery', source: 'organization' },
        { code: 'after_full_payment', source: 'organization_category' },
        { code: 'after_deposit', source: 'organization', percent: '30.00', required: '3000.00', paid: '1000.00', currency: 'MAD' },
    ];
    for (const refusal of cases) {
        const text = refusalText(inAr, refusal, 'FRENCH FALLBACK');
        assert.match(text, arabic, refusal.code);
        assert.doesNotMatch(text, /\{(source|percent|required|paid)\}/, `${refusal.code}: every placeholder is filled`);
        assert.ok(text.includes(ar[`invoicePolicy.refusal.source.${refusal.source}`]), `${refusal.code}: names where the rule comes from`);
    }
    assert.match(refusalText(inAr, cases[3]), /30/);
});

test('without a known refusal code the server text is kept, never a blank', () => {
    assert.equal(refusalText(inAr, null, 'Texte serveur'), 'Texte serveur');
    assert.equal(refusalText(inAr, { code: 'unknown', source: 'customer' }, 'Texte serveur'), 'Texte serveur');
});

test('the finance and invoicing confirmations have an Arabic toast', () => {
    for (const message of ['Facture partielle créée en brouillon.', 'Facture groupée créée en brouillon.', 'Règlement affecté à la facture.', 'Traitement financier du retour enregistré.']) {
        const text = localizeFlash(inAr, message);
        assert.match(text, arabic, message);
        assert.doesNotMatch(text, latinWords, message);
    }
    assert.equal(localizeFlash(inAr, 'Message inconnu.'), 'Message inconnu.');
});

test('the quarantine inspection confirmation is translated with its remaining quantity (UAT-01 T24)', () => {
    const plain = localizeFlash(inAr, 'Inspection enregistrée.');
    assert.match(plain, arabic);
    assert.doesNotMatch(plain, latinWords);
    const held = localizeFlash(inAr, 'Inspection enregistrée. 2.0000 unité(s) restent en quarantaine.');
    assert.match(held, arabic);
    assert.match(held, /2\.0000/);
    assert.doesNotMatch(held, latinWords);
    assert.doesNotMatch(held, /\{quantity\}/);
    const inFr = (key: string) => fr[key] ?? key;
    assert.equal(localizeFlash(inFr, 'Inspection enregistrée. 1.5000 unité(s) restent en quarantaine.'), 'Inspection enregistrée. 1.5000 unité(s) restent en quarantaine.', 'French is unchanged');
});

test('the Arabic guidance added for these workflows has no French left in it', () => {
    const keys = Object.keys(fr).filter((key) => /^(invoicePolicy\.refusal\.|flash\.|cp4\.|cp6\.|returns\.(debtReduction|orderOutstanding)|orders\.show\.invoicePolicy\.)/.test(key));
    assert.ok(keys.length > 60);
    for (const key of keys) {
        assert.match(ar[key], arabic, key);
    }
});
