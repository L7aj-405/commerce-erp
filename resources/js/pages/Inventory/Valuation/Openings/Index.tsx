import { ButtonLink } from '@/components/ui/Button';
import PageHeader from '@/components/ui/PageHeader';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import { formatBusinessDate } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';
import { OpeningStatusBadge, type Paginated } from '../shared';

type Row = {
    id: number;
    valuation_number: string;
    status: string;
    cut_off_date: string;
    effective_date: string | null;
    prepared_by: string | null;
    approved_by: string | null;
    lines_count: number;
};
type Props = { rows: Paginated<Row>; can: { declare: boolean } };

export default function OpeningValuationsIndex({ rows, can }: Props) {
    const { t } = useI18n();
    const empty = rows.data.length === 0;
    // New openings start from the worklist, which supplies the article lines.
    const create = can.declare ? <ButtonLink href="/inventory/valuation/unvalued">{t('valuation.opening.new')}</ButtonLink> : undefined;

    return (
        <InventoryLayout wide>
            <Head title={t('valuation.openings.title')} />
            <PageHeader title={t('valuation.openings.title')} description={t('valuation.openings.description')} actions={create} />
            <TableShell
                label={t('valuation.openings.title')}
                state={empty ? 'empty' : 'ready'}
                emptyTitle={t('valuation.openings.empty')}
                emptyDescription={t('valuation.openings.emptyHelp')}
                footer={empty ? undefined : <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />}
            >
                <table className="erp-table min-w-[820px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-2.5">{t('valuation.opening.number')}</th>
                            <th className="px-4 py-2.5">{t('valuation.opening.status')}</th>
                            <th className="px-4 py-2.5">{t('valuation.opening.cutOff')}</th>
                            <th className="px-4 py-2.5">{t('valuation.opening.effective')}</th>
                            <th className="num px-4 py-2.5">{t('valuation.opening.lines')}</th>
                            <th className="px-4 py-2.5">{t('valuation.opening.preparedBy')}</th>
                            <th className="px-4 py-2.5">{t('valuation.opening.approvedBy')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => (
                            <tr key={row.id}>
                                <td className="px-4 py-3">
                                    <Link href={`/inventory/valuation/openings/${row.id}`} className="font-semibold text-ink underline hover:text-accent">
                                        <bdi>{row.valuation_number}</bdi>
                                    </Link>
                                </td>
                                <td className="px-4 py-3">
                                    <OpeningStatusBadge status={row.status} />
                                </td>
                                <td className="px-4 py-3 tabular-nums">{formatBusinessDate(row.cut_off_date)}</td>
                                <td className="px-4 py-3 tabular-nums">{formatBusinessDate(row.effective_date)}</td>
                                <td className="num px-4 py-3">{row.lines_count}</td>
                                <td className="px-4 py-3">{row.prepared_by ?? '—'}</td>
                                <td className="px-4 py-3">{row.approved_by ?? '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>
        </InventoryLayout>
    );
}
