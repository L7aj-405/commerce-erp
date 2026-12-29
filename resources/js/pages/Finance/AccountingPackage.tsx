import FinanceFilters, { type FinanceStore } from '@/components/finance/FinanceFilters';
import { Button, DownloadLink } from '@/components/ui/Button';
import { SectionHeading } from '@/components/ui/FinanceVisuals';
import { MetricCard } from '@/components/ui/MetricCard';
import PageHeader from '@/components/ui/PageHeader';
import { Spinner } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/toast';
import { FileTextIcon, LandmarkIcon, UndoIcon, WalletIcon } from '@/components/ui/icons';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatMoney, isMoneyNegative, type MoneyValue } from '@/utils/format';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';

type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    stores: FinanceStore[];
    summary: { gross: MoneyValue; refunds: MoneyValue; net: MoneyValue; in_count: number; out_count: number };
    documents: { invoices_issued: number; credit_notes_issued: number; referenced: number };
    can: { situation: boolean; registers: boolean; payments: boolean; purchases: boolean; inventoryClosing: boolean };
};

type Part = { key: string; label: TranslationKey; hint: TranslationKey; needs?: 'situation' | 'registers' | 'purchases' | 'inventoryClosing'; checked: boolean };

const PARTS: Part[] = [
    { key: 'dossier', label: 'finance.pkg.part.dossier', hint: 'finance.pkg.part.dossierHint', checked: true },
    { key: 'ca_report', label: 'finance.pkg.part.caReport', hint: 'finance.pkg.part.caReportHint', checked: false },
    { key: 'invoices_pdf', label: 'finance.pkg.part.invoicesPdf', hint: 'finance.pkg.part.invoicesPdfHint', checked: true },
    { key: 'credit_notes_pdf', label: 'finance.pkg.part.creditNotesPdf', hint: 'finance.pkg.part.creditNotesPdfHint', checked: true },
    { key: 'invoices_excel', label: 'finance.pkg.part.invoicesExcel', hint: 'finance.pkg.part.invoicesExcelHint', checked: false },
    { key: 'invoice_register', label: 'finance.pkg.part.invoiceRegister', hint: 'finance.pkg.part.invoiceRegisterHint', needs: 'registers', checked: false },
    { key: 'situation', label: 'finance.pkg.part.situation', hint: 'finance.pkg.part.situationHint', needs: 'situation', checked: false },
    { key: 'purchase_journal', label: 'finance.pkg.part.purchaseJournal', hint: 'finance.pkg.part.purchaseJournalHint', needs: 'purchases', checked: false },
    { key: 'purchase_vat', label: 'finance.pkg.part.purchaseVat', hint: 'finance.pkg.part.purchaseVatHint', needs: 'purchases', checked: false },
    { key: 'supplier_invoice_register', label: 'finance.pkg.part.supplierInvoiceRegister', hint: 'finance.pkg.part.supplierInvoiceRegisterHint', needs: 'purchases', checked: false },
    { key: 'supplier_invoice_attachments', label: 'finance.pkg.part.supplierInvoiceAttachments', hint: 'finance.pkg.part.supplierInvoiceAttachmentsHint', needs: 'purchases', checked: false },
    { key: 'inventory_closing', label: 'finance.pkg.part.inventory_closing', hint: 'finance.pkg.part.inventory_closingHint', needs: 'inventoryClosing', checked: false },
];

/**
 * Trésorerie → Clôture mensuelle → Dossier comptable. A launcher, not a second report: every figure comes from the movement
 * register, every file from the generator the standalone register already exports with. Registers keep their own export buttons.
 */
