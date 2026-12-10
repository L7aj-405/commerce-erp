import assert from 'node:assert/strict';
import { test } from 'node:test';
import { columnFit, type PdfLayout } from '../../resources/js/utils/invoiceRegister.ts';
import { unbilledExportQuery, unbilledNarrowed, unbilledParams, type UnbilledFilters } from '../../resources/js/utils/unbilledRegister.ts';

const base: UnbilledFilters = { period: 'month', category: 'finalized', search: null, payment: null, delivery: null, date_type: 'sale', date_from: null, date_to: null, age: null };

test('default filters add nothing to the URL and every parameter is prefixed', () => {
    assert.deepEqual(unbilledParams(base), {});
    const params = unbilledParams({ ...base, period: 'all', category: 'to_collect', search: 'atlas', payment: 'partial', delivery: 'unknown', age: '8_15' });
    assert.deepEqual(params, { u_period: 'all', u_category: 'to_collect', u_search: 'atlas', u_payment: 'partial', u_delivery: 'unknown', u_age: '8_15' });
    assert.ok(Object.keys(params).every((key) => key.startsWith('u_')));
});

test('a monthly sale-date interval is dropped with the month, other intervals are kept', () => {
    const range = { date_from: '2026-11-02', date_to: '2026-11-05' };
    assert.equal(unbilledParams({ ...base, ...range }, true).u_date_from, undefined);
    assert.equal(unbilledParams({ ...base, ...range }, false).u_date_from, '2026-11-02');
    assert.equal(unbilledParams({ ...base, ...range, date_type: 'delivery' }, true).u_date_to, '2026-11-05');
    assert.equal(unbilledParams({ ...base, ...range, period: 'all' }, true).u_date_from, '2026-11-02');
});

test('the category alone does not count as a narrowed register', () => {
    assert.equal(unbilledNarrowed({ ...base, category: 'all' }), false);
    assert.equal(unbilledNarrowed({ ...base, date_type: 'delivery' }), false);
    assert.equal(unbilledNarrowed({ ...base, period: 'all' }), true);
});

test('an export asks for exactly the displayed scope', () => {
    assert.equal(unbilledExportQuery('2026-11', 4, { ...base, category: 'all', search: 'a b' }).toString(), 'month=2026-11&store_id=4&u_category=all&u_search=a+b');
});

test('a dense report accepts what the normal type size could not, and warns', () => {
    const layout: PdfLayout = { columns: [{ key: 'a', width: 160, default: true }, { key: 'b', width: 150, default: true }], pageWidths: { landscape: 277, portrait: 190 }, dense: 84 };
    assert.deepEqual(columnFit(layout, ['a', 'b'], 'landscape'), { fits: true, tight: true, fitsLandscape: true });
    assert.equal(columnFit({ ...layout, dense: undefined }, ['a', 'b'], 'landscape').fits, false);
    assert.equal(columnFit(layout, ['a', 'b'], 'portrait').fits, false);
});
