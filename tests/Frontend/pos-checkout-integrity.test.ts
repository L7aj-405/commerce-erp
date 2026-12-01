// POS checkout rules (payment choice, validation, snapshots, customer guard) and one server
// render of the checkout panel: NOT a browser test, dialog interactions are not covered here.
import assert from 'node:assert/strict';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { createServer, type ViteDevServer } from 'vite';

type Rules = typeof import('../../resources/js/pages/Pos/pos-shared');
type Validation = typeof import('../../resources/js/pages/Pos/paymentValidation');
type Store = typeof import('../../resources/js/pages/Pos/paymentStore');
type Guard = typeof import('../../resources/js/pages/Pos/checkoutGuard');
type Renderer = { renderCheckout: (sale: unknown, accounts: unknown[]) => string };

const root = path.resolve(import.meta.dirname, '../..');
let server: ViteDevServer;
let rules: Rules;
let validation: Validation;
let store: Store;
let guard: Guard;
let ui: Renderer;

const storage = new Map<string, string>();

before(async () => {
    server = await createServer({
        root,
        configFile: false,
        appType: 'custom',
        logLevel: 'silent',
        server: { middlewareMode: true, hmr: false, watch: null },
        optimizeDeps: { noDiscovery: true },
        resolve: { alias: { '@inertiajs/react': path.join(root, 'tests/Frontend/support/inertia-stub.tsx'), '@': path.join(root, 'resources/js') } },
    });
    rules = (await server.ssrLoadModule('/resources/js/pages/Pos/pos-shared.ts')) as Rules;
    validation = (await server.ssrLoadModule('/resources/js/pages/Pos/paymentValidation.ts')) as Validation;
    store = (await server.ssrLoadModule('/resources/js/pages/Pos/paymentStore.ts')) as Store;
    guard = (await server.ssrLoadModule('/resources/js/pages/Pos/checkoutGuard.ts')) as Guard;
    ui = (await server.ssrLoadModule('/tests/Frontend/support/render-pos-checkout.tsx')) as Renderer;
});

after(async () => {
    delete (globalThis as { window?: unknown }).window;
    await server?.close();
});

beforeEach(() => {
    storage.clear();
    (globalThis as { window?: unknown }).window = {
        localStorage: { getItem: () => 'fr', setItem: () => {} },
        sessionStorage: {
            getItem: (key: string) => storage.get(key) ?? null,
            setItem: (key: string, value: string) => void storage.set(key, value),
            removeItem: (key: string) => void storage.delete(key),
        },
    };
});

const account = (id: number, ...accepted: string[]) => ({ id, name: `Account ${id}`, code: `A${id}`, type: 'cash', currency_code: 'MAD', accepted_methods: accepted });
const cashBox = account(1, 'cash');
const bankA = account(2, 'bank_transfer');
const bankB = account(3, 'bank_transfer');
const cardAccount = account(4, 'card');
const chequeAccount = account(5, 'cheque');
const accounts = [cashBox, bankA, bankB, cardAccount, chequeAccount];

const TOTAL = '100.0000';
const initial = () => [rules.buildInitialPayment(TOTAL)];
const pick = (method: 'cash' | 'card' | 'bank_transfer' | 'cheque' | '', list = accounts) => rules.assignPaymentMethod(initial(), 0, method, TOTAL, list);
const codes = (mode: 'full' | 'partial' | 'deferred', payments: ReturnType<typeof initial>, list = accounts) =>
    validation.validatePayments(mode, payments, TOTAL, list).issues.map((issue) => issue.code);

test('P01/P02: a new payment has the amount but no method, account or cash received', () => {
    assert.deepEqual(initial()[0], {
        method: '', financial_account_id: '', amount: TOTAL, cash_received: '', reference: '',
        amountTouched: false, cashReceivedTouched: false, accountTouched: false,
    });
});

test('P03: reviewing without a method is blocked in full and partial settlement', () => {
    assert.deepEqual(codes('full', initial()), ['methodRequired']);
    assert.deepEqual(codes('partial', [rules.buildEmptyPayment()]), ['methodRequired']);
});

