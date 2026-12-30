// Run: node --test tests/Frontend/purchase-order-return.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { purchaseOrderReturnFrom, safePurchaseOrderReturn, withPurchaseOrderReturn } from '../../resources/js/utils/purchaseOrderReturn.ts';

test('only the exact same-site purchase order path is honoured as a return target', () => {
    assert.equal(safePurchaseOrderReturn('/procurement/purchase-orders/12'), '/procurement/purchase-orders/12');
    for (const bad of [
        'https://evil.test/procurement/purchase-orders/12',
        '//evil.test/procurement/purchase-orders/12',
        '/procurement/purchase-orders/12/edit',
        '/procurement/purchase-orders/abc',
        '/procurement/purchase-orders/12?x=1',
        '/sales/orders/1',
        '',
        null,
        undefined,
    ]) {
        assert.equal(safePurchaseOrderReturn(bad as string | null | undefined), null, String(bad));
    }
});

test('the return target round-trips through a page URL', () => {
    const href = withPurchaseOrderReturn('/catalog/products/5?variant=9', 12);
    assert.equal(href, '/catalog/products/5?variant=9&po_return=%2Fprocurement%2Fpurchase-orders%2F12');
    assert.equal(purchaseOrderReturnFrom(href), '/procurement/purchase-orders/12');
    assert.equal(purchaseOrderReturnFrom('/procurement/suppliers/3?po_return=%2F%2Fevil.test'), null);
    assert.equal(purchaseOrderReturnFrom('/procurement/suppliers/3'), null);
});
