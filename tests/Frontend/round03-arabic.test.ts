// Run: node --experimental-strip-types --test tests/Frontend/round03-arabic.test.ts
// UAT-FIX-03 FIX-11: Arabic completeness and one Arabic term per business concept on the screens of this round.
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

/* eslint-disable @typescript-eslint/no-explicit-any */
const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let ar: Record<string, string>;
let fr: Record<string, string>;
let localizeFlash: any;

/** Proper names, legal identifiers and file formats: identical in both languages on purpose. */
const SAME_AS_FRENCH = new Set([
    'common.french', 'common.arabic', 'ux21.scope.store', 'fc.reports.xlsx', 'fc.reports.pdf', 'mcp.oauthBadge', 'quotations.taxId',
    'cts.ice', 'cts.rc', 'security.google', 'suppliers.fiscal.ice', 'suppliers.fiscal.iban', 'pos.taxIdentifiers', 'docProfile.patente','po.docs.pdf',
]);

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
    localizeFlash = (await server.ssrLoadModule('/resources/js/i18n/flashMessages.ts')).localizeFlash;
});
after(async () => server?.close());

const arabic = /[؀-ۿ]/;

test('every French key has a non-empty Arabic wording', () => {
    for (const key of Object.keys(fr)) {
        assert.ok(typeof ar[key] === 'string', `${key}: missing`);
        if (fr[key] !== '') assert.notEqual(ar[key].trim(), '', `${key}: empty`);
    }
});

test('Arabic is never a copy of the French text', () => {
    const copies = Object.keys(fr).filter((key) => ar[key] === fr[key] && /\p{L}{2,}/u.test(fr[key]) && !SAME_AS_FRENCH.has(key));
    assert.deepEqual(copies, []);
});

test('handed to the customer is not worded as delivered', () => {
    for (const key of ['initialDelivered', 'initialPartial', 'addendumDelivered', 'addendumPartial', 'exchangeDelivered']) {
        const text = ar[`orders.show.${key}`];
        assert.match(text, /بحوزة العميل/, key);
        assert.doesNotMatch(text, /التسليم|مسلّم/, key);
    }
    assert.match(ar['orders.show.lineDelivered'], /التسليم/);
});

test('one Arabic term per concept', () => {
    assert.match(ar['pos.customerDiscount'], /خصم/);
    for (const key of ['returns.confirmRefundTitle', 'returns.refundCustomer', 'returns.stage.refunded', 'orders.show.refund', 'fc2.col.toRefund', 'invoices.customerRefundDue']) {
        assert.match(ar[key], /استرداد/, key);
    }
    for (const key of ['fc2.inst.effet', 'fc2.col.instruments', 'fc.inst.title']) assert.match(ar[key], /كمبيال/, key);
    for (const key of ['fc2.terms.deposit', 'invoicePolicy.refusal.after_deposit']) assert.match(ar[key], /المسبقة|مسبقة/, key);
    assert.match(ar['returns.roundingDifference'], /فرق التقريب/);
    assert.match(ar['uat3.aging.anonymous'], /طلبات دون عميل/);
});

test('the confirmations flashed by this round have an Arabic toast', () => {
    for (const message of [
        'Remis au transporteur.', 'Expédition livrée.', 'Retour réceptionné.', 'Retour réceptionné. Le traitement financier est en attente.',
        'Nouveaux articles remis depuis le stock local.', 'La commande a été complétée.', 'Commercial réattribué avec succès.',
        'Attention : le plafond de crédit de ce client est dépassé.',
    ]) {
        assert.match(localizeFlash((key: string) => ar[key] ?? key, message), arabic, message);
    }
});
