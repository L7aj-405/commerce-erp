// Run: node --experimental-strip-types --test tests/Frontend/confirm-failure.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { confirmFailureMessages } from '../../resources/js/utils/confirmFailure.ts';

test('order, lines and procurement messages come first, without duplicates', () => {
    assert.deepEqual(
        confirmFailureMessages({ 'lines.0.quantity': 'B', procurement: 'C', order: 'A', lines: 'B' }),
        ['A', 'B', 'C'],
    );
});

test('any other error key is still shown', () => {
    assert.deepEqual(confirmFailureMessages({ stock: 'Stock insuffisant' }), ['Stock insuffisant']);
    assert.deepEqual(confirmFailureMessages({}), []);
});
