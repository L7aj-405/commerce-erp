import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useI18n } from '@/i18n';
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';

type Summary = {
    targeted: number;
    eligible: number;
    excluded: number;
    imported_conflicts: number;
    campaign_conflicts: Array<{ id: number; name: string }>;
    conflict_mode: 'exclude_existing' | 'cumulative' | 'best_offer';
    lifecycle_after: string;
};
type Row = {
    variant_id: number;
    sku: string | null;
    name: string;
    status: 'eligible' | 'excluded';
    reason: string | null;
    original_price: string | null;
    current_price: string | null;
    resulting_price: string | null;
    discount_percent: string | null;
    /** Buy X get Y: the rule instead of a price change. */
    bonus?: { buy: number; get: number };
};
type Rows = { data: Row[]; total: number; page: number; per_page: number };
type Scope = 'all' | 'eligible' | 'excluded';

const money = (value: string | null) => (value === null ? '—' : Number(value).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));

async function getJson<T>(url: string): Promise<T> {
    const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
    if (!response.ok) throw new Error(String(response.status));
    return response.json() as Promise<T>;
}

type Props = {
    promotion: { id: number; name: string } | null;
    /** Server permission: promotions.activate. Without it the dialog is read-only. */
    canActivate: boolean;
    /** False when the form has unsaved edits: the preview would describe the saved version. */
    saved?: boolean;
    onClose: () => void;
};

/**
 * Pre-activation preview. Every figure is computed by the server with the pricing engine the POS
 * uses; this component only displays it. Activating is a separate, explicit button.
 */
