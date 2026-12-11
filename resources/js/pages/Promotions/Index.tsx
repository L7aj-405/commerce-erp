import { Button, ButtonLink } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { Badge, type StatusVariant } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import CatalogLayout from '@/layouts/CatalogLayout';
import { Head, router } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import PromotionPreviewDialog from './PromotionPreviewDialog';

export type PromotionSummary = {
    id: number;
    name: string;
    type: 'percentage' | 'fixed_amount' | 'fixed_price' | 'quantity_tier' | 'buy_x_get_y' | 'cart_percentage' | 'cart_fixed';
    value: string | null;
    amount_basis: 'ttc' | 'ht';
    lifecycle: 'draft' | 'scheduled' | 'active' | 'expired' | 'paused' | 'archived';
    conflict_mode: string;
    applies_to_all: boolean;
    target_count: number;
    exclusion_count: number;
    starts_at: string | null;
    ends_at: string | null;
    badge_text: string | null;
    background_color: string | null;
    text_color: string | null;
};

type Props = {
    promotions: PromotionSummary[];
    filters: { q: string; lifecycle: string };
    can: { manage: boolean; activate: boolean };
};

const LIFECYCLES = ['draft', 'scheduled', 'active', 'expired', 'paused', 'archived'] as const;
const TONES: Record<PromotionSummary['lifecycle'], StatusVariant> = {
    draft: 'neutral',
    scheduled: 'info',
    active: 'success',
    expired: 'warning',
    paused: 'warning',
    archived: 'neutral',
};

export function formatValue(p: Pick<PromotionSummary, 'type' | 'value' | 'amount_basis'>, t: (key: never) => string): string {
    if (p.type === 'quantity_tier' || p.type === 'buy_x_get_y') return (t as (k: string) => string)(`promo.type.${p.type}`);
    const n = Number(p.value ?? 0).toLocaleString('fr-FR', { maximumFractionDigits: 4 });
    return p.type === 'percentage' || p.type === 'cart_percentage' ? `${n} %` : `${n} ${p.amount_basis.toUpperCase()}`;
}

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' }) : '';
}

