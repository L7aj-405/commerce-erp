// Run: node --test tests/Frontend/currency-format.test.ts
import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { formatMoney } from '../../resources/js/utils/format.ts';

const setLang = (lang: string) => {
    (globalThis as { document?: unknown }).document = { documentElement: { lang } };
};

afterEach(() => {
    delete (globalThis as { document?: unknown }).document;
});

// Summary cards and the customer timeline both call formatMoney, so they share one unit label.
test('French renders MAD as DH', () => {
    setLang('fr');
    assert.match(formatMoney('1428', 'MAD'), /^1\s428,00 DH$/u);
    assert.doesNotMatch(formatMoney('1428', 'MAD'), /د\.م/u);
});

test('Arabic renders MAD as DH, never د.م.', () => {
    setLang('ar');
    const out = formatMoney('1428', 'MAD');
    assert.match(out, /DH$/u);
    assert.doesNotMatch(out, /د\.م/u);
});

test('same amount gives the same unit in both locales; precision unchanged', () => {
    setLang('fr');
    const fr = formatMoney('19668.5', 'MAD');
    setLang('ar');
    const ar = formatMoney('19668.5', 'MAD');
    assert.ok(fr.endsWith(' DH') && ar.endsWith(' DH'));
    assert.match(fr, /,50 DH$/u);
});

test('non-MAD currencies keep their ISO code', () => {
    setLang('ar');
    assert.ok(formatMoney('10', 'EUR').endsWith(' EUR'));
});

// UAT-FIX-03: amounts are shown at the currency's minor units, the precision the server enforces (App\Support\Money).
test('three-decimal currencies keep three decimals', () => {
    setLang('fr');
    assert.match(formatMoney('370.371', 'TND'), /370,371 TND$/u);
});

test('zero-decimal currencies show no decimals', () => {
    setLang('fr');
    assert.match(formatMoney('370.4', 'JPY'), /^370 JPY$/u);
});

test('MAD stays at two decimals and rounds half-up the internal 4-decimal value', () => {
    setLang('fr');
    assert.match(formatMoney('456.7850', 'MAD'), /456,79 DH$/u);
});

test('decimal strings round half-up without floating point', async () => {
    const { roundDecimalString } = await import('../../resources/js/utils/format.ts');
    assert.equal(roundDecimalString('456.7850', 2), '456.79');
    assert.equal(roundDecimalString('456.7849', 2), '456.78');
    assert.equal(roundDecimalString('-0.0049', 2), '0.00');
    assert.equal(roundDecimalString('-1.005', 2), '-1.01');
    assert.equal(roundDecimalString('9.995', 2), '10.00');
    assert.equal(roundDecimalString('370.3715', 3), '370.372');
    assert.equal(roundDecimalString('370.5', 0), '371');
    assert.equal(roundDecimalString('abc', 2), 'abc');
});
