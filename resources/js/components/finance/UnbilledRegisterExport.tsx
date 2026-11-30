import RegisterExport from '@/components/finance/RegisterExport';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { rangeText, type PdfLayout } from '@/utils/invoiceRegister';
import { unbilledExportQuery, type UnbilledFilters } from '@/utils/unbilledRegister';

type Props = {
    period: string;
    monthText: string;
    storeId: number | null;
    storeName: string | null;
    filters: UnbilledFilters;
    /** Matching orders of the active category, across every page. */
    total: number;
    layout: PdfLayout;
};

const BASE = '/finance/facturation/export';

/** The exports of the unbilled sales register. No ZIP: these orders have no issued invoice. */
export default function UnbilledRegisterExport({ period, monthText, storeId, storeName, filters, total, layout }: Props) {
    const { t } = useI18n();
    const key = (value: string) => value as TranslationKey;
    const applied: [string, string][] = [
        [t('common.period'), filters.period === 'all' ? t('fur.period.all') : monthText],
        [t('common.store'), storeName ?? t('common.allStores')],
        [t('fur.category'), t(key(`fur.cat.${filters.category}`))],
        ...(filters.search ? [[t('common.search'), filters.search] as [string, string]] : []),
        ...(filters.payment ? [[t('fur.payment'), t(key(`fur.payment.${filters.payment}`))] as [string, string]] : []),
        ...(filters.delivery ? [[t('fur.delivery'), t(key(`fur.delivery.${filters.delivery}`))] as [string, string]] : []),
        ...(filters.date_from || filters.date_to ? [[t(key(`fur.dateType.${filters.date_type}`)), rangeText(filters.date_from, filters.date_to)] as [string, string]] : []),
        ...(filters.age ? [[t('fur.age'), t(key(`fur.age.${filters.age}`))] as [string, string]] : []),
        [t('fur.orders'), String(total)],
    ];

    return (
        <RegisterExport
            urls={{ xlsx: `${BASE}/unbilled-xlsx`, pdf: `${BASE}/unbilled-pdf` }}
            query={() => unbilledExportQuery(period, storeId, filters)}
            total={total}
            layout={layout}
            columnKey={(column) => key(`fur.col.${column}`)}
            applied={applied}
            labels={{ count: t('fur.export.count'), empty: t('fur.export.empty'), description: t('fur.pdf.description') }}
            fallbackName="commandes-non-facturees"
        />
    );
}
