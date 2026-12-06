// Run: node --test tests/Frontend/finance-return.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { carryFinanceReturn, safeFinanceReturn, withFinanceReturn } from '../../resources/js/utils/financeReturn.ts';

test('only same-site Finance clients paths are honoured as a return target', () => {
    assert.equal(safeFinanceReturn('/finance/clients/comptes/12?section=invoices'), '/finance/clients/comptes/12?section=invoices');
    for (const bad of ['https://evil.test/finance/clients/x', '//evil.test/finance/clients/', '/sales/orders/1', '/finance/clients/' + String.fromCharCode(92) + 'evil', '/finance/clients/a' + String.fromCharCode(10) + 'b', '', null, undefined]) {
        assert.equal(safeFinanceReturn(bad as string | null | undefined), null, String(bad));
    }
});

test('the return target keeps the originating tab and filters, and legacy URLs map to their Finance clients alias', () => {
    assert.equal(withFinanceReturn('/invoices/5', '/finance/clients/comptes/12?section=invoices'), '/invoices/5?fc_return=%2Ffinance%2Fclients%2Fcomptes%2F12%3Fsection%3Dinvoices');
    assert.equal(withFinanceReturn('/sales/orders/9?x=1', '/finance/encaissements?month=2026-11&section=refunds'), '/sales/orders/9?x=1&fc_return=%2Ffinance%2Fclients%2Fencaissements%3Fmonth%3D2026-11%26section%3Drefunds');
    assert.equal(safeFinanceReturn(decodeURIComponent(new URL(withFinanceReturn('/payments/1', '/finance/creances?section=aging'), 'http://x').searchParams.get('fc_return') ?? '')), '/finance/clients/creances?section=aging');
});

test('UX-21: moving between documents carries the ORIGINAL Finance origin, never the document page, and ignores unsafe origins', () => {
    const origin = '/finance/clients/facturation?month=2026-11&store_id=3&section=credit_notes';
    const invoice = withFinanceReturn('/invoices/5', origin);
    assert.equal(carryFinanceReturn('/credit-notes/8', invoice), `/credit-notes/8?fc_return=${encodeURIComponent(origin)}`);
    assert.equal(carryFinanceReturn('/sales/orders/9?x=1', invoice), `/sales/orders/9?x=1&fc_return=${encodeURIComponent(origin)}`);
    assert.equal(carryFinanceReturn('/credit-notes/8', '/invoices/5'), '/credit-notes/8', 'no Finance origin: unchanged');
    assert.equal(carryFinanceReturn('/credit-notes/8', '/invoices/5?fc_return=https%3A%2F%2Fevil.test'), '/credit-notes/8', 'unsafe origin dropped');
});
