import RegisterExport from '@/components/finance/RegisterExport';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { exportQuery, rangeText, type PdfLayout, type RegisterFilters } from '@/utils/invoiceRegister';

type Props = {
    period: string;
    monthText: string;
    storeId: number | null;
    storeName: string | null;
    filters: RegisterFilters;
    /** Matching invoices across every page. */
    total: number;
    layout: PdfLayout;
};

const BASE = '/finance/facturation/export';

/** The exports of the invoice register: XLSX, PDF report and the ZIP of the official invoice PDFs. */
export default function InvoiceRegisterExport({ period, monthText, storeId, storeName, filters, total, layout }: Props) {
    const { t } = useI18n();
    const applied: [string, string][] = [
        [t('common.period'), monthText],
        [t('common.store'), storeName ?? t('common.allStores')],
        ...(filters.search ? [[t('common.search'), filters.search] as [string, string]] : []),
        ...(filters.date_from || filters.date_to
            ? [[t(filters.date_type === 'due' ? 'fir.dateType.due' : 'fir.dateType.invoice'), rangeText(filters.date_from, filters.date_to)] as [string, string]]
            : []),
        ...(filters.status ? [[t('common.status'), t(`fir.status.${filters.status}` as TranslationKey)] as [string, string]] : []),
        [t('fir.pdf.invoices'), String(total)],
    ];

    return (
        <RegisterExport
            urls={{ xlsx: `${BASE}/xlsx`, pdf: `${BASE}/pdf`, zip: `${BASE}/invoices-zip` }}
            query={() => exportQuery(period, storeId, filters)}
            total={total}
            layout={layout}
            columnKey={(key) => `fir.col.${key}` as TranslationKey}
            applied={applied}
            labels={{ count: t('fir.export.count'), empty: t('fir.export.empty'), description: t('fir.pdf.description') }}
            fallbackName={`facturation-${period}`}
        />
    );
}
