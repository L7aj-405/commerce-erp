import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import InventoryLayout from '@/layouts/InventoryLayout';
import { Head } from '@inertiajs/react';
import OpeningEditor, { type OpeningLineInput } from './OpeningEditor';

type Props = { valuation: null; lines: OpeningLineInput[]; base_currency: string; today: string };

export default function OpeningValuationForm({ valuation, lines, base_currency, today }: Props) {
    const { t } = useI18n();

    return (
        <InventoryLayout width="reading">
            <Head title={t('valuation.opening.new')} />
            <PageHeader title={t('valuation.opening.new')} description={t('valuation.openings.description')} />
            <OpeningEditor valuation={valuation} lines={lines} baseCurrency={base_currency} today={today} />
        </InventoryLayout>
    );
}
