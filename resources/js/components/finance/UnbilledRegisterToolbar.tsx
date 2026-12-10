import { FilterSearch } from '@/components/ui/AdvancedFilterBar';
import DateRangePicker from '@/components/ui/DateRangePicker';
import FilterSelect from '@/components/ui/FilterSelect';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { monthBounds } from '@/utils/invoiceRegister';
import {
    UNBILLED_AGES, UNBILLED_CATEGORIES, UNBILLED_DATE_TYPES, UNBILLED_DELIVERIES, UNBILLED_PAYMENTS, unbilledNarrowed, type UnbilledFilters,
} from '@/utils/unbilledRegister';
import { router } from '@inertiajs/react';
import { useId, useState } from 'react';

type Props = { path: string; period: string; filters: UnbilledFilters; counts: Record<UnbilledFilters['category'], number> };

/**
 * Category selector and filter toolbar of the unbilled sales register. Same design as the invoice register toolbar: all
 * state lives in the URL (`u_` parameters), secondary filters sit behind a button on phones, and reset never touches the
 * month, the store or the category.
 */
export default function UnbilledRegisterToolbar({ path, period, filters, counts }: Props) {
    const { t } = useI18n();
    const key = (value: string) => value as TranslationKey;
    const panelId = useId();
    // UX-21: secondary filters are progressive disclosure at every width; they open by themselves when one of them is active.
    const [expanded, setExpanded] = useState(() => Boolean(filters.period === 'all' || filters.payment || filters.delivery || filters.date_from || filters.date_to || filters.age));
    const query = useQueryFilters(
        path,
        {
            u_search: filters.search ?? undefined,
            u_period: filters.period === 'all' ? 'all' : undefined,
            u_payment: filters.payment ?? undefined,
            u_delivery: filters.delivery ?? undefined,
            u_date_type: filters.date_type === 'sale' ? undefined : filters.date_type,
            u_date_from: filters.date_from ?? undefined,
            u_date_to: filters.date_to ?? undefined,
            u_age: filters.age ?? undefined,
        },
        { searchKey: 'u_search' },
    );
    // The category is not one of the toolbar's filters, so it survives every change and the reset.
    const choose = (category: UnbilledFilters['category']) => {
        const params = new URLSearchParams(window.location.search);
        params.delete('page');
        if (category === 'finalized') params.delete('u_category');
        else params.set('u_category', category);
        router.get(path, Object.fromEntries(params), { preserveState: true, preserveScroll: true, replace: true });
    };
    const bounds = filters.date_type === 'sale' && filters.period === 'month' ? monthBounds(period) : undefined;
    const dateTypeLabel = t(key(`fur.dateType.${filters.date_type}`));
    const hidden = [filters.period === 'all', filters.payment, filters.delivery, filters.date_from || filters.date_to, filters.age].filter(Boolean).length;
    const active = unbilledNarrowed(filters) || Boolean(query.search);
    const select = (name: 'u_payment' | 'u_delivery' | 'u_age', label: string, all: string, values: readonly string[], current: string | null, prefix: string) => (
        <FilterSelect aria-label={label} value={current ?? ''} onChange={(event) => query.set(name, event.target.value || undefined)} className="max-sm:w-full!">
            <option value="">{all}</option>
            {values.map((value) => (
                <option key={value} value={value}>
                    {t(key(`${prefix}.${value}`))}
                </option>
            ))}
        </FilterSelect>
    );

    return (
        <>
            <div role="group" aria-label={t('fur.category')} className="mb-3 flex flex-wrap gap-1.5">
                {UNBILLED_CATEGORIES.map((value) => {
                    const pressed = filters.category === value;

                    return (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={pressed}
                            onClick={() => choose(value)}
                            className={`inline-flex min-h-10 cursor-pointer items-center gap-2 rounded-full border px-3.5 text-sm font-medium transition-soft focus-visible:outline-2 focus-visible:outline-primary ${
                                pressed ? 'border-ink bg-ink text-surface' : 'border-line-strong bg-surface text-ink-muted hover:text-ink'
                            }`}
                        >
                            {t(key(`fur.cat.${value}`))}
                            <span className="text-[12px] tabular-nums opacity-80">{counts[value]}</span>
                        </button>
                    );
                })}
            </div>
            <p className="mb-3 text-[13px] text-ink-muted">{t(key(`fur.cat.${filters.category}.help`))}</p>

            <section role="search" aria-label={t('fur.filters')} className="surface-card mb-4 flex flex-wrap items-center gap-2 p-2.5">
                <div className="min-w-0 flex-1 basis-full sm:basis-72">
                    <FilterSearch value={query.search} onChange={query.setSearch} label={t('fur.search')} placeholder={t('fur.search')} loading={query.loading} />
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
                <button
                    type="button"
                    aria-expanded={expanded}
                    aria-controls={panelId}
                    onClick={() => setExpanded((value) => !value)}
                    className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-field border border-line-strong bg-surface px-3 text-sm font-medium text-ink transition-soft hover:bg-raised"
                >
                    {t('ux21.unb.moreFilters')}
                    {hidden > 0 && <span className="rounded-md bg-accent-soft px-1.5 text-[12px] font-semibold text-accent">{hidden}</span>}
                </button>
                <div id={panelId} className={`${expanded ? 'grid sm:flex sm:flex-wrap sm:items-center' : 'hidden'} w-full min-w-0 grid-cols-1 gap-2`}>
                    <FilterSelect
                        aria-label={t('fur.period')}
                        value={filters.period}
                        onChange={(event) => query.patch({ u_period: event.target.value === 'all' ? 'all' : undefined, u_date_from: undefined, u_date_to: undefined })}
                        className="max-sm:w-full!"
                    >
                        <option value="month">{t('fur.period.month')}</option>
                        <option value="all">{t('fur.period.all')}</option>
                    </FilterSelect>
                    <FilterSelect
                        aria-label={t('fir.dateType')}
                        value={filters.date_type}
                        onChange={(event) => query.patch({ u_date_type: event.target.value === 'sale' ? undefined : (event.target.value as 'delivery' | 'settlement'), u_date_from: undefined, u_date_to: undefined })}
                        className="max-sm:w-full!"
                    >
                        {UNBILLED_DATE_TYPES.map((value) => (
                            <option key={value} value={value}>
                                {t(key(`fur.dateType.${value}`))}
                            </option>
                        ))}
                    </FilterSelect>
                    <DateRangePicker
                        key={`${filters.date_type}-${filters.period}-${period}`}
                        className="sm:w-64"
                        label={`${t('fir.range')} (${dateTypeLabel})`}
                        placeholder={t('fir.range')}
                        from={filters.date_from}
                        to={filters.date_to}
                        min={bounds?.from}
                        max={bounds?.to}
                        onApply={(from, to) => query.patch({ u_date_from: from || undefined, u_date_to: to || undefined })}
                    />
                    {select('u_payment', t('fur.payment'), t('fur.payment.all'), UNBILLED_PAYMENTS, filters.payment, 'fur.payment')}
                    {select('u_delivery', t('fur.delivery'), t('fur.delivery.all'), UNBILLED_DELIVERIES, filters.delivery, 'fur.delivery')}
                    {select('u_age', t('fur.age'), t('fur.age.all'), UNBILLED_AGES, filters.age, 'fur.age')}
                </div>
            </section>
        </>
    );
}
