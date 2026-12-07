import { isShown, type FinanceExperience } from '@/utils/financeExperience';
import type { SharedPageProps } from '@/types/app';
import EmptyState from '@/components/ui/EmptyState';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { Link, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

/**
 * Shared presentation helpers for the Finance clients section (Phase 1 UI/UX).
 * Presentation only: no financial rule lives here.
 */

/** Current path without query string (so a page keeps working under its legacy URL AND its Finance clients alias). */
export function useCurrentPath(): string {
    return usePage().url.split('?')[0] ?? '';
}

export function useQueryParams(): URLSearchParams {
    const url = usePage().url;
    return new URLSearchParams(url.includes('?') ? url.slice(url.indexOf('?') + 1) : '');
}

/** The active `?section=` value, restricted to the page's known sections (anything else falls back). */
export function useSection<T extends string>(keys: readonly T[], fallback: T): T {
    const value = useQueryParams().get('section');
    return (keys as readonly string[]).includes(value ?? '') ? (value as T) : fallback;
}

export type SectionDef = { key: string; label: string; /** Explicit destination when the section is a different page. */ href?: string };

/** Compact tab strip: each tab is a real link (keyboard + middle-click friendly) that keeps month / store filters. */
export function SectionTabs({ sections, active, label, fit = false }: { sections: SectionDef[]; active: string; label: string; /** Few short tabs: share the width instead of scrolling sideways. */ fit?: boolean }) {
    const path = useCurrentPath();
    const params = useQueryParams();
    const hrefFor = (key: string) => {
        const next = new URLSearchParams(params);
        next.set('section', key);
        next.delete('page');
        return `${path}?${next.toString()}`;
    };
    // On a narrow screen the strip scrolls: bring the current tab into view.
    const strip = useRef<HTMLElement>(null);
    useEffect(() => {
        strip.current?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'center' });
    }, [active]);
    return (
        <nav ref={strip} aria-label={label} className={`mb-4 border-b border-line ${fit ? '' : 'overflow-x-auto overflow-y-hidden'}`}>
            <ul className={fit ? 'flex gap-0.5 sm:gap-1' : 'flex min-w-max gap-1'}>
                {sections.map((section) => {
                    const isActive = section.key === active;
                    return (
                        <li key={section.key} className={fit ? 'min-w-0 flex-1 sm:flex-none' : undefined}>
                            <Link
                                href={section.href ?? hrefFor(section.key)}
                                preserveState
                                preserveScroll
                                aria-current={isActive ? 'page' : undefined}
                                className={`-mb-px inline-flex h-10 items-center justify-center border-b-2 text-sm font-medium transition-soft ${fit ? 'w-full px-1.5 text-[13px] sm:w-auto sm:px-3.5 sm:text-sm' : 'px-3.5'} ${
                                    isActive ? 'border-ink text-ink' : 'border-transparent text-ink-muted hover:text-ink'
                                }`}
                            >
                                {section.label}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}

/** Honest "not built yet" state. `plannedKey` says what will live here; there is never a fake figure or an active-looking action. */
export function FinancePlaceholder({ title, plannedKey }: { title?: string; plannedKey?: TranslationKey }) {
    const { t } = useI18n();
    return <EmptyState compact title={title ?? t('fc.placeholder')} description={plannedKey ? t(plannedKey) : t('fc.placeholderHint')} />;
}

/** Unavailable figures are an em dash, never a fabricated zero. */
export const UNAVAILABLE = '—';

/**
 * Phase 3: one tab strip per consolidated destination. Each tab is a real link to an existing authorized page
 * (legacy URLs are preserved), so relocating a page never changes what its route authorizes. Month and store filters carry over.
 */
export type ParentGroup = 'collections' | 'receivables' | 'reports';

type ParentTab = { key: string; label: TranslationKey; path: string; section?: string; permission: string[]; alsoRequires?: string; feature?: string };

const VIEW = ['finance.view'];
const RECEIVABLES = ['finance.view', 'finance.receivables.view'];

/** `permission`: any of these; `alsoRequires`: and this one. Mirrors what each page's controller authorizes. */
export const PARENT_TABS: Record<ParentGroup, ParentTab[]> = {
    collections: [
        { key: 'settlements', label: 'p3.tab.settlements', path: '/finance/clients/encaissements', section: 'settlements', permission: VIEW },
        { key: 'advances', label: 'p3.tab.advances', path: '/finance/clients/avances', permission: VIEW, alsoRequires: 'payments.view' },
        { key: 'refunds', label: 'p3.tab.refunds', path: '/finance/clients/encaissements', section: 'refunds', permission: VIEW },
        { key: 'instruments', feature: 'fin.payments.instruments', label: 'ux20.tab.instruments', path: '/finance/clients/instruments', permission: VIEW },
        { key: 'analysis', feature: 'fin.payments.monthly_analysis', label: 'ux20.tab.analysis', path: '/finance/ca-encaisse', permission: VIEW },
    ],
    receivables: [
        { key: 'receivables', label: 'p3.tab.receivables', path: '/finance/clients/creances', section: 'receivables', permission: RECEIVABLES },
        { key: 'dues', feature: 'fin.collection.schedules', label: 'p3.tab.schedules', path: '/finance/clients/creances', section: 'dues', permission: RECEIVABLES },
        { key: 'aging', feature: 'fin.collection.aging', label: 'p3.tab.aging', path: '/finance/clients/creances', section: 'aging', permission: RECEIVABLES },
        { key: 'reminders', feature: 'fin.collection.reminders', label: 'p3.tab.reminders', path: '/finance/clients/creances', section: 'reminders', permission: RECEIVABLES },
        { key: 'forecasts', feature: 'fin.collection.forecast', label: 'p3.tab.forecasts', path: '/finance/clients/creances', section: 'forecasts', permission: RECEIVABLES },
        { key: 'credit', feature: 'fin.risk.credit', label: 'p3.tab.credit', path: '/finance/clients/credit', permission: VIEW },
    ],
    reports: [
        { key: 'catalog', label: 'p3.tab.reports', path: '/finance/clients/rapports', section: 'catalog', permission: VIEW },
        { key: 'profitability', feature: 'fin.reports.profitability', label: 'p3.tab.profitability', path: '/finance/clients/rapports', section: 'profitability', permission: VIEW },
        { key: 'journal', feature: 'fin.reports.journal', label: 'p3.tab.journal', path: '/finance/clients/journal', permission: VIEW },
    ],
};

/** The tabs of a destination that this member may actually open. */
export const parentTabsFor = (group: ParentGroup, permissions: string[], experience: FinanceExperience = null, active = '') =>
    PARENT_TABS[group].filter(
        (tab) => tab.permission.some((p) => permissions.includes(p)) && (!tab.alsoRequires || permissions.includes(tab.alsoRequires)) && (tab.key === active || isShown(experience, tab.feature)),
    );

export function ParentTabs({ group, active }: { group: ParentGroup; active: string }) {
    const { t } = useI18n();
    const params = useQueryParams();
    const { tenant, financeExperience } = usePage<SharedPageProps>().props;
    const sections: SectionDef[] = parentTabsFor(group, tenant.permissions, financeExperience, active).map((tab) => {
        const next = new URLSearchParams();
        for (const carried of group === 'receivables' ? ['month', 'store_id', 'as_of'] : ['month', 'store_id']) {
            const value = params.get(carried);
            if (value) next.set(carried, value);
        }
        if (tab.section) next.set('section', tab.section);
        const query = next.toString();
        return { key: tab.key, label: t(tab.label), href: query ? `${tab.path}?${query}` : tab.path };
    });
    // A single remaining view needs no tab bar.
    return sections.length > 1 ? <SectionTabs sections={sections} active={active} label={t('p3.tabs.label')} /> : null;
}
