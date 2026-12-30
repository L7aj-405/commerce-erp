// Run: node --experimental-strip-types --test tests/Frontend/sourcing-remaining.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { defaultRequestQuantity, remainingToCover } from '../../resources/js/utils/sourcing.ts';

test('P-21: a partial confirmation leaves only the remainder to request', () => {
    assert.equal(remainingToCover('10.0000', '6.0000'), 4);
    assert.equal(defaultRequestQuantity('10.0000', '6.0000'), '4');
    assert.equal(defaultRequestQuantity('10.0000', '0.0000'), '10');
    assert.equal(remainingToCover('1.1000', '1.0000'), 0.1);
});

test('P-21: the remainder is never negative and a zero quantity is never prefilled', () => {
    assert.equal(remainingToCover('10.0000', '12.0000'), 0);
    assert.equal(defaultRequestQuantity('10.0000', '10.0000'), '10.0000');
});
