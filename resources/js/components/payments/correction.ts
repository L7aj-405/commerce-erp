import type { ChoiceAccount } from './paymentChoice';

export type CorrectionInvoice = {
    id: number;
    invoice_number: string | null;
    version: number;
    status: 'draft' | 'issued';
    payment_method_summary: string | null;
    differs: boolean;
    sales_order_id: number;
};

export type CorrectionSide = { id: number; payment_number: string; method: string; account: string; reference: string | null };

export type PaymentCorrectionData = {
    permitted: boolean;
    blockers: string[];
    submit_url: string;
    accounts: Array<ChoiceAccount & { code: string }>;
    invoices: CorrectionInvoice[];
    history: Array<{
        id: number;
        original: CorrectionSide;
        replacement: CorrectionSide;
        reason: string;
        corrected_by: string | null;
        corrected_at: string | null;
    }>;
};

export type CorrectionDraft = { method: string; financial_account_id: string; reference: string; reason: string };
export type CurrentPayment = { method: string; financial_account_id: number; reference: string | null };

export const canCorrect = (data: PaymentCorrectionData): boolean => data.permitted && data.blockers.length === 0;

/** The first reason the draft cannot be reviewed, as a translation key suffix, or null. */
export function correctionProblem(draft: CorrectionDraft, current: CurrentPayment, accounts: ChoiceAccount[]) {
    if (!draft.method) return 'selectMethod' as const;
    if (!accounts.some((a) => String(a.id) === draft.financial_account_id && a.accepted_methods.includes(draft.method))) return 'accountRequired' as const;
    const unchanged =
        draft.method === current.method && draft.financial_account_id === String(current.financial_account_id) && draft.reference.trim() === (current.reference ?? '').trim();
    if (unchanged) return 'noChange' as const;

    return draft.reason.trim().length < 3 ? ('reasonRequired' as const) : null;
}