test('P04: a split row with an amount and no method is reported, never dropped', () => {
    const rows = [{ ...pick('cash')[0]!, amount: '60', amountTouched: true, cash_received: '60' }, { ...rules.buildEmptyPayment(), amount: '40', amountTouched: true }];
    const result = validation.validatePayments('full', rows, TOTAL, accounts);
    assert.deepEqual(result.issues, [{ code: 'methodRequired', index: 1, field: 'method' }]);
    assert.equal(result.active.length, 2);
});

test('P05: incomplete rows are rejected; only a genuinely empty row is ignored', () => {
    const paid = pick('cash')[0]!;
    assert.deepEqual(codes('full', [paid, { ...rules.buildEmptyPayment(), method: 'card', financial_account_id: 4 }]), ['amountRequired']);
    assert.deepEqual(codes('full', [paid, { ...rules.buildEmptyPayment(), amount: '0' }]), ['methodRequired', 'amountRequired']);
    assert.deepEqual(codes('full', [paid, { ...rules.buildEmptyPayment(), reference: 'VIR-1' }]), ['methodRequired', 'amountRequired']);
    const result = validation.validatePayments('full', [paid, rules.buildEmptyPayment()], TOTAL, accounts);
    assert.deepEqual(result.issues, []);
    assert.equal(result.active.length, 1);
});

test('P09: cash fills the tender only once chosen, and keeps the sufficiency rule', () => {
    const [cash] = pick('cash');
    assert.equal(cash!.cash_received, TOTAL);
    assert.equal(cash!.financial_account_id, cashBox.id);
    assert.deepEqual(codes('full', [cash!]), []);
    assert.deepEqual(codes('full', [{ ...cash!, cash_received: '150', cashReceivedTouched: true }]), []);
    assert.deepEqual(codes('full', [{ ...cash!, cash_received: '99' }]), ['cashReceivedTooLow']);
    assert.deepEqual(codes('full', [{ ...cash!, cash_received: '' }]), ['cashReceivedRequired']);
});

test('P08/P10/P11: the chosen method is the one submitted, without cash data', () => {
    for (const [method, accountId] of [['card', 4], ['cheque', 5]] as const) {
        const [row] = pick(method);
        assert.deepEqual([row!.method, row!.financial_account_id, row!.cash_received], [method, accountId, '']);
        assert.deepEqual(codes('full', [row!]), []);
    }
    const [transfer] = pick('bank_transfer', [cashBox, bankA]);
    assert.deepEqual([transfer!.method, transfer!.financial_account_id, transfer!.cash_received], ['bank_transfer', bankA.id, '']);
});

test('P12: with several compatible accounts none is chosen for the cashier', () => {
    const [row] = pick('bank_transfer');
    assert.equal(row!.financial_account_id, '');
    assert.deepEqual(codes('full', [row!]), ['accountRequired']);
    assert.deepEqual(codes('full', [{ ...row!, financial_account_id: cashBox.id, accountTouched: true }]), ['accountRequired']);
    assert.deepEqual(codes('full', [pick('card', [cashBox])[0]!], [cashBox]), ['accountMissing']);
});

test('P13: changing the method keeps only an account the cashier chose and that stays compatible', () => {
    const multi = account(9, 'cash', 'bank_transfer');
    const list = [multi, bankA];
    // Filled in automatically (sole cash account): not carried to a method with a choice.
    const auto = rules.assignPaymentMethod(initial(), 0, 'cash', TOTAL, list);
    assert.equal(auto[0]!.financial_account_id, multi.id);
    assert.equal(rules.assignPaymentMethod(auto, 0, 'bank_transfer', TOTAL, list)[0]!.financial_account_id, '');
    // Chosen by the cashier: kept while compatible, cleared when it is not.
    const chosen = [{ ...auto[0]!, financial_account_id: multi.id, accountTouched: true }];
    assert.equal(rules.assignPaymentMethod(chosen, 0, 'bank_transfer', TOTAL, list)[0]!.financial_account_id, multi.id);
    const cheque = rules.assignPaymentMethod(chosen, 0, 'cheque', TOTAL, [...list, chequeAccount]);
    assert.deepEqual([cheque[0]!.financial_account_id, cheque[0]!.accountTouched, cheque[0]!.cash_received], [chequeAccount.id, false, '']);
    // The account disappears: it is not replaced by another one silently.
    assert.equal(rules.reconcilePaymentAccounts([{ ...chosen[0]!, method: 'bank_transfer' }], [bankA, bankB])[0]!.financial_account_id, '');
});

