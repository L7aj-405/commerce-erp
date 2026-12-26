import { TablePager, TableShell } from '@/components/ui/TableShell';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import type { Column } from './shared';

/** One wide data table; narrow screens scroll it horizontally inside the shell, never the page. */
export default function HistoryTable<R>({ label, rows, columns, rowKey, busy, emptyTitle, emptyDescription }: {
    label: string;
    rows: Paginated<R>;
    columns: Column<R>[];
    rowKey: (row: R) => string;
    busy: boolean;
    emptyTitle: string;
    emptyDescription?: string;
}) {
    const empty = rows.data.length === 0;

    return (
        <TableShell
            label={label}
            busy={busy}
            state={empty ? 'empty' : 'ready'}
            emptyTitle={emptyTitle}
            emptyDescription={emptyDescription}
            footer={empty ? undefined : <TablePager links={rows.links} from={rows.from} to={rows.to} total={rows.total} />}
        >
            <table className="erp-table min-w-max text-sm">
                <thead>
                    <tr>
                        {columns.map((column) => (
                            <th key={column.label} className={`px-4 py-2.5 ${column.numeric ? 'num' : ''}`}>
                                {column.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.data.map((row) => (
                        <tr key={rowKey(row)}>
                            {columns.map((column) => (
                                <td key={column.label} className={`px-4 py-3 ${column.numeric ? 'num whitespace-nowrap' : 'max-w-72'}`}>
                                    {column.render(row)}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </TableShell>
    );
}
