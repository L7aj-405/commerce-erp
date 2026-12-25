import assert from 'node:assert/strict';
import { test } from 'node:test';
import { editablePrice, isValidPriceInput, normalizePriceInput, priceSourceKey, typedUnitPrices } from '../../resources/js/utils/purchaseOrderPricing.ts';

test('a typed price accepts a decimal comma and at most four decimals', () => {
    assert.equal(normalizePriceInput(' 12,5 '), '12.5');
    assert.equal(isValidPriceInput('0'), true);
    assert.equal(isValidPriceInput('12,3456'), true);
    assert.equal(isValidPriceInput('12.34567'), false);
    assert.equal(isValidPriceInput('-1'), false);
    assert.equal(isValidPriceInput(''), false);
});

test('a stored price is editable without padding zeros', () => {
    assert.equal(editablePrice('120.0000'), '120');
    assert.equal(editablePrice('12.5000'), '12.5');
    assert.equal(editablePrice('100'), '100');
    assert.equal(editablePrice(null), '');
});

test('empty prices are never sent', () => {
    assert.deepEqual(typedUnitPrices({ '1': '', '2': '  ', '3': '7,5', '4': '0' }), { '3': '7.5', '4': '0' });
});

test('the badge states the price source, or that there is no price', () => {
    assert.equal(priceSourceKey(null, null), 'purchaseOrders.priceSource.missing');
    assert.equal(priceSourceKey('10.0000', 'manual'), 'purchaseOrders.priceSource.manual');
    assert.equal(priceSourceKey('10.0000', 'catalog'), 'purchaseOrders.priceSource.catalog');
    assert.equal(priceSourceKey('10.0000', null), null);
});