test('P14: partial payment stays below the total', () => {
    const row = { ...pick('cash')[0]!, amount: '40', amountTouched: true, cash_received: '40' };
    assert.deepEqual(codes('partial', [row]), []);
    assert.deepEqual(codes('partial', [{ ...row, amount: '100', cash_received: '100' }]), ['partialTooHigh']);
    assert.deepEqual(codes('full', [row]), ['fullAmountMismatch']);
});

test('P15/P16: deferred settlement needs no method and submits no payment row', () => {
    assert.deepEqual(validation.validatePayments('deferred', [], TOTAL, accounts), { issues: [], active: [] });
});

test('the full amount follows the order total before and after a method is chosen; added rows stay blank', () => {
    const rows = [...initial(), rules.buildEmptyPayment()];
    const next = rules.followOrderTotal(rows, '125.0000');
    assert.deepEqual(next.map((row) => [row.method, row.amount, row.cash_received]), [['', '125.0000', ''], ['', '', '']]);
    assert.equal(rules.followOrderTotal(pick('cash'), '125.0000')[0]!.cash_received, '125.0000');
});

test('P17/P18/P19: an explicit choice survives remount and reload, scoped to its draft', async () => {
    const payments = pick('bank_transfer', [bankA]);
    store.savePaymentSnapshot(11, { settlementMode: 'full', payments });
    assert.equal(store.loadPaymentSnapshot(11)!.payments[0]!.method, 'bank_transfer');
    assert.equal(JSON.parse(storage.get('pos:payment-state:11')!).version, 2);

    // A reload starts with an empty memory: only sessionStorage remains.
    storage.set('pos:payment-state:12', JSON.stringify({ version: 2, settlementMode: 'partial', payments: pick('cash') }));
    assert.equal(store.loadPaymentSnapshot(12)!.payments[0]!.method, 'cash');
});

test('P20: another draft inherits nothing, and completing a sale forgets only that sale', () => {
    store.savePaymentSnapshot(21, { settlementMode: 'full', payments: pick('card') });
    store.savePaymentSnapshot(22, { settlementMode: 'full', payments: pick('cheque') });
    assert.equal(store.loadPaymentSnapshot(23), null);
    store.clearPaymentSnapshot(21);
    assert.equal(store.loadPaymentSnapshot(21), null);
    assert.equal(storage.has('pos:payment-state:21'), false);
    assert.equal(store.loadPaymentSnapshot(22)!.payments[0]!.method, 'cheque');
});

// The exact shape the previous release stored (no version, no accountTouched).
const legacyRow = (method: string, extra: Record<string, unknown> = {}) => ({
    method, financial_account_id: 1, amount: TOTAL, cash_received: method === 'cash' ? TOTAL : '', reference: '',
    amountTouched: false, cashReceivedTouched: false, ...extra,
});

test('P21: a legacy cash selection must be confirmed again; the rest of the draft is kept', () => {
    storage.set('pos:payment-state:31', JSON.stringify({ settlementMode: 'full', payments: [legacyRow('cash')] }));
    const snapshot = store.loadPaymentSnapshot(31)!;
    assert.equal(snapshot.settlementMode, 'full');
    assert.deepEqual(
        [snapshot.payments[0]!.method, snapshot.payments[0]!.financial_account_id, snapshot.payments[0]!.cash_received, snapshot.payments[0]!.amount],
        ['', '', '', TOTAL],
    );
    assert.deepEqual(codes('full', snapshot.payments), ['methodRequired']);
});

