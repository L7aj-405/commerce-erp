import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { AdvancedFilterBar, ChoiceFilter } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import DatePicker from '@/components/ui/DatePicker';
import InfoTip from '@/components/ui/InfoTip';
import MonthPicker, { currentMonthValue } from '@/components/ui/MonthPicker';
import { useI18n } from '@/i18n';
import { formatBusinessDate } from '@/utils/format';

export type FinanceStore = { id: number; name: string; code: string };

/** The operational "as of" position of a page (server-resolved: today unless an explicit cutoff was chosen). */
export type FinancePosition = { date: string; today: string; kind: 'today' | 'historical' | 'projection'; explicit: boolean };

type Props = {
    path: string;
    /** Position pages (receivables, aging, forecasts, balances): show the as-of date control and the situation badge. */
    position?: FinancePosition;
    /** `false` on position pages: the reporting month is carried silently (never applied) and its picker is not shown. */
    showMonth?: boolean;
    /** `false` on organization-wide pages that accept no store filter. */
    showStore?: boolean;
    period: string;
    storeId: number | null;
    stores: FinanceStore[];
    /** A function receives the month being navigated to, for params that depend on it. */
    extra?: Record<string, string | number | undefined> | ((month: string) => Record<string, string | number | undefined>);
    /** Page-level actions (exports…) rendered at the end of the bar. */
    actions?: ReactNode;
    /** Page-specific filter controls rendered after the store filter. */
    children?: ReactNode;
    /** Called by « Réinitialiser » so the page can drop its own filters too. */
    resetExtra?: Record<string, string | number | undefined>;
    /** The controls below already show the month and the store: the summary chips would only repeat them (only the position chip stays). */
    compact?: boolean;
};

/** Localised "novembre 2026" / Arabic month label for the period chip. */
export const monthLabel = (month: string, intlLocale: string) => {
    const [year, m] = month.split('-').map(Number);
    if (!year || !m) return month;
    return new Intl.DateTimeFormat(intlLocale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(year, m - 1, 1)));
};

/**
 * Shared month + store filter bar for every Finance page. The backend accepts only
 * `month` (Y-m, defaults to the current month) and `store_id` (all stores when empty);
 * `extra` carries page-specific params. Navigating keeps the user's global
 * active store untouched — this is Finance's own, independent filter.
 */
export default function FinanceFilters({ path, period, storeId, stores, extra, actions, children, resetExtra, position, showMonth = true, showStore = true, compact = false }: Props) {
    const { t, locale } = useI18n();
    const [loading, setLoading] = useState(false);
    useEffect(() => () => setLoading(false), []);

    const go = (next: { month?: string; store_id?: string; as_of?: string }, reset = false) => {
        // The cutoff is independent of the month: kept when only the month/store changes, dropped by reset or « Aujourd’hui ».
        const asOf = reset ? '' : (next.as_of ?? (position?.explicit ? position.date : ''));
        router.get(
            path,
            {
                month: next.month ?? period,
                store_id: next.store_id ?? (storeId ? String(storeId) : ''),
                ...(asOf && asOf !== position?.today ? { as_of: asOf } : {}),
                ...(reset ? resetExtra : typeof extra === 'function' ? extra(next.month ?? period) : extra),
            },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    };

    const store = stores.find((s) => s.id === storeId);
    const current = currentMonthValue();
    // The context strip above already states month / store / date: no duplicate chips.
    const chips: FilterChip[] = [];
    const activeCount = (showMonth && period !== current ? 1 : 0) + (storeId ? 1 : 0) + (position?.explicit ? 1 : 0);

    return (
        <div className="mb-6">
            <FinanceContextStrip compact={compact} period={period} storeLabel={store ? `${store.name} · ${store.code}` : null} position={position} showMonth={showMonth} onToday={() => go({ as_of: '' })} />
            <AdvancedFilterBar
                label={t('filters.title')}
                chips={chips}
                activeCount={activeCount}
                loading={loading}
                onReset={() => go({ month: current, store_id: '' }, true)}
                actions={actions}
            >
                {showMonth && <MonthPicker label={t('common.period')} value={period} onChange={(month) => month && go({ month })} />}
                {position && (
                    <label className="flex flex-col gap-1 text-[12px] font-medium text-ink-muted">
                        {t('ctx.position.asOf')}
                        <DatePicker clearable={false} aria-label={t('ctx.position.asOf')} value={position.date} onChange={(value) => value && go({ as_of: value })} className="min-w-[10rem]" />
                    </label>
                )}
                {showStore && <ChoiceFilter
                    label={t('common.store')}
                    allLabel={t('common.allStores')}
                    searchable={stores.length > 8}
                    options={stores.map((s) => ({ value: String(s.id), label: `${s.name} · ${s.code}` }))}
                    value={storeId ? String(storeId) : undefined}
                    onChange={(value) => go({ store_id: value ?? '' })}
                />}
                {children}
            </AdvancedFilterBar>
        </div>
    );
}

const TONE: Record<FinancePosition['kind'], string> = {
    today: 'border-success/30 bg-success-soft text-success',
    historical: 'border-warning/30 bg-warning-soft text-warning',
    projection: 'border-info/25 bg-info-soft text-info',
};

const icon = { width: 16, height: 16, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round', 'aria-hidden': true, focusable: false } as const;

/**
 * Compact financial context: WHICH month (activity), WHICH store and — on position pages — WHICH day the figures describe.
 * Reporting month and operational as-of date are independent; the strip never mixes them in one sentence.
 */
export function FinanceContextStrip({ period, storeLabel, position, showMonth, onToday, compact = false }: { period: string; storeLabel: string | null; position?: FinancePosition; showMonth: boolean; onToday: () => void; compact?: boolean }) {
    const { t, locale } = useI18n();
    return (
        <div role="group" aria-label={t('ctx.label')} className="mb-3 flex flex-wrap items-center gap-x-2 gap-y-2 text-[13px]">
            {showMonth && !compact && (
                <span className="inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1 text-ink">
                    <svg {...icon}><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M7 3v4M17 3v4M3 10h18" /></svg>
                    <span className="text-ink-muted">{t('ctx.month.label')}</span>
                    <strong className="font-semibold">{monthLabel(period, locale === 'ar' ? 'ar-MA' : 'fr-FR')}</strong>
                </span>
            )}
            {!compact && <span className="inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1 text-ink">
                <svg {...icon}><path d="M4 9h16l-1-5H5L4 9ZM5 9v11h14V9M9 20v-6h6v6" /></svg>
                <strong className="font-semibold">{storeLabel ?? t('common.allStores')}</strong>
            </span>}
            {position && (
                <span className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1 ${TONE[position.kind]}`} data-position-kind={position.kind}>
                    <svg {...icon}>{position.kind === 'today' ? <><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></> : position.kind === 'historical' ? <path d="M3 12a9 9 0 1 0 3-6.7M3 4v5h5M12 8v4l3 2" /> : <path d="M3 17l6-6 4 4 8-8M15 7h6v6" />}</svg>
                    <span>{t(`ctx.position.${position.kind}` as const)}</span>
                    <strong className="font-semibold"><bdi dir="ltr">{formatBusinessDate(position.date)}</bdi></strong>
                    <InfoTip label={t('ctx.position.help')}>{t(`ctx.position.hint.${position.kind}` as const)}</InfoTip>
                </span>
            )}
            {position?.explicit && (
                <button type="button" onClick={onToday} className="rounded-field px-2 py-1 text-[13px] font-medium text-ink underline underline-offset-4 hover:bg-raised focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2">
                    {t('ctx.position.backToToday')}
                </button>
            )}
        </div>
    );
}
