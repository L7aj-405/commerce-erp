import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Dropdown, MenuButton } from '@/components/ui/Menu';
import { Spinner } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/toast';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { columnFit, downloadName, exportQuery, orderedColumns, rangeText, type PdfLayout, type PdfOrientation, type RegisterFilters } from '@/utils/invoiceRegister';
import { useRef, useState } from 'react';

type Props = {
    period: string;
    monthText: string;
    storeId: number | null;
    storeName: string | null;
    filters: RegisterFilters;
    /** Matching invoices across every page. */
    total: number;
    layout: PdfLayout;
};

type Format = 'xlsx' | 'pdf' | 'zip';
const PATHS: Record<Format, string> = { xlsx: 'xlsx', pdf: 'pdf', zip: 'invoices-zip' };
const column = (key: string) => `fir.col.${key}` as TranslationKey;

/**
 * "Exporter" of the invoice register: the table (XLSX, configurable PDF report) and the original documents (ZIP). Every
 * export sends exactly the filters the page displays. Downloads go through fetch so a refusal is shown as a message
 * instead of saving a broken file, and only one export can run at a time.
 */
export default function InvoiceRegisterExport({ period, monthText, storeId, storeName, filters, total, layout }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const running = useRef(false);
    const [busy, setBusy] = useState<Format | null>(null);
    const [configuring, setConfiguring] = useState(false);
    const [selected, setSelected] = useState<string[]>(() => layout.columns.filter((item) => item.default).map((item) => item.key));
    const [orientation, setOrientation] = useState<PdfOrientation>('landscape');
    const [totals, setTotals] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const empty = total === 0;
    const countText = t('fir.export.count').replace('{n}', String(total));
    const columns = orderedColumns(layout, selected);
    const fit = columnFit(layout, columns, orientation);

    /** Resolves to null on success, otherwise to the message to show. */
    const download = async (format: Format, params: URLSearchParams): Promise<string | null> => {
        if (running.current) return null;
        running.current = true;
        setBusy(format);
        try {
            const response = await fetch(`/finance/facturation/export/${PATHS[format]}?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                if (response.status === 429) return t('fir.export.tooMany');
                if (response.status === 403) return t('ui.forbidden');
                const data = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };
                // 422 carries a message written for the user; anything else is not shown verbatim.
                return (response.status === 422 && (Object.values(data.errors ?? {})[0]?.[0] ?? data.message)) || t('fir.export.failed');
            }
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = downloadName(response.headers.get('Content-Disposition'), `facturation-${period}.${format}`);
            document.body.appendChild(link);
            link.click();
            link.remove();
            // Revoked later: some browsers start reading the blob after the click returns.
            window.setTimeout(() => URL.revokeObjectURL(url), 30_000);
            toast.success(t('fir.export.done'));

            return null;
        } catch {
            return t('fir.export.failed');
        } finally {
            running.current = false;
            setBusy(null);
        }
    };

    const direct = async (format: 'xlsx' | 'zip') => {
        const message = await download(format, exportQuery(period, storeId, filters));
        if (message) toast.error(message);
    };

    const generatePdf = async () => {
        setError(null);
        const params = exportQuery(period, storeId, filters);
        columns.forEach((key) => params.append('columns[]', key));
        params.set('orientation', orientation);
        params.set('totals', totals ? '1' : '0');
        const message = await download('pdf', params);
        if (message) setError(message);
        else setConfiguring(false);
    };

    const applied: [string, string][] = [
        [t('common.period'), monthText],
        [t('common.store'), storeName ?? t('common.allStores')],
        ...(filters.search ? [[t('common.search'), filters.search] as [string, string]] : []),
        ...(filters.date_from || filters.date_to
            ? [[t(filters.date_type === 'due' ? 'fir.dateType.due' : 'fir.dateType.invoice'), rangeText(filters.date_from, filters.date_to)] as [string, string]]
            : []),
        ...(filters.status ? [[t('common.status'), t(`fir.status.${filters.status}` as TranslationKey)] as [string, string]] : []),
        [t('fir.pdf.invoices'), String(total)],
    ];
    const heading = 'px-3 pt-2 pb-1 text-[12px] font-semibold text-ink-muted';

    return (
        <>
            <Dropdown
                label={busy ? t('fir.export.busy') : t('fir.export')}
                icon={busy ? <Spinner size="xs" /> : undefined}
                align="end"
                width="w-72"
                buttonClassName="inline-flex min-h-10 cursor-pointer items-center justify-center gap-1.5 rounded-field border border-line-strong bg-surface px-3.5 text-sm font-medium text-ink transition-soft hover:bg-raised"
            >
                <p className="px-3 py-1.5 text-[13px] font-medium text-ink" role="status">
                    {empty ? t('fir.export.empty') : countText}
                </p>
                <p className={`${heading} border-t border-line`}>{t('fir.export.table')}</p>
                <MenuButton onClick={() => void direct('xlsx')} disabled={empty || busy !== null}>
                    Excel (.xlsx)
                </MenuButton>
                <MenuButton
                    onClick={() => {
                        setError(null);
                        setConfiguring(true);
                    }}
                    disabled={empty || busy !== null}
                >
                    PDF (.pdf)
                </MenuButton>
                <p className={`${heading} mt-1 border-t border-line`}>{t('fir.export.originals')}</p>
                <MenuButton onClick={() => void direct('zip')} disabled={empty || busy !== null}>
                    {t('fir.export.zip')}
                </MenuButton>
            </Dropdown>
            {busy && busy !== 'pdf' && (
                <span className="sr-only" role="status">
                    {t('fir.export.busy')}
                </span>
            )}

            <Dialog
                open={configuring}
                onClose={() => setConfiguring(false)}
                dismissible={busy === null}
                title={t('fir.pdf.title')}
                description={t('fir.pdf.description')}
                footer={
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" onClick={() => setConfiguring(false)} disabled={busy !== null}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void generatePdf()} loading={busy === 'pdf'} loadingText={t('fir.export.busy')} disabled={empty || columns.length === 0 || !fit.fits}>
                            {t('fir.pdf.generate')}
                        </Button>
                    </div>
                }
            >
                <div className="space-y-5 px-4 py-4 sm:px-6">
                    {error && <Alert tone="danger">{error}</Alert>}

                    <dl className="grid grid-cols-2 gap-x-4 gap-y-2 rounded-field bg-raised p-3 text-sm sm:grid-cols-3">
                        {applied.map(([label, value]) => (
                            <div key={label} className="min-w-0">
                                <dt className="text-[12px] text-ink-muted">{label}</dt>
                                <dd className="font-medium break-words text-ink">
                                    <bdi>{value}</bdi>
                                </dd>
                            </div>
                        ))}
                    </dl>

                    <fieldset>
                        <legend className="mb-2 text-sm font-semibold text-ink">{t('fir.pdf.format')}</legend>
                        <div className="flex flex-wrap gap-4">
                            {(['landscape', 'portrait'] as const).map((value) => (
                                <label key={value} className="inline-flex min-h-9 cursor-pointer items-center gap-2 text-sm text-ink">
                                    <input type="radio" name="pdf-orientation" value={value} checked={orientation === value} onChange={() => setOrientation(value)} className="size-4 accent-[var(--color-primary)]" />
                                    {t(`fir.pdf.${value}`)}
                                </label>
                            ))}
                        </div>
                    </fieldset>

                    <fieldset className="min-w-0">
                        <legend className="text-sm font-semibold text-ink">{t('fir.pdf.columns')}</legend>
                        <div className="mt-1 mb-2 flex flex-wrap items-center gap-x-1">
                            <p className="me-auto text-[13px] text-ink-muted" aria-live="polite">
                                {t('fir.pdf.selected').replace('{n}', String(columns.length)).replace('{total}', String(layout.columns.length))}
                            </p>
                            <Button variant="ghost" size="sm" onClick={() => setSelected(layout.columns.map((item) => item.key))}>
                                {t('fir.pdf.all')}
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => setSelected([])}>
                                {t('fir.pdf.none')}
                            </Button>
                            <Button variant="ghost" size="sm" onClick={() => setSelected(layout.columns.filter((item) => item.default).map((item) => item.key))}>
                                {t('fir.pdf.defaults')}
                            </Button>
                        </div>
                        <div className="grid grid-cols-2 gap-x-4 sm:grid-cols-3">
                            {layout.columns.map(({ key }) => (
                                <label key={key} className="flex min-h-9 cursor-pointer items-center gap-2 text-sm text-ink">
                                    <input
                                        type="checkbox"
                                        checked={selected.includes(key)}
                                        onChange={(event) => setSelected((current) => (event.target.checked ? [...current, key] : current.filter((item) => item !== key)))}
                                        className="size-4 accent-[var(--color-primary)]"
                                    />
                                    {t(column(key))}
                                </label>
                            ))}
                        </div>
                        {columns.length > 0 && (
                            <ol aria-label={t('fir.pdf.preview')} className="mt-3 flex gap-px overflow-x-auto rounded-field border border-line bg-line">
                                {columns.map((key) => (
                                    <li key={key} className="flex-1 bg-raised px-2 py-1.5 text-[11px] font-semibold whitespace-nowrap text-ink-muted">
                                        {t(column(key))}
                                    </li>
                                ))}
                            </ol>
                        )}
                    </fieldset>

                    <label className="flex min-h-9 cursor-pointer items-center gap-2 text-sm text-ink">
                        <input type="checkbox" checked={totals} onChange={(event) => setTotals(event.target.checked)} className="size-4 accent-[var(--color-primary)]" />
                        {t('fir.pdf.totals')}
                    </label>

                    {columns.length === 0 ? (
                        <Alert tone="warning">{t('fir.pdf.needColumn')}</Alert>
                    ) : !fit.fits ? (
                        <Alert tone="danger">{t(orientation === 'portrait' && fit.fitsLandscape ? 'fir.pdf.useLandscape' : 'fir.pdf.tooMany')}</Alert>
                    ) : (
                        fit.tight && <Alert tone="warning">{t(orientation === 'portrait' ? 'fir.pdf.tightPortrait' : 'fir.pdf.tight')}</Alert>
                    )}
                    <p className="text-[12px] text-ink-muted">{t('fir.pdf.note')}</p>
                </div>
            </Dialog>
        </>
    );
}
