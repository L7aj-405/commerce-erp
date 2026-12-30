import { Badge, type StatusVariant } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { formatMoney, formatRoundingDifference } from '@/utils/format';
import { Link } from '@inertiajs/react';

/* PUR-06: display helpers shared by the valuation pages. Amounts are decimal strings; nothing here does float arithmetic. */

export type LinkData = { url: string | null; label: string; active: boolean };
export type Paginated<T> = { data: T[]; links: LinkData[]; from?: number | null; to?: number | null; total?: number };

export const isNonZero = (value: string | null | undefined): boolean => /[1-9]/.test(value ?? '');
export const isPositive = (value: string | null | undefined): boolean => isNonZero(value) && !String(value).startsWith('-');

/** Unit costs and averages keep up to the 4 internal decimals. */
export const formatUnitCost = (value: string, currency: string): string => formatRoundingDifference(value, currency);

export const formatSignedMoney = (value: string, currency: string): string => `${isPositive(value) ? '+' : ''}${formatMoney(value, currency)}`;

/** Unknown cost is never shown as zero. */
export function UnvaluedBadge() {
    const { t } = useI18n();

    return (
        <Badge size="sm" variant="warning">
            {t('valuation.unvalued')}
        </Badge>
    );
}

export function ArticleCell({ product, variant, sku, productId }: { product: string | null; variant: string | null; sku: string | null; productId?: number }) {
    const { t } = useI18n();

    return (
        <div className="min-w-0">
            {productId ? (
                <Link href={`/catalog/products/${productId}`} className="block truncate font-semibold text-ink underline-offset-2 hover:underline">
                    {product ?? '—'}
                </Link>
            ) : (
                <span className="block truncate font-semibold text-ink">{product ?? '—'}</span>
            )}
            <span className="block truncate text-xs text-ink-muted">
                {variant ?? t('inventory.mainVariant')} · <bdi dir="ltr">{sku || '—'}</bdi>
            </span>
        </div>
    );
}

const openingVariants: Record<string, StatusVariant> = { draft: 'neutral', approved: 'success', reversed: 'danger', cancelled: 'neutral' };

export function OpeningStatusBadge({ status }: { status: string }) {
    const { t } = useI18n();

    return <Badge variant={openingVariants[status] ?? 'neutral'}>{t(`valuation.status.${status}` as TranslationKey)}</Badge>;
}
