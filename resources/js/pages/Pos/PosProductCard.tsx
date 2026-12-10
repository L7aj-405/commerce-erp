import ProductImage from '@/components/catalog/ProductImage';
import SandboxStockBadge from '@/components/SandboxStockBadge';
import { Money, Quantity } from '@/components/pos/primitives';
import type { PosCardSize } from '@/components/pos/usePosPreferences';
import { Spinner } from '@/components/ui/Spinner';
import { useI18n } from '@/i18n';
import { hasPromotion, OriginalPrice, PromoBadge, sellingPriceInclTax } from './PosPromoPrice';
import type { ProductResult } from './types';

type Props = {
    product: ProductResult;
    onAdd: (product: ProductResult) => void;
    /** This card's product is being added to the cart right now. */
    pending?: boolean;
    /** Show a brief success pulse (just added). */
    added?: boolean;
    size?: PosCardSize;
    showImage?: boolean;
    showLocalStock?: boolean;
    showCompanyStock?: boolean;
};

const sizeConfig: Record<PosCardSize, { pad: string; aspect: string; name: string; price: string }> = {
    compact: { pad: 'p-2', aspect: 'aspect-square', name: 'text-[13px]', price: 'text-sm' },
    normal: { pad: 'p-2.5', aspect: 'aspect-[4/3]', name: 'text-sm', price: 'text-[15px]' },
    large: { pad: 'p-3', aspect: 'aspect-[5/4]', name: 'text-[15px]', price: 'text-base' },
};

export default function PosProductCard({ product, onAdd, pending = false, added = false, size = 'normal', showImage = true, showLocalStock = true, showCompanyStock = true }: Props) {
    const { t } = useI18n();
    const local = Number(product.stock.available);
    const total = Number(product.stock.total_available);
    const taxMissing = product.tax_config_missing === true;
    // Zero company stock is no longer a blocker — the item can be sold as a
    // supplier special order. Only a missing tax config still prevents selling.
    const sellable = !taxMissing;
    const backorder = total <= 0;
    const remote = local < 1 && total > 0;
    const low = total > 0 && total <= 1;
    const c = sizeConfig[size];

    return (
        <button
            type="button"
            onClick={() => sellable && !pending && onAdd(product)}
            disabled={!sellable || pending}
            aria-busy={pending || undefined}
            title={taxMissing ? t('pos.taxMissing') : undefined}
            className={`group relative flex h-full flex-col rounded-card border bg-surface ${c.pad} text-start transition-soft hover:shadow-card focus-visible:outline-2 disabled:cursor-not-allowed ${
                added ? 'border-success ring-2 ring-success/25' : 'border-line hover:border-line-strong'
            } ${!sellable && !pending ? 'opacity-55' : ''}`}
        >
            {/* Pending / added overlay — scoped to THIS card only */}
            {(pending || added) && (
                <span className="absolute inset-0 z-20 grid place-items-center rounded-card bg-surface/70">
                    {pending ? (
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-surface px-2.5 py-1 text-[12px] font-medium text-ink-muted shadow-card">
                            <Spinner size="xs" /> {t('pos.adding')}
                        </span>
                    ) : (
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-success-soft px-2.5 py-1 text-[12px] font-semibold text-success shadow-card">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" aria-hidden="true"><path d="m5 13 4 4L19 7" /></svg>
                            {t('pos.added')}
                        </span>
                    )}
                </span>
            )}

            {(taxMissing || remote || low || backorder) && (
                <span
                    className={`absolute end-2 top-2 z-10 rounded-full border px-2 py-0.5 text-[11.5px] leading-4 font-semibold ${
                        taxMissing
                            ? 'border-danger/30 bg-danger-soft text-danger'
                            : backorder || remote
                              ? 'border-warning/35 bg-warning-soft text-warning'
                              : 'border-line-strong bg-sage text-ink-muted'
                    }`}
                >
                    {taxMissing ? t('pos.taxUnknown') : backorder ? t('pos.backorder') : remote ? t('pos.internal') : t('pos.last')}
                </span>
            )}

            {/* Promotion badge: top-start. Stock / tax badges own top-end, so they never overlap. */}
            <PromoBadge product={product} className="absolute start-2 top-2 z-10" />
            {!hasPromotion(product) && product.bonus_offer && product.bonus_offer.show_badge && (
                <span
                    dir="auto"
                    className="absolute start-2 top-2 z-10 rounded-full bg-danger px-2 py-0.5 text-[11.5px] leading-4 font-semibold text-white"
                    style={{
                        ...(product.bonus_offer.background_color ? { backgroundColor: product.bonus_offer.background_color } : {}),
                        ...(product.bonus_offer.text_color ? { color: product.bonus_offer.text_color } : {}),
                    }}
                    title={product.bonus_offer.name}
                >
                    {product.bonus_offer.badge_text ?? `${product.bonus_offer.buy_quantity}+${product.bonus_offer.get_quantity}`}
                </span>
            )}

            {showImage && (
                <div className={`${c.aspect} overflow-hidden rounded-field bg-raised`}>
                    <ProductImage name={product.product_name} imageUrl={product.image_url} className="h-full w-full p-1.5" roundedClassName="rounded-none" />
                </div>
            )}

            <div className={`flex flex-1 flex-col ${showImage ? 'mt-2' : ''}`}>
                <p className={`line-clamp-2 font-semibold text-ink ${c.name}`}>{product.product_name}</p>
                {size !== 'compact' && product.variant_name && <p className="text-[12px] text-ink-muted">{product.variant_name}</p>}
                <p className={`mt-1 flex flex-wrap items-baseline gap-x-1.5 font-semibold tabular-nums ${hasPromotion(product) ? 'text-danger' : 'text-ink'} ${c.price}`}>
                    <span><Money value={sellingPriceInclTax(product)} /> <span className="text-[11px] font-medium text-ink-muted">{t('pos.vatIncluded')}</span></span>
                    <OriginalPrice product={product} className="text-[12px] font-normal" />
                </p>
                {(showLocalStock || showCompanyStock) && (
                    <p className={`mt-0.5 text-[12px] leading-4 ${backorder ? 'font-medium text-warning' : 'text-ink-muted'}`}>
                        {backorder ? (
                            t('pos.companyBackorder')
                        ) : (
                            <>
                                {showLocalStock && <><Quantity value={product.stock.available} /> {t('pos.here')}<SandboxStockBadge inline /></>}
                                {showLocalStock && showCompanyStock && ' · '}
                                {showCompanyStock && <><Quantity value={product.stock.total_available} /> {t('pos.companyShort')}</>}
                            </>
                        )}
                    </p>
                )}
            </div>
        </button>
    );
}
