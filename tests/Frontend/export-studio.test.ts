import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    activeFilters,
    copyConfig,
    filterValues,
    initialConfig,
    isSavedTemplate,
    moveColumn,
    optionsUrl,
    patchColumn,
    setAllColumns,
    visibleCount,
    type ExportConfig,
    type ExportOptions,
} from '../../resources/js/utils/exportStudio.ts';

const config: ExportConfig = {
    format: 'pdf',
    mode: 'professional',
    title: null,
    columns: [
        { key: 'a', visible: true, width: 10 },
        { key: 'b', visible: false, width: 12 },
        { key: 'c', visible: true, width: 14 },
    ],
    branding: { logo: true, name: true, address: true, contacts: true, identifiers: true },
    totals: true,
    subtotal_by: null,
    orientation: 'landscape',
    font_size: 7.5,
    margin: 10,
    page_numbers: true,
};

const keys = (c: { key: string }[]) => c.map((column) => column.key).join('');

test('columns move one place and stop at the edges', () => {
    assert.equal(keys(moveColumn(config.columns, 'b', -1)), 'bac');
    assert.equal(keys(moveColumn(config.columns, 'b', 1)), 'acb');
    assert.equal(keys(moveColumn(config.columns, 'a', -1)), 'abc');
    assert.equal(keys(moveColumn(config.columns, 'c', 1)), 'abc');
    assert.equal(keys(moveColumn(config.columns, 'z', 1)), 'abc');
});

test('select all, deselect all and single changes never mutate the source', () => {
    assert.equal(visibleCount({ ...config, columns: setAllColumns(config.columns, true) }), 3);
    assert.equal(visibleCount({ ...config, columns: setAllColumns(config.columns, false) }), 0);
    assert.equal(patchColumn(config.columns, 'b', { width: 30 })[1].width, 30);
    assert.equal(visibleCount(config), 2);
    assert.equal(config.columns[1].width, 12);
});

test('a format opens with the last configuration, otherwise the complete report', () => {
    const options = {
        formats: {
            pdf: { templates: [{ id: 'builtin:full', name: 'Rapport complet', config }], last: { ...config, font_size: 9 } },
            xlsx: { templates: [{ id: 'builtin:full', name: 'Rapport complet', config: { ...config, format: 'xlsx' } }], last: null },
        },
    } as unknown as ExportOptions;

    assert.equal(initialConfig(options, 'pdf').font_size, 9);
    assert.equal(initialConfig(options, 'xlsx').format, 'xlsx');
    const copy = copyConfig(config);
    copy.columns[0].visible = false;
    copy.branding.logo = false;
    assert.ok(config.columns[0].visible && config.branding.logo);
});

test('only filled filters travel to the server', () => {
    assert.deepEqual(activeFilters({ month: '2026-11', store_id: '', search: 'atlas' }), { month: '2026-11', search: 'atlas' });
    assert.deepEqual(filterValues([{ key: 'month', label: 'Mois', type: 'month', value: '2026-11' }, { key: 'status', label: 'Statut', type: 'select', value: null }]), { month: '2026-11' });
    assert.equal(optionsUrl('invoices', {}), '/exports/invoices/options');
    assert.equal(decodeURIComponent(optionsUrl('invoices', { month: '2026-11', search: '' })), '/exports/invoices/options?filters[month]=2026-11');
});

test('built-in templates cannot be renamed or deleted', () => {
    assert.ok(isSavedTemplate(4));
    assert.ok(!isSavedTemplate('builtin:raw'));
});
