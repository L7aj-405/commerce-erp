import { Money } from '@/components/pos/primitives';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useI18n } from '@/i18n';
import type { AdditionalDiscountConfirmation } from './types';

type Props = {
    confirmation: AdditionalDiscountConfirmation | null;
    currencyCode: string;
    busy?: boolean;
    onConfirm: () => void;
    onCancel: () => void;
};

/**
 * The seller asked for a manual discount on an article that already benefits from a promotion.
 * Shown ONLY for that case (never when a promotional article is merely added): it states the original
 * price, the promotion in force, the extra discount asked and the resulting price, and the extra
 * discount is applied only if the seller confirms. The server re-checks permission and stacking rules.
 */
export default function PosAdditionalDiscountDialog({ confirmation, currencyCode, busy = false, onConfirm, onCancel }: Props) {
    const { t } = useI18n();
    const extra = confirmation?.additional_discount;

    return (
        <Dialog
            open={confirmation !== null}
            onClose={onCancel}
            size="sm"
            title={t('pos.extraDiscount.title')}
            description={confirmation?.message ?? t('pos.extraDiscount.question')}
            footer={
                <div className="flex w-full gap-2">
                    <Button type="button" variant="secondary" onClick={onCancel} className="flex-1" disabled={busy}>
                        {t('pos.extraDiscount.cancel')}
                    </Button>
                    <Button type="button" onClick={onConfirm} className="flex-1" disabled={busy} data-testid="pos-extra-discount-confirm">
                        {t('pos.extraDiscount.confirm')}
                    </Button>
                </div>
            }
        >
            {confirmation && extra && (
                <div className="space-y-3 text-sm" data-testid="pos-extra-discount">
                    <p className="font-medium text-ink">{confirmation.product}</p>
                    <dl className="space-y-1 tabular-nums">
                        <div className="flex justify-between gap-3">
                            <dt className="text-ink-muted">{t('pos.extraDiscount.original')}</dt>
                            <dd><Money value={confirmation.original_unit_price_incl_tax} currency={currencyCode} /></dd>
                        </div>
                        {confirmation.existing_promotions.map((promotion) => (
                            <div key={promotion.name} className="flex justify-between gap-3">
                                <dt className="text-ink-muted">{t('pos.extraDiscount.existing')}</dt>
                                <dd dir="auto" className="text-success">{promotion.name}</dd>
                            </div>
                        ))}
                        <div className="flex justify-between gap-3">
                            <dt className="text-ink-muted">{t('pos.extraDiscount.requested')}</dt>
                            <dd dir="ltr">{extra.type === 'percentage' ? `${Number(extra.value)} %` : <Money value={extra.value} currency={currencyCode} />}</dd>
                        </div>
                        <div className="flex justify-between gap-3">
                            <dt className="text-ink-muted">{t('pos.extraDiscount.totalDiscount')}</dt>
                            <dd className="text-success">- <Money value={confirmation.total_discount_excl_tax} currency={currencyCode} /></dd>
                        </div>
                    </dl>
                    <Alert tone="info" className="px-3 py-2">
                        <div className="flex justify-between gap-3 font-semibold tabular-nums">
                            <span>{t('pos.extraDiscount.final')}</span>
                            <span><Money value={confirmation.final_unit_price_incl_tax} currency={currencyCode} /></span>
                        </div>
                    </Alert>
                </div>
            )}
        </Dialog>
    );
}
