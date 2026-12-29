import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import EmptyState from '@/components/ui/EmptyState';
import { TextAreaField, TextField } from '@/components/ui/form';
import { TablePager } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatDateTime, formatQuantity } from '@/utils/format';
import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import SearchForm from './SearchForm';
import { ArticleName, LineStatusBadge, type CountLine } from './shared';

export type OwnEntry = {
    id: number;
    product: string | null;
    variant: string | null;
    sku: string | null;
    quantity: string;
    note: string | null;
    created_at: string | null;
    voided: boolean;
    can_void: boolean;
};
export type FoundVariant = { id: number; product: string | null; variant: string | null; sku: string | null; barcode: string | null };

type Props = {
    base: string;
    lines: Paginated<CountLine>;
    search: string;
    foundSearch: string;
    ownEntries: OwnEntry[];
    foundResults: FoundVariant[];
    onQuery: (query: Record<string, string>) => void;
};

/** One line, one quantity: large targets for a phone on the shelf. Several entries of a line are added up. */
function EntryCard({ base, line, autoFocus }: { base: string; line: CountLine; autoFocus: boolean }) {
    const { t } = useI18n();
    const form = useForm({ quantity: '', note: '' });
    const open = ['pending', 'counted', 'recount_requested'].includes(line.status);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, line_id: line.id }));
        form.post(`${base}/entries`, { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const errors = form.errors as Record<string, string>;

    return (
        <li className="surface-card p-4">
            <div className="mb-3 flex flex-wrap items-start justify-between gap-2">
                <ArticleName line={line} />
                <div className="flex items-center gap-2">
                    <LineStatusBadge status={line.status} />
                    {line.own_quantity !== null && (
                        <span className="text-xs text-ink-muted">
                            {t('counts.line.own')} : <strong className="tabular-nums">{formatQuantity(line.own_quantity)}</strong>
                        </span>
                    )}
                </div>
            </div>
            {open && (
                <form onSubmit={submit} className="grid gap-2 sm:grid-cols-[8rem_1fr_auto] sm:items-end">
                    <TextField
                        label={t('counts.entry.quantity')}
                        required
                        inputMode="decimal"
                        autoFocus={autoFocus}
                        value={form.data.quantity}
                        onChange={(event) => form.setData('quantity', event.target.value)}
                        error={errors.quantity}
                    />
                    <TextField label={t('counts.entry.note')} maxLength={500} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} error={errors.note} />
                    <Button type="submit" loading={form.processing}>
                        {t('counts.entry.record')}
                    </Button>
                </form>
            )}
        </li>
    );
}

export default function EntryPanel({ base, lines, search, foundSearch, ownEntries, foundResults, onQuery }: Props) {
    const { t } = useI18n();
    const [voiding, setVoiding] = useState<OwnEntry | null>(null);
    const voidForm = useForm({ reason: '' });
    const submitVoid = (event: FormEvent) => {
        event.preventDefault();
        if (voiding === null) return;
        voidForm.post(`${base}/entries/${voiding.id}/void`, { preserveScroll: true, onSuccess: () => setVoiding(null) });
    };

    return (
        <div className="space-y-5">
            <SearchForm label={t('counts.search')} initial={search} onSearch={(value) => onQuery({ line_search: value })} />
            {lines.data.length === 0 ? (
                <EmptyState title={t('counts.lines.empty')} description={t('counts.lines.emptyHelp')} />
            ) : (
                <>
                    <ul className="space-y-3">
                        {lines.data.map((line) => (
                            <EntryCard key={line.id} base={base} line={line} autoFocus={search !== '' && lines.data.length === 1} />
                        ))}
                    </ul>
                    <TablePager links={lines.links} from={lines.from} to={lines.to} total={lines.total} />
                </>
            )}

            <section className="surface-card space-y-3 p-4" aria-label={t('counts.found.title')}>
                <h2 className="text-base font-semibold text-ink">{t('counts.found.title')}</h2>
                <p className="text-[13px] text-ink-muted">{t('counts.found.help')}</p>
                <SearchForm label={t('counts.search')} initial={foundSearch} onSearch={(value) => onQuery({ found_search: value })} />
                {foundSearch.length >= 2 && foundResults.length === 0 && <p role="status" className="text-sm text-ink-muted">{t('counts.found.none')}</p>}
                <ul className="divide-y divide-line">
                    {foundResults.map((variant) => (
                        <li key={variant.id} className="flex items-center justify-between gap-3 py-2">
                            <ArticleName line={variant} />
                            <Button variant="secondary" size="sm" onClick={() => router.post(`${base}/found`, { product_variant_id: variant.id }, { preserveScroll: true })}>
                                {t('counts.found.add')}
                            </Button>
                        </li>
                    ))}
                </ul>
            </section>

            <section className="surface-card space-y-3 p-4" aria-label={t('counts.entry.mine')}>
                <h2 className="text-base font-semibold text-ink">{t('counts.entry.mine')}</h2>
                {ownEntries.length === 0 ? (
                    <p className="text-sm text-ink-muted">{t('counts.entry.none')}</p>
                ) : (
                    <ul className="divide-y divide-line">
                        {ownEntries.map((entry) => (
                            <li key={entry.id} className="flex flex-wrap items-center justify-between gap-3 py-2">
                                <ArticleName line={entry} />
                                <div className="flex items-center gap-3">
                                    <span className={`font-semibold tabular-nums ${entry.voided ? 'text-ink-muted line-through' : 'text-ink'}`}>{formatQuantity(entry.quantity)}</span>
                                    <span className="text-xs text-ink-muted">{formatDateTime(entry.created_at)}</span>
                                    {entry.voided && <span className="text-xs text-danger">{t('counts.entry.voided')}</span>}
                                    {entry.can_void && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => {
                                                voidForm.reset();
                                                voidForm.clearErrors();
                                                setVoiding(entry);
                                            }}
                                        >
                                            {t('counts.entry.void')}
                                        </Button>
                                    )}
                                </div>
                                {entry.note && <p className="w-full text-xs text-ink-muted">{entry.note}</p>}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <Dialog
                open={voiding !== null}
                onClose={() => setVoiding(null)}
                title={t('counts.entry.voidTitle')}
                size="sm"
                danger
                footer={
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" onClick={() => setVoiding(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" form="count-void" variant="danger-solid" loading={voidForm.processing}>
                            {t('counts.entry.void')}
                        </Button>
                    </div>
                }
            >
                <form id="count-void" onSubmit={submitVoid}>
                    <TextAreaField
                        label={t('counts.reason')}
                        required
                        minLength={3}
                        maxLength={500}
                        value={voidForm.data.reason}
                        onChange={(event) => voidForm.setData('reason', event.target.value)}
                        error={(voidForm.errors as Record<string, string>).reason ?? (voidForm.errors as Record<string, string>).entry}
                    />
                </form>
            </Dialog>
        </div>
    );
}
