import { useI18n } from '@/i18n';

/** The server's laid-out workbook: the same rows, order and totals as the downloaded file. */
export type SheetPreview = {
    mode: 'professional' | 'simple' | 'raw';
    title: string | null;
    identity: { name: string | null; lines: string[] };
    logo: string | null;
    accent: string;
    facts: [string, string][];
    columns: { label: string; width: number; numeric: boolean }[];
    rows: { kind: string; cells: string[] }[];
    notes: string[];
    records: number;
    truncated: boolean;
    shown: number;
    body_rows: number;
};

const letter = (index: number): string => (index >= 26 ? letter(Math.floor(index / 26) - 1) : '') + String.fromCharCode(65 + (index % 26));

/** A spreadsheet is paper-like: it keeps a white sheet in both themes, as the file opens. */
export default function SpreadsheetPreview({ sheet }: { sheet: SheetPreview }) {
    const { t } = useI18n();
    const pro = sheet.mode === 'professional';

    return (
        <>
            {sheet.truncated && (
                <p className="text-[13px] text-ink-muted">{t('xs.truncated').replace('{shown}', String(sheet.shown)).replace('{total}', String(sheet.body_rows))}</p>
            )}
            <div dir="ltr" className="min-h-0 flex-1 overflow-auto rounded-field border border-line bg-[#ffffff] text-[12px] text-neutral-900">
                {sheet.mode !== 'raw' && (
                    <div className="space-y-0.5 p-3">
                        {sheet.logo && <img src={sheet.logo} alt="" className="mb-2 max-h-12 max-w-44" />}
                        {sheet.identity.name && <p className="text-sm font-bold">{sheet.identity.name}</p>}
                        {sheet.identity.lines.map((line) => (
                            <p key={line} className="text-[11px] text-neutral-600">{line}</p>
                        ))}
                        <p className="text-[13px] font-bold" style={pro ? { color: sheet.accent } : undefined}>{sheet.title}</p>
                        {sheet.facts.map(([name, value]) => (
                            <p key={name} className="text-[11px] text-neutral-600">{name} : {value}</p>
                        ))}
                    </div>
                )}
                <table className="table-fixed border-collapse">
                    <thead>
                        <tr aria-hidden="true">
                            <th className="w-10 border border-neutral-300 bg-neutral-100" />
                            {sheet.columns.map((column, index) => (
                                <th key={column.label} style={{ width: `${column.width}ch`, minWidth: `${column.width}ch` }} className="border border-neutral-300 bg-neutral-100 font-normal text-neutral-500">
                                    {letter(index)}
                                </th>
                            ))}
                        </tr>
                        <tr>
                            <td className="border border-neutral-300 bg-neutral-100 text-center text-neutral-500">1</td>
                            {sheet.columns.map((column) => (
                                <th key={column.label} scope="col" style={pro ? { background: sheet.accent, color: '#fff' } : undefined} className={`border border-neutral-300 px-1.5 py-1 ${column.numeric ? 'text-right' : 'text-left'} ${sheet.mode === 'raw' ? 'font-normal' : 'font-bold'}`}>
                                    {column.label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {sheet.rows.map((row, index) => (
                            <tr key={index} className={row.kind === 'row' || row.kind === 'line' || sheet.mode === 'raw' ? '' : pro ? 'bg-[#e9ede5] font-bold' : 'font-bold'}>
                                <td className="border border-neutral-300 bg-neutral-100 text-center text-neutral-500">{index + 2}</td>
                                {row.cells.map((cell, position) => (
                                    <td key={position} className={`border border-neutral-300 px-1.5 py-0.5 align-top break-words ${sheet.columns[position].numeric ? 'text-right tabular-nums' : ''}`}>
                                        <bdi>{cell}</bdi>
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
                {sheet.notes.map((note) => (
                    <p key={note} className="p-3 text-[11px] text-neutral-500">{note}</p>
                ))}
            </div>
        </>
    );
}