test('legacy non-cash choices and references are kept, their automatic account is re-checked', () => {
    storage.set('pos:payment-state:32', JSON.stringify({ settlementMode: 'partial', payments: [legacyRow('bank_transfer', { amount: '40', amountTouched: true, reference: 'VIR-7' })] }));
    const [row] = store.loadPaymentSnapshot(32)!.payments;
    assert.deepEqual([row!.method, row!.reference, row!.amount, row!.financial_account_id], ['bank_transfer', 'VIR-7', '40', '']);
    assert.equal(rules.reconcilePaymentAccounts([row!], [bankA])[0]!.financial_account_id, bankA.id);
    assert.equal(rules.reconcilePaymentAccounts([row!], [bankA, bankB])[0]!.financial_account_id, '');
});

test('an unknown snapshot version or a damaged value is ignored', () => {
    storage.set('pos:payment-state:33', JSON.stringify({ version: 9, settlementMode: 'full', payments: [] }));
    storage.set('pos:payment-state:34', '{');
    assert.equal(store.loadPaymentSnapshot(33), null);
    assert.equal(store.loadPaymentSnapshot(34), null);
});

const sale = (id: number, customer: { id: number } | null, lines: unknown[] = [{}]) => ({ id, customer, lines });

test('C01/C02/C03: only a draft without a customer asks for identification, whatever the name', () => {
    assert.equal(guard.needsCustomerIdentification(sale(1, { id: 5 }), null), false);
    assert.equal(guard.needsCustomerIdentification(sale(1, null), null), true);
    // A real record that happens to be called "Client comptoir" is an identified customer.
    assert.equal(guard.needsCustomerIdentification(sale(1, { id: 8, display_name: 'Client comptoir' } as { id: number }), null), false);
});

test('C06/C11: the walk-in acknowledgement belongs to one draft and one attempt', () => {
    assert.equal(guard.needsCustomerIdentification(sale(1, null), 1), false);
    assert.equal(guard.needsCustomerIdentification(sale(2, null), 1), true);
    assert.equal(guard.retainedAcknowledgement(1, sale(1, null)), 1);
    assert.equal(guard.retainedAcknowledgement(1, sale(2, null)), null);
    assert.equal(guard.retainedAcknowledgement(1, null), null);
    assert.equal(guard.retainedAcknowledgement(1, sale(1, { id: 5 })), null);
    assert.equal(guard.retainedAcknowledgement(1, sale(1, null, [])), null);
});

test('C04/C08: checkout resumes only when the requesting draft holds the chosen customer', () => {
    assert.equal(guard.canResumeCheckout(1, sale(1, { id: 5 }), 5), true);
    assert.equal(guard.canResumeCheckout(1, sale(1, null), 5), false);
    assert.equal(guard.canResumeCheckout(1, sale(2, { id: 5 }), 5), false);
    assert.equal(guard.canResumeCheckout(null, sale(1, { id: 5 }), 5), false);
});

const draft = {
    id: 41, order_number: 'SO-41', customer: null, warehouse: { id: 1, name: 'Showroom', code: 'S' }, sale_date: '2026-12-01',
    currency_code: 'MAD', held_at: null, lines: [], availability_warnings: [], requires_replenishment: false, remote_required: '0',
    checkout: { global_discount_type: 'none', global_discount_value: '0', global_discount_amount: '0', fulfillment_mode: 'pickup', fulfillment_origin: 'showroom', shipping_fee: '0', delivery_address: null, delivery_phone: null, delivery_notes: null },
    summary: { merchandise_total: TOTAL, subtotal_excl_tax: TOTAL, line_discount_total: '0', global_discount_amount: '0', net_excl_tax: TOTAL, tax_total: '0', shipping_fee: '0', total: TOTAL },
};

test('the checkout panel opens on the placeholder: no method, account or cash field preselected', () => {
    const html = ui.renderCheckout(draft, accounts);
    assert.match(html, /<option value="" selected="">Modalité de paiement<\/option>/);
    assert.doesNotMatch(html, /<option value="cash" selected/);
    // The amount is the only payment input: no tender, reference or account field yet.
    assert.equal(html.match(/<input/g)?.length, 1);
    assert.doesNotMatch(html, /Compte de réception/);
});
