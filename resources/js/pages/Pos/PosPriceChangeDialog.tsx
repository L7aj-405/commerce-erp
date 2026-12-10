import { Money } from '@/components/pos/primitives';
import { Alert } from '@/components/ui/Alert';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { useI18n } from '@/i18n';
import type { PriceChange } from './types';

type Props = {
    change: PriceChange | null;
    currencyCode: string;
    onAcknowledge: () => void;
};

/**
 * A promotion started or ended between adding the articles and paying. The cart has already been
 * re-priced by the server; the seller must acknowledge the new amount before anything is charged.
 * Deliberately not dismissible by Escape/backdrop: acknowledging is the only way forward.
 */
export default function PosPriceChangeDialog({ change, currencyCode, onAcknowledge }: Props) {
    const { t } = useI18n();
    const reason = (key: PriceChange['changes'][number]['reason']) => t(`pos.priceChange.reason.${key}`);

    return (
        <Dialog
            open={change !== null}
            onClose={() => undefined}
            dismissible={false}
            size="sm"
            title={t('pos.priceChange.title')}
            description={t('pos.priceChange.help')}
            footer={
                <Button type="button" onClick={onAcknowledge} className="w-full">
                    {t('pos.priceChange.acknowledge')}
                </Button>
            }
        >
            {change && (
                <div className="space-y-3 text-sm">
                    <Alert tone="warning" className="px-3 py-2">
                        <dl className="space-y-1 tabular-nums">
                            <div className="flex justify-between gap-3">
                                <dt className="text-ink-muted">{t('pos.priceChange.previousTotal')}</dt>
                                <dd className="line-through">
                                    <Money value={change.previous_total} currency={currencyCode} />
                                </dd>
                            </div>
                            <div className="flex justify-between gap-3 font-semibold">
                                <dt>{t('pos.priceChange.newTotal')}</dt>
                                <dd>
                                    <Money value={change.new_total} currency={currencyCode} />
                                </dd>
                            </div>
                        </dl>
                    </Alert>
                    <ul className="space-y-1.5">
                        {change.changes.map((line, index) => (
                            <li key={line.line_id ?? `bonus-${index}`} className="rounded-lg border border-line px-3 py-2">
                                <p className="font-medium text-ink">{line.description}</p>
                                <p className="text-[12px] text-ink-muted">
                                    {reason(line.reason)}
                                    {line.previous_promotion ? ` — ${line.previous_promotion}` : ''}
                                    {line.new_promotion ? ` → ${line.new_promotion}` : ''}
                                </p>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </Dialog>
    );
}
