import { FilterSearch } from '@/components/ui/AdvancedFilterBar';
import DateRangePicker from '@/components/ui/DateRangePicker';
import FilterSelect from '@/components/ui/FilterSelect';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { monthBounds, SETTLEMENT_STATUSES, type RegisterFilters } from '@/utils/invoiceRegister';
import { useId, useState } from 'react';

/**
 * Compact secondary filter toolbar of the invoice register (FC-03.1): search, date type, one interval control, settlement
 * status and reset. One row on desktop, wraps on tablet, behind a "Filtres" button on phones. All state lives in the URL;
 * reset never touches the month or the store.
 */
export default function InvoiceRegisterToolbar({ path, period, filters }: { path: string; period: string; filters: RegisterFilters }) {
    const { t } = useI18n();
    const panelId = useId();
    const [expanded, setExpanded] = useState(false);
    const query = useQueryFilters(path, {
        search: filters.search ?? undefined,
        date_type: filters.date_type === 'due' ? 'due' : undefined,
        date_from: filters.date_from ?? undefined,
        date_to: filters.date_to ?? undefined,
        status: filters.status ?? undefined,
    });
    const dateType = filters.date_type;
    // An invoice-date interval only narrows the selected issuance month; a due date may fall anywhere.
    const bounds = dateType === 'invoice' ? monthBounds(period) : undefined;
    const hidden = [filters.date_type === 'due' || filters.date_from || filters.date_to, filters.status].filter(Boolean).length;
    const active = Boolean(filters.search || filters.date_type === 'due' || filters.date_from || filters.date_to || filters.status || query.search);
    const dateTypeLabel = dateType === 'due' ? t('fir.dateType.due') : t('fir.dateType.invoice');

    return (
        <section role="search" aria-label={t('fir.filters')} className="surface-card mb-4 flex flex-wrap items-center gap-2 p-2.5">
            <div className="min-w-0 flex-1 basis-full sm:basis-72">
                <FilterSearch value={query.search} onChange={query.setSearch} label={t('fir.search')} placeholder={t('fir.search')} loading={query.loading} />
            </div>
            <button
                type="button"
                aria-expanded={expanded}
                aria-controls={panelId}
                onClick={() => setExpanded((value) => !value)}
                className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-field border border-line-strong bg-surface px-3 text-sm font-medium text-ink transition-soft hover:bg-raised sm:hidden"
            >
                {t('fir.moreFilters')}
                {hidden > 0 && <span className="rounded-md bg-accent-soft px-1.5 text-[12px] font-semibold text-accent">{hidden}</span>}
            </button>
            <div id={panelId} className={`${expanded ? 'grid' : 'hidden'} w-full min-w-0 grid-cols-1 gap-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center`}>
                <FilterSelect
                    aria-label={t('fir.dateType')}
                    value={dateType}
                    onChange={(event) => query.patch({ date_type: event.target.value === 'due' ? 'due' : undefined, date_from: undefined, date_to: undefined })}
                    className="max-sm:w-full!"
                >
                    <option value="invoice">{t('fir.dateType.invoice')}</option>
                    <option value="due">{t('fir.dateType.due')}</option>
                </FilterSelect>
                <DateRangePicker
                    // A new scope gets a fresh calendar, so it never reopens on another month.
                    key={`${dateType}-${period}`}
                    className="sm:w-64"
                    label={`${t('fir.range')} (${dateTypeLabel})`}
                    placeholder={t('fir.range')}
                    from={filters.date_from}
                    to={filters.date_to}
                    min={bounds?.from}
                    max={bounds?.to}
                    onApply={(from, to) => query.patch({ date_from: from || undefined, date_to: to || undefined })}
                />
                <FilterSelect aria-label={t('fir.status')} value={filters.status ?? ''} onChange={(event) => query.set('status', event.target.value || undefined)} className="max-sm:w-full!">
                    <option value="">{t('fir.status.all')}</option>
                    {SETTLEMENT_STATUSES.map((status) => (
                        <option key={status} value={status}>
                            {t(`fir.status.${status}` as TranslationKey)}
                        </option>
                    ))}
                </FilterSelect>
            </div>
            {active && (
                <button
                    type="button"
                    onClick={query.reset}
                    aria-label={t('fir.reset')}
                    title={t('fir.reset')}
                    className="grid size-10 shrink-0 cursor-pointer place-items-center rounded-field text-ink-muted transition-soft hover:bg-sage hover:text-ink focus-visible:outline-2 focus-visible:outline-primary"
                >
                    <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
                        <path d="M3 12a9 9 0 1 0 3-6.7M3 4v5h5" />
                    </svg>
                </button>
            )}
        </section>
    );
}
