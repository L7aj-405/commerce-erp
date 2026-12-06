// Run: node --test tests/Frontend/billing-reconciliation.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reconciliationGaps } from '../../resources/js/utils/billingReconciliation.ts';

const zero = { ht: '0.0000', tva: '0.0000', ttc: '0.0000' };

test('a consistent reconciliation raises no warning', () => {
    assert.deepEqual(reconciliationGaps({ gross: { gap: '0.0000' }, credit_notes: { gap: '0.0000' }, lines_gap_sides: { gross: zero, credit_notes: zero } }), []);
});

test('opposite gross and credit-note gaps are both reported, never cancelled', () => {
    const gaps = reconciliationGaps({ gross: { gap: '10.0000' }, credit_notes: { gap: '-10.0000' }, lines_gap_sides: { gross: { ...zero, ttc: '10.0000' }, credit_notes: { ...zero, ttc: '-10.0000' } } });
    assert.deepEqual(gaps.map((g) => [g.id, g.amount]), [['gross-doc', 10], ['gross-lines-ttc', 10], ['credit-doc', -10], ['credit-lines-ttc', -10]]);
});

test('each non-zero measure is listed on its own, a zero TTC gap does not hide an HT or VAT gap', () => {
    const gaps = reconciliationGaps({ gross: { gap: '0.0000' }, credit_notes: { gap: '0.0000' }, lines_gap_sides: { gross: { ht: '0.0100', tva: '-0.0100', ttc: '0.0000' }, credit_notes: zero } });
    assert.deepEqual(gaps.map((g) => [g.side, g.measure, g.amount]), [['gross', 'ht', 0.01], ['gross', 'tva', -0.01]]);
});
