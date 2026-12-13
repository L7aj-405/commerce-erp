/* Pure state rules of the Export Studio. No React: covered by tests/frontend/export-studio.test.ts. */

export type ExportFormat = 'pdf' | 'xlsx';
export type ExportMode = 'professional' | 'simple' | 'raw';
export type BrandingKey = 'logo' | 'name' | 'address' | 'contacts' | 'identifiers';

export type ColumnChoice = { key: string; visible: boolean; width: number };

export type ExportConfig = {
    format: ExportFormat;
    mode: ExportMode;
    title: string | null;
    columns: ColumnChoice[];
    branding: Record<BrandingKey, boolean>;
    totals: boolean;
    subtotal_by: string | null;
    orientation: 'landscape' | 'portrait';
    font_size: number;
    margin: number;
    page_numbers: boolean;
};

export type ExportColumnInfo = { key: string; label: string; type: string; width: number; summable: boolean; groupable: boolean };

export type ExportFilter = {
    key: string;
    label: string;
    type: 'month' | 'date' | 'select' | 'text';
    value: string | null;
    options?: { value: string; label: string }[];
};

export type ExportTemplate = { id: string | number; name: string; config: ExportConfig };

export type FormatState = { templates: ExportTemplate[]; last: ExportConfig | null };

export type ExportOptions = {
    report: { key: string; label: string };
    columns: ExportColumnInfo[];
    filters: ExportFilter[];
    formats: Record<ExportFormat, FormatState>;
    last_format: ExportFormat;
    limits: { pdf: { records: number; rows: number }; xlsx: { records: number } };
};

export const copyConfig = (config: ExportConfig): ExportConfig => ({
    ...config,
    columns: config.columns.map((column) => ({ ...column })),
    branding: { ...config.branding },
});

/** The configuration a format opens with: the member's last one, otherwise « Rapport complet ». */
export const initialConfig = (options: ExportOptions, format: ExportFormat): ExportConfig =>
    copyConfig(options.formats[format].last ?? options.formats[format].templates[0].config);

export function moveColumn(columns: ColumnChoice[], key: string, delta: -1 | 1): ColumnChoice[] {
    const from = columns.findIndex((column) => column.key === key);
    const to = from + delta;
    if (from < 0 || to < 0 || to >= columns.length) return columns;
    const next = [...columns];
    [next[from], next[to]] = [next[to], next[from]];
    return next;
}

export const patchColumn = (columns: ColumnChoice[], key: string, patch: Partial<Omit<ColumnChoice, 'key'>>): ColumnChoice[] =>
    columns.map((column) => (column.key === key ? { ...column, ...patch } : column));

export const setAllColumns = (columns: ColumnChoice[], visible: boolean): ColumnChoice[] => columns.map((column) => ({ ...column, visible }));

export const visibleCount = (config: ExportConfig): number => config.columns.filter((column) => column.visible).length;

export const filterValues = (filters: ExportFilter[]): Record<string, string> =>
    Object.fromEntries(filters.filter((filter) => filter.value !== null && filter.value !== '').map((filter) => [filter.key, filter.value as string]));

/** Only filled filters travel: an empty value means « no filter ». */
export const activeFilters = (values: Record<string, string>): Record<string, string> =>
    Object.fromEntries(Object.entries(values).filter(([, value]) => value !== ''));

export const optionsUrl = (report: string, filters: Record<string, string>): string => {
    const query = new URLSearchParams(Object.entries(activeFilters(filters)).map(([key, value]) => [`filters[${key}]`, value]));
    return `/exports/${report}/options${query.size ? `?${query}` : ''}`;
};

export const isSavedTemplate = (id: string | number): id is number => typeof id === 'number';
