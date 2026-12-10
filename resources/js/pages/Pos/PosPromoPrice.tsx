import { Money } from '@/components/pos/primitives';
import { useI18n } from '@/i18n';
import type { ProductResult } from './types';

/** "-20%" label, or null when the product has no promotion to show. */
function promoPercent(product: ProductResult): string | null {
    const promo = product.imported_promotion;
    if (!promo) return null;
    const percent = Math.round(Number(promo.discount_percent));
    return percent > 0 ? `-${percent}%` : null;
}

/** Promotion badge. Rendered top-start on a card; stock badges stay top-end. */
export function PromoBadge({ product, className = '' }: { product: ProductResult; className?: string }) {
    const { t } = useI18n();
    const percent = promoPercent(product);
    if (!percent) return null;

    return (
        // dir="ltr": a signed percentage must read "-20%" in Arabic too (bidi would flip it to "20%-").
        <span
            dir="ltr"
            className={`inline-flex items-center gap-1 rounded-full border border-danger/30 bg-danger-soft px-2 py-0.5 text-[11.5px] leading-4 font-semibold text-danger ${className}`}
            title={t('pos.promo.badge')}
        >
            {percent}
        </span>
    );
}

/** The original price, struck through. Nothing when there is no promotion. */
export function OriginalPrice({ product, className = '' }: { product: ProductResult; className?: string }) {
    const { t } = useI18n();
    const promo = product.imported_promotion;
    if (!promo) return null;

    return (
        <span className={`text-ink-faint line-through tabular-nums ${className}`} title={t('pos.promo.originalPrice')}>
            <span className="sr-only">{t('pos.promo.originalPrice')}: </span>
            <Money value={promo.regular_price_incl_tax} />
        </span>
    );
}
