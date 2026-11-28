// Pure rules plus a server render of the notice: a render test, NOT a browser test.
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';
import { hasReturnSelection, returnPolicyKey } from '../../resources/js/utils/returns.ts';

type Renderer = { renderReturnNotice: (state: string) => string };

const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let ui: Renderer;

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
    ui = (await server.ssrLoadModule('/tests/Frontend/support/render-return-notice.tsx')) as Renderer;
});

after(async () => {
    delete (globalThis as { window?: unknown }).window;
    await server?.close();
});

test('submission needs a positive quantity on a line with something left', () => {
    const lines = [{ id: 1, returnable: '0.0000' }, { id: 2, returnable: '2.0000' }];
    const pick = (id: number, quantity: string) => hasReturnSelection([{ sales_order_line_id: id, quantity }], lines);
    assert.equal(hasReturnSelection([], lines), false);
    assert.equal(pick(2, ''), false);
    assert.equal(pick(2, '0'), false);
    assert.equal(pick(1, '1'), false);
    assert.equal(pick(2, '1'), true);
});

test('each policy status keeps its own wording', () => {
    assert.equal(returnPolicyKey('within_window'), 'returns.authorized');
    assert.equal(returnPolicyKey('disabled'), 'returns.disabled');
    assert.equal(returnPolicyKey('window_expired'), 'returns.deadlineExceeded');
    assert.equal(returnPolicyKey('not_fulfilled'), 'returns.notDelivered');
});

test('a fully returned order says so in French and Arabic', () => {
    setLocale('fr');
    assert.ok(ui.renderReturnNotice('all_returned').includes('Tous les articles ont déjà été retournés'));
    setLocale('ar');
    assert.ok(ui.renderReturnNotice('all_returned').includes('تم إرجاع جميع المنتجات'));
});

test('nothing is shown while a return is still possible', () => {
    assert.equal(ui.renderReturnNotice('available'), '');
});
