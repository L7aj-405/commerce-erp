import { Alert } from '@/components/ui/Alert';
import { Badge, type StatusVariant } from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import { usePage } from '@inertiajs/react';

/* INV-01: types and display helpers of the physical count pages. Quantities are decimal strings from the server. */

export type CountSummary = {
    id: number;
    number: string;
    title: string | null;
    warehouse: string | null;
    mode: 'cut_off' | 'frozen';
    blind: boolean;
    status: string;
    count_date: string;
    line_count: number;
};

export type CountCan = {
    edit: boolean;
    start: boolean;
    count: boolean;
    submit: boolean;
    recount: boolean;
    approve: boolean;
    post: boolean;
    cancel: boolean;
    close: boolean;
    sheet: boolean;
    variances: boolean;
    reports: boolean;
    archive: boolean;
    costs: boolean;
    adjust: boolean;
};

/** Restricted fields are absent (not just hidden) for a blind member. */
export type CountLine = {
    id: number;
    sku: string | null;
    reference: string | null;
    barcode: string | null;
    product: string | null;
    variant: string | null;
    round: number;
    added_during_count: boolean;
    status: string;
    own_quantity: string | null;
    snapshot_on_hand?: string;
    snapshot_reserved?: string;
    snapshot_in_transit?: string;
    snapshot_quarantine?: string;
    expected_quantity?: string | null;
    counted_quantity?: string | null;
    variance_quantity?: string | null;
    variance_unit_cost?: string | null;
    variance_value?: string | null;
    approvals_required?: number;
    approvers?: string[];
    counters?: string[];
    posted_movement_id?: number | null;
    can_approve?: boolean;
    refusal?: string | null;
};

const statusVariants: Record<string, StatusVariant> = {
    draft: 'neutral',
    counting: 'info',
    review: 'warning',
    approved: 'accent',
    posted: 'success',
    closed: 'success',
    cancelled: 'danger',
};
const lineVariants: Record<string, StatusVariant> = {
    pending: 'neutral',
    counted: 'info',
    recount_requested: 'warning',
    approved: 'success',
    posted: 'success',
};

export function CountStatusBadge({ status }: { status: string }) {
    const { t } = useI18n();

    return <Badge variant={statusVariants[status] ?? 'neutral'}>{t(`counts.status.${status}` as TranslationKey)}</Badge>;
}

export function LineStatusBadge({ status }: { status: string }) {
    const { t } = useI18n();

    return (
        <Badge size="sm" variant={lineVariants[status] ?? 'neutral'}>
            {t(`counts.lineStatus.${status}` as TranslationKey)}
        </Badge>
    );
}

export function ArticleName({ line }: { line: { product: string | null; variant: string | null; sku: string | null; barcode?: string | null } }) {
    const { t } = useI18n();

    return (
        <div className="min-w-0">
            <span className="block truncate font-semibold text-ink">{line.product ?? '—'}</span>
            <span className="block truncate text-xs text-ink-muted">
                {line.variant ?? t('inventory.mainVariant')} · <bdi dir="ltr">{line.sku || line.barcode || '—'}</bdi>
            </span>
        </div>
    );
}

/** Every server refusal of the page (messages are produced by the domain actions). */
export function CountErrors() {
    const errors = (usePage().props.errors ?? {}) as Record<string, string>;
    const messages = [...new Set(Object.values(errors))];
    if (messages.length === 0) return null;

    return (
        <Alert tone="danger" className="mb-4">
            {messages.join(' ')}
        </Alert>
    );
}
