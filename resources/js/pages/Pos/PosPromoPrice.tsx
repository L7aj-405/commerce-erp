import { Money } from '@/components/pos/primitives';
import { useI18n } from '@/i18n';
import type { CSSProperties } from 'react';
import type { ProductResult } from './types';

/** The unit price the customer pays: the live campaign price when one applies, else the catalogue price. */
export function sellingPriceInclTax(product: ProductResult): string {
    return product.promotion?.price_incl_tax ?? product.unit_price_incl_tax;
}

/** The original (struck-through) price, or null when nothing should be crossed out. */
export function originalPriceInclTax(product: ProductResult): string | null {
    if (product.promotion) return product.promotion.show_original_price ? product.promotion.original_price_incl_tax : null;

    return product.imported_promotion?.regular_price_incl_tax ?? null;
}

export function hasPromotion(product: ProductResult): boolean {
    return Boolean(product.promotion || product.imported_promotion);
}

function percentLabel(raw: string | undefined): string | null {
    const percent = Math.round(Number(raw));

    return percent > 0 ? `-${percent}%` : null;
}

/** Badge text + optional custom colours for this product's promotion. */
function badgeFor(product: ProductResult): { label: string; style?: CSSProperties } | null {
    const campaign = product.promotion;
    if (campaign) {
        if (!campaign.show_badge) return null;
        const label = campaign.badge_text?.trim() || percentLabel(campaign.discount_percent);
        if (!label) return null;
        const style: CSSProperties = {};
        if (campaign.background_color) style.backgroundColor = campaign.background_color;
        if (campaign.text_color) style.color = campaign.text_color;
        if (campaign.background_color) style.borderColor = campaign.background_color;

        return { label, style: Object.keys(style).length ? style : undefined };
    }
    const label = percentLabel(product.imported_promotion?.discount_percent);

    return label ? { label } : null;
}

/** Promotion badge. Rendered top-start on a card; stock badges stay top-end. */
export function PromoBadge({ product, className = '' }: { product: ProductResult; className?: string }) {
    const { t } = useI18n();
    const badge = badgeFor(product);
    if (!badge) return null;

    return (
        // dir="ltr": a signed percentage must read "-20%" in Arabic too (bidi would flip it to "20%-").
        <span
            dir="ltr"
            style={badge.style}
            className={`inline-flex max-w-[70%] items-center gap-1 truncate rounded-full border px-2 py-0.5 text-[11.5px] leading-4 font-semibold ${badge.style ? '' : 'border-danger/30 bg-danger-soft text-danger'} ${className}`}
            title={product.promotion?.name ?? t('pos.promo.badge')}
        >
            {badge.label}
        </span>
    );
}

/** The original price, struck through. Nothing when there is no promotion. */
export function OriginalPrice({ product, className = '' }: { product: ProductResult; className?: string }) {
    const { t } = useI18n();
    const original = originalPriceInclTax(product);
    if (!original) return null;

    return (
        <span className={`text-ink-faint line-through tabular-nums ${className}`} title={t('pos.promo.originalPrice')}>
            <span className="sr-only">{t('pos.promo.originalPrice')}: </span>
            <Money value={original} />
        </span>
    );
}
