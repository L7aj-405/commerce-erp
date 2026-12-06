import { useI18n } from '@/i18n';
import { formatMoney } from '@/utils/format';
import { useState } from 'react';

type Side = { count: number; ht: string; tva: string; ttc: string; discount: string; gap: string };
type Net = { ht: string; tva: string; ttc: string; discount: string; gap: string };
type Rate = { rate: string; gross_ht: string; gross_tva: string; gross_ttc: string; credit_ht: string; credit_tva: string; credit_ttc: string; net_ht: string; net_tva: string; net_ttc: string };
export type Reconciliation = { gross: Side; credit_notes: Side; net: Net; by_rate: Rate[]; lines_gap: { ht: string; tva: string; ttc: string } };

const cell = 'num whitespace-nowrap px-3 py-1.5';

/**
 * UX-21 — the compact HT / TVA / TTC reconciliation of the month (replaces the old « Synthèse » tab). Collapsed: one line with the
 * net figures. Expanded: gross invoicing, issued credit notes and net, then the split by VAT rate. All values are the issued documents' own.
 */
export default function BillingReconciliation({ data, monthText, initiallyOpen }: { data: Reconciliation; monthText: string; initiallyOpen: boolean }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(initiallyOpen);
    const rows: { key: string; label: string; v: { ht: string; tva: string; ttc: string }; tone?: string; strong?: boolean; sign?: boolean }[] = [
        { key: 'gross', label: t('ux21.rec.gross'), v: data.gross },
        { key: 'credit', label: t('ux21.rec.credits'), v: data.credit_notes, tone: 'text-danger', sign: true },
        { key: 'net', label: t('ux21.rec.net'), v: data.net, strong: true },
    ];
    // A deduction is shown with a minus only when it is not zero: no "-0,00".
    const money = (value: string, sign?: boolean) => (sign && Number(value) !== 0 ? `−${formatMoney(value)}` : formatMoney(value));
    const gap = Number(data.net.gap) !== 0 || Number(data.lines_gap.ttc) !== 0 || Number(data.lines_gap.tva) !== 0 || Number(data.lines_gap.ht) !== 0;

    return (
        <section aria-label={t('ux21.rec.title')} className="surface-card mb-4 p-0">
            <button type="button" aria-expanded={open} onClick={() => setOpen((v) => !v)} className="flex w-full cursor-pointer flex-wrap items-center gap-x-5 gap-y-1 px-4 py-2.5 text-start">
                <span className="text-[13px] font-semibold text-ink">{t('ux21.rec.title')}</span>
                <span className="text-[12px] text-ink-muted">{monthText} · {t('ux21.rec.docs').replace('{n}', String(data.gross.count)).replace('{m}', String(data.credit_notes.count))}</span>
                <span className="ms-auto flex flex-wrap items-center gap-x-5 gap-y-1 text-[13px]">
                    <span className="text-ink-muted">{t('ux21.rec.ht')} <strong className="num text-ink" dir="ltr">{formatMoney(data.net.ht)}</strong></span>
                    <span className="text-ink-muted">{t('ux21.rec.tva')} <strong className="num text-ink" dir="ltr">{formatMoney(data.net.tva)}</strong></span>
                    <span className="text-ink-muted">{t('ux21.rec.ttc')} <strong className="num text-ink" dir="ltr">{formatMoney(data.net.ttc)}</strong></span>
                    <span className="text-[12px] font-medium text-accent">{open ? t('ux21.rec.hide') : t('ux21.rec.show')}</span>
                </span>
            </button>
            {open && (
                <div className="border-t border-line px-4 pb-3 pt-2">
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[420px] text-sm">
                            <thead>
                                <tr className="text-[12px] text-ink-muted">
                                    <th className="px-3 py-1.5 text-start font-medium" />
                                    <th className="num px-3 py-1.5 font-medium">{t('ux21.rec.ht')}</th>
                                    <th className="num px-3 py-1.5 font-medium">{t('ux21.rec.tva')}</th>
                                    <th className="num px-3 py-1.5 font-medium">{t('ux21.rec.ttc')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.key} className={r.strong ? 'border-t border-line font-semibold' : ''}>
                                        <th className="px-3 py-1.5 text-start font-medium text-ink">{r.label}</th>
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
                                                <td className="num px-3 py-1" dir="ltr">{formatMoney(r.gross_ht)}</td>
                                                <td className="num px-3 py-1 text-danger" dir="ltr">{money(r.credit_ht, true)}</td>
                                                <td className="num px-3 py-1" dir="ltr">{formatMoney(r.net_ht)}</td>
                                                <td className="num px-3 py-1" dir="ltr">{formatMoney(r.net_tva)}</td>
                                                <td className="num px-3 py-1 font-medium" dir="ltr">{formatMoney(r.net_ttc)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    )}
                    {gap && <p className="mt-2 text-[12px] text-warning">{t('ux21.rec.gap').replace('{amount}', formatMoney(data.lines_gap.ttc))}</p>}
                    <p className="mt-2 text-[12px] text-ink-muted">{t('ux21.rec.defn')}</p>
                </div>
            )}
        </section>
    );
}
