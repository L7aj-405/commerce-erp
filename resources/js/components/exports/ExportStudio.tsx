import { exportLabel } from '@/components/exports/exportLabels';
import SpreadsheetPreview, { type SheetPreview } from '@/components/exports/SpreadsheetPreview';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Spinner } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/toast';
import { useI18n } from '@/i18n';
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
    type BrandingKey,
    type ExportConfig,
    type ExportFormat,
    type ExportMode,
    type ExportOptions,
    type ExportTemplate,
} from '@/utils/exportStudio';
import { downloadName } from '@/utils/invoiceRegister';
import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type ReactNode } from 'react';

/** A report of the server registry, preset with the filters the page currently shows. */
export type StudioReport = { key: string; filters?: Record<string, string | number | null | undefined> };

/** An existing download kept next to the studio (ZIP, accounting package, CSV): same URL as before. */
export type StudioDownload = { label: string; href: string; filename: string };

type Props = { reports: StudioReport[]; downloads?: StudioDownload[]; label?: string; variant?: 'secondary' | 'ghost' | 'primary'; size?: 'sm' | 'md' };

const BRANDING: BrandingKey[] = ['logo', 'name', 'address', 'contacts', 'identifiers'];
const MODES: ExportMode[] = ['professional', 'simple', 'raw'];

const field = 'min-h-10 w-full rounded-field border border-line-strong bg-surface px-2.5 text-sm text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';
const check = 'size-4 shrink-0 accent-[var(--color-primary)]';

const stringFilters = (filters: StudioReport['filters']): Record<string, string> =>
    Object.fromEntries(Object.entries(filters ?? {}).filter(([, v]) => v !== null && v !== undefined && v !== '').map(([k, v]) => [k, String(v)]));

function xsrf(): Record<string, string> {
    const token = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];
    return token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {};
}

function save(blob: Blob, name: string) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    // Revoked later: some browsers start reading the blob after the click returns.
    window.setTimeout(() => URL.revokeObjectURL(url), 30_000);
}

function Section({ title, children, actions }: { title: string; children: ReactNode; actions?: ReactNode }) {
    return (
        <fieldset className="min-w-0 space-y-2 border-b border-line px-4 py-4">
            <div className="flex flex-wrap items-center gap-1">
                <legend className="me-auto text-sm font-semibold text-ink">{title}</legend>
                {actions}
            </div>
            {children}
        </fieldset>
    );
}

/** « Exporter »: choose the content and layout of a report, preview it, download it. */
export default function ExportStudio({ reports, downloads = [], label, variant = 'secondary', size = 'md' }: Props) {
    const { t } = useI18n();
    const sandbox = (usePage().props as { sandbox?: { active?: boolean; restricted?: boolean } }).sandbox;
    const [open, setOpen] = useState(false);

    // The studio reads Production registers: the server refuses it in Test Mode.
    if (sandbox?.active || sandbox?.restricted || reports.length === 0) return null;

    return (
        <>
            <Button type="button" variant={variant} size={size} onClick={() => setOpen(true)} aria-haspopup="dialog">
                {label ?? t('xs.export')}
            </Button>
            {open && <Studio reports={reports} downloads={downloads} onClose={() => setOpen(false)} />}
        </>
    );
}

