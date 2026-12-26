import { SelectField } from '@/components/ui/form';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatQuantity } from '@/utils/format';
import SearchForm from './SearchForm';
import { ArticleName, LineStatusBadge, type CountLine } from './shared';

type Props = {
    lines: Paginated<CountLine>;
    blind: boolean;
    search: string;
    status: string;
    onQuery: (query: Record<string, string>) => void;
};

export default function LinesPanel({ lines, blind, search, status, onQuery }: Props) {
    const { t } = useI18n();
    const statuses = blind ? ['pending', 'counted', 'recount_requested'] : ['pending', 'counted', 'recount_requested', 'approved', 'posted'];
    const quantity = (value: string | null | undefined) => (value === null || value === undefined ? '—' : formatQuantity(value));

    return (
        <div className="space-y-3">
            <SearchForm label={t('counts.search')} initial={search} onSearch={(value) => onQuery({ line_search: value })}>
                <SelectField label={t('counts.lineStatusFilter')} value={status} onChange={(event) => onQuery({ line_status: event.target.value })}>
                    <option value="">{t('counts.all')}</option>
                    {statuses.map((value) => (
                        <option key={value} value={value}>
                            {t(`counts.lineStatus.${value}` as TranslationKey)}
                        </option>
                    ))}
                </SelectField>
            </SearchForm>
            <TableShell
                label={t('counts.tab.lines')}
                state={lines.data.length === 0 ? 'empty' : 'ready'}
                emptyTitle={t('counts.lines.empty')}
                emptyDescription={t('counts.lines.emptyHelp')}
                footer={lines.data.length === 0 ? undefined : <TablePager links={lines.links} from={lines.from} to={lines.to} total={lines.total} />}
            >
                <table className={`erp-table text-sm ${blind ? 'min-w-[560px]' : 'min-w-[900px]'}`}>
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('inventory.product')}</th>
                            <th className="px-4 py-2.5">{t('counts.line.status')}</th>
                            {!blind && (
                                <>
                                    <th className="num px-4 py-2.5">{t('counts.line.snapshot')}</th>
                                    <th className="num px-4 py-2.5">{t('counts.line.reserved')}</th>
                                    <th className="num px-4 py-2.5">{t('counts.line.inTransit')}</th>
                                    <th className="num px-4 py-2.5">{t('counts.line.quarantine')}</th>
                                    <th className="num px-4 py-2.5">{t('counts.line.counted')}</th>
                                </>
                            )}
                            <th className="num px-4 py-2.5">{t('counts.line.own')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {lines.data.map((line) => (
                            <tr key={line.id}>
                                <td className="max-w-72 px-4 py-3">
                                    <ArticleName line={line} />
                                    {line.added_during_count && <span className="text-xs text-warning">{t('counts.line.added')}</span>}
                                </td>
                                <td className="px-4 py-3">
                                    <LineStatusBadge status={line.status} />
                                    {line.round > 1 && <span className="ms-2 text-xs text-ink-muted">{t('counts.line.round').replace('{round}', String(line.round))}</span>}
                                </td>
                                {!blind && (
                                    <>
                                        <td className="num px-4 py-3 tabular-nums">{quantity(line.snapshot_on_hand)}</td>
                                        <td className="num px-4 py-3 tabular-nums">{quantity(line.snapshot_reserved)}</td>
                                        <td className="num px-4 py-3 tabular-nums">{quantity(line.snapshot_in_transit)}</td>
                                        <td className="num px-4 py-3 tabular-nums">{quantity(line.snapshot_quarantine)}</td>
                                        <td className="num px-4 py-3 tabular-nums">{quantity(line.counted_quantity)}</td>
                                    </>
                                )}
                                <td className="num px-4 py-3 tabular-nums">{quantity(line.own_quantity)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </div>
    );
}
