// Run: node --test tests/Frontend/invoice-register.test.ts
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { columnFit, downloadName, exportQuery, filterParams, monthBounds, orderedColumns, pickDay, rangeText, type PdfLayout, type RegisterFilters } from '../../resources/js/utils/invoiceRegister.ts';

const widths: [string, number, boolean][] = [['number', 20, true], ['invoice_date', 18, true], ['customer', 30, true], ['due_date', 18, false], ['ht', 21, true], ['tva', 21, true], ['ttc', 21, true], ['credit_notes', 21, false], ['net', 21, false], ['paid', 21, true], ['outstanding', 21, true], ['status', 24, false]];
const layout: PdfLayout = { columns: widths.map(([key, width, isDefault]) => ({ key, width, default: isDefault })), pageWidths: { landscape: 277, portrait: 190 } };
const none: RegisterFilters = { search: null, date_type: 'invoice', date_from: null, date_to: null, status: null };

test('chosen columns keep the register order and ignore unknown keys', () => {
    assert.deepEqual(orderedColumns(layout, ['paid', 'bogus', 'number']), ['number', 'paid']);
    assert.deepEqual(orderedColumns(layout, []), []);
});

test('page fit: defaults fit portrait with a warning, everything needs landscape', () => {
    const defaults = layout.columns.filter((column) => column.default).map((column) => column.key);
    const all = layout.columns.map((column) => column.key);
    assert.deepEqual(columnFit(layout, defaults, 'portrait'), { fits: true, tight: true, fitsLandscape: true });
    assert.equal(columnFit(layout, defaults, 'landscape').tight, false);
    assert.deepEqual(columnFit(layout, all, 'portrait'), { fits: false, tight: true, fitsLandscape: true });
    assert.equal(columnFit(layout, all, 'landscape').fits, true);
});

test('two clicks make an interval: ordered, single day allowed, a third click starts again', () => {
    const start = pickDay({ from: '', to: '' }, '2026-11-20');
    assert.deepEqual(start, { from: '2026-11-20', to: '' });
    assert.deepEqual(pickDay(start, '2026-11-05'), { from: '2026-11-05', to: '2026-11-20' });
    assert.deepEqual(pickDay(start, '2026-11-20'), { from: '2026-11-20', to: '2026-11-20' });
    assert.deepEqual(pickDay({ from: '2026-11-05', to: '2026-11-20' }, '2026-11-25'), { from: '2026-11-25', to: '' });
    assert.equal(rangeText('2026-11-05', '2026-11-20'), '05/11/2026 — 20/11/2026');
    assert.equal(rangeText(null, null), '');
    assert.deepEqual(monthBounds('2028-02'), { from: '2028-02-01', to: '2028-02-29' });
});

test('changing the month drops an invoice-date interval and keeps a due-date interval and the other filters', () => {
    const invoice: RegisterFilters = { search: 'Atlas', date_type: 'invoice', date_from: '2026-11-05', date_to: '2026-11-20', status: 'partial' };
    assert.deepEqual(filterParams(invoice), { search: 'Atlas', date_from: '2026-11-05', date_to: '2026-11-20', status: 'partial' });
    assert.deepEqual(filterParams(invoice, true), { search: 'Atlas', status: 'partial' });
    assert.deepEqual(filterParams({ ...invoice, date_type: 'due' }, true), { search: 'Atlas', date_type: 'due', date_from: '2026-11-05', date_to: '2026-11-20', status: 'partial' });
    assert.deepEqual(filterParams(none), {});
});

test('an export carries exactly the displayed scope', () => {
    assert.equal(exportQuery('2026-11', null, none).toString(), 'month=2026-11');
    assert.equal(exportQuery('2026-11', 4, { ...none, search: 'A & B', status: 'paid' }).toString(), 'month=2026-11&store_id=4&search=A+%26+B&status=paid');
});

test('the download name comes from the server and never contains a path', () => {
    assert.equal(downloadName('attachment; filename=Factures_2026-11.zip', 'x.zip'), 'Factures_2026-11.zip');
    assert.equal(downloadName('attachment; filename="Rapport_Facturation_2026-11.pdf"', 'x.pdf'), 'Rapport_Facturation_2026-11.pdf');
    assert.equal(downloadName('attachment; filename="../x"', 'safe.pdf'), 'safe.pdf');
    assert.equal(downloadName(null, 'safe.pdf'), 'safe.pdf');
});
