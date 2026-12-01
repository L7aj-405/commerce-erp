import { compatibleAccounts, positiveAmount, type Account, type PaymentDraft, type SettlementMode } from './pos-shared';

export type PaymentField = 'method' | 'amount' | 'account' | 'cash';

export type PaymentIssue = {
    code:
        | 'methodRequired'
        | 'amountRequired'
        | 'cashReceivedRequired'
        | 'cashReceivedTooLow'
        | 'accountMissing'
        | 'accountRequired'
        | 'fullAmountMismatch'
        | 'partialTooHigh';
    /** Payment row concerned; null for a rule about the sum of all rows. */
    index: number | null;
    field: PaymentField | null;
};

export type PaymentValidation = {
    issues: PaymentIssue[];
    /** The rows to submit. Only meaningful when `issues` is empty. */
    active: PaymentDraft[];
};

/** A row the cashier added and never filled in: the only kind that may be ignored. */
export function isUnusedPayment(payment: PaymentDraft): boolean {
    return !payment.method && payment.amount.trim() === '' && payment.reference.trim() === '' && payment.financial_account_id === '';
}

/**
 * Validates the intended payment BEFORE any row is filtered out or turned into a payload: an
 * incomplete row is reported, never silently dropped. The server re-validates everything.
 */
export function validatePayments(settlementMode: SettlementMode, payments: PaymentDraft[], total: string, financialAccounts: Account[]): PaymentValidation {
    if (settlementMode === 'deferred') return { issues: [], active: [] };

    const issues: PaymentIssue[] = [];
    const active: PaymentDraft[] = [];

    payments.forEach((payment, index) => {
        if (isUnusedPayment(payment)) return;
        active.push(payment);
        const amount = positiveAmount(payment.amount);

        if (!payment.method) issues.push({ code: 'methodRequired', index, field: 'method' });
        if (amount <= 0) issues.push({ code: 'amountRequired', index, field: 'amount' });
        if (!payment.method) return;

        if (payment.method === 'cash' && amount > 0) {
            if (!payment.cash_received) issues.push({ code: 'cashReceivedRequired', index, field: 'cash' });
            else if (positiveAmount(payment.cash_received) < amount) issues.push({ code: 'cashReceivedTooLow', index, field: 'cash' });
        }

        const compatible = compatibleAccounts(payment.method, financialAccounts);
        if (compatible.length === 0) issues.push({ code: 'accountMissing', index, field: 'account' });
        else if (!compatible.some((account) => account.id === payment.financial_account_id)) issues.push({ code: 'accountRequired', index, field: 'account' });
    });

    if (active.length === 0) {
        return { issues: [{ code: 'methodRequired', index: 0, field: 'method' }], active };
    }

    const paid = active.reduce((carry, payment) => carry + positiveAmount(payment.amount), 0);
    if (paid > 0) {
        if (settlementMode === 'full' && Math.abs(Number(total) - paid) > 0.00005) issues.push({ code: 'fullAmountMismatch', index: null, field: null });
        if (settlementMode === 'partial' && paid >= Number(total)) issues.push({ code: 'partialTooHigh', index: null, field: null });
    }

    return { issues, active };
}
