// Rules of the explicit payment choice and of the correction draft, plus source checks on the
// sales payment forms: NOT a browser test.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { accountsFor, choiceProblems, withMethod } from '../../resources/js/components/payments/paymentChoice.ts';
import { correctionProblem } from '../../resources/js/components/payments/correction.ts';

const account = (id: number, ...accepted: string[]) => ({ id, name: `A${id}`, accepted_methods: accepted });
const cash = account(1, 'cash');
const bankA = account(2, 'bank_transfer');
const bankB = account(3, 'bank_transfer', 'card');
const accounts = [cash, bankA, bankB];
const entry = { method: '', financial_account_id: '', amount: '10' };

test('PF08: only compatible accounts are offered; one is filled in only when it is the sole one', () => {
    assert.deepEqual(accountsFor('', accounts), []);
    assert.deepEqual(accountsFor('bank_transfer', accounts).map((a) => a.id), [2, 3]);
    assert.deepEqual(withMethod(entry, 'cash', accounts), { method: 'cash', financial_account_id: '1', amount: '10' });
    assert.equal(withMethod({ ...entry, method: 'cash', financial_account_id: '1' }, 'bank_transfer', accounts).financial_account_id, '');
    assert.equal(withMethod(entry, 'cheque', accounts).financial_account_id, '');
});

test('PF02: a missing method or account is reported per row', () => {
    assert.deepEqual(choiceProblems([entry], accounts), [{ index: 0, field: 'method' }]);
    assert.deepEqual(choiceProblems([{ method: 'bank_transfer', financial_account_id: '' }, { method: 'cash', financial_account_id: '2' }], accounts), [
        { index: 0, field: 'account' },
        { index: 1, field: 'account' },
    ]);
    assert.deepEqual(choiceProblems([{ method: 'cash', financial_account_id: '1' }], accounts), []);
});

const current = { method: 'cash', financial_account_id: 1, reference: null };
const draft = { method: 'bank_transfer', financial_account_id: '2', reference: '', reason: 'Erreur' };

test('a correction needs a compatible account, a real change and a reason', () => {
    assert.equal(correctionProblem(draft, current, accounts), null);
    assert.equal(correctionProblem({ ...draft, method: '' }, current, accounts), 'selectMethod');
    assert.equal(correctionProblem({ ...draft, financial_account_id: '1' }, current, accounts), 'accountRequired');
    assert.equal(correctionProblem({ ...draft, method: 'cash', financial_account_id: '1' }, current, accounts), 'noChange');
    assert.equal(correctionProblem({ ...draft, method: 'cash', financial_account_id: '1', reference: 'R' }, current, accounts), null);
    assert.equal(correctionProblem({ ...draft, reason: '  a ' }, current, accounts), 'reasonRequired');
});

test('PF01/PF09: neither sales payment form initializes a method', () => {
    for (const file of ['resources/js/pages/Sales/Orders/Show.tsx', 'resources/js/pages/Sales/Exchanges/Show.tsx', 'resources/js/pages/Pos/pos-shared.ts']) {
        const source = readFileSync(path.resolve(import.meta.dirname, '../..', file), 'utf8');
        assert.doesNotMatch(source, /method:\s*['"](cash|card|bank_transfer|cheque)['"]\s*,/, file);
    }
});