export default function PromotionPreviewDialog({ promotion, canActivate, saved = true, onClose }: Props) {
    const { t } = useI18n();
    const tt = t as (key: string) => string;
    const [summary, setSummary] = useState<Summary | null>(null);
    const [rows, setRows] = useState<Rows | null>(null);
    const [scope, setScope] = useState<Scope>('all');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [error, setError] = useState(false);
    const [activating, setActivating] = useState(false);
    const id = promotion?.id ?? null;

    useEffect(() => {
        setSummary(null);
        setRows(null);
        setScope('all');
        setSearch('');
        setPage(1);
        setError(false);
        if (id === null) return;
        getJson<{ data: Summary }>(`/promotions/${id}/preview`)
            .then((payload) => setSummary(payload.data))
            .catch(() => setError(true));
    }, [id]);

    const loadRows = useCallback(() => {
        if (id === null) return;
        const params = new URLSearchParams({ scope, page: String(page) });
        if (search.trim()) params.set('q', search.trim());
        getJson<Rows>(`/promotions/${id}/preview/rows?${params}`)
            .then(setRows)
            .catch(() => setError(true));
    }, [id, scope, page, search]);

    useEffect(() => {
        const handle = window.setTimeout(loadRows, search ? 250 : 0);
        return () => window.clearTimeout(handle);
    }, [loadRows, search]);

    function activate() {
        if (id === null) return;
        setActivating(true);
        router.post(`/promotions/${id}/activate`, {}, { preserveScroll: true, onFinish: () => setActivating(false), onSuccess: onClose });
    }

    const pages = rows ? Math.max(1, Math.ceil(rows.total / rows.per_page)) : 1;
    const reasonLabel = (reason: string | null) => (reason ? tt(`promo.reason.${reason}`) : '');

    return (
        <Dialog
            open={promotion !== null}
            onClose={onClose}
            title={tt('promo.preview.title').replace('{name}', promotion?.name ?? '')}
            description={t('promo.preview.help')}
            footer={
                <div className="flex w-full flex-wrap items-center justify-end gap-2">
                    {!saved && <span className="me-auto text-[12px] text-warning">{t('promo.preview.unsaved')}</span>}
                    <Button variant="secondary" onClick={onClose}>
                        {t('promo.preview.close')}
                    </Button>
                    {canActivate && (
                        <Button onClick={activate} loading={activating} disabled={!saved || !summary || summary.eligible === 0}>
                            {t('promo.preview.activate')}
                        </Button>
                    )}
                </div>
            }
        >
            {error && <Alert tone="danger">{t('promo.preview.error')}</Alert>}
            {!summary && !error && <p className="text-sm text-ink-muted">{t('promo.preview.loading')}</p>}
            {summary && (
                <div className="space-y-4">
                    <dl className="grid grid-cols-3 gap-2 text-center">
                        {(
                            [
                                ['targeted', summary.targeted],
                                ['eligible', summary.eligible],
                                ['excluded', summary.excluded],
                            ] as const
                        ).map(([key, value]) => (
                            <div key={key} className="rounded-xl border border-line bg-raised px-3 py-2">
                                <dd className="text-xl font-semibold tabular-nums text-ink">{value}</dd>
                                <dt className="text-[12px] text-ink-muted">{tt(`promo.preview.${key}`)}</dt>
                            </div>
                        ))}
                    </dl>

                    {summary.eligible === 0 && <Alert tone="warning">{t('promo.preview.nothingEligible')}</Alert>}
                    {(summary.imported_conflicts > 0 || summary.campaign_conflicts.length > 0) && (
                        <Alert tone="warning">
                            <p className="font-medium">{t('promo.preview.conflictsTitle')}</p>
                            <ul className="mt-1 list-disc ps-5 text-[13px]">
                                {summary.imported_conflicts > 0 && <li>{tt('promo.preview.importedConflicts').replace('{count}', String(summary.imported_conflicts))}</li>}
                                {summary.campaign_conflicts.map((conflict) => (
                                    <li key={conflict.id}>{tt('promo.preview.campaignConflict').replace('{name}', conflict.name)}</li>
                                ))}
                            </ul>
                            <p className="mt-1 text-[13px]">{tt(`promo.mode.${summary.conflict_mode}.effect`)}</p>
                        </Alert>
                    )}
                    {summary.lifecycle_after === 'scheduled' && <Alert tone="info">{t('promo.preview.scheduledNote')}</Alert>}

                    <div className="flex flex-wrap items-center gap-2">
                        <div role="tablist" className="flex overflow-hidden rounded-lg border border-line-strong">
                            {(['all', 'eligible', 'excluded'] as const).map((key) => (
                                <button
                                    key={key}
                                    type="button"
                                    role="tab"
                                    aria-selected={scope === key}
                                    onClick={() => {
                                        setScope(key);
                                        setPage(1);
                                    }}
                                    className={`px-3 py-1.5 text-[13px] ${scope === key ? 'bg-primary text-primary-fg' : 'bg-surface text-ink-muted hover:bg-sage'}`}
                                >
                                    {tt(`promo.preview.scope.${key}`)}
                                </button>
                            ))}
                        </div>
                        <input
                            type="search"
                            value={search}
                            onChange={(event) => {
                                setSearch(event.target.value);
                                setPage(1);
                            }}
                            placeholder={t('promo.preview.search')}
                            aria-label={t('promo.preview.search')}
                            className="control-input min-w-48 flex-1"
                        />
                    </div>

                    <div className="max-h-72 overflow-auto rounded-xl border border-line">
                        <table className="erp-table w-full min-w-[560px] text-start text-[13px]">
                            <thead className="sticky top-0 bg-raised text-ink-muted">
                                <tr>
                                    <th className="px-3 py-2">{t('promo.preview.product')}</th>
                                    <th className="px-3 py-2 text-end">{t('promo.preview.original')}</th>
                                    <th className="px-3 py-2 text-end">{t('promo.preview.current')}</th>
                                    <th className="px-3 py-2 text-end">{t('promo.preview.resulting')}</th>
                                    <th className="px-3 py-2 text-end">%</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows?.data.map((row) => (
                                    <tr key={row.variant_id} className="border-t border-line">
                                        <td className="px-3 py-2">
                                            <p className="font-medium text-ink">{row.name}</p>
                                            <p className="text-[11px] text-ink-faint">
                                                {row.sku}
                                                {row.status === 'excluded' && <span className="ms-2 text-warning">{reasonLabel(row.reason)}</span>}
                                            </p>
                                        </td>
                                        <td className="px-3 py-2 text-end tabular-nums text-ink-muted" dir="ltr">
                                            {money(row.original_price)}
                                        </td>
                                        <td className="px-3 py-2 text-end tabular-nums" dir="ltr">
                                            {money(row.current_price)}
                                        </td>
                                        <td className={`px-3 py-2 text-end font-semibold tabular-nums ${row.status === 'eligible' ? 'text-success' : 'text-ink-muted'}`} dir="ltr">
                                            {money(row.resulting_price)}
                                        </td>
                                        <td className="px-3 py-2 text-end tabular-nums" dir="ltr">
                                            {row.bonus ? `${row.bonus.buy}+${row.bonus.get}` : row.discount_percent !== null ? `${Number(row.discount_percent).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} %` : '—'}
                                        </td>
                                    </tr>
                                ))}
                                {rows && rows.data.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="px-3 py-6 text-center text-ink-muted">
                                            {t('promo.preview.noRows')}
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="flex items-center justify-between text-[12px] text-ink-muted">
                        <span>{tt('promo.preview.total').replace('{count}', String(rows?.total ?? 0))} · {t('promo.preview.pricesNote')}</span>
                        <span className="flex items-center gap-2">
                            <Button size="sm" variant="ghost" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
                                ‹
                            </Button>
                            {page} / {pages}
                            <Button size="sm" variant="ghost" disabled={page >= pages} onClick={() => setPage((p) => p + 1)}>
                                ›
                            </Button>
                        </span>
                    </div>
                </div>
            )}
        </Dialog>
    );
}
