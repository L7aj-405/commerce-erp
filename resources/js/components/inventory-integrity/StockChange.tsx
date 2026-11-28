import { useI18n } from '@/i18n';
import { formatQuantity } from '@/utils/format';
import type { Stock } from './types';

const rows = ['on_hand', 'reserved', 'available'] as const;

/** Before / after quantities of one record. Changed values are marked in words, not only by weight. */
export default function StockChange({ before, after }: { before: Stock; after: Stock | null }) {
    const { t } = useI18n();
    return (
        <table className="w-full max-w-md text-sm">
            <thead>
                <tr className="text-[12.5px] text-ink-muted">
                    <th scope="col" className="py-1 text-start font-medium">{t('integrity.quantity')}</th>
                    <th scope="col" className="py-1 text-end font-medium">{t('integrity.before')}</th>
                    {after && <th scope="col" className="py-1 text-end font-medium">{t('integrity.after')}</th>}
                </tr>
            </thead>
            <tbody>
                {rows.map((row) => (
                    <tr key={row} className="border-t border-line">
                        <th scope="row" className="py-1 text-start font-normal text-ink-muted">{t(`integrity.stock.${row}`)}</th>
                        <td className="py-1 text-end tabular-nums" dir="ltr">{formatQuantity(before[row])}</td>
                        {after && (
                            <td className={`py-1 text-end tabular-nums ${after[row] === before[row] ? 'text-ink-muted' : 'font-semibold text-ink'}`} dir="ltr">
                                {formatQuantity(after[row])}
                                {after[row] !== before[row] && <span className="sr-only"> {t('integrity.changed')}</span>}
                            </td>
                        )}
                    </tr>
                ))}
            </tbody>
        </table>
    );
}
