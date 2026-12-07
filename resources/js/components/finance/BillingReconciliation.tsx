import { useI18n } from '@/i18n';
import { reconciliationGaps } from '@/utils/billingReconciliation';
import { formatMoney } from '@/utils/format';
import { useState } from 'react';

type Side = { count: number; ht: string; tva: string; ttc: string; discount: string; gap: string };
type Net = { ht: string; tva: string; ttc: string; discount: string; gap: string };
type Rate = { rate: string; gross_ht: string; gross_tva: string; gross_ttc: string; credit_ht: string; credit_tva: string; credit_ttc: string; net_ht: string; net_tva: string; net_ttc: string };
export type CurrencyReconciliation = { currency?: string; gross: Side; credit_notes: Side; net: Net; by_rate: Rate[]; lines_gap: { ht: string; tva: string; ttc: string }; lines_gap_sides: { gross: { ht: string; tva: string; ttc: string }; credit_notes: { ht: string; tva: string; ttc: string } } };

export type Reconciliation = CurrencyReconciliation | { by_currency: CurrencyReconciliation[] };

const cell = 'num whitespace-nowrap px-1.5 py-1.5 text-[12px] sm:px-3 sm:text-sm';

/**
 * UX-21 — the compact HT / TVA / TTC reconciliation of the month (replaces the old « Synthèse » tab). Collapsed: one line with the
 * net figures. Expanded: gross invoicing, issued credit notes and net, then the split by VAT rate. All values are the issued documents' own.
 */
export default function BillingReconciliation({ data, ...rest }: { data: Reconciliation; monthText: string; storeText: string; initiallyOpen: boolean }) {
    // One block per document currency: HT / TVA / TTC of different currencies are never added together.
    const reports = 'by_currency' in data ? data.by_currency : [data];

    return <>{reports.map((report) => <ReconciliationBlock key={report.currency ?? 'MAD'} data={report} labelled={reports.length > 1} {...rest} />)}</>;
}

