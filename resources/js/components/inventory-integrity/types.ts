import type { TranslationKey } from '@/i18n/translations';

/** Mirrors App\Services\Inventory\Integrity (scanner, reconciliation results, records). */
export type Stock = { on_hand: string; reserved: string; available: string };

export type Blocker = { code: string; params: Record<string, string> };

export type Anomaly = {
    key: string;
    type: string;
    /** null when an uncovered order has no warehouse to point at. */
    warehouse_id: number | null;
    product_variant_id: number;
    warehouse: string | null;
    sku: string | null;
    product: string | null;
    product_id: number | null;
    quantity: string;
    repair: 'reconcile_reserved' | 'release_orphan' | null;
    blockers: Blocker[];
    details: Record<string, string | number | null>;
    state: Stock | null;
    proposed: Stock | null;
    fingerprint: string | null;
    order_id: number | null;
    reservation_id: number | null;
    return_id: number | null;
    resolved?: boolean;
};

export type PreviewItem = Anomaly | { key: string; type: null; repair: null; resolved: true };

export type CorrectionResult = {
    key: string;
    status: 'applied' | 'refused' | 'resolved' | 'failed';
    code: string;
    message: string;
    type: string | null;
    sku: string | null;
    warehouse: string | null;
    blockers: Blocker[];
    before: Stock | null;
    after: Stock | null;
    audit_id: number | null;
};

export type Records = {
    reservations: { id: number; quantity: string; status: string; reference_type: string; reference_id: number | null; reference: string | null; created_at: string }[];
    orders: { id: number; order_number: string; status: string; fulfillment_status: string; quantity: string; allocated: string | null; reservation_id: number | null; reservation_status: string | null }[];
    procurements: { id: number; procurement_number: string; status: string; quantity: string; sales_order_id: number | null }[];
    transfers: { id: number; request_number: string; status: string; quantity: string }[];
    movements: { id: number; movement_type: string; quantity: string; quantity_before: string; quantity_after: string; reference: string | null; created_at: string }[];
    vanished_reservations: { id: number; quantity: string | null; last_event: string; created_at: string }[];
    data_resets: { id: number; created_at: string; scope: string | null; reservations_deleted: number | null; defective_version: boolean }[];
};

export const typeKey = (type: string) => `integrity.type.${type}` as TranslationKey;
export const typeHelpKey = (type: string) => `integrity.help.${type}` as TranslationKey;

/** Translated reason, with the server's parameters (e.g. order numbers) filled in. */
export function blockerText(t: (key: TranslationKey) => string, blocker: Blocker): string {
    return Object.entries(blocker.params ?? {}).reduce(
        (text, [name, value]) => text.replace(`{${name}}`, value),
        t(`integrity.blocker.${blocker.code}` as TranslationKey),
    );
}

/** Only anomalies with a safe correction can be selected. */
export const isSelectable = (anomaly: Anomaly) => anomaly.repair !== null && anomaly.fingerprint !== null;

/** The server requires a reason of at least this length. */
export const MIN_REASON = 5;

/** Applying needs at least one safe record, a reason and an explicit confirmation. */
export function canApply(items: PreviewItem[], reason: string, confirmed: boolean): boolean {
    return confirmed && reason.trim().length >= MIN_REASON && items.some((item) => item.repair !== null);
}

/** What is sent to the server: exactly what was previewed, with its fingerprint. */
export function applyPayload(items: PreviewItem[]): { key: string; fingerprint: string }[] {
    return items.flatMap((item) => ('fingerprint' in item && item.repair !== null && item.fingerprint ? [{ key: item.key, fingerprint: item.fingerprint }] : []));
}
