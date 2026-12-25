import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseInspection } from '../../resources/js/utils/returns.ts';

test('fractional quantities that add up to what is held are accepted', () => {
    assert.deepEqual(parseInspection('0.3000', '0.1', '0.2'), { release: '0.1', writeOff: '0.2', remaining: '0', problem: null });
});

test('a decimal comma is read, not silently treated as zero', () => {
    assert.equal(parseInspection('2.0000', '1,5', '0').release, '1.5');
});

test('each blocked decision has a reason', () => {
    assert.equal(parseInspection('2.0000', '0', '0').problem, 'empty');
    assert.equal(parseInspection('2.0000', '2', '1').problem, 'exceeds');
    assert.equal(parseInspection('2.0000', 'abc', '0').problem, 'invalid');
    assert.equal(parseInspection('2.0000', '-1', '2').problem, 'invalid');
});
