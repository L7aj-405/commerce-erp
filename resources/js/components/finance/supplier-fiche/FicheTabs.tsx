import { Button } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import { DateField, SelectField } from '@/components/ui/form';
import { Badge } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import { formatDate, formatMoney, isMoneyPositive } from '@/utils/format';
import { Link } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import type { Advance, AdvanceAllocation, Aging, Credit, FicheFilters, Statement } from './types';

const th = 'px-4 py-3';
const num = `${th} text-end tabular-nums`;
const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'] as const;

export function StatementTab({ statement, onFilter }: { statement: Statement; onFilter: (filters: FicheFilters) => void }) {
    const { t } = useI18n();
    const [filters, setFilters] = useState({ currency: statement.currency, from: statement.from, to: statement.to });
    const c = statement.currency;
    const submit = (event: FormEvent) => {
        event.preventDefault();
        onFilter(filters);
    };
    const balanceRow = (label: string, value: string) => (
        <tr className="bg-sage font-semibold">
            <td className={th} colSpan={5}>
                {label}
            </td>
            <td className={num}>{formatMoney(value, c)}</td>
        </tr>
    );

    return (
        <div className="space-y-4">
            <form onSubmit={submit} className="surface-card flex flex-wrap items-end gap-3 p-4">
                <SelectField className="w-32" label={t('supplierFiche.currency')} value={filters.currency} onChange={(e) => setFilters({ ...filters, currency: e.target.value })}>
                    {statement.currencies.map((code) => (
                        <option key={code} value={code}>
                            {code}
                        </option>
                    ))}
                </SelectField>
                <DateField label={t('supplierFiche.from')} value={filters.from} max={filters.to} onChange={(from) => setFilters({ ...filters, from })} />
                <DateField label={t('supplierFiche.to')} value={filters.to} min={filters.from} onChange={(to) => setFilters({ ...filters, to })} />
                <Button type="submit" variant="secondary">
                    {t('supplierFiche.apply')}
                </Button>
            </form>
            <p className="text-sm text-ink-muted">{t('supplierFiche.balanceHint')}</p>
            <div className="surface-card overflow-x-auto">
                <table className="erp-table min-w-[760px] text-sm">
                    <thead>
                        <tr>
                            <th className={th}>{t('supplierFiche.col.date')}</th>
                            <th className={th}>{t('supplierFiche.col.operation')}</th>
                            <th className={th}>{t('supplierFiche.col.number')}</th>
                            <th className={`${th} text-end`}>{t('supplierFiche.col.increase')}</th>
                            <th className={`${th} text-end`}>{t('supplierFiche.col.decrease')}</th>
                            <th className={`${th} text-end`}>{t('supplierFiche.col.balance')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {balanceRow(t('supplierFiche.opening'), statement.opening)}
                        {statement.rows.map((row) => (
                            <tr key={`${row.kind}-${row.id}`}>
                                <td className={th}>{formatDate(row.date)}</td>
                                <td className={th}>
                                    {t(`supplierFiche.kind.${row.kind}`)}
                                    <span className="block text-[12.5px] text-ink-muted">
                                        <bdi>{row.label}</bdi>
                                    </span>
                                </td>
                                <td className={th}>
                                    {row.url ? (
                                        <Link href={row.url} className="font-medium text-ink underline hover:text-accent">
                                            <bdi>{row.number}</bdi>
                                        </Link>
                                    ) : (
                                        <bdi>{row.number}</bdi>
                                    )}
                                </td>
                                <td className={num}>{isMoneyPositive(row.debit) ? formatMoney(row.debit, c) : '—'}</td>
                                <td className={num}>{isMoneyPositive(row.credit) ? formatMoney(row.credit, c) : '—'}</td>
                                <td className={num}>{formatMoney(row.balance, c)}</td>
                            </tr>
                        ))}
                        {statement.rows.length === 0 && (
                            <tr>
                                <td className={`${th} text-ink-muted`} colSpan={6}>
                                    {t('supplierFiche.noMovement')}
                                </td>
                            </tr>
                        )}
                        {balanceRow(t('supplierFiche.closing'), statement.closing)}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

export function AgingTab({ aging, onFilter }: { aging: Aging; onFilter: (filters: FicheFilters) => void }) {
    const { t } = useI18n();
    const [asOf, setAsOf] = useState(aging.as_of);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        onFilter({ as_of: asOf });
    };

    return (
        <div className="space-y-4">
            <form onSubmit={submit} className="surface-card flex flex-wrap items-end gap-3 p-4">
                <DateField label={t('supplierFiche.asOf')} value={asOf} onChange={setAsOf} />
                <Button type="submit" variant="secondary">
                    {t('supplierFiche.apply')}
                </Button>
            </form>
            {aging.rows.length === 0 ? (
                <EmptyState title={t('supplierFiche.nothingOpen')} />
            ) : (
                <div className="surface-card overflow-x-auto">
                    <table className="erp-table min-w-[960px] text-sm">
                        <thead>
                            <tr>
                                <th className={th}>{t('supplierFiche.currency')}</th>
                                {BUCKETS.map((bucket) => (
                                    <th key={bucket} className={`${th} text-end`}>
                                        {t(`supplierFiche.bucket.${bucket}`)}
                                    </th>
                                ))}
                                <th className={`${th} text-end`}>{t('supplierFiche.open')}</th>
                                <th className={`${th} text-end`}>{t('supplierFiche.unallocatedAdvances')}</th>
                                <th className={`${th} text-end`}>{t('supplierFiche.unallocatedCredits')}</th>
                                <th className={`${th} text-end`}>{t('supplierFiche.net')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {aging.rows.map((row) => (
                                <tr key={row.currency_code}>
                                    <td className={th}>{row.currency_code}</td>
                                    {BUCKETS.map((bucket) => (
                                        <td key={bucket} className={num}>
                                            {formatMoney(row.buckets[bucket], row.currency_code)}
                                        </td>
                                    ))}
                                    {[row.open, row.advances, row.credits, row.net].map((value, index) => (
                                        <td key={index} className={`${num} font-medium`}>
                                            {formatMoney(value, row.currency_code)}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

export function AdvancesTab({
    rows,
    canPay,
    onAllocate,
    onDeallocate,
}: {
    rows: Advance[];
    canPay: boolean;
    onAllocate: (advance: Advance) => void;
    onDeallocate: (advance: Advance, allocation: AdvanceAllocation) => void;
}) {
    const { t } = useI18n();
    if (rows.length === 0) return <EmptyState title={t('supplierFiche.noAdvances')} />;
    const figure = (label: string, value: string, currency: string) => (
        <div>
            <dt className="text-[13px] text-ink-muted">{label}</dt>
            <dd className="font-semibold text-ink tabular-nums">{formatMoney(value, currency)}</dd>
        </div>
    );

    return (
        <ul className="space-y-3">
            {rows.map((advance) => (
                <li key={advance.id} className="surface-card p-4 text-sm">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-semibold text-ink">
                            <bdi>{advance.number}</bdi>
                        </span>
                        <Badge size="sm" variant={advance.status === 'posted' ? 'success' : 'danger'}>
                            {t(`supplierFiche.status.${advance.status}`)}
                        </Badge>
                        <span className="text-ink-muted">
                            {[formatDate(advance.date), t(`supplierFiche.method.${advance.method}`), advance.store, advance.reference].filter(Boolean).join(' · ')}
                        </span>
                        {canPay && advance.status === 'posted' && isMoneyPositive(advance.available) && (
                            <Button type="button" size="sm" variant="secondary" className="ms-auto" onClick={() => onAllocate(advance)}>
                                {t('supplierFiche.allocate')}
                            </Button>
                        )}
                    </div>
                    <dl className="mt-3 grid gap-3 sm:grid-cols-3">
                        {figure(t('supplierFiche.amount'), advance.amount, advance.currency_code)}
                        {figure(t('supplierFiche.allocated'), advance.allocated, advance.currency_code)}
                        {figure(t('supplierFiche.available'), advance.available, advance.currency_code)}
                    </dl>
                    {advance.allocations.length > 0 && (
                        <ul className="mt-3 divide-y divide-line border-t border-line">
                            {advance.allocations.map((allocation) => (
                                <li key={allocation.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2">
                                    <bdi className="font-medium text-ink">{allocation.obligation_number}</bdi>
                                    <span className="text-ink-muted">
                                        {t('supplierFiche.effectiveDate')} {formatDate(allocation.effective_date)}
                                    </span>
                                    <span className="ms-auto tabular-nums">{formatMoney(allocation.amount, advance.currency_code)}</span>
                                    {canPay && allocation.removable && (
                                        <Button type="button" size="sm" variant="ghost" onClick={() => onDeallocate(advance, allocation)}>
                                            {t('supplierFiche.deallocate')}
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </li>
            ))}
        </ul>
    );
}

export function CreditsTab({ rows }: { rows: Credit[] }) {
    const { t } = useI18n();
    if (rows.length === 0) return <EmptyState title={t('supplierFiche.noCredits')} />;

    return (
        <div className="surface-card overflow-x-auto">
            <table className="erp-table min-w-[760px] text-sm">
                <thead>
                    <tr>
                        <th className={th}>{t('supplierFiche.col.number')}</th>
                        <th className={th}>{t('supplierFiche.col.date')}</th>
                        <th className={th}>{t('supplierFiche.col.status')}</th>
                        <th className={`${th} text-end`}>{t('supplierFiche.amount')}</th>
                        <th className={`${th} text-end`}>{t('supplierFiche.allocated')}</th>
                        <th className={`${th} text-end`}>{t('supplierFiche.available')}</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.id}>
                            <td className={th}>
                                <Link href={`/finance/supplier-credit-notes/${row.id}`} className="font-medium text-ink underline hover:text-accent">
                                    <bdi>{row.internal_number}</bdi>
                                </Link>
                                <span className="block text-[12.5px] text-ink-muted">
                                    <bdi>{row.credit_note_number}</bdi>
                                </span>
                            </td>
                            <td className={th}>{row.date ? formatDate(row.date) : '—'}</td>
                            <td className={th}>
                                <Badge size="sm" variant={row.status === 'approved' ? 'success' : row.status === 'void' ? 'danger' : 'neutral'}>
                                    {t(`supplierCreditNotes.status.${row.status}`)}
                                </Badge>
                            </td>
                            <td className={num}>{formatMoney(row.total_ttc, row.currency_code)}</td>
                            <td className={num}>{formatMoney(row.allocated, row.currency_code)}</td>
                            <td className={num}>{formatMoney(row.available, row.currency_code)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
