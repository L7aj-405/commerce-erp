import EntryPanel, { type FoundVariant, type OwnEntry } from '@/components/inventory/counts/EntryPanel';
import HistoryPanel, { type HistoryEvent } from '@/components/inventory/counts/HistoryPanel';
import LinesPanel from '@/components/inventory/counts/LinesPanel';
import { CountErrors, CountStatusBadge, type CountCan, type CountLine, type CountSummary } from '@/components/inventory/counts/shared';
import VariancePanel, { type VarianceSummary } from '@/components/inventory/counts/VariancePanel';
import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink, DownloadLink } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import { Dialog } from '@/components/ui/Dialog';
import { TextAreaField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import InventoryLayout from '@/layouts/InventoryLayout';
import type { Paginated } from '@/pages/Inventory/Valuation/shared';
import { formatBusinessDate } from '@/utils/format';
import { Head, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

type Tab = 'lines' | 'entry' | 'variances' | 'history';
type Props = {
    count: CountSummary & {
        blind_restricted: boolean;
        notes: string | null;
        row_version: number;
        cancel_reason: string | null;
        archive_sha256: string | null;
        warehouse_id: number;
        history: HistoryEvent[];
    };
    tab: Tab;
    filters: { line_search: string; line_status: string; variance: boolean; found_search: string };
    lines: Paginated<CountLine>;
    progress: { total: number; counted: number };
    summary: VarianceSummary | null;
    own_entries: OwnEntry[];
    found_results: FoundVariant[];
    base_currency: string;
    can: CountCan;
};

export default function InventoryCountShow({ count, tab, filters, lines, progress, summary, own_entries, found_results, base_currency, can }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const [busy, setBusy] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const cancel = useForm({ reason: '' });
    const base = `/inventory/counts/${count.id}`;
    const frozen = count.mode === 'frozen' && ['counting', 'review', 'approved'].includes(count.status);

    const visit = (next: Tab, query: Record<string, string> = {}) => {
        const current: Record<string, string> = { tab: next };
        if (next === tab) {
            if (filters.line_search) current.line_search = filters.line_search;
            if (filters.line_status) current.line_status = filters.line_status;
            if (filters.found_search) current.found_search = filters.found_search;
            if (next === 'variances') current.variance = filters.variance ? '1' : '0';
        }
        const data = Object.fromEntries(Object.entries({ ...current, ...query }).filter(([, value]) => value !== ''));
        router.get(base, data, { preserveState: true, preserveScroll: true });
    };

    const act = async (action: 'start' | 'submit' | 'post' | 'close') => {
        const accepted = await confirm({
            title: t(`counts.confirm.${action}.title` as TranslationKey),
            description: t(`counts.confirm.${action}.help` as TranslationKey),
            confirmLabel: t(`counts.action.${action}` as TranslationKey),
        });
        if (!accepted) return;
        router.post(`${base}/${action}`, { row_version: count.row_version }, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    };
    const submitCancel = (event: FormEvent) => {
        event.preventDefault();
        cancel.post(`${base}/cancel`, { preserveScroll: true, onSuccess: () => setCancelling(false) });
    };

    const tabs: Tab[] = ['lines', ...(can.count ? (['entry'] as Tab[]) : []), ...(can.variances ? (['variances'] as Tab[]) : []), 'history'];

    return (
        <InventoryLayout wide>
            <Head title={count.number} />
            <PageHeader
                title={<bdi>{count.number}</bdi>}
                description={[count.title, count.warehouse, t(`counts.mode.${count.mode}` as TranslationKey), formatBusinessDate(count.count_date)].filter(Boolean).join(' · ')}
                actions={
                    <>
                        <ButtonLink href="/inventory/counts" variant="ghost">
                            {t('common.back')}
                        </ButtonLink>
                        {can.edit && (
                            <ButtonLink href={`${base}/edit`} variant="secondary">
                                {t('common.edit')}
                            </ButtonLink>
                        )}
                        {can.cancel && (
                            <Button
                                variant="danger"
                                onClick={() => {
                                    cancel.reset();
                                    cancel.clearErrors();
                                    setCancelling(true);
                                }}
                            >
                                {t('counts.action.cancel')}
                            </Button>
                        )}
                        {(['start', 'submit', 'post', 'close'] as const).map(
                            (action) =>
                                can[action] && (
                                    <Button key={action} disabled={busy} onClick={() => void act(action)}>
                                        {t(`counts.action.${action}` as TranslationKey)}
                                    </Button>
                                ),
                        )}
                    </>
                }
            />

            <div className="mb-4 flex flex-wrap items-center gap-3">
                <CountStatusBadge status={count.status} />
                {count.blind && <span className="text-[13px] text-ink-muted">{t('counts.blindBadge')}</span>}
                {count.status !== 'draft' && (
                    <span className="text-[13px] text-ink-muted" role="status">
                        {t('counts.progress').replace('{counted}', String(progress.counted)).replace('{total}', String(progress.total))}
                    </span>
                )}
                {can.sheet && (
                    <>
                        <DownloadLink href={`${base}/sheet/pdf`} variant="outline" size="sm">
                            {t('counts.sheet')} PDF
                        </DownloadLink>
                        <DownloadLink href={`${base}/sheet/xlsx`} variant="outline" size="sm">
                            {t('counts.sheet')} Excel
                        </DownloadLink>
                    </>
                )}
                {can.reports && (
                    <>
                        <DownloadLink href={`${base}/variance/pdf`} variant="outline" size="sm">
                            {t('counts.varianceReport')} PDF
                        </DownloadLink>
                        <DownloadLink href={`${base}/variance/xlsx`} variant="outline" size="sm">
                            {t('counts.varianceReport')} Excel
                        </DownloadLink>
                    </>
                )}
                {can.archive && (
                    <DownloadLink href={`${base}/archive`} size="sm">
                        {t('counts.archive')}
                    </DownloadLink>
                )}
            </div>

            <CountErrors />
            {frozen && (
                <Alert tone="warning" className="mb-4">
                    {t('counts.frozenWarning')}
                </Alert>
            )}
            {count.notes && <p className="mb-4 text-sm whitespace-pre-line text-ink-muted">{count.notes}</p>}
            {can.adjust && (
                <Alert tone="info" className="mb-4">
                    <span className="me-2">{t('counts.adjustHelp')}</span>
                    <ButtonLink href={`/inventory/stock?warehouse=${count.warehouse_id}`} variant="outline" size="sm">
                        {t('counts.adjustLink')}
                    </ButtonLink>
                </Alert>
            )}

            {count.status === 'draft' ? (
                <Alert tone="info">{t('counts.draftHelp')}</Alert>
            ) : (
                <>
                    <div role="tablist" aria-label={count.number} className="mb-4 flex gap-1 overflow-x-auto border-b border-line">
                        {tabs.map((key) => (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={tab === key}
                                onClick={() => visit(key)}
                                className={`cursor-pointer whitespace-nowrap border-b-2 px-4 py-2 text-sm focus-visible:outline-2 focus-visible:outline-accent ${tab === key ? 'border-accent font-semibold text-ink' : 'border-transparent text-ink-muted hover:text-ink'}`}
                            >
                                {t(`counts.tab.${key}` as TranslationKey)}
                            </button>
                        ))}
                    </div>
                    <div role="tabpanel">
                        {tab === 'lines' && (
                            <LinesPanel lines={lines} blind={count.blind_restricted} search={filters.line_search} status={filters.line_status} onQuery={(query) => visit('lines', query)} />
                        )}
                        {tab === 'entry' && (
                            <EntryPanel
                                base={base}
                                lines={lines}
                                search={filters.line_search}
                                foundSearch={filters.found_search}
                                ownEntries={own_entries}
                                foundResults={found_results}
                                onQuery={(query) => visit('entry', query)}
                            />
                        )}
                        {tab === 'variances' && (
                            <VariancePanel
                                base={base}
                                lines={lines}
                                summary={summary}
                                can={can}
                                currency={base_currency}
                                rowVersion={count.row_version}
                                search={filters.line_search}
                                varianceOnly={filters.variance}
                                onQuery={(query) => visit('variances', query)}
                            />
                        )}
                        {tab === 'history' && <HistoryPanel events={count.history} cancelReason={count.cancel_reason} sha={count.archive_sha256} />}
                    </div>
                </>
            )}

            <Dialog
                open={cancelling}
                onClose={() => setCancelling(false)}
                title={t('counts.cancelTitle')}
                description={t('counts.cancelHelp')}
                size="sm"
                danger
                footer={
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="secondary" onClick={() => setCancelling(false)}>
                            {t('common.close')}
                        </Button>
                        <Button type="submit" form="count-cancel" variant="danger-solid" loading={cancel.processing}>
                            {t('counts.action.cancel')}
                        </Button>
                    </div>
                }
            >
                <form id="count-cancel" onSubmit={submitCancel}>
                    <TextAreaField
                        label={t('counts.reason')}
                        required
                        minLength={3}
                        maxLength={1000}
                        value={cancel.data.reason}
                        onChange={(event) => cancel.setData('reason', event.target.value)}
                        error={(cancel.errors as Record<string, string>).reason ?? (cancel.errors as Record<string, string>).status}
                    />
                </form>
            </Dialog>
        </InventoryLayout>
    );
}
