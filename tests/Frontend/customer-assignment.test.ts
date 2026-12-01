// Payload, preview and server render of the customer identification entry point: NOT a browser
// test, the dialog flow is covered by the local browser run.
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

type Rules = typeof import('../../resources/js/components/customers/assignment');
type Renderer = { renderNotice: (assignment: unknown, source: string) => string };

const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let rules: Rules;
let ui: Renderer;

before(async () => {
    (globalThis as { window?: unknown }).window = { localStorage: { getItem: () => 'fr', setItem: () => {} } };
    server = await createServer({
        root,
        configFile: false,
        appType: 'custom',
        logLevel: 'silent',
        server: { middlewareMode: true, hmr: false, watch: null },
        optimizeDeps: { noDiscovery: true },
        resolve: { alias: { '@inertiajs/react': path.join(root, 'tests/Frontend/support/inertia-stub.tsx'), '@': path.join(root, 'resources/js') } },
    });
    rules = (await server.ssrLoadModule('/resources/js/components/customers/assignment.ts')) as Rules;
    ui = (await server.ssrLoadModule('/tests/Frontend/support/render-customer-assignment.tsx')) as Renderer;
});

after(async () => {
    delete (globalThis as { window?: unknown }).window;
    await server?.close();
});

const context = { operationId: 'op-1', reason: '  Facture demandée  ', source: 'invoice' as const, invoiceId: 9 };
const values = {
    kind: 'organization', display_name: ' Atlas SARL ', contact_person: 'Karim', phone: '0522', email: '',
    tax_identifier: 'ICE-1', address: '1 Rue Atlas',
};

test('an existing customer is sent by id only; no identity text travels', () => {
    const payload = rules.assignmentPayload({ kind: 'existing', customer: { id: 5, display_name: 'A', company_name: null, phone: null, email: null } }, context);
    assert.deepEqual(payload, { operation_id: 'op-1', reason: 'Facture demandée', source: 'invoice', invoice_id: 9, customer_id: 5 });
});

test('a new customer is sent for the server to create at confirmation', () => {
    const payload = rules.assignmentPayload({ kind: 'new', values: values as never }, { ...context, source: 'sales_order' as never, invoiceId: undefined });
    assert.equal('customer_id' in payload, false);
    assert.equal(payload.invoice_id, null);
    assert.deepEqual((payload as { customer: Record<string, string> }).customer, {
        type: 'company', display_name: '', company_name: 'Atlas SARL', contact_name: 'Karim', phone: '0522', email: '',
        tax_identifier: 'ICE-1', billing_address: '1 Rue Atlas',
    });
});

test('the preview lists only supplied fields', () => {
    assert.deepEqual(rules.previewOf({ kind: 'new', values: values as never }).map((row) => [row.field, row.value]), [
        ['company', 'Atlas SARL'], ['phone', '0522'], ['taxIdentifier', 'ICE-1'], ['address', '1 Rue Atlas'],
    ]);
    const existing = rules.previewOf({ kind: 'existing', customer: { id: 1, display_name: 'Amina', company_name: null, phone: '06', email: null } });
    assert.deepEqual(existing.map((row) => row.field), ['name', 'phone']);
});

const assignment = {
    order_id: 1, order_number: 'SO-1', current_name: null, permitted: true, can_select: true, can_create: true, blockers: [] as string[],
    search_url: '/s', submit_url: '/p',
};

test('the action is offered only when permitted and unblocked; otherwise the reason is shown', () => {
    assert.match(ui.renderNotice(assignment, 'sales_order'), /<button[^>]*>.*Associer un client/s);
    assert.match(ui.renderNotice(assignment, 'invoice'), /Identifier le client/);

    const blocked = ui.renderNotice({ ...assignment, blockers: ['Une facture officielle a déjà été émise.'] }, 'sales_order');
    assert.match(blocked, /facture officielle/);
    assert.doesNotMatch(blocked, /<button/);

    const forbidden = ui.renderNotice({ ...assignment, permitted: false }, 'invoice');
    assert.match(forbidden, /pas l’autorisation/);
    assert.doesNotMatch(forbidden, /<button/);
});