function Studio({ reports, downloads, onClose }: { reports: StudioReport[]; downloads: StudioDownload[]; onClose: () => void }) {
    const { t, locale } = useI18n();
    const toast = useToast();
    const name = (french: string) => exportLabel(locale, french);

    const [reportKey, setReportKey] = useState(reports[0].key);
    const [options, setOptions] = useState<ExportOptions | null>(null);
    const [config, setConfig] = useState<ExportConfig | null>(null);
    const [filters, setFilters] = useState<Record<string, string>>({});
    const [templateId, setTemplateId] = useState<string | number>('');
    const [naming, setNaming] = useState<null | 'new' | 'rename' | 'copy'>(null);
    const [templateName, setTemplateName] = useState('');
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [preview, setPreview] = useState<{ pdf?: string; sheet?: SheetPreview; fontSize?: number; records?: number } | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [refreshing, setRefreshing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [tab, setTab] = useState<'settings' | 'preview'>('settings');
    const running = useRef(false);

    /** The message of a refused request: 422 carries one written for the user. */
    const refusal = async (response: Response): Promise<string> => {
        if (response.status === 403) return t('ui.forbidden');
        if (response.status === 429) return t('xs.tooMany');
        const data = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };
        return (response.status === 422 && (Object.values(data.errors ?? {})[0]?.[0] ?? data.message)) || t('xs.failed');
    };

    const call = (url: string, method: string, body?: unknown, signal?: AbortSignal) =>
        fetch(url, {
            method,
            signal,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(body ? { 'Content-Type': 'application/json' } : {}), ...xsrf() },
            body: body ? JSON.stringify(body) : undefined,
        });

    // Columns, filters, templates and the last configuration of the chosen report.
    useEffect(() => {
        const controller = new AbortController();
        setOptions(null);
        setConfig(null);
        setPreview(null);
        setPreviewError(null);
        setLoadError(null);
        setTemplateId('');
        setNaming(null);
        const initial = stringFilters(reports.find((report) => report.key === reportKey)?.filters);
        call(optionsUrl(reportKey, initial), 'GET', undefined, controller.signal)
            .then(async (response) => {
                if (!response.ok) return setLoadError(await refusal(response));
                const data = (await response.json()) as ExportOptions;
                setOptions(data);
                setFilters(filterValues(data.filters));
                setConfig(initialConfig(data, data.last_format));
            })
            .catch((error: Error) => error.name !== 'AbortError' && setLoadError(t('xs.failed')));
        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [reportKey]);

    const columns = config ? visibleCount(config) : 0;

    // Every change of settings refreshes the preview, after a short pause.
    const signature = config ? JSON.stringify({ config, filters: activeFilters(filters), reportKey }) : null;
    useEffect(() => {
        if (!config || !options || options.report.key !== reportKey) return;
        if (columns === 0) {
            setPreview(null);
            setPreviewError(t('xs.needColumn'));
            return;
        }
        const controller = new AbortController();
        setRefreshing(true);
        const timer = window.setTimeout(async () => {
            try {
                const response = await call(`/exports/${reportKey}/preview`, 'POST', { config, filters: activeFilters(filters) }, controller.signal);
                if (!response.ok) {
                    setPreview(null);
                    setPreviewError(await refusal(response));
                } else if (config.format === 'pdf') {
                    const blob = await response.blob();
                    setPreview({ pdf: URL.createObjectURL(blob), fontSize: Number(response.headers.get('X-Export-Font-Size')), records: Number(response.headers.get('X-Export-Records')) });
                    setPreviewError(null);
                } else {
                    setPreview({ sheet: (await response.json()) as SheetPreview });
                    setPreviewError(null);
                }
                setRefreshing(false);
            } catch (error) {
                if ((error as Error).name === 'AbortError') return;
                setPreview(null);
                setPreviewError(t('xs.failed'));
                setRefreshing(false);
            }
        }, 600);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [signature]);

    useEffect(() => {
        const url = preview?.pdf;
        return () => {
            if (url) URL.revokeObjectURL(url);
        };
    }, [preview?.pdf]);

    const change = (patch: Partial<ExportConfig>) => setConfig((current) => (current ? { ...current, ...patch } : current));

    const changeFormat = (format: ExportFormat) => {
        if (!options || !config) return;
        const last = options.formats[format].last;
        setTemplateId('');
        setNaming(null);
        setPreview(null);
        setConfig(last ? copyConfig(last) : { ...copyConfig(config), format });
    };

    const templates: ExportTemplate[] = options && config ? options.formats[config.format].templates : [];
    const template = templates.find((item) => String(item.id) === String(templateId));

    const applyTemplate = (id: string) => {
        const item = templates.find((candidate) => String(candidate.id) === id);
        setTemplateId(item ? item.id : '');
        setNaming(null);
        setConfirmDelete(false);
        if (item) setConfig(copyConfig(item.config));
    };

    const putTemplates = (format: ExportFormat, update: (list: ExportTemplate[]) => ExportTemplate[]) =>
        setOptions((current) => current && { ...current, formats: { ...current.formats, [format]: { ...current.formats[format], templates: update(current.formats[format].templates) } } });

    const storeTemplate = async () => {
        if (!config || !naming) return;
        const rename = naming === 'rename' && template && isSavedTemplate(template.id);
        // A copy duplicates the template as stored; « save as » keeps what is on screen.
        const source = naming === 'copy' && template ? { ...template.config, format: config.format } : config;
        const response = await call(
            rename ? `/exports/${reportKey}/templates/${template.id}` : `/exports/${reportKey}/templates`,
            rename ? 'PUT' : 'POST',
            rename ? { name: templateName } : { name: templateName, config: source },
        );
        if (!response.ok) return toast.error(await refusal(response));
        const saved = (await response.json()) as ExportTemplate;
        putTemplates(config.format, (list) => (rename ? list.map((item) => (item.id === saved.id ? saved : item)) : [...list, saved]));
        setTemplateId(saved.id);
        setNaming(null);
        toast.success(t('xs.templateSaved'));
    };

    const updateTemplate = async () => {
        if (!config || !template || !isSavedTemplate(template.id)) return;
        const response = await call(`/exports/${reportKey}/templates/${template.id}`, 'PUT', { config });
        if (!response.ok) return toast.error(await refusal(response));
        const saved = (await response.json()) as ExportTemplate;
        putTemplates(config.format, (list) => list.map((item) => (item.id === saved.id ? saved : item)));
        toast.success(t('xs.templateSaved'));
    };

    const deleteTemplate = async () => {
        if (!config || !template || !isSavedTemplate(template.id)) return;
        const response = await call(`/exports/${reportKey}/templates/${template.id}`, 'DELETE');
        if (!response.ok) return toast.error(await refusal(response));
        putTemplates(config.format, (list) => list.filter((item) => item.id !== template.id));
        setTemplateId('');
        setConfirmDelete(false);
    };

    /** One export at a time; a refusal is shown as a message instead of saving a broken file. */
    const fetchFile = async (request: () => Promise<Response>, fallback: string) => {
        if (running.current) return;
        running.current = true;
        setBusy(true);
        try {
            const response = await request();
            if (!response.ok) return toast.error(await refusal(response));
            save(await response.blob(), downloadName(response.headers.get('Content-Disposition'), fallback));
            toast.success(t('xs.done'));
        } catch {
            toast.error(t('xs.failed'));
        } finally {
            running.current = false;
            setBusy(false);
        }
    };

    const download = () =>
        config && fetchFile(() => call(`/exports/${reportKey}/download`, 'POST', { config, filters: activeFilters(filters) }), `${reportKey}.${config.format}`);

    const info = new Map(options?.columns.map((column) => [column.key, column]) ?? []);
    const groupable = options?.columns.filter((column) => column.groupable) ?? [];
    // UAT-FIX-01 T29: offer totals only when a visible column can actually be summed (otherwise the option did nothing).
    const summable = config?.columns.some((column) => column.visible && info.get(column.key)?.summable) ?? false;
    const raw = config?.mode === 'raw';

    const tabButton = (value: 'settings' | 'preview', text: string) => (
        <button
            type="button"
            role="tab"
            aria-selected={tab === value}
            onClick={() => setTab(value)}
            className={`min-h-10 flex-1 cursor-pointer border-b-2 text-sm font-medium ${tab === value ? 'border-primary text-ink' : 'border-transparent text-ink-muted'}`}
        >
            {text}
        </button>
    );

    return (
        <Dialog
            open
            onClose={onClose}
            size="full"
            title={t('xs.title')}
            description={options ? name(options.report.label) : undefined}
            footer={
                <div className="flex flex-wrap items-center justify-end gap-2">
                    <p className="me-auto text-[13px] text-ink-muted" role="status">
                        {refreshing ? t('xs.refreshing') : preview ? t('xs.records').replace('{n}', String(preview.sheet?.records ?? preview.records ?? 0)) : ''}
                    </p>
                    <Button variant="secondary" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                    <Button onClick={() => void download()} loading={busy} loadingText={t('xs.downloading')} disabled={!config || columns === 0 || !!previewError || refreshing}>
                        {t('xs.download')} {config?.format === 'xlsx' ? 'Excel' : 'PDF'}
                    </Button>
                </div>
            }
        >
            <div className="flex h-[calc(100dvh-15rem)] min-h-0 flex-col sm:h-[calc(90dvh-10rem)] lg:flex-row">
                <div role="tablist" className="flex shrink-0 border-b border-line lg:hidden">
                    {tabButton('settings', t('xs.settings'))}
                    {tabButton('preview', t('xs.preview'))}
                </div>

                <div className={`${tab === 'settings' ? 'block' : 'hidden'} min-h-0 flex-1 overflow-y-auto lg:block lg:w-96 lg:flex-none lg:border-e lg:border-line`}>
                    {reports.length > 1 && (
                        <Section title={t('xs.report')}>
                            <select className={field} value={reportKey} onChange={(e) => setReportKey(e.target.value)} aria-label={t('xs.report')}>
                                {reports.map((report) => (
                                    <option key={report.key} value={report.key}>
                                        {t(`xs.report.${report.key}` as never)}
                                    </option>
                                ))}
                            </select>
                        </Section>
                    )}

                    {loadError && <Alert tone="danger">{loadError}</Alert>}
                    {!options && !loadError && (
                        <p className="flex items-center gap-2 px-4 py-6 text-sm text-ink-muted" role="status">
                            <Spinner size="xs" /> {t('xs.loading')}
                        </p>
                    )}

                    {options && config && (
                        <>
                            <Section title={t('xs.format')}>
                                <div className="grid grid-cols-2 gap-2">
                                    {(['pdf', 'xlsx'] as const).map((format) => (
                                        <label key={format} className={`flex min-h-10 cursor-pointer items-center justify-center gap-2 rounded-field border text-sm font-medium ${config.format === format ? 'border-primary bg-sage text-ink' : 'border-line-strong text-ink-muted'}`}>
                                            <input type="radio" name="xs-format" className={check} checked={config.format === format} onChange={() => changeFormat(format)} />
                                            {format === 'pdf' ? 'PDF' : 'Excel (.xlsx)'}
                                        </label>
                                    ))}
                                </div>
                                <p className="text-[13px] text-ink-muted">
                                    {config.format === 'pdf'
                                        ? t('xs.limit.pdf').replace('{records}', String(options.limits.pdf.records)).replace('{rows}', String(options.limits.pdf.rows)).replace('{xlsx}', String(options.limits.xlsx.records))
                                        : t('xs.limit.xlsx').replace('{xlsx}', String(options.limits.xlsx.records))}
                                </p>
                            </Section>

                            <Section title={t('xs.template')}>
                                <select className={field} value={String(templateId)} onChange={(e) => applyTemplate(e.target.value)} aria-label={t('xs.template')}>
                                    <option value="">{t('xs.template.current')}</option>
                                    {templates.map((item) => (
                                        <option key={item.id} value={String(item.id)}>
                                            {isSavedTemplate(item.id) ? item.name : name(item.name)}
                                        </option>
                                    ))}
                                </select>
                                {naming ? (
                                    <form
                                        className="flex gap-1"
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            void storeTemplate();
                                        }}
                                    >
                                        <input autoFocus required maxLength={80} className={field} value={templateName} onChange={(e) => setTemplateName(e.target.value)} aria-label={t('xs.templateName')} placeholder={t('xs.templateName')} />
                                        <Button type="submit" size="sm">{t('xs.save')}</Button>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => setNaming(null)}>{t('common.cancel')}</Button>
                                    </form>
                                ) : (
                                    <div className="flex flex-wrap gap-1">
                                        <Button type="button" variant="ghost" size="sm" onClick={() => { setTemplateName(''); setNaming('new'); }}>{t('xs.saveAs')}</Button>
                                        {template && (
                                            <Button type="button" variant="ghost" size="sm" onClick={() => { setTemplateName(`${isSavedTemplate(template.id) ? template.name : name(template.name)} (2)`); setNaming('copy'); }}>{t('xs.duplicate')}</Button>
                                        )}
                                        {template && isSavedTemplate(template.id) && (
                                            <>
                                                <Button type="button" variant="ghost" size="sm" onClick={() => void updateTemplate()}>{t('xs.update')}</Button>
                                                <Button type="button" variant="ghost" size="sm" onClick={() => { setTemplateName(template.name); setNaming('rename'); }}>{t('xs.rename')}</Button>
                                                <Button type="button" variant="ghost" size="sm" onClick={() => (confirmDelete ? void deleteTemplate() : setConfirmDelete(true))}>
                                                    {confirmDelete ? t('xs.confirmDelete') : t('xs.delete')}
                                                </Button>
                                            </>
                                        )}
                                    </div>
                                )}
                            </Section>

                            <Section title={t('xs.mode')}>
                                {MODES.map((mode) => (
                                    <label key={mode} className="flex min-h-9 cursor-pointer items-center gap-2 text-sm text-ink">
                                        <input type="radio" name="xs-mode" className={check} checked={config.mode === mode} onChange={() => change({ mode })} />
                                        {t(`xs.mode.${mode}`)}
                                    </label>
                                ))}
                            </Section>

                            <Section title={t('xs.filters')}>
                                {options.filters.map((filter) => {
                                    const value = filters[filter.key] ?? '';
                                    const set = (next: string) => setFilters((current) => ({ ...current, [filter.key]: next }));
                                    return (
                                        <label key={filter.key} className="block text-[13px] text-ink-muted">
                                            {name(filter.label)}
                                            {filter.type === 'select' ? (
                                                <select className={field} value={value} onChange={(e) => set(e.target.value)}>
                                                    <option value="">{t('xs.all')}</option>
                                                    {filter.options?.map((option) => (
                                                        <option key={option.value} value={option.value}>{name(option.label)}</option>
                                                    ))}
                                                </select>
                                            ) : (
                                                <input type={filter.type} className={field} value={value} onChange={(e) => set(e.target.value)} />
                                            )}
                                        </label>
                                    );
                                })}
                            </Section>

                            <Section
                                title={`${t('xs.columns')} (${columns}/${config.columns.length})`}
                                actions={
                                    <>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => change({ columns: setAllColumns(config.columns, true) })}>{t('xs.selectAll')}</Button>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => change({ columns: setAllColumns(config.columns, false) })}>{t('xs.deselectAll')}</Button>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => change({ columns: copyConfig(options.formats[config.format].templates[0].config).columns })}>{t('xs.restore')}</Button>
                                    </>
                                }
                            >
                                <ol className="space-y-1">
                                    {config.columns.map((column, index) => {
                                        const text = name(info.get(column.key)?.label ?? column.key);
                                        return (
                                            <li key={column.key} className="flex items-center gap-1.5">
                                                <label className="flex min-h-9 min-w-0 flex-1 cursor-pointer items-center gap-2 text-sm text-ink">
                                                    <input type="checkbox" className={check} checked={column.visible} onChange={(e) => change({ columns: patchColumn(config.columns, column.key, { visible: e.target.checked }) })} />
                                                    <span className="truncate">{text}</span>
                                                </label>
                                                <input type="number" min={5} max={80} value={column.width} onChange={(e) => change({ columns: patchColumn(config.columns, column.key, { width: Number(e.target.value) || column.width }) })} aria-label={`${t('xs.width')} — ${text}`} title={t('xs.width')} className={`${field} !w-16`} />
                                                <button type="button" disabled={index === 0} onClick={() => change({ columns: moveColumn(config.columns, column.key, -1) })} aria-label={`${t('xs.moveUp')} — ${text}`} className="size-9 shrink-0 cursor-pointer rounded-field text-ink-muted hover:bg-sage disabled:cursor-default disabled:opacity-30">↑</button>
                                                <button type="button" disabled={index === config.columns.length - 1} onClick={() => change({ columns: moveColumn(config.columns, column.key, 1) })} aria-label={`${t('xs.moveDown')} — ${text}`} className="size-9 shrink-0 cursor-pointer rounded-field text-ink-muted hover:bg-sage disabled:cursor-default disabled:opacity-30">↓</button>
                                            </li>
                                        );
                                    })}
                                </ol>
                            </Section>

                            {!raw && (
                                <Section title={t('xs.content')}>
                                    <label className="block text-[13px] text-ink-muted">
                                        {t('xs.reportTitle')}
                                        <input type="text" maxLength={120} className={field} value={config.title ?? ''} placeholder={options.report.label} onChange={(e) => change({ title: e.target.value || null })} />
                                    </label>
                                    <div className="grid grid-cols-2 gap-x-3">
                                        {BRANDING.filter((key) => key !== 'logo' || config.mode === 'professional').map((key) => (
                                            <label key={key} className="flex min-h-9 cursor-pointer items-center gap-2 text-sm text-ink">
                                                <input type="checkbox" className={check} checked={config.branding[key]} onChange={(e) => change({ branding: { ...config.branding, [key]: e.target.checked } })} />
                                                {t(`xs.brand.${key}`)}
                                            </label>
                                        ))}
                                    </div>
                                    {summable && (
                                        <label className="flex min-h-9 cursor-pointer items-center gap-2 text-sm text-ink">
                                            <input type="checkbox" className={check} checked={config.totals} onChange={(e) => change({ totals: e.target.checked })} />
                                            {t('xs.totals')}
                                        </label>
                                    )}
                                    {groupable.length > 0 && (
                                        <label className="block text-[13px] text-ink-muted">
                                            {t('xs.subtotalBy')}
                                            <select className={field} value={config.subtotal_by ?? ''} onChange={(e) => change({ subtotal_by: e.target.value || null })}>
                                                <option value="">{t('xs.none')}</option>
                                                {groupable.map((column) => (
                                                    <option key={column.key} value={column.key}>{name(column.label)}</option>
                                                ))}
                                            </select>
                                        </label>
                                    )}
                                </Section>
                            )}

                            {config.format === 'pdf' && (
                                <Section title={t('xs.page')}>
                                    <div className="grid grid-cols-2 gap-2">
                                        <label className="block text-[13px] text-ink-muted">
                                            {t('xs.orientation')}
                                            <select className={field} value={config.orientation} onChange={(e) => change({ orientation: e.target.value as ExportConfig['orientation'] })}>
                                                <option value="landscape">{t('xs.landscape')}</option>
                                                <option value="portrait">{t('xs.portrait')}</option>
                                            </select>
                                        </label>
                                        <label className="block text-[13px] text-ink-muted">
                                            {t('xs.fontSize')}
                                            <select className={field} value={config.font_size} onChange={(e) => change({ font_size: Number(e.target.value) })}>
                                                {[6, 6.5, 7, 7.5, 8, 9, 10, 11].map((value) => (
                                                    <option key={value} value={value}>{value} pt</option>
                                                ))}
                                            </select>
                                        </label>
                                        <label className="block text-[13px] text-ink-muted">
                                            {t('xs.margin')}
                                            <select className={field} value={config.margin} onChange={(e) => change({ margin: Number(e.target.value) })}>
                                                {[5, 8, 10, 15, 20, 25].map((value) => (
                                                    <option key={value} value={value}>{value} mm</option>
                                                ))}
                                            </select>
                                        </label>
                                        <label className="flex min-h-10 cursor-pointer items-center gap-2 self-end text-sm text-ink">
                                            <input type="checkbox" className={check} checked={config.page_numbers} onChange={(e) => change({ page_numbers: e.target.checked })} />
                                            {t('xs.pageNumbers')}
                                        </label>
                                    </div>
                                </Section>
                            )}

                            {downloads.length > 0 && (
                                <Section title={t('xs.other')}>
                                    <div className="flex flex-col items-start gap-1">
                                        {downloads.map((item) => (
                                            <Button key={item.href} type="button" variant="ghost" size="sm" disabled={busy} onClick={() => void fetchFile(() => fetch(item.href, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }), item.filename)}>
                                                {item.label}
                                            </Button>
                                        ))}
                                    </div>
                                </Section>
                            )}
                        </>
                    )}
                </div>

                <section aria-label={t('xs.preview')} aria-busy={refreshing || undefined} className={`${tab === 'preview' ? 'flex' : 'hidden'} min-h-0 min-w-0 flex-1 flex-col gap-2 bg-raised p-3 lg:flex`}>
                    {previewError && <Alert tone="warning">{previewError}</Alert>}
                    {preview?.pdf && config && preview.fontSize !== undefined && preview.fontSize < config.font_size && (
                        <Alert tone="info">{t('xs.fontReduced').replace('{n}', String(preview.fontSize))}</Alert>
                    )}
                    {preview?.pdf && (
                        <>
                            <a href={preview.pdf} target="_blank" rel="noopener" className="self-end text-[13px] font-medium text-ink underline">
                                {t('xs.openPdf')}
                            </a>
                            {navigator.pdfViewerEnabled === false ? (
                                <p className="m-auto max-w-xs text-center text-sm text-ink-muted">{t('xs.noViewer')}</p>
                            ) : (
                                <iframe title={t('xs.preview')} src={preview.pdf} className="min-h-0 w-full flex-1 rounded-field border border-line bg-white" />
                            )}
                        </>
                    )}
                    {preview?.sheet && <SpreadsheetPreview sheet={preview.sheet} />}
                    {!preview && !previewError && !loadError && (
                        <p className="m-auto flex items-center gap-2 text-sm text-ink-muted" role="status">
                            <Spinner size="xs" /> {t('xs.refreshing')}
                        </p>
                    )}
                </section>
            </div>
        </Dialog>
    );
}