function ReconciliationBlock({ data, labelled, monthText, storeText, initiallyOpen }: { data: CurrencyReconciliation; labelled: boolean; monthText: string; storeText: string; initiallyOpen: boolean }) {
    const { t } = useI18n();
    const code = data.currency ?? 'MAD';
    const [open, setOpen] = useState(initiallyOpen);
    const rows: { key: string; label: string; v: { ht: string; tva: string; ttc: string }; tone?: string; strong?: boolean; sign?: boolean }[] = [
        { key: 'gross', label: t('ux21.rec.gross'), v: data.gross },
        { key: 'credit', label: t('ux21.rec.credits'), v: data.credit_notes, tone: 'text-danger', sign: true },
        { key: 'net', label: t('ux21.rec.net'), v: data.net, strong: true },
    ];
    // A deduction is shown with a minus only when it is not zero: no "-0,00".
    const signed = (value: string) => `${Number(value) > 0 ? '+' : '−'}${formatMoney(String(Math.abs(Number(value))), code)}`;
    const money = (value: string, sign?: boolean) => (sign && Number(value) !== 0 ? `−${formatMoney(value, code)}` : formatMoney(value, code));
    // Every actual discrepancy is listed with its side and measure (see reconciliationGaps).
    const sideLabel = { gross: t('ux21.rec.gross'), credit: t('ux21.rec.credits') };
    const measureLabel = { ht: t('ux21.rec.ht'), tva: t('ux21.rec.tva'), ttc: t('ux21.rec.ttc') };
    const warnings = reconciliationGaps(data).map((g) => {
        const amount = signed(String(g.amount));
        const text = g.kind === 'doc'
            ? t('ux21.rec.gapDoc').replace('{side}', sideLabel[g.side]).replace('{amount}', amount)
            : t('ux21.rec.gapLines').replace('{side}', sideLabel[g.side]).replace('{measure}', measureLabel[g.measure]).replace('{amount}', amount);

        return { id: g.id, text };
    });

    return (
        <section aria-label={t('ux21.rec.title')} className="surface-card mb-4 p-0">
            <button type="button" aria-expanded={open} onClick={() => setOpen((v) => !v)} className="flex w-full cursor-pointer flex-wrap items-center gap-x-5 gap-y-1 px-4 py-2.5 text-start">
                <span className="text-[13px] font-semibold text-ink">{t('ux21.rec.title')}{labelled && ` · ${code}`}</span>
                <span className="text-[12px] text-ink-muted">{monthText} · {storeText} · {t('ux21.rec.docs').replace('{n}', String(data.gross.count)).replace('{m}', String(data.credit_notes.count))}</span>
                <span className="ms-auto flex flex-wrap items-center gap-x-5 gap-y-1 text-[13px]">
                    <span className="text-ink-muted">{t('ux21.rec.ht')} <strong className="num text-ink" dir="ltr">{formatMoney(data.net.ht, code)}</strong></span>
                    <span className="text-ink-muted">{t('ux21.rec.tva')} <strong className="num text-ink" dir="ltr">{formatMoney(data.net.tva, code)}</strong></span>
                    <span className="text-ink-muted">{t('ux21.rec.ttc')} <strong className="num text-ink" dir="ltr">{formatMoney(data.net.ttc, code)}</strong></span>
                    <span className="text-[12px] font-medium text-accent">{open ? t('ux21.rec.hide') : t('ux21.rec.show')}</span>
                </span>
            </button>
            {open && (
                <div className="border-t border-line px-4 pb-3 pt-2">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-[12px] text-ink-muted">
                                    <th className="px-1.5 py-1.5 text-start font-medium sm:px-3" />
                                    <th className="num px-1.5 py-1.5 font-medium sm:px-3">{t('ux21.rec.ht')}</th>
                                    <th className="num px-1.5 py-1.5 font-medium sm:px-3">{t('ux21.rec.tva')}</th>
                                    <th className="num px-1.5 py-1.5 font-medium sm:px-3">{t('ux21.rec.ttc')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.key} className={r.strong ? 'border-t border-line font-semibold' : ''}>
                                        <th className="px-1.5 py-1.5 text-start text-[12px] font-medium text-ink sm:px-3 sm:text-sm">{r.label}</th>
                                        <td className={`${cell} ${r.tone ?? ''}`} dir="ltr">{money(r.v.ht, r.sign)}</td>
                                        <td className={`${cell} ${r.tone ?? ''}`} dir="ltr">{money(r.v.tva, r.sign)}</td>
                                        <td className={`${cell} ${r.tone ?? ''}`} dir="ltr">{money(r.v.ttc, r.sign)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {data.by_rate.length > 0 && (
                        <details className="mt-2" open={initiallyOpen}>
                            <summary className="cursor-pointer select-none text-[13px] font-medium text-ink-muted hover:text-ink">{t('ux21.rec.byRate')}</summary>
                            <div className="mt-1 overflow-x-auto">
                                <table className="w-full min-w-[560px] text-[13px]">
                                    <thead>
                                        <tr className="text-[12px] text-ink-muted">
                                            <th className="px-3 py-1 text-start font-medium">{t('ux21.rec.rate')}</th>
                                            <th className="num px-3 py-1 font-medium">{t('ux21.rec.gross')} {t('ux21.rec.ht')}</th>
                                            <th className="num px-3 py-1 font-medium">{t('ux21.rec.credits')} {t('ux21.rec.ht')}</th>
                                            <th className="num px-3 py-1 font-medium">{t('ux21.rec.net')} {t('ux21.rec.ht')}</th>
                                            <th className="num px-3 py-1 font-medium">{t('ux21.rec.net')} {t('ux21.rec.tva')}</th>
                                            <th className="num px-3 py-1 font-medium">{t('ux21.rec.net')} {t('ux21.rec.ttc')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.by_rate.map((r) => (
                                            <tr key={r.rate}>
                                                <td className="px-3 py-1 font-medium" dir="ltr">{Number(r.rate)} %</td>
                                                <td className="num px-3 py-1" dir="ltr">{formatMoney(r.gross_ht, code)}</td>
                                                <td className="num px-3 py-1 text-danger" dir="ltr">{money(r.credit_ht, true)}</td>
                                                <td className="num px-3 py-1" dir="ltr">{formatMoney(r.net_ht, code)}</td>
                                                <td className="num px-3 py-1" dir="ltr">{formatMoney(r.net_tva, code)}</td>
                                                <td className="num px-3 py-1 font-medium" dir="ltr">{formatMoney(r.net_ttc, code)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    )}
                    {warnings.length > 0 && (
                        <ul className="mt-2 space-y-0.5 text-[12px] text-warning" role="status" data-testid="reconciliation-gaps">
                            {warnings.map((w) => <li key={w.id}>{w.text}</li>)}
                        </ul>
                    )}
                    <p className="mt-2 text-[12px] text-ink-muted">{t('ux21.rec.defn')}</p>
                    <p className="mt-1 text-[12px] font-medium text-ink-muted" data-testid="reconciliation-scope">{monthText} · {storeText}. {t('ux21.rec.scope')}</p>
                </div>
            )}
        </section>
    );
}
