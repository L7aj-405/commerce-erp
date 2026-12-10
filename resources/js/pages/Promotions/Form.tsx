import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import CatalogLayout from '@/layouts/CatalogLayout';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import type { PromotionSummary } from './Index';
import PromotionPreviewDialog from './PromotionPreviewDialog';

type TargetKey = 'product' | 'variant' | 'category' | 'brand' | 'store';
type Targets = Record<TargetKey, number[]>;
type Tier = { min_quantity: string; type: 'percentage' | 'fixed_amount' | 'fixed_price'; value: string };
type Appearance = {
    public_title: string;
    announcement_text: string;
    badge_text: string;
    filter_label: string;
    background_color: string;
    text_color: string;
    show_announcement_bar: boolean;
    show_badge: boolean;
    show_original_price: boolean;
    show_filter: boolean;
};
type Option = { id: number; name: string };
type Detail = PromotionSummary & {
    status: string;
    channels: string[];
    tiers: Array<{ min_quantity: number; type: Tier['type']; value: string }>;
    min_purchase?: string | null;
    allows_manual_discount?: boolean;
    bonus: { buy_quantity: number; get_quantity: number; bonus_variant_id: number | null; bonus_mode: 'auto' | 'confirm'; bonus_label: string | null } | null;
    include: Targets;
    exclude: Targets;
    target_labels: { product: Record<string, string>; variant: Record<string, string> };
    appearance: Partial<Appearance>;
};
type Props = {
    promotion: Detail | null;
    options: { categories: Option[]; brands: Option[]; stores: Option[] };
    can: { manage: boolean; activate: boolean };
};

const emptyTargets = (): Targets => ({ product: [], variant: [], category: [], brand: [], store: [] });
const CHANNELS = ['manual', 'pos', 'ecommerce'] as const;
const field = 'control-input mt-1.5';
const select = 'control-select mt-1.5';
const label = 'block text-[13px] font-medium text-ink';

/** ISO (UTC) -> value of <input type="datetime-local"> in the browser's local time. */
function toLocalInput(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function Section({ title, hint, children }: { title: string; hint?: string; children: React.ReactNode }) {
    return (
        <section className="surface-card space-y-4 p-5">
            <div>
                <h2 className="text-[15px] font-semibold text-ink">{title}</h2>
                {hint && <p className="mt-0.5 text-[13px] text-ink-muted">{hint}</p>}
            </div>
            {children}
        </section>
    );
}

/** Typeahead over the tenant-scoped search endpoint (products / variants). */
function SearchPicker({ type, selected, labels, onChange, onLabel, placeholder }: {
    type: 'product' | 'variant';
    selected: number[];
    labels: Record<string, string>;
    onChange: (ids: number[]) => void;
    onLabel: (id: number, text: string) => void;
    placeholder: string;
}) {
    const [term, setTerm] = useState('');
    const [results, setResults] = useState<Array<{ id: number; label: string }>>([]);
    async function run(value: string) {
        setTerm(value);
        if (value.trim().length < 2) return setResults([]);
        const response = await fetch(`/promotions/search?type=${type}&q=${encodeURIComponent(value.trim())}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (response.ok) setResults((await response.json()).data);
    }
    return (
        <div>
            <input value={term} onChange={(event) => void run(event.target.value)} placeholder={placeholder} aria-label={placeholder} className={field} />
            {results.length > 0 && (
                <ul className="mt-1 max-h-40 overflow-auto rounded-lg border border-line bg-surface text-[13px]">
                    {results.filter((row) => !selected.includes(row.id)).map((row) => (
                        <li key={row.id}>
                            <button
                                type="button"
                                className="w-full px-3 py-1.5 text-start hover:bg-sage"
                                onClick={() => {
                                    onLabel(row.id, row.label);
                                    onChange([...selected, row.id]);
                                    setTerm('');
                                    setResults([]);
                                }}
                            >
                                {row.label}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <div className="mt-2 flex flex-wrap gap-1.5">
                {selected.map((id) => (
                    <span key={id} className="inline-flex items-center gap-1 rounded-full bg-sage px-2 py-0.5 text-[12px] text-ink">
                        {labels[String(id)] ?? `#${id}`}
                        <button type="button" aria-label="×" onClick={() => onChange(selected.filter((x) => x !== id))} className="text-ink-muted hover:text-danger">
                            ×
                        </button>
                    </span>
                ))}
            </div>
        </div>
    );
}

