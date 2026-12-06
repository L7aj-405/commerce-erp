import assert from 'node:assert/strict';
import { test } from 'node:test';
import { periodChange } from '../../resources/js/components/finance/periodChange.ts';
import { planSettlement } from '../../resources/js/components/finance/settlementPlan.ts';

const orders = [
    { id: 1, remaining: '100.0000', currency_code: 'MAD' },
    { id: 2, remaining: '0.3000', currency_code: 'MAD' },
    { id: 3, remaining: '500.0000', currency_code: 'EUR' },
];

test('only orders in the account currency are payable', () => {
    const plan = planSettlement(orders, 'MAD', '50', { 3: '50' });
    assert.deepEqual(plan.eligible, [1, 2]);
    assert.deepEqual(plan.allocations, []);
    assert.equal(plan.before, '100.3000');
});

test('decimals are exact and the remainder is announced as an advance', () => {
    const plan = planSettlement(orders, 'MAD', '100,30', { 1: '0.1', 2: '0.2' });
    assert.equal(plan.allocated, '0.3000');
    assert.equal(plan.advance, '100.0000');
    assert.equal(plan.after, '100.0000');
    assert.equal(plan.createsAdvance, true);
});

test('an allocation above the order balance or the amount blocks the payment', () => {
    const row = planSettlement(orders, 'MAD', '500', { 1: '100.01' });
    assert.equal(row.problem, 'rows');
    assert.equal(row.rows[1], 'exceeds');
    assert.equal(row.after, null);

    const total = planSettlement(orders, 'MAD', '40', { 1: '60' });
    assert.equal(total.problem, 'overAllocated');
    assert.equal(total.advance, '-20.0000');
    assert.equal(total.createsAdvance, false);
});

test('missing, negative or malformed values are never treated as zero', () => {
    assert.equal(planSettlement(orders, 'MAD', '', {}).problem, 'amount');
    assert.equal(planSettlement(orders, 'MAD', '0', {}).problem, 'amount');
    assert.equal(planSettlement(orders, 'MAD', '10', { 1: 'abc' }).rows[1], 'invalid');
    assert.equal(planSettlement(orders, 'MAD', '10', { 1: '-1' }).rows[1], 'invalid');
});

test('a period comparison needs a positive base', () => {
    assert.equal(periodChange('150', '100'), 50);
    assert.equal(periodChange('0', '100'), -100);
    assert.equal(periodChange('150', '0'), null);
    assert.equal(periodChange('150', '-20'), null);
});