export default function PromotionsIndex({ promotions, filters, can }: Props) {
    const { t } = useI18n();
    const tt = t as (key: string) => string;
    const [query, setQuery] = useState(filters.q);
    const [previewing, setPreviewing] = useState<PromotionSummary | null>(null);

    function apply(next: Partial<Props['filters']>) {
        router.get('/promotions', { q: next.q ?? query, lifecycle: next.lifecycle ?? filters.lifecycle }, { preserveState: true, replace: true });
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        apply({ q: query });
    }
    const act = (id: number, action: 'duplicate' | 'pause' | 'archive') => router.post(`/promotions/${id}/${action}`, {}, { preserveScroll: true });

    return (
        <CatalogLayout>
            <Head title={t('promo.title')} />
            <PageHeader
                title={t('promo.title')}
                description={t('promo.description')}
                actions={can.manage && <ButtonLink href="/promotions/create">{t('promo.new')}</ButtonLink>}
            />

            <form onSubmit={submit} className="mb-4 flex flex-wrap items-center gap-2" role="search">
                <input
                    type="search"
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder={t('promo.search')}
                    aria-label={t('promo.search')}
                    className="control-input min-w-64 flex-1"
                />
                <select
                    value={filters.lifecycle}
                    onChange={(event) => apply({ lifecycle: event.target.value })}
                    aria-label={t('promo.filterState')}
                    className="control-select w-auto"
                >
                    <option value="">{t('promo.allStates')}</option>
                    {LIFECYCLES.map((state) => (
                        <option key={state} value={state}>
                            {tt(`promo.lifecycle.${state}`)}
                        </option>
                    ))}
                </select>
                <Button type="submit" variant="secondary">
                    {t('promo.searchButton')}
                </Button>
            </form>

            {promotions.length === 0 ? (
                <EmptyState title={t('promo.empty')} description={can.manage ? t('promo.emptyHelp') : undefined} />
            ) : (
                <section className="overflow-x-auto surface-card">
                    <table className="erp-table w-full min-w-[820px] text-start text-sm">
                        <thead className="bg-raised text-[13px] font-medium text-ink-muted">
                            <tr>
                                <th className="px-4 py-2.5">{t('promo.col.name')}</th>
                                <th className="px-4 py-2.5">{t('promo.col.discount')}</th>
                                <th className="px-4 py-2.5">{t('promo.col.targets')}</th>
                                <th className="px-4 py-2.5">{t('promo.col.period')}</th>
                                <th className="px-4 py-2.5">{t('promo.col.state')}</th>
                                <th className="px-4 py-2.5" />
                            </tr>
                        </thead>
                        <tbody>
                            {promotions.map((p) => (
                                <tr key={p.id} className="border-t border-line align-top">
                                    <td className="px-4 py-3">
                                        <p className="font-medium text-ink">{p.name}</p>
                                        {p.badge_text && (
                                            <span
                                                dir="auto"
                                                className="mt-1 inline-flex rounded-full bg-danger-soft px-2 py-0.5 text-[11px] font-semibold text-danger"
                                                style={p.background_color ? { backgroundColor: p.background_color, color: p.text_color ?? '#ffffff' } : undefined}
                                            >
                                                {p.badge_text}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-ink-muted" dir="ltr">
                                        <span className="block text-ink">{formatValue(p, t as never)}</span>
                                        <span className="text-[12px]">{tt(`promo.type.${p.type}`)}</span>
                                    </td>
                                    <td className="px-4 py-3 text-[13px] text-ink-muted">
                                        {p.applies_to_all ? t('promo.allCatalogue') : tt('promo.targetsCount').replace('{count}', String(p.target_count))}
                                        {p.exclusion_count > 0 && <span> · {tt('promo.exclusionsCount').replace('{count}', String(p.exclusion_count))}</span>}
                                    </td>
                                    <td className="px-4 py-3 text-[13px] text-ink-muted">
                                        {p.starts_at ? formatDate(p.starts_at) : t('promo.immediately')}
                                        <br />→ {p.ends_at ? formatDate(p.ends_at) : t('promo.noEnd')}
                                    </td>
                                    <td className="px-4 py-3">
                                        <Badge variant={TONES[p.lifecycle]}>{tt(`promo.lifecycle.${p.lifecycle}`)}</Badge>
                                    </td>
                                    <td className="px-4 py-3">
                                        <div className="flex flex-wrap justify-end gap-1.5">
                                            {can.manage && p.lifecycle !== 'archived' && (
                                                <ButtonLink href={`/promotions/${p.id}/edit`} variant="secondary" size="sm">
                                                    {t('promo.action.edit')}
                                                </ButtonLink>
                                            )}
                                            {can.activate && (p.lifecycle === 'draft' || p.lifecycle === 'paused') && (
                                                <Button size="sm" onClick={() => setPreviewing(p)}>
                                                    {t('promo.action.activate')}
                                                </Button>
                                            )}
                                            {can.activate && (p.lifecycle === 'active' || p.lifecycle === 'scheduled') && (
                                                <Button size="sm" variant="secondary" onClick={() => act(p.id, 'pause')}>
                                                    {t('promo.action.pause')}
                                                </Button>
                                            )}
                                            {can.manage && (
                                                <Button size="sm" variant="ghost" onClick={() => act(p.id, 'duplicate')}>
                                                    {t('promo.action.duplicate')}
                                                </Button>
                                            )}
                                            {can.manage && p.lifecycle !== 'archived' && (
                                                <Button size="sm" variant="ghost" onClick={() => act(p.id, 'archive')}>
                                                    {t('promo.action.archive')}
                                                </Button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            )}

            <PromotionPreviewDialog promotion={previewing} canActivate={can.activate} onClose={() => setPreviewing(null)} />
        </CatalogLayout>
    );
}