function CheckList({ options, selected, onChange, title }: { options: Option[]; selected: number[]; onChange: (ids: number[]) => void; title: string }) {
    if (options.length === 0) return null;
    return (
        <fieldset>
            <legend className={label}>{title}</legend>
            <div className="mt-1.5 flex max-h-36 flex-wrap gap-x-4 gap-y-1.5 overflow-auto rounded-lg border border-line p-2.5">
                {options.map((option) => (
                    <label key={option.id} className="inline-flex items-center gap-1.5 text-[13px]">
                        <input
                            type="checkbox"
                            checked={selected.includes(option.id)}
                            onChange={(event) => onChange(event.target.checked ? [...selected, option.id] : selected.filter((id) => id !== option.id))}
                        />
                        {option.name}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

export default function PromotionForm({ promotion, options, can }: Props) {
    const { t } = useI18n();
    const tt = t as (key: string) => string;
    const [labels, setLabels] = useState<{ product: Record<string, string>; variant: Record<string, string> }>(() => {
        const base = promotion?.target_labels ?? { product: {}, variant: {} };
        const bonus = promotion?.bonus;

        return bonus?.bonus_variant_id && bonus.bonus_label ? { ...base, variant: { ...base.variant, [bonus.bonus_variant_id]: bonus.bonus_label } } : base;
    });
    const [previewing, setPreviewing] = useState(false);
    const form = useForm({
        name: promotion?.name ?? '',
        type: (promotion?.type ?? 'percentage') as PromotionSummary['type'],
        value: promotion?.value ? String(Number(promotion.value)) : '',
        amount_basis: (promotion?.amount_basis ?? 'ttc') as 'ttc' | 'ht',
        conflict_mode: promotion?.conflict_mode ?? 'exclude_existing',
        applies_to_all: promotion?.applies_to_all ?? true,
        channels: promotion?.channels ?? ([] as string[]),
        starts_at: toLocalInput(promotion?.starts_at ?? null),
        ends_at: toLocalInput(promotion?.ends_at ?? null),
        tiers: (promotion?.tiers ?? []).map((tier) => ({ ...tier, min_quantity: String(tier.min_quantity), value: String(Number(tier.value)) })) as Tier[],
        // Buy X get Y: "buy N, get M free" — the free article is the one bought unless another is picked.
        buy_quantity: String(promotion?.bonus?.buy_quantity ?? 2),
        get_quantity: String(promotion?.bonus?.get_quantity ?? 1),
        bonus_variant_id: (promotion?.bonus?.bonus_variant_id ?? null) as number | null,
        bonus_mode: (promotion?.bonus?.bonus_mode ?? 'auto') as 'auto' | 'confirm',
        // Basket campaigns: minimum purchase (TTC). Any campaign: may a seller add a manual discount on top?
        min_purchase: promotion?.min_purchase ? String(Number(promotion.min_purchase)) : '',
        allows_manual_discount: promotion?.allows_manual_discount ?? true,
        include: promotion?.include ?? emptyTargets(),
        exclude: promotion?.exclude ?? emptyTargets(),
        appearance: {
            public_title: '',
            announcement_text: '',
            badge_text: '',
            filter_label: '',
            background_color: '',
            text_color: '',
            show_announcement_bar: true,
            show_badge: true,
            show_original_price: true,
            show_filter: false,
            ...(promotion?.appearance ?? {}),
        } as Appearance,
    });
    const { data, setData } = form;
    const setAppearance = <K extends keyof Appearance>(key: K, value: Appearance[K]) => setData('appearance', { ...data.appearance, [key]: value });
    const setTargets = (kind: 'include' | 'exclude', key: TargetKey, ids: number[]) => setData(kind, { ...data[kind], [key]: ids });
    const isTier = data.type === 'quantity_tier';
    const isBonus = data.type === 'buy_x_get_y';
    const isCart = data.type === 'cart_percentage' || data.type === 'cart_fixed';
    const isPercent = data.type === 'percentage' || data.type === 'cart_percentage';
    const saved = promotion !== null && !form.isDirty;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((payload) => ({
            ...payload,
            starts_at: payload.starts_at || null,
            ends_at: payload.ends_at || null,
            value: isTier || isBonus ? null : payload.value,
            min_purchase: isCart ? payload.min_purchase || '0' : null,
            tiers: isTier ? payload.tiers : [],
            buy_quantity: isBonus ? payload.buy_quantity : null,
            get_quantity: isBonus ? payload.get_quantity : null,
            bonus_variant_id: isBonus ? payload.bonus_variant_id : null,
            bonus_mode: isBonus ? payload.bonus_mode : null,
            channels: payload.channels,
            appearance: {
                ...payload.appearance,
                background_color: payload.appearance.background_color || null,
                text_color: payload.appearance.text_color || null,
            },
        }));
        if (promotion) form.patch(`/promotions/${promotion.id}`, { preserveScroll: true });
        else form.post('/promotions');
    }

    const err = (key: string) => (form.errors as Record<string, string | undefined>)[key];
    const bg = data.appearance.background_color || '#c8343a';
    const fg = data.appearance.text_color || '#ffffff';
    const announcement = data.appearance.announcement_text || data.appearance.public_title || data.name || t('promo.form.previewName');
    const badge = data.appearance.badge_text || (isBonus ? `${Number(data.buy_quantity) || 0}+${Number(data.get_quantity) || 0}` : isPercent && data.value ? `-${Number(data.value)}%` : t('promo.form.previewBadge'));
    const exampleBefore = 100;
    const exampleAfter = data.type === 'percentage' ? exampleBefore * (1 - Math.min(Number(data.value) || 0, 100) / 100) : data.type === 'fixed_amount' ? Math.max(exampleBefore - (Number(data.value) || 0), 0) : data.type === 'fixed_price' ? Number(data.value) || exampleBefore : exampleBefore;

    return (
        <CatalogLayout>
            <Head title={promotion ? promotion.name : t('promo.new')} />
            <PageHeader
                title={promotion ? promotion.name : t('promo.new')}
                description={t('promo.form.description')}
                actions={<ButtonLink href="/promotions" variant="secondary">{t('promo.form.back')}</ButtonLink>}
            />

            {Object.keys(form.errors).length > 0 && (
                <Alert tone="danger" className="mb-4">
                    <p className="font-medium">{t('promo.form.errorsTitle')}</p>
                    <ul className="mt-1 list-disc ps-5 text-[13px]">
                        {Object.values(form.errors).map((message, index) => (
                            <li key={index}>{message}</li>
                        ))}
                    </ul>
                </Alert>
            )}
            {promotion?.lifecycle === 'active' && <Alert tone="warning" className="mb-4">{t('promo.form.editingLive')}</Alert>}

            <div className="grid gap-6 xl:grid-cols-[1fr_22rem]">
                <form onSubmit={submit} className="space-y-5">
                    <Section title={t('promo.form.discount')}>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <label className={label}>
                                {t('promo.form.name')}
                                <input value={data.name} onChange={(event) => setData('name', event.target.value)} className={field} maxLength={160} required />
                                {err('name') && <span className="text-[12px] text-danger">{err('name')}</span>}
                            </label>
                            <label className={label}>
                                {t('promo.form.type')}
                                <select value={data.type} onChange={(event) => { const next = event.target.value as PromotionSummary['type']; setData((current) => ({ ...current, type: next, conflict_mode: (next === 'cart_percentage' || next === 'cart_fixed') && current.conflict_mode === 'best_offer' ? 'exclude_existing' : current.conflict_mode })); }} className={select}>
                                    {(['percentage', 'fixed_amount', 'fixed_price', 'quantity_tier', 'buy_x_get_y', 'cart_percentage', 'cart_fixed'] as const).map((type) => (
                                        <option key={type} value={type}>{tt(`promo.type.${type}`)}</option>
                                    ))}
                                </select>
                            </label>
                            {isBonus && (
                                <div className="grid gap-3 sm:col-span-2 sm:grid-cols-2">
                                    <label className={label}>
                                        {t('promo.form.buyQty')}
                                        <input value={data.buy_quantity} onChange={(event) => setData('buy_quantity', event.target.value)} inputMode="numeric" dir="ltr" className={field} required />
                                        {err('buy_quantity') && <span className="text-[12px] text-danger">{err('buy_quantity')}</span>}
                                    </label>
                                    <label className={label}>
                                        {t('promo.form.getQty')}
                                        <input value={data.get_quantity} onChange={(event) => setData('get_quantity', event.target.value)} inputMode="numeric" dir="ltr" className={field} required />
                                        {err('get_quantity') && <span className="text-[12px] text-danger">{err('get_quantity')}</span>}
                                    </label>
                                    <div className={`${label} sm:col-span-2`}>
                                        {t('promo.form.bonusArticle')}
                                        <SearchPicker
                                            type="variant"
                                            selected={data.bonus_variant_id ? [data.bonus_variant_id] : []}
                                            labels={labels.variant}
                                            placeholder={t('promo.form.bonusArticleHelp')}
                                            onChange={(ids) => setData('bonus_variant_id', ids.length ? ids[ids.length - 1] : null)}
                                            onLabel={(id, text) => setLabels((l) => ({ ...l, variant: { ...l.variant, [id]: text } }))}
                                        />
                                        {err('bonus_variant_id') && <span className="text-[12px] text-danger">{err('bonus_variant_id')}</span>}
                                    </div>
                                    <label className={`${label} sm:col-span-2`}>
                                        {t('promo.form.bonusMode')}
                                        <select value={data.bonus_mode} onChange={(event) => setData('bonus_mode', event.target.value as 'auto' | 'confirm')} className={select}>
                                            <option value="auto">{t('promo.form.bonusAuto')}</option>
                                            <option value="confirm">{t('promo.form.bonusConfirm')}</option>
                                        </select>
                                    </label>
                                </div>
                            )}
                            {!isTier && !isBonus && (
                                <>
                                    <label className={label}>
                                        {isPercent ? t('promo.form.percent') : data.type === 'fixed_price' ? t('promo.form.newPrice') : t('promo.form.amount')}
                                        <input value={data.value} onChange={(event) => setData('value', event.target.value)} inputMode="decimal" dir="ltr" className={field} required />
                                        {err('value') && <span className="text-[12px] text-danger">{err('value')}</span>}
                                    </label>
                                    {!isPercent && (
                                        <label className={label}>
                                            {t('promo.form.basis')}
                                            <select value={data.amount_basis} onChange={(event) => setData('amount_basis', event.target.value as 'ttc' | 'ht')} className={select}>
                                                <option value="ttc">{t('promo.form.basisTtc')}</option>
                                                <option value="ht">{t('promo.form.basisHt')}</option>
                                            </select>
                                        </label>
                                    )}
                                </>
                            )}
                        </div>
                        {isTier && (
                            <div className="space-y-2">
                                {data.tiers.map((tier, index) => (
                                    <div key={index} className="grid grid-cols-[6rem_1fr_6rem_auto] items-end gap-2" dir="ltr">
                                        <label className={label}>{t('promo.form.minQty')}<input value={tier.min_quantity} onChange={(event) => setData('tiers', data.tiers.map((x, i) => (i === index ? { ...x, min_quantity: event.target.value } : x)))} inputMode="numeric" className={field} /></label>
                                        <label className={label}>{t('promo.form.type')}
                                            <select value={tier.type} onChange={(event) => setData('tiers', data.tiers.map((x, i) => (i === index ? { ...x, type: event.target.value as Tier['type'] } : x)))} className={select}>
                                                {(['percentage', 'fixed_amount', 'fixed_price'] as const).map((type) => <option key={type} value={type}>{tt(`promo.type.${type}`)}</option>)}
                                            </select>
                                        </label>
                                        <label className={label}>{t('promo.form.value')}<input value={tier.value} onChange={(event) => setData('tiers', data.tiers.map((x, i) => (i === index ? { ...x, value: event.target.value } : x)))} inputMode="decimal" className={field} /></label>
                                        <Button type="button" variant="ghost" size="sm" onClick={() => setData('tiers', data.tiers.filter((_, i) => i !== index))}>×</Button>
                                    </div>
                                ))}
                                {err('tiers') && <span className="text-[12px] text-danger">{err('tiers')}</span>}
                                <Button type="button" variant="secondary" size="sm" onClick={() => setData('tiers', [...data.tiers, { min_quantity: '', type: 'percentage', value: '' }])}>{t('promo.form.addTier')}</Button>
                            </div>
                        )}
                    </Section>

                    <Section title={t('promo.form.targeting')} hint={t('promo.form.targetingHint')}>
                        <label className="inline-flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={data.applies_to_all} onChange={(event) => setData('applies_to_all', event.target.checked)} />
                            {t('promo.allCatalogue')}
                        </label>
                        {err('targets') && <Alert tone="danger">{err('targets')}</Alert>}
                        {!data.applies_to_all && (
                            <div className="space-y-4">
                                <CheckList title={t('promo.form.categories')} options={options.categories} selected={data.include.category} onChange={(ids) => setTargets('include', 'category', ids)} />
                                <CheckList title={t('promo.form.brands')} options={options.brands} selected={data.include.brand} onChange={(ids) => setTargets('include', 'brand', ids)} />
                                <div>
                                    <p className={label}>{t('promo.form.products')}</p>
                                    <SearchPicker type="product" selected={data.include.product} labels={labels.product} placeholder={t('promo.form.searchProduct')} onChange={(ids) => setTargets('include', 'product', ids)} onLabel={(id, text) => setLabels((l) => ({ ...l, product: { ...l.product, [id]: text } }))} />
                                </div>
                                <div>
                                    <p className={label}>{t('promo.form.variants')}</p>
                                    <SearchPicker type="variant" selected={data.include.variant} labels={labels.variant} placeholder={t('promo.form.searchVariant')} onChange={(ids) => setTargets('include', 'variant', ids)} onLabel={(id, text) => setLabels((l) => ({ ...l, variant: { ...l.variant, [id]: text } }))} />
                                </div>
                            </div>
                        )}
                        <CheckList title={t('promo.form.stores')} options={options.stores} selected={data.include.store} onChange={(ids) => setTargets('include', 'store', ids)} />
                        <details className="rounded-lg border border-line p-3" open={Object.values(data.exclude).some((ids) => ids.length > 0)}>
                            <summary className="cursor-pointer text-[13px] font-medium text-ink">{t('promo.form.exclusions')}</summary>
                            <div className="mt-3 space-y-4">
                                <CheckList title={t('promo.form.categories')} options={options.categories} selected={data.exclude.category} onChange={(ids) => setTargets('exclude', 'category', ids)} />
                                <CheckList title={t('promo.form.brands')} options={options.brands} selected={data.exclude.brand} onChange={(ids) => setTargets('exclude', 'brand', ids)} />
                                <SearchPicker type="product" selected={data.exclude.product} labels={labels.product} placeholder={t('promo.form.searchProduct')} onChange={(ids) => setTargets('exclude', 'product', ids)} onLabel={(id, text) => setLabels((l) => ({ ...l, product: { ...l.product, [id]: text } }))} />
                                <SearchPicker type="variant" selected={data.exclude.variant} labels={labels.variant} placeholder={t('promo.form.searchVariant')} onChange={(ids) => setTargets('exclude', 'variant', ids)} onLabel={(id, text) => setLabels((l) => ({ ...l, variant: { ...l.variant, [id]: text } }))} />
                            </div>
                        </details>
                    </Section>

                    <Section title={t('promo.form.schedule')} hint={t('promo.form.priorityHint')}>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <label className={label}>{t('promo.form.startsAt')}<input type="datetime-local" value={data.starts_at} onChange={(event) => setData('starts_at', event.target.value)} className={field} /></label>
                            <label className={label}>{t('promo.form.endsAt')}<input type="datetime-local" value={data.ends_at} onChange={(event) => setData('ends_at', event.target.value)} className={field} />
                                {err('ends_at') && <span className="text-[12px] text-danger">{err('ends_at')}</span>}
                            </label>
                        </div>
                        {isCart && (
                            <label className={label}>
                                {t('promo.form.minPurchase')}
                                <input value={data.min_purchase} onChange={(event) => setData('min_purchase', event.target.value)} inputMode="decimal" dir="ltr" className={field} placeholder="0" />
                                <span className="mt-1 block text-[12px] font-normal text-ink-muted">{t('promo.form.minPurchaseHelp')}</span>
                                {err('min_purchase') && <span className="text-[12px] text-danger">{err('min_purchase')}</span>}
                            </label>
                        )}
                        <label className="flex items-start gap-2 text-sm text-ink">
                            <input type="checkbox" checked={data.allows_manual_discount} onChange={(event) => setData('allows_manual_discount', event.target.checked)} className="mt-0.5" />
                            <span>{t('promo.form.allowManual')}<span className="block text-[12px] text-ink-muted">{t('promo.form.allowManualHelp')}</span></span>
                        </label>
                        <label className={label}>
                            {t('promo.form.conflictMode')}
                            <select value={data.conflict_mode} onChange={(event) => setData('conflict_mode', event.target.value)} className={select}>
                                {(isCart ? (['exclude_existing', 'cumulative'] as const) : (['exclude_existing', 'cumulative', 'best_offer'] as const)).map((mode) => <option key={mode} value={mode}>{tt(`promo.mode.${mode}.label`)}</option>)}
                            </select>
                            <span className="mt-1 block text-[12px] font-normal text-ink-muted">{tt(`promo.mode.${data.conflict_mode}.effect`)}</span>
                        </label>
                        <fieldset>
                            <legend className={label}>{t('promo.form.channels')}</legend>
                            <div className="mt-1.5 flex flex-wrap gap-4">
                                {CHANNELS.map((channel) => (
                                    <label key={channel} className="inline-flex items-center gap-1.5 text-[13px]">
                                        <input type="checkbox" checked={data.channels.includes(channel)} onChange={(event) => setData('channels', event.target.checked ? [...data.channels, channel] : data.channels.filter((c) => c !== channel))} />
                                        {tt(`promo.channel.${channel}`)}
                                    </label>
                                ))}
                            </div>
                            <p className="mt-1 text-[12px] text-ink-muted">{t('promo.form.channelsHint')}</p>
                        </fieldset>
                    </Section>

                    <Section title={t('promo.form.appearance')}>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {(['public_title', 'announcement_text', 'badge_text', 'filter_label'] as const).map((key) => (
                                <label key={key} className={label}>
                                    {tt(`promo.form.${key}`)}
                                    <input value={data.appearance[key]} onChange={(event) => setAppearance(key, event.target.value)} dir="auto" className={field} maxLength={key === 'badge_text' ? 24 : key === 'filter_label' ? 60 : key === 'announcement_text' ? 160 : 120} />
                                </label>
                            ))}
                            {(['background_color', 'text_color'] as const).map((key) => (
                                <label key={key} className={label}>
                                    {tt(`promo.form.${key}`)}
                                    <span className="mt-1.5 flex items-center gap-2">
                                        <input type="color" value={data.appearance[key] || (key === 'background_color' ? '#c8343a' : '#ffffff')} onChange={(event) => setAppearance(key, event.target.value)} className="h-10 w-14 cursor-pointer rounded border border-line" aria-label={tt(`promo.form.${key}`)} />
                                        <input value={data.appearance[key]} onChange={(event) => setAppearance(key, event.target.value)} placeholder="#rrggbb" dir="ltr" className="control-input" />
                                    </span>
                                    {err(`appearance.${key}`) && <span className="text-[12px] text-danger">{err(`appearance.${key}`)}</span>}
                                </label>
                            ))}
                        </div>
                        <div className="grid gap-2 sm:grid-cols-2">
                            {(['show_announcement_bar', 'show_badge', 'show_original_price', 'show_filter'] as const).map((key) => (
                                <label key={key} className="inline-flex items-center gap-2 text-[13px]">
                                    <input type="checkbox" checked={data.appearance[key]} onChange={(event) => setAppearance(key, event.target.checked)} />
                                    {tt(`promo.form.${key}`)}
                                </label>
                            ))}
                        </div>
                    </Section>

                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="submit" loading={form.processing}>{t('promo.form.save')}</Button>
                        {promotion && can.activate && (promotion.lifecycle === 'draft' || promotion.lifecycle === 'paused') && (
                            <Button type="button" variant="outline" onClick={() => setPreviewing(true)}>{t('promo.form.previewAndActivate')}</Button>
                        )}
                        {promotion && <Button type="button" variant="ghost" onClick={() => setPreviewing(true)}>{t('promo.form.viewImpact')}</Button>}
                    </div>
                </form>

                <aside aria-label={t('promo.form.livePreview')} className="xl:sticky xl:top-4 xl:self-start">
                    <div className="surface-card space-y-4 p-5">
                        <h2 className="text-[15px] font-semibold text-ink">{t('promo.form.livePreview')}</h2>
                        {data.appearance.show_announcement_bar && (
                            <div className="flex flex-wrap gap-2">
                                <span dir="auto" className="inline-flex h-8 items-center gap-1.5 rounded-full px-3 text-[12.5px] font-medium" style={{ backgroundColor: bg, color: fg }}>
                                    {announcement}
                                    <span className="rounded-full bg-black/10 px-1.5 text-[11px]">12</span>
                                </span>
                            </div>
                        )}
                        <div className="relative w-44 rounded-xl border border-line bg-surface p-2">
                            {data.appearance.show_badge && (
                                <span dir="ltr" className="absolute start-3 top-3 rounded-full px-2 py-0.5 text-[11px] font-semibold" style={{ backgroundColor: bg, color: fg }}>{badge}</span>
                            )}
                            <div className="grid h-24 place-items-center rounded-lg bg-raised text-ink-faint">{t('promo.form.previewProduct')}</div>
                            <p className="mt-2 text-[13px] font-medium text-ink">{t('promo.form.previewName')}</p>
                            <p className="text-sm" dir="ltr">
                                <span className="font-semibold text-danger">{exampleAfter.toLocaleString('fr-FR', { minimumFractionDigits: 2 })}</span>{' '}
                                {data.appearance.show_original_price && <span className="text-[12px] text-ink-faint line-through">{exampleBefore.toFixed(2)}</span>}
                            </p>
                        </div>
                        {data.appearance.show_filter && (
                            <p className="rounded-lg border border-line px-3 py-1.5 text-[13px]" dir="auto">○ {data.appearance.filter_label || data.appearance.public_title || data.name || t('promo.form.previewName')}</p>
                        )}
                        <p className="text-[12px] text-ink-muted">{t('promo.form.previewNote')}</p>
                    </div>
                </aside>
            </div>

            <PromotionPreviewDialog promotion={previewing && promotion ? { id: promotion.id, name: promotion.name } : null} canActivate={can.activate && promotion !== null && ['draft', 'paused'].includes(promotion.lifecycle)} saved={saved} onClose={() => setPreviewing(false)} />
        </CatalogLayout>
    );
}
