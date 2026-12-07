import { ParentTabs, useCurrentPath, useSection } from '@/components/finance/FinanceClientsKit';
import ReceivablesRegister, { type Queue, type QueueRow } from '@/components/finance/ReceivablesRegister';
import { AgingSection, DuesSection, ForecastSection, RemindersSection } from '@/components/finance/ReceivableSections';
import type { Aging, Forecast, Reminders } from '@/components/finance/ReceivableSections';
import FinanceFilters, { type FinancePosition, type FinanceStore } from '@/components/finance/FinanceFilters';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import ApplicationShell from '@/layouts/ApplicationShell';
import { formatBusinessDate, type MoneyValue } from '@/utils/format';
import { Head, usePage } from '@inertiajs/react';

type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    asOf: string;
    position: FinancePosition;
    storeId: number | null;
    stores: FinanceStore[];
    total: MoneyValue;
    orders: { data: QueueRow[]; links: LinkData[]; total: number; from?: number | null; to?: number | null };
    aging?: Aging | null;
    forecast?: Forecast | null;
    reminders?: Reminders | null;
    queue?: Queue | null;
    reminderCustomerId?: number | null;
    openingByCurrency?: Record<string, string>;
    can?: { export: boolean; monthEnd: boolean };
};

export default function FinanceCreances({ organization, period, asOf, position, storeId, stores, total, orders, aging, forecast, reminders, queue, reminderCustomerId, openingByCurrency, can }: Props) {
    const { t } = useI18n();
    const path = useCurrentPath();
    const current = usePage().url;
    const section = useSection(['receivables', 'dues', 'aging', 'reminders', 'forecasts'] as const, 'receivables');
    return (
        <ApplicationShell wide>
            <Head title={`${t('finance.receivables.title')} — Finance`} />
            <PageHeader
                title={t('finance.receivables.title')}
                description={`${organization.name} · ${t(`ctx.position.${position.kind}` as const)} ${formatBusinessDate(asOf)}`}
            />
            <ParentTabs group="receivables" active={section} />
            <FinanceFilters path={path} extra={{ section }} period={period} storeId={storeId} stores={stores} position={position} showMonth={false} />

            {section === 'receivables' && queue && <ReceivablesRegister queue={queue} orders={orders} asOf={asOf} path={path} total={total} />}
            {/* Future: due dates (no payment-terms field exists), aged balance, reminders (no automation), customer forecasts. */}
            {section === 'dues' && <DuesSection forecast={forecast ?? null} />}
            {section === 'aging' && <AgingSection openingByCurrency={openingByCurrency} aging={aging ?? null} canExport={Boolean(can?.export)} query={new URLSearchParams({ month: period, ...(storeId ? { store_id: String(storeId) } : {}), ...(position.explicit ? { as_of: position.date } : {}) }).toString()} />}
            {section === 'reminders' && <RemindersSection reminders={reminders ?? null} initialCustomerId={reminderCustomerId ?? null} />}
            {section === 'forecasts' && <ForecastSection forecast={forecast ?? null} monthEnd={Boolean(can?.monthEnd)} />}
        </ApplicationShell>
    );
}
