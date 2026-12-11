import { NumericInput } from '@/components/pos/primitives';
import { useI18n } from '@/i18n';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { Option, PosCampaign } from './types';

export type CatalogueFilters = {
    brandId: number | null;
    categoryId: number | null;
    availability: 'all' | 'in_stock' | 'out_of_stock';
    priceMin: string;
    priceMax: string;
    /** 'all' = every product on a live promotion; a number = one campaign's eligible products. */
    promotion: number | 'all' | null;
};

export const emptyFilters: CatalogueFilters = {
    brandId: null,
    categoryId: null,
    availability: 'all',
    priceMin: '',
    priceMax: '',
    promotion: null,
};

export function filtersActive(filters: CatalogueFilters): boolean {
    return (
        filters.promotion !== null ||
        filters.brandId !== null ||
        filters.categoryId !== null ||
        filters.availability !== 'all' ||
        filters.priceMin !== '' ||
        filters.priceMax !== ''
    );
}

type Props = {
    brands: Option[];
    categories: Option[];
    value: CatalogueFilters;
    onChange: (next: CatalogueFilters) => void;
    /** Live campaigns; the "Promotions" group only exists while at least one is live. */
    campaigns?: PosCampaign[];
    /** `sheet` drops the fixed sidebar width/border for use inside a mobile bottom sheet. */
    variant?: 'sidebar' | 'sheet';
};

function Group({ title, defaultOpen = true, children }: { title: string; defaultOpen?: boolean; children: ReactNode }) {
    const { direction } = useI18n();
    const [open, setOpen] = useState(defaultOpen);

    return (
        <div className="border-b border-line last:border-b-0">
            <button
                type="button"
                onClick={() => setOpen((value) => !value)}
                className="flex w-full items-center justify-between py-2.5 text-[13px] font-semibold text-ink"
                aria-expanded={open}
            >
                {title}
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className={`directional-icon text-ink-faint transition-transform ${open ? '' : direction === 'rtl' ? 'rotate-90' : '-rotate-90'}`}>
                    <path d="m6 9 6 6 6-6" />
                </svg>
            </button>
            {open && <div className="pb-3">{children}</div>}
        </div>
    );
}

function OptionRow({ active, label, onClick }: { active: boolean; label: string; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={`flex w-full items-center gap-2 rounded-field px-2 py-1.5 text-start text-[13px] transition-soft ${
                active ? 'bg-sage font-medium text-ink' : 'text-ink-muted hover:bg-sage/60 hover:text-ink'
            }`}
        >
            <span className={`grid size-3.5 shrink-0 place-items-center rounded-full border ${active ? 'border-primary bg-primary' : 'border-line-strong'}`}>
                {active && <span className="size-1.5 rounded-full bg-primary-fg" />}
            </span>
            <span className="truncate">{label}</span>
        </button>
    );
}

export default function PosFilters({ brands, categories, value, onChange, campaigns = [], variant = 'sidebar' }: Props) {
    const { t } = useI18n();
    const set = (patch: Partial<CatalogueFilters>) => onChange({ ...value, ...patch });
    const isSheet = variant === 'sheet';

    return (
        <aside className={isSheet ? 'flex h-full w-full flex-col' : 'flex h-full w-56 shrink-0 flex-col rounded-card border border-line bg-surface'}>
            {!isSheet && (
                <div className="flex items-center justify-between border-b border-line px-3.5 py-3">
                    <h2 className="text-sm font-semibold text-ink">{t('pos.filters')}</h2>
                    {filtersActive(value) && (
                        <button type="button" onClick={() => onChange(emptyFilters)} className="text-[12px] font-medium text-ink-muted transition-soft hover:text-ink">
                            {t('pos.reset')}
                        </button>
                    )}
                </div>
            )}
            {isSheet && filtersActive(value) && (
                <div className="flex justify-end px-4 pt-3 rtl:justify-start">
                    <button type="button" onClick={() => onChange(emptyFilters)} className="text-[12px] font-medium text-ink-muted transition-soft hover:text-ink">
                        {t('pos.reset')}
                    </button>
                </div>
            )}

            <div className={`min-h-0 flex-1 overflow-y-auto ${isSheet ? 'px-4' : 'px-3.5'}`}>
                {campaigns.length > 0 && (
                    <Group title={t('pos.promo.group')}>
                        <div className="space-y-0.5">
                            <OptionRow active={value.promotion === 'all'} label={t('pos.promo.filterAll')} onClick={() => set({ promotion: value.promotion === 'all' ? null : 'all' })} />
                            {campaigns.filter((campaign) => campaign.show_filter).map((campaign) => (
                                <OptionRow
                                    key={campaign.id}
                                    active={value.promotion === campaign.id}
                                    label={campaign.filter_label?.trim() || campaign.public_title?.trim() || campaign.name}
                                    onClick={() => set({ promotion: value.promotion === campaign.id ? null : campaign.id })}
                                />
                            ))}
                        </div>
                    </Group>
                )}

                <Group title={t('pos.availability')}>
                    <div className="space-y-0.5">
                        <OptionRow active={value.availability === 'all'} label={t('pos.allProducts')} onClick={() => set({ availability: 'all' })} /><OptionRow active={value.availability === 'in_stock'} label={t('pos.inStockCompany')} onClick={() => set({ availability: 'in_stock' })} /><OptionRow active={value.availability === 'out_of_stock'} label={t('pos.outOfStock')} onClick={() => set({ availability: 'out_of_stock' })} />
                    </div>
                </Group>

                <Group title={t('pos.price')}>
                    <div className="flex items-center gap-2">
                        <NumericInput
                            value={value.priceMin}
                            onValueChange={(next) => set({ priceMin: next })}
                            placeholder="Min"
                            className="h-9 w-full rounded-field border border-line-strong bg-surface px-2.5 text-[13px] outline-none focus:border-primary"
                        />
                        <span className="text-ink-faint">–</span>
                        <NumericInput
                            value={value.priceMax}
                            onValueChange={(next) => set({ priceMax: next })}
                            placeholder="Max"
                            className="h-9 w-full rounded-field border border-line-strong bg-surface px-2.5 text-[13px] outline-none focus:border-primary"
                        />
                    </div>
                </Group>

                {categories.length > 0 && (
                    <Group title={t('pos.category')}>
                        <div className="max-h-52 space-y-0.5 overflow-y-auto">
                            <OptionRow active={value.categoryId === null} label={t('pos.all')} onClick={() => set({ categoryId: null })} />
                            {categories.map((category) => (
                                <OptionRow
                                    key={category.id}
                                    active={value.categoryId === category.id}
                                    label={category.name}
                                    onClick={() => set({ categoryId: value.categoryId === category.id ? null : category.id })}
                                />
                            ))}
                        </div>
                    </Group>
                )}

                {brands.length > 0 && (
                    <Group title={t('pos.brand')}>
                        <div className="max-h-52 space-y-0.5 overflow-y-auto">
                            <OptionRow active={value.brandId === null} label={t('pos.all')} onClick={() => set({ brandId: null })} />
                            {brands.map((brand) => (
                                <OptionRow
                                    key={brand.id}
                                    active={value.brandId === brand.id}
                                    label={brand.name}
                                    onClick={() => set({ brandId: value.brandId === brand.id ? null : brand.id })}
                                />
                            ))}
                        </div>
                    </Group>
                )}
            </div>
        </aside>
    );
}
