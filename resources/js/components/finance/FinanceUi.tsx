import { Badge } from '@/components/ui/StatusBadge';
import type { StatusVariant } from '@/components/ui/StatusBadge';
import { Button } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { SkeletonRows } from '@/components/ui/Skeleton';
import { useI18n } from '@/i18n';
import { formatMoney } from '@/utils/format';
import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

/**
 * UX-R04 — shared presentation layer of the Finance clients section. Presentation only: no financial rule and no
 * calculation lives here (every figure arrives from the authoritative backend services). Scoped to Finance; the
 * ERP-wide Design System V1.0 primitives (Badge, EmptyState, Skeleton, Sheet, ConfirmDialog, Dropdown) are reused as is.
 *
 * Inventory: FinancePageHeader · Amount · MoneyLines · KpiGroup/Kpi · ScopeNote · RegisterToolbar · FilterChips ·
 * FinanceStatus · ContextLinks · Disclosure · RegisterCard · FinanceEmpty · FinanceLoading.
 */

/** Page title + one quiet context line (position date / month / store) + primary actions. Titles equal the navigation label. */
export function FinancePageHeader({ title, context, actions }: { title: ReactNode; context?: ReactNode; actions?: ReactNode }) {
    return <PageHeader title={title} description={context} actions={actions} />;
}

/**
 * One money figure. A missing value (not visible with this member's permissions, or several currencies) is an em dash,
 * NEVER a zero: `formatMoney(null)` would print « 0,00 DH ».
 */
export function Amount({ value, currency, strong = false, tone, className = '' }: { value: number | string | null | undefined; currency?: string | null; strong?: boolean; tone?: 'danger' | 'muted'; className?: string }) {
    const { t } = useI18n();
    const cls = `tabular-nums whitespace-nowrap ${strong ? 'font-semibold text-ink' : ''} ${tone === 'danger' ? 'text-danger' : tone === 'muted' ? 'text-ink-muted' : ''} ${className}`;
    if (value === null || value === undefined || value === '') {
        return (
            <span className={cls} title={t('fin.ui.unavailable')} aria-label={t('fin.ui.unavailable')}>
                —
            </span>
        );
    }
    return <span className={cls} dir="ltr">{formatMoney(value, currency ?? 'MAD')}</span>;
}

export type CurrencyAmount = { currency: string; value: number | string | null };

/** Amounts of several currencies: one line per currency, never added together. Zero lines are kept out of the way. */
export function MoneyLines({ amounts, strong = false, hideZero = true }: { amounts: CurrencyAmount[]; strong?: boolean; hideZero?: boolean }) {
    const shown = amounts.filter((a) => a.value === null || !hideZero || Number(a.value) !== 0);
    if (shown.length === 0) return <Amount value={amounts.length === 0 ? null : 0} currency={amounts[0]?.currency} strong={strong} />;
    return (
        <span className="inline-flex flex-col items-end gap-0.5">
            {shown.map((a) => (
                <Amount key={a.currency} value={a.value} currency={a.currency} strong={strong} />
            ))}
        </span>
    );
}

/** A compact group of headline figures. Not a wall of cards: one bordered strip, hairline separators. */
export function KpiGroup({ children, label }: { children: ReactNode; label: string }) {
    return (
        <dl aria-label={label} className="grid grid-cols-1 divide-y divide-line overflow-hidden rounded-card border border-line bg-surface sm:grid-cols-2 sm:divide-x sm:divide-y-0 lg:grid-cols-4 rtl:sm:divide-x-reverse">
            {children}
        </dl>
    );
}

export function Kpi({ label, children, hint, href, emphasis = false }: { label: string; children: ReactNode; hint?: ReactNode; href?: string; emphasis?: boolean }) {
    const body = (
        <>
            <dt className="text-[13px] font-medium text-ink-muted">{label}</dt>
            <dd className={`mt-1 tabular-nums ${emphasis ? 'text-2xl font-semibold text-ink' : 'text-lg font-semibold text-ink'}`}>{children}</dd>
            {hint && <p className="mt-1 text-xs leading-5 text-ink-muted">{hint}</p>}
        </>
    );
    return href ? (
        <Link href={href} className="block min-w-0 px-4 py-3.5 transition-soft hover:bg-sage focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent">
            {body}
        </Link>
    ) : (
        <div className="min-w-0 px-4 py-3.5">{body}</div>
    );
}

/** Says which population a total covers: the active filter, or every customer. Totals and rows must share one scope. */
export function ScopeNote({ filtered }: { filtered: boolean }) {
    const { t } = useI18n();
    return <p className="text-xs text-ink-muted">{filtered ? t('fin.ui.scopeFiltered') : t('fin.ui.scopeAll')}</p>;
}

export type ActiveFilter = { key: string; label: string; onRemove?: () => void; href?: string };

/** Removable chips for the active filters (customer, bucket, status…). */
export function FilterChips({ filters }: { filters: ActiveFilter[] }) {
    const { t } = useI18n();
    if (filters.length === 0) return null;
    return (
        <ul className="flex flex-wrap items-center gap-2" aria-label={t('fin.ui.activeFilters')}>
            {filters.map((f) => (
                <li key={f.key} className="inline-flex items-center gap-1.5 rounded-full border border-line-strong bg-sage px-2.5 py-1 text-xs font-medium text-ink">
                    <span>{f.label}</span>
                    {f.href ? (
                        <Link href={f.href} preserveScroll aria-label={`${t('fin.ui.clearFilter')}: ${f.label}`} className="text-ink-muted hover:text-ink">
                            ×
                        </Link>
                    ) : (
                        <button type="button" onClick={f.onRemove} aria-label={`${t('fin.ui.clearFilter')}: ${f.label}`} className="text-ink-muted hover:text-ink">
                            ×
                        </button>
                    )}
                </li>
            ))}
        </ul>
    );
}

