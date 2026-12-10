import assert from 'node:assert/strict';
import test from 'node:test';
import { partsEqualWhole, validShare } from '../../resources/js/utils/financeRatios.ts';

test('collection share matches the UAT example (2 499 of 3 798 = 65.8 %)', () => {
    assert.equal(validShare('2499.0000', '3798.0000'), 65.8);
});

test('no share without a valid denominator and relationship', () => {
    assert.equal(validShare('100', '0'), null, 'zero sales');
    assert.equal(validShare('100', '-5'), null, 'negative whole');
    assert.equal(validShare('-1', '100'), null, 'negative part (refund)');
    assert.equal(validShare('150', '100'), null, 'over-collection / overpayment');
    assert.equal(validShare(null, '100'), null, 'unavailable or restricted numerator');
    assert.equal(validShare('50', undefined), null, 'unavailable denominator');
    assert.equal(validShare('', '100'), null);
    assert.equal(validShare('abc', '100'), null);
});

test('boundaries are valid: nothing collected and fully collected', () => {
    assert.equal(validShare('0', '100'), 0);
    assert.equal(validShare('100', '100'), 100);
});

test('a composition is drawn only when the parts add up exactly to the total', () => {
    assert.ok(partsEqualWhole(['0.0000', '1299.0000', '0.0000'], '1299.0000'), 'UAT example: receivable 0 + unbilled 1 299 = 1 299');
    assert.ok(!partsEqualWhole(['100', '50'], '200'), 'parts missing: no assumed partition');
    assert.ok(!partsEqualWhole(['100', null], '100'), 'an unavailable part is not zero');
    assert.ok(!partsEqualWhole(['100'], null), 'unavailable total');
});