export default function AccountingPackage({ organization, period, periodLabel, storeId, stores, summary, documents, can }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [busy, setBusy] = useState(false);
    const available = PARTS.filter((p) => !p.needs || can[p.needs]);
    const [selected, setSelected] = useState<string[]>(available.filter((p) => p.checked).map((p) => p.key));
    const q = new URLSearchParams({ month: period, ...(storeId ? { store_id: String(storeId) } : {}) }).toString();
    const netNegative = isMoneyNegative(summary.net);

    const downloadZip = async (href: string, filename: string) => {
        if (busy) return;
        setBusy(true);
        try {
            const response = await fetch(href, { headers: { Accept: 'application/json' } });
            if (!response.ok) {
                const data = (await response.json().catch(() => ({}))) as { message?: string };
                toast.error(data.message ?? t('finance.cash.packageExportFailed'));
                return;
            }
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch {
            toast.error(t('finance.cash.packageExportFailed'));
        } finally {
            setBusy(false);
        }
    };

    const individual: { label: TranslationKey; links: { label: string; href: string }[]; show: boolean }[] = [
        { label: 'finance.pkg.ind.dossier', show: true, links: [{ label: 'Excel', href: `/finance/ca-encaisse/export/dossier?${q}` }] },
        { label: 'finance.pkg.ind.collections', show: true, links: [{ label: 'Excel', href: `/finance/ca-encaisse/export/xlsx?${q}` }, { label: 'PDF', href: `/finance/ca-encaisse/export/pdf?${q}&orientation=landscape` }] },
        { label: 'finance.pkg.ind.invoices', show: can.registers, links: [{ label: 'Excel', href: `/finance/facturation/export/xlsx?${q}` }, { label: 'PDF', href: `/finance/facturation/export/pdf?${q}` }, { label: 'ZIP', href: `/finance/facturation/export/invoices-zip?${q}` }] },
        { label: 'finance.pkg.ind.advances', show: can.registers, links: [{ label: 'CSV', href: `/finance/clients/avances/export/csv?${q}` }, { label: 'Excel', href: `/finance/clients/avances/export/xlsx?${q}` }] },
        { label: 'finance.pkg.ind.journal', show: can.registers, links: [{ label: 'CSV', href: `/finance/clients/journal/export/csv?${q}` }, { label: 'Excel', href: `/finance/clients/journal/export/xlsx?${q}` }] },
        { label: 'finance.pkg.ind.situation', show: can.situation, links: [{ label: 'Excel', href: `/finance/situation-fin-de-mois/export/xlsx?${q}` }] },
    ];

    return (
        <ApplicationShell wide>
            <Head title={`${t('nav.accountingPackage')} — Finance`} />
            <PageHeader title={t('nav.accountingPackage')} description={`${organization.name} · ${periodLabel} · ${stores.find((s) => s.id === storeId)?.name ?? t('common.allStores')} · ${t('finance.pkg.description')}`} />
            <FinanceFilters path="/finance/dossier-comptable" period={period} storeId={storeId} stores={stores} />

            <section aria-label={t('finance.pkg.summary')} className="mb-6">
                <div className="grid gap-3 sm:grid-cols-3">
                    <MetricCard icon={<WalletIcon size={18} />} tone="positive" label={t('finance.cash.gross')} value={<bdi>{formatMoney(summary.gross)}</bdi>} helper={`${summary.in_count} ${t('finance.pkg.movements')}`} />
                    <MetricCard icon={<UndoIcon size={18} />} tone="warning" label={t('finance.cash.refunds')} value={<bdi>{formatMoney(summary.refunds)}</bdi>} helper={`${summary.out_count} ${t('finance.pkg.movements')}`} />
                    <MetricCard icon={<LandmarkIcon size={18} />} tone={netNegative ? 'negative' : 'neutral'} label={t('finance.cash.net')} value={<bdi>{formatMoney(summary.net)}</bdi>} helper={<Link href={`/finance/ca-encaisse?${q}`} className="underline">{t('finance.pkg.seeMovements')}</Link>} />
                </div>
                <p className="mt-3 text-[13px] text-ink-muted">
                    {documents.invoices_issued} {t('finance.pkg.invoicesIssued')} · {documents.credit_notes_issued} {t('finance.pkg.creditNotesIssued')} · {documents.referenced} {t('finance.pkg.referenced')}
                </p>
            </section>

            <div className="grid gap-4 lg:grid-cols-2">
                <section className="surface-card flex flex-col gap-3 p-5" aria-label={t('finance.pkg.complete')}>
                    <SectionHeading icon={<FileTextIcon size={18} />} title={t('finance.pkg.complete')} />
                    <p className="text-sm text-ink-muted">{t('finance.pkg.completeHint')}</p>
                    <div className="mt-auto">
                        <Button type="button" disabled={busy} aria-busy={busy || undefined} onClick={() => downloadZip(`/finance/ca-encaisse/export/full-package?${q}`, `Package_CA_${period}.zip`)}>
                            {busy ? <Spinner size="xs" /> : null} {t('finance.cash.dossierZip')}
                        </Button>
                    </div>
                </section>

                <section className="surface-card flex flex-col gap-3 p-5" aria-label={t('finance.pkg.custom')}>
                    <SectionHeading icon={<FileTextIcon size={18} />} title={t('finance.pkg.custom')} />
                    <fieldset className="space-y-2">
                        <legend className="sr-only">{t('finance.pkg.custom')}</legend>
                        {available.map((part) => (
                            <label key={part.key} className="flex cursor-pointer items-start gap-2.5 text-sm">
                                <input
                                    type="checkbox"
                                    className="mt-0.5 size-4 accent-primary"
                                    checked={selected.includes(part.key)}
                                    onChange={(e) => setSelected((cur) => (e.target.checked ? [...cur, part.key] : cur.filter((k) => k !== part.key)))}
                                />
                                <span><span className="font-medium text-ink">{t(part.label)}</span><span className="block text-[12px] text-ink-faint">{t(part.hint)}</span></span>
                            </label>
                        ))}
                    </fieldset>
                    <div className="mt-auto">
                        <Button
                            type="button"
                            variant="secondary"
                            disabled={busy || selected.length === 0}
                            onClick={() => downloadZip(`/finance/dossier-comptable/export?${q}&${selected.map((k) => `parts[]=${k}`).join('&')}`, `Dossier_comptable_personnalise_${period}.zip`)}
                        >
                            {t('finance.pkg.downloadSelection')} ({selected.length})
                        </Button>
                    </div>
                </section>
            </div>

            <section className="mt-6" aria-label={t('finance.pkg.individual')}>
                <SectionHeading title={t('finance.pkg.individual')} />
                <p className="mb-3 text-[13px] text-ink-muted">{t('finance.pkg.individualHint')}</p>
                <ul className="divide-y divide-line rounded-card border border-line bg-surface">
                    {individual.filter((row) => row.show).map((row) => (
                        <li key={row.label} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                            <span className="text-sm font-medium text-ink">{t(row.label)}</span>
                            <span className="flex flex-wrap gap-2">
                                {row.links.map((link) => <DownloadLink key={link.href} href={link.href} size="sm" variant="secondary">{link.label}</DownloadLink>)}
                            </span>
                        </li>
                    ))}
                    {can.payments && (
                        <li className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                            <span className="text-sm font-medium text-ink">{t('finance.pkg.ind.accounts')}</span>
                            <Link href="/financial-accounts" className="text-sm underline">{t('finance.pkg.ind.accountsHint')}</Link>
                        </li>
                    )}
                </ul>
                <p className="mt-3 text-[13px] text-ink-muted">{t('finance.pkg.situationNote')}</p>
            </section>
        </ApplicationShell>
    );
}