/** Register toolbar: search + filters on the first row, active chips and the scope note below. Actions stay at the end. */
export function RegisterToolbar({ search, filters, actions, chips, scope }: { search?: ReactNode; filters?: ReactNode; actions?: ReactNode; chips?: ActiveFilter[]; scope?: ReactNode }) {
    return (
        <div className="mb-3 space-y-2">
            <div className="flex flex-wrap items-center gap-2">
                {search && <div className="min-w-[12rem] flex-1 sm:max-w-sm">{search}</div>}
                {filters}
                {actions && <div className="ms-auto flex flex-wrap items-center gap-2">{actions}</div>}
            </div>
            {(chips?.length || scope) && (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <FilterChips filters={chips ?? []} />
                    {scope}
                </div>
            )}
        </div>
    );
}

const STATUS_TONE: Record<string, StatusVariant> = { normal: 'success', watch: 'warning', overdue: 'danger', over_limit: 'danger', blocked: 'danger', due: 'warning', partial: 'warning', done: 'success', none: 'neutral', pending: 'info', cleared: 'success', rejected: 'danger' };

/** A status is always a word (colour is never the only signal). Unknown statuses stay neutral. */
export function FinanceStatus({ status, label }: { status: string; label: string }) {
    return <Badge variant={STATUS_TONE[status] ?? 'neutral'} size="sm">{label}</Badge>;
}

export type ContextLink = { key: string; label: string; href: string; hidden?: boolean };

/** Contextual navigation of a record (customer → its payments, invoices, aging…). Links carry ids, never names. */
export function ContextLinks({ links, label }: { links: ContextLink[]; label: string }) {
    const visible = links.filter((l) => !l.hidden);
    if (visible.length === 0) return null;
    return (
        <nav aria-label={label} className="flex flex-wrap items-center gap-x-1 gap-y-1.5 text-[13px]">
            <span className="me-1 text-ink-muted">{label}</span>
            {visible.map((l) => (
                <Link key={l.key} href={l.href} className="rounded-full border border-line px-2.5 py-1 font-medium text-ink transition-soft hover:bg-sage focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                    {l.label}
                </Link>
            ))}
        </nav>
    );
}

/** Progressive disclosure (native <details>: keyboard, screen reader and no-JS safe). */
export function Disclosure({ summary, children, defaultOpen = false }: { summary?: ReactNode; children: ReactNode; defaultOpen?: boolean }) {
    const { t } = useI18n();
    return (
        <details className="group text-sm" open={defaultOpen}>
            <summary className="inline-flex cursor-pointer list-none items-center gap-1 rounded-md px-1 py-0.5 text-[13px] font-medium text-ink-muted hover:text-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent [&::-webkit-details-marker]:hidden">
                <span aria-hidden="true" className="transition-transform group-open:rotate-90 rtl:-scale-x-100 rtl:group-open:rotate-[-90deg]">▸</span>
                {summary ?? t('fin.ui.details')}
            </summary>
            <div className="mt-2">{children}</div>
        </details>
    );
}

/**
 * Phone layout of a register row: the essential amounts and the primary action are always visible (no horizontal scroll);
 * secondary columns live behind « Détails ».
 */
export function RegisterCard({ title, status, amounts, action, details, href }: { title: ReactNode; status?: ReactNode; amounts: { label: string; value: ReactNode }[]; action?: ReactNode; details?: ReactNode; href?: string }) {
    return (
        <li className="surface-card p-3.5">
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0 text-base font-semibold text-ink">{href ? <Link href={href} className="hover:underline">{title}</Link> : title}</div>
                {status}
            </div>
            <dl className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1.5 text-sm">
                {amounts.map((a) => (
                    <div key={a.label} className="min-w-0">
                        <dt className="text-xs text-ink-muted">{a.label}</dt>
                        <dd className="font-medium text-ink tabular-nums">{a.value}</dd>
                    </div>
                ))}
            </dl>
            {(action || details) && (
                <div className="mt-2.5 flex items-start justify-between gap-2">
                    <div>{details && <Disclosure>{details}</Disclosure>}</div>
                    {action}
                </div>
            )}
        </li>
    );
}

/** Empty register. When a filter is active it offers to remove it (a filtered-empty is not an empty database). */
export function FinanceEmpty({ filtered, title, description, clearHref }: { filtered?: boolean; title?: string; description?: string; clearHref?: string }) {
    const { t } = useI18n();
    return (
        <EmptyState
            compact
            title={title ?? (filtered ? t('fin.ui.noResults') : t('fin.ui.nothingHere'))}
            description={description ?? (filtered ? t('fin.ui.noResultsHint') : undefined)}
            actions={filtered && clearHref ? <Link href={clearHref}><Button variant="outline" size="sm">{t('fin.ui.clearFilter')}</Button></Link> : undefined}
        />
    );
}

export function FinanceLoading({ rows = 6 }: { rows?: number }) {
    const { t } = useI18n();
    return (
        <div role="status" aria-live="polite" aria-label={t('fin.ui.loading')}>
            <SkeletonRows rows={rows} />
        </div>
    );
}
